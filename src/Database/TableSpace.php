<?php
/**
 * How much room StageBridge's own tables take, and giving it back.
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

use StageBridge\Deploy\DeploymentService;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\SystemClock;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the planned items of checks nobody approved, then rebuilds a table that holds mostly free space.
 *
 * Each check stores what it found, and a newer check replaces it. The
 * replaced check is cancelled, never runs and has nothing to undo, but its
 * items stayed for good. Only those go: the check itself stays, and so does
 * every item of a pull, push or undo that was approved, whatever its age,
 * because Undo, History and the times of a baseline read them. Undo data and
 * full backups are never touched here: RecoveryService::collect_garbage()
 * removes them when their keep time is over.
 */
final class TableSpace {

	/**
	 * When a table was last rebuilt, a time. Not autoloaded.
	 */
	public const REBUILT_OPTION = 'stagebridge_tables_rebuilt';

	/**
	 * Seconds a cancelled check keeps its items. A page left open can still ask for a new check that
	 * takes over the choices made in it.
	 */
	public const GRACE = 86400;

	/**
	 * Items removed by one statement.
	 */
	private const BATCH = 500;

	/**
	 * Free bytes inside a table before a rebuild is worth it.
	 */
	public const REBUILD_BYTES = 33554432;

	/**
	 * Seconds between rebuilds by the daily clean up. A server that keeps every table in one file
	 * reports the free space of that file for each of them, and no rebuild makes it smaller.
	 */
	private const REBUILD_EVERY = 604800;

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Schema.
	 *
	 * @var Schema
	 */
	private $schema;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param \wpdb      $wpdb   Database.
	 * @param Schema     $schema Schema.
	 * @param Clock|null $clock  Clock, the system clock when null.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, ?Clock $clock = null ) {
		$this->wpdb   = $wpdb;
		$this->schema = $schema;
		$this->clock  = $clock ?? new SystemClock();
	}

	/**
	 * For the current site.
	 */
	public static function for_current_site(): self {
		global $wpdb;
		return new self( $wpdb, Installer::for_wpdb( $wpdb )->schema() );
	}

	/**
	 * Bytes StageBridge's tables use, and the free bytes inside their files.
	 *
	 * @return array{used: int, free: int, tables: array<string, array{used: int, free: int}>}
	 */
	public function usage(): array {
		$wpdb  = $this->wpdb;
		$names = $this->schema->table_names();
		$total = array(
			'used'   => 0,
			'free'   => 0,
			'tables' => array(),
		);

		// MySQL 8 remembers these numbers for a day. MariaDB and older servers have no such setting and refuse it.
		$previous = $wpdb->suppress_errors( true );
		$wpdb->query( 'SET SESSION information_schema_stats_expiry = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fresh numbers for this request only.
		$wpdb->suppress_errors( $previous );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Sizes of StageBridge's own tables, never cached.
			$wpdb->prepare(
				'SELECT TABLE_NAME AS name, DATA_LENGTH + INDEX_LENGTH AS used, DATA_FREE AS free FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode( ', ', array_fill( 0, count( $names ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are added; arguments match them.
				array_values( $names )
			),
			ARRAY_A
		);
		$keys = array_flip( $names );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$key = $keys[ (string) $row['name'] ] ?? null;
			if ( null === $key ) {
				continue;
			}
			$total['tables'][ $key ] = array(
				'used' => (int) $row['used'],
				'free' => (int) $row['free'],
			);
			$total['used']          += (int) $row['used'];
			$total['free']          += (int) $row['free'];
		}
		return $total;
	}

	/**
	 * Give the free space inside the tables back. Goes last, after everything that removes rows.
	 *
	 * @param bool $asked Whether a person asked for it, so a recent rebuild does not hold the next one.
	 * @return array{rebuilt: list<string>, freed: int} Freed is the bytes the tables gave back.
	 */
	public function rebuild( bool $asked = false ): array {
		$result = array(
			'rebuilt' => array(),
			'freed'   => 0,
		);
		/**
		 * Filters whether StageBridge may rebuild its own tables. Return false where that is not wanted, for example on a replicated database.
		 *
		 * @param bool $rebuild Whether to rebuild tables that are mostly empty.
		 */
		if ( ! apply_filters( 'stagebridge_rebuild_tables', true ) || $this->working() ) {
			return $result;
		}
		$now  = (int) $this->clock->now();
		$last = (int) get_option( self::REBUILT_OPTION, 0 );
		if ( ! $asked && $last > 0 && $now - $last < self::REBUILD_EVERY ) {
			return $result;
		}

		$before = $this->usage();
		$wanted = self::worth_rebuilding( $before['tables'] );
		if ( array() === $wanted ) {
			return $result;
		}
		// Noted first: a rebuild the server cuts off is not started again by every daily run.
		update_option( self::REBUILT_OPTION, $now, false );
		foreach ( $wanted as $key ) {
			if ( $this->rebuild_table( $key ) ) {
				$result['rebuilt'][] = $key;
			}
		}
		$after           = $this->usage();
		$result['freed'] = max( 0, $before['used'] + $before['free'] - $after['used'] - $after['free'] );
		return $result;
	}

	/**
	 * Tables whose free space is large, and at least a quarter of what they use.
	 *
	 * @param array<string, array{used: int, free: int}> $tables Sizes by table key.
	 * @return list<string>
	 */
	public static function worth_rebuilding( array $tables ): array {
		$wanted = array();
		foreach ( $tables as $key => $size ) {
			if ( $size['free'] >= self::REBUILD_BYTES && $size['free'] * 4 >= $size['used'] ) {
				$wanted[] = $key;
			}
		}
		return $wanted;
	}

	/**
	 * Remove the items of old cancelled checks, a batch per statement.
	 *
	 * @param float $seconds Most seconds.
	 * @return array{items: int, more: bool}
	 */
	public function prune( float $seconds = 15.0 ): array {
		$wpdb    = $this->wpdb;
		$items   = $this->schema->table( 'job_items' );
		$began   = microtime( true );
		$removed = 0;
		$after   = 0;
		$held    = $this->replaced_by_open_checks();
		if ( null === $held ) {
			return array(
				'items' => 0,
				'more'  => false,
			);
		}
		while ( true ) {
			$id = $this->next_check( $after );
			if ( null === $id ) {
				return array(
					'items' => $removed,
					'more'  => false,
				);
			}
			$after = $id;
			if ( isset( $held[ $id ] ) ) {
				continue;
			}
			do {
				// A row that holds a result, or that was ever run, is not a plan any more and stays.
				$count    = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Items of a check that never ran.
					$wpdb->prepare(
						'DELETE FROM %i WHERE job_id = %d AND status IN (%s, %s, %s) AND attempts = 0 AND (result IS NULL OR result IN (%s, %s, %s)) LIMIT %d',
						$items,
						$id,
						ItemStatus::PENDING,
						ItemStatus::CONFLICT,
						ItemStatus::SKIPPED,
						'',
						'[]',
						'{}',
						self::BATCH
					)
				);
				$removed += (int) $count;
				if ( microtime( true ) - $began >= $seconds ) {
					return array(
						'items' => $removed,
						'more'  => false !== $count,
					);
				}
			} while ( is_int( $count ) && $count >= self::BATCH );
			if ( false === $count ) {
				// Busy or refused: the next run goes on.
				return array(
					'items' => $removed,
					'more'  => false,
				);
			}
		}
	}

	/**
	 * The next cancelled check that still has items: never started, and without an undo checkpoint.
	 *
	 * @param int $after Only jobs with a larger ID.
	 */
	private function next_check( int $after ): ?int {
		$wpdb = $this->wpdb;
		$id   = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live job state, never cached.
			$wpdb->prepare(
				'SELECT j.id FROM %i j WHERE j.job_type = %s AND j.status = %s AND j.id > %d AND j.started_at IS NULL AND j.finished_at IS NOT NULL AND j.finished_at <= %s AND EXISTS (SELECT 1 FROM %i i WHERE i.job_id = j.id) AND NOT EXISTS (SELECT 1 FROM %i s WHERE s.job_id = j.id) ORDER BY j.id LIMIT 1',
				$this->schema->table( 'jobs' ),
				DeploymentService::JOB_TYPE,
				JobStatus::CANCELLED,
				$after,
				UtcDatetime::format( (int) $this->clock->now() - self::GRACE ),
				$this->schema->table( 'job_items' ),
				$this->schema->table( 'snapshots' )
			)
		);
		return null === $id ? null : (int) $id;
	}

	/**
	 * Checks an open check replaced: it copies the choices made in them while it is planned.
	 *
	 * @return array<int, true>|null Null when the jobs cannot be read.
	 */
	private function replaced_by_open_checks(): ?array {
		$wpdb   = $this->wpdb;
		$scopes = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live job state, never cached.
			$wpdb->prepare( 'SELECT scope FROM %i WHERE job_type = %s AND status IN (%s, %s, %s, %s)', array_merge( array( $this->schema->table( 'jobs' ), DeploymentService::JOB_TYPE ), DeploymentService::OPEN ) ) // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The table, the type and the four open statuses.
		);
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		$held = array();
		foreach ( $scopes as $scope ) {
			$scope = json_decode( (string) $scope, true );
			$from  = is_array( $scope ) ? (int) ( $scope['replaces'] ?? 0 ) : 0;
			if ( $from > 0 ) {
				$held[ $from ] = true;
			}
		}
		return $held;
	}

	/**
	 * Whether any job is at work, so no table is rebuilt under it. A review only waits for a person.
	 */
	private function working(): bool {
		$wpdb  = $this->wpdb;
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live job state, never cached.
			$wpdb->prepare( 'SELECT id FROM %i WHERE status IN (%s, %s, %s) LIMIT 1', $this->schema->table( 'jobs' ), JobStatus::PLANNING, JobStatus::READY, JobStatus::RUNNING )
		);
		return null !== $found || '' !== $wpdb->last_error;
	}

	/**
	 * Rebuild one of StageBridge's tables, which gives its free space back to the server. No row changes.
	 *
	 * @param string $key Table key.
	 */
	private function rebuild_table( string $key ): bool {
		$wpdb     = $this->wpdb;
		$previous = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $wpdb->prepare( 'OPTIMIZE TABLE %i', $this->schema->table( $key ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Maintenance of StageBridge's own table.
		$failed   = '' !== $wpdb->last_error || ! is_array( $rows ) || array() === $rows;
		$wpdb->suppress_errors( $previous );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			// InnoDB answers with a note that it rebuilds instead, then its status.
			$failed = $failed || 'error' === strtolower( (string) ( $row['Msg_type'] ?? '' ) );
		}
		return ! $failed;
	}
}
