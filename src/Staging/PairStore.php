<?php
/**
 * Pairs in the stagebridge_pairs table.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Schema;
use StageBridge\Staging\Database\DbError;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Storage\UtcDatetime;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes pairs on one site. Works for the live and the staging
 * connection alike, so the mirror row on staging is written the same way.
 */
final class PairStore {

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Pairs table.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Jobs table. Its rows keep a removed pair's ID for History, and its pair_status key makes
	 * MAX(pair_id) one index read.
	 *
	 * @var string
	 */
	private $jobs;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Whether reads are served from one read of the table, until hold( false ).
	 *
	 * @var bool
	 */
	private $holding = false;

	/**
	 * Rows of that one read, or null before it and after any write through this store.
	 *
	 * @var list<array<string, mixed>>|null
	 */
	private $held = null;

	/**
	 * Constructor.
	 *
	 * @param \wpdb  $wpdb   Database.
	 * @param Schema $schema Schema of that site.
	 * @param Clock  $clock  Clock.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, Clock $clock ) {
		$this->wpdb  = $wpdb;
		$this->table = $schema->table( 'pairs' );
		$this->jobs  = $schema->table( 'jobs' );
		$this->clock = $clock;
	}

	/**
	 * Pair by row ID.
	 *
	 * @param int $id Row ID.
	 */
	public function find( int $id ): ?Pair {
		if ( $this->holding ) {
			foreach ( $this->rows() as $row ) {
				if ( (int) $row['id'] === $id ) {
					return self::pair( $row );
				}
			}
			return null;
		}
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, live state.
		return is_array( $row ) ? self::pair( $row ) : null;
	}

	/**
	 * Pair by UUID.
	 *
	 * @param string $uuid Pair UUID.
	 */
	public function find_by_uuid( string $uuid ): ?Pair {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE pair_uuid = %s', $this->table, $uuid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, live state.
		return is_array( $row ) ? self::pair( $row ) : null;
	}

	/**
	 * Every pair, oldest first.
	 *
	 * @return list<Pair>
	 */
	public function all(): array {
		$pairs = array();
		foreach ( $this->rows() as $row ) {
			$pairs[] = self::pair( $row );
		}
		return $pairs;
	}

	/**
	 * Serve find() and all() from one read of the table until hold( false ), for a run that only reads, such as
	 * the idle part of the background check. Every write through this store reads the table again on the next
	 * read. Each read returns new Pair objects, so a caller that changes one never changes what is held.
	 * Never left on across work that writes or that runs for long: writes of other requests are not seen.
	 *
	 * @param bool $on Whether to hold the rows.
	 */
	public function hold( bool $on ): void {
		$this->holding = $on;
		$this->held    = null;
	}

	/**
	 * Every row, oldest first: the held ones while holding.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function rows(): array {
		if ( $this->holding && null !== $this->held ) {
			return $this->held;
		}
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $this->table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, live state.
		$rows = is_array( $rows ) ? $rows : array();
		if ( $this->holding && '' === DbError::of( $wpdb ) ) {
			$this->held = $rows;
		}
		return $rows;
	}

	/**
	 * UUID this site already uses in its pairs, or null when it has none.
	 */
	public function site_uuid(): ?string {
		$wpdb = $this->wpdb;
		$uuid = $wpdb->get_var( $wpdb->prepare( 'SELECT local_site_uuid FROM %i WHERE role = %s ORDER BY id LIMIT 1', $this->table, Pair::ROLE_LIVE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, live state.
		return is_string( $uuid ) ? $uuid : null;
	}

	/**
	 * Store a new pair, or return the stored pair with the same UUID.
	 *
	 * @param Pair $pair Pair without an ID.
	 * @throws \RuntimeException When the row cannot be written.
	 */
	public function insert( Pair $pair ): Pair {
		$existing = $this->find_by_uuid( $pair->pair_uuid );
		if ( null !== $existing ) {
			return $existing;
		}

		$now                    = UtcDatetime::format( (int) $this->clock->now() );
		$row                    = $this->row( $pair );
		$row['pair_uuid']       = $pair->pair_uuid;
		$row['local_site_uuid'] = $pair->local_site_uuid;
		$row['peer_site_uuid']  = $pair->peer_site_uuid;
		$row['role']            = $pair->role;
		$row['created_at']      = $now;
		$row['updated_at']      = $now;
		// The ID is chosen here, never by AUTO_INCREMENT: after a database server restart, MySQL before
		// 8.0 hands out the ID of a removed pair again, and that pair's History would attach to the new
		// one. Two inserts at once choose the same ID, so the second one tries the next.
		$this->held = null;
		for ( $attempt = 0; ; $attempt++ ) {
			$row['id'] = $this->next_id();
			if ( false !== $this->wpdb->insert( $this->table, $row ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
				break;
			}
			$existing = $this->find_by_uuid( $pair->pair_uuid );
			if ( null !== $existing ) {
				return $existing;
			}
			if ( $attempt >= 4 ) {
				throw new \RuntimeException( 'The pair could not be stored.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
		}
		$pair->id = (int) $row['id'];
		do_action( 'stagebridge_pair_stored', $pair );
		return $pair;
	}

	/**
	 * One above every pair ID in use or ever used: the pairs table, and the jobs that keep a removed
	 * pair's ID for History. Both reads are index reads.
	 *
	 * @throws \RuntimeException When either cannot be read: a guess could hand out a used ID.
	 */
	private function next_id(): int {
		$wpdb    = $this->wpdb;
		$highest = 0;
		foreach ( array(
			'id'      => $this->table,
			'pair_id' => $this->jobs,
		) as $column => $table ) {
			$wpdb->last_error = '';
			$value            = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(%i) FROM %i', $column, $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables, live state.
			if ( null === $value && '' !== DbError::of( $wpdb ) ) {
				throw new \RuntimeException( 'The pair could not be stored.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
			$highest = max( $highest, (int) $value );
		}
		return $highest + 1;
	}

	/**
	 * Save a pair's mutable fields, all but its name: only save_label() changes that, so a job that loaded the
	 * pair before a rename never writes the old name back when it ends.
	 *
	 * @param Pair $pair Pair.
	 * @return bool False when the database refused it.
	 */
	public function save( Pair $pair ): bool {
		$row = $this->row( $pair );
		unset( $row['label'] );
		$row['updated_at'] = UtcDatetime::format( (int) $this->clock->now() );
		$this->held        = null;
		$saved             = $this->wpdb->update( $this->table, $row, array( 'id' => $pair->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		/**
		 * Fires after a pair row is saved, so live can schedule its background check once a staging site is active.
		 *
		 * @param Pair $pair Pair.
		 */
		do_action( 'stagebridge_pair_stored', $pair );
		return false !== $saved;
	}

	/**
	 * Change only the label of a pair row, then say the pair was stored, read again whole.
	 *
	 * @param int    $id    Row ID.
	 * @param string $label New label.
	 */
	public function save_label( int $id, string $label ): void {
		$this->held = null;
		$this->wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$this->table,
			array(
				'label'      => $label,
				'updated_at' => UtcDatetime::format( (int) $this->clock->now() ),
			),
			array( 'id' => $id )
		);
		$pair = $this->find( $id );
		if ( null !== $pair ) {
			/** This action is documented in src/Staging/PairStore.php */
			do_action( 'stagebridge_pair_stored', $pair );
		}
	}

	/**
	 * Change only the security metadata of a pair row, when it is still what the pair was read with.
	 *
	 * @param Pair                 $pair Pair as it was read.
	 * @param array<string, mixed> $meta New metadata.
	 * @return bool False when the row changed or went away meanwhile.
	 */
	public function save_meta( Pair $pair, array $meta ): bool {
		$wpdb   = $this->wpdb;
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT security_meta FROM %i WHERE id = %d', $this->table, $pair->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, live state.
		if ( ! is_string( $stored ) || self::decode( $stored ) !== $pair->security_meta ) {
			return false;
		}
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET security_meta = %s WHERE id = %d AND security_meta = %s', $this->table, (string) wp_json_encode( $meta ), $pair->id, $stored ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
	}

	/**
	 * Delete a pair row.
	 *
	 * @param int $id Row ID.
	 */
	public function delete( int $id ): void {
		$this->held = null;
		$this->wpdb->delete( $this->table, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		/**
		 * Fires after a pair row is deleted, so live can stop its background check when no staging site is left.
		 *
		 * @param int $id Row ID.
		 */
		do_action( 'stagebridge_pair_deleted', $id );
	}

	/**
	 * Mutable columns.
	 *
	 * @param Pair $pair Pair.
	 * @return array<string, mixed>
	 */
	private function row( Pair $pair ): array {
		return array(
			'label'           => $pair->label,
			'topology'        => $pair->topology,
			'peer_url'        => $pair->peer_url,
			'status'          => $pair->status,
			'same_host'       => $pair->same_host ? 1 : 0,
			'capabilities'    => (string) wp_json_encode( $pair->capabilities ),
			'security_meta'   => (string) wp_json_encode( $pair->security_meta ),
			'baseline_job_id' => $pair->baseline_job_id,
			'baseline_at'     => null === $pair->baseline_at ? null : UtcDatetime::format( $pair->baseline_at ),
		);
	}

	/**
	 * Pair from a row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function pair( array $row ): Pair {
		$pair                  = new Pair( (string) $row['pair_uuid'], (string) $row['local_site_uuid'], (string) $row['peer_site_uuid'], (string) $row['role'] );
		$pair->id              = (int) $row['id'];
		$pair->label           = (string) $row['label'];
		$pair->topology        = (string) $row['topology'];
		$pair->peer_url        = (string) $row['peer_url'];
		$pair->status          = (string) $row['status'];
		$pair->same_host       = 1 === (int) $row['same_host'];
		$pair->capabilities    = self::decode( $row['capabilities'] );
		$pair->security_meta   = self::decode( $row['security_meta'] );
		$pair->baseline_job_id = null === $row['baseline_job_id'] ? null : (int) $row['baseline_job_id'];
		$pair->baseline_at     = UtcDatetime::parse( isset( $row['baseline_at'] ) ? (string) $row['baseline_at'] : null );
		$pair->created_at      = (int) UtcDatetime::parse( isset( $row['created_at'] ) ? (string) $row['created_at'] : null );
		return $pair;
	}

	/**
	 * Array from a JSON column.
	 *
	 * @param mixed $value Column value.
	 * @return array<string, mixed>
	 */
	private static function decode( $value ): array {
		$decoded = is_string( $value ) ? json_decode( $value, true ) : null;
		return is_array( $decoded ) ? $decoded : array();
	}
}
