<?php
/**
 * Jobs and job items in the stagebridge_jobs and stagebridge_job_items tables.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Storage;

use StageBridge\Database\Answered;
use StageBridge\Database\Schema;
use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\AddsItems;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\CountsAtEnd;
use StageBridge\Kernel\Contracts\PagesRunnableItems;
use StageBridge\Kernel\Contracts\ResumesPlanning;
use StageBridge\Kernel\FailedReads;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobEnds;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Recovery\CheckpointEntry;
use StageBridge\Kernel\TakenAddress;
use StageBridge\Kernel\SystemClock;
use StageBridge\Staging\Database\DbError;

defined( 'ABSPATH' ) || exit;

/**
 * Persists the job cursor and every planned item so a job survives closed browsers and dead requests.
 *
 * Operation IDs are unique keys in both tables, so creating a job or item
 * twice returns the first one instead of a duplicate.
 */
final class WpdbJobStore implements \StageBridge\Kernel\Contracts\MergesMetrics, JobStore, CountsAtEnd, PagesRunnableItems, \StageBridge\Kernel\Contracts\PagesChangedItems, AddsItems, ResumesPlanning, \StageBridge\Kernel\Contracts\ListsItemStatuses, \StageBridge\Kernel\Contracts\IteratesItems, \StageBridge\Kernel\Contracts\ConfirmsSaves, \StageBridge\Kernel\Contracts\SavesTogether {

	/**
	 * Whether the last save_item() was stored.
	 *
	 * @var bool
	 */
	private $last_save_stored = true;

	/**
	 * Reads of a job, saves of items and steps of planning this request made that the database refused.
	 *
	 * @var int
	 */
	private $refused = 0;

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Jobs table name.
	 *
	 * @var string
	 */
	private $jobs_table;

	/**
	 * Job items table name.
	 *
	 * @var string
	 */
	private $items_table;

	/**
	 * Clock that stamps updated_at, so drain windows compare with the same time source.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Shared copies of values that repeat across items (WpdbJobStore::shared()).
	 *
	 * @var array<string, string>
	 */
	private $shared_values = array();

	/**
	 * First and last item ID of a job when they were last asked for, and whether most IDs between them are its
	 * own (WpdbJobStore::id_span()).
	 *
	 * @var array<int, array{0: int, 1: int, 2: bool}>
	 */
	private $spans = array();

	/**
	 * Jobs whose span was read ahead and is still good for one read from the start (WpdbJobStore::read_spans()).
	 *
	 * @var array<int, true>
	 */
	private $ahead = array();

	/**
	 * Items of one job during together(), by resource UUID, null for one the job does not have. Null otherwise.
	 *
	 * @var array<string, JobItem|null>|null
	 */
	private $held = null;

	/**
	 * Job of together().
	 *
	 * @var int
	 */
	private $held_job = 0;

	/**
	 * Columns of the items saved during together(), as they were read, by resource UUID.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $held_saves = array();

	/**
	 * A job's items are walked by ID when they are at least one in this many of the IDs they span.
	 */
	private const DENSE_SPAN = 4;

	/**
	 * Constructor.
	 *
	 * @param \wpdb      $wpdb        Database.
	 * @param string     $jobs_table  Jobs table name.
	 * @param string     $items_table Job items table name.
	 * @param Clock|null $clock       Clock for updated_at and created_at, the system clock when null.
	 */
	public function __construct( \wpdb $wpdb, string $jobs_table, string $items_table, ?Clock $clock = null ) {
		$this->wpdb        = $wpdb;
		$this->jobs_table  = $jobs_table;
		$this->items_table = $items_table;
		$this->clock       = $clock ?? new SystemClock();
	}

	/**
	 * Store for a schema.
	 *
	 * @param \wpdb      $wpdb   Database.
	 * @param Schema     $schema Schema.
	 * @param Clock|null $clock  Clock, the system clock when null.
	 */
	public static function for_schema( \wpdb $wpdb, Schema $schema, ?Clock $clock = null ): self {
		return new self( $wpdb, $schema->table( 'jobs' ), $schema->table( 'job_items' ), $clock );
	}

	/**
	 * Store a new job, or return the existing job with the same operation ID.
	 *
	 * @param Job $job Job without an ID.
	 * @throws \RuntimeException When the row cannot be written.
	 */
	public function create( Job $job ): Job {
		$wpdb = $this->wpdb;

		$existing = $this->find_by_operation( $job->operation_id );
		if ( null !== $existing ) {
			return $existing;
		}

		$row                 = $this->job_row( $job );
		$row['operation_id'] = $job->operation_id;
		$row['pair_id']      = $job->pair_id;
		$row['job_type']     = $job->job_type;
		$row['direction']    = $job->direction;
		$row['created_at']   = UtcDatetime::format( $job->created_at );

		if ( false === $wpdb->insert( $this->jobs_table, $row ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
			// Another request may have created it first.
			$existing = $this->find_by_operation( $job->operation_id );
			if ( null === $existing ) {
				throw new \RuntimeException( 'The job could not be stored.' );
			}
			return $existing;
		}

		$job->id = (int) $wpdb->insert_id;
		return $job;
	}

	/**
	 * Job by ID.
	 *
	 * @param int $job_id Job ID.
	 */
	public function find( int $job_id ): ?Job {
		$wpdb = $this->wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->jobs_table, $job_id ),
			ARRAY_A
		);
		if ( ! is_array( $row ) && '' !== $wpdb->last_error ) {
			++$this->refused;
		}

		return is_array( $row ) ? $this->job( $row ) : null;
	}

	/**
	 * Several jobs by ID in one query for each 500, for a page that lists many.
	 *
	 * @param int[] $job_ids Job IDs.
	 * @return array<int, Job> Found jobs by ID.
	 */
	public function find_many( array $job_ids ): array {
		$wpdb = $this->wpdb;
		$jobs = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $job_ids ) ) ), 500 ) as $chunk ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live job state, never cached. Only generated placeholders are concatenated.
				$wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')', ...array_merge( array( $this->jobs_table ), $chunk ) ),
				ARRAY_A
			);
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$job              = $this->job( $row );
				$jobs[ $job->id ] = $job;
			}
		}
		return $jobs;
	}

	/**
	 * Text as valid UTF-8, so a raw file name in a failure detail can never make a job save fail.
	 *
	 * @param string $text Text that may hold invalid bytes.
	 */
	public static function valid_utf8( string $text ): string {
		if ( 1 === preg_match( '//u', $text ) ) {
			return $text;
		}
		$clean = function_exists( 'mb_convert_encoding' ) ? (string) mb_convert_encoding( $text, 'UTF-8', 'UTF-8' ) : '';
		return 1 === preg_match( '//u', $clean ) ? $clean : (string) preg_replace( '/[\x80-\xff]/', '?', $text );
	}

	/**
	 * A job and its raw row from the same read, for a caller that compares the row later.
	 *
	 * @param int $job_id Job ID.
	 * @return array{job: Job, row: array<string, mixed>}|null
	 */
	public function find_with_row( int $job_id ): ?array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->jobs_table, $job_id ),
			ARRAY_A
		);
		return is_array( $row ) ? array(
			'job' => $this->job( $row ),
			'row' => $row,
		) : null;
	}

	/**
	 * Job by operation ID.
	 *
	 * @param string $operation_id Operation ID.
	 */
	public function find_by_operation( string $operation_id ): ?Job {
		$wpdb = $this->wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
			$wpdb->prepare( 'SELECT * FROM %i WHERE operation_id = %s', $this->jobs_table, $operation_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->job( $row ) : null;
	}

	/**
	 * Newest jobs of some types, optionally only some statuses and one pair.
	 *
	 * Not part of the JobStore contract: only the admin screens list jobs.
	 *
	 * @param string[] $job_types Job types.
	 * @param string[] $statuses  Statuses, every status when empty.
	 * @param int      $pair_id   Pair ID, every pair when 0.
	 * @param int      $limit     Most jobs.
	 * @return list<Job>
	 */
	public function latest( array $job_types, array $statuses = array(), int $pair_id = 0, int $limit = 20 ): array {
		if ( array() === $job_types ) {
			return array();
		}
		$wpdb  = $this->wpdb;
		$where = $this->latest_where( $job_types, $statuses, $pair_id );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live job state, never cached; the optional pair and status filters add only placeholders, and every value is a prepare() argument; IN() is kept for the job lookup index, which FIND_IN_SET cannot use.
			$wpdb->prepare( 'SELECT * FROM %i' . $where[0] . ' ORDER BY id DESC LIMIT %d', ...array_merge( array( $this->jobs_table ), $where[1], array( max( 1, $limit ) ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The optional pair and status filters add only placeholders, and every value is a prepare() argument; IN() is kept for the job lookup index, which FIND_IN_SET cannot use.
			ARRAY_A
		);

		$jobs = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$jobs[] = $this->job( $row );
		}
		return $jobs;
	}

	/**
	 * Whether any job of some types (and statuses, and one pair) exists, read along an index without loading a row.
	 *
	 * Not part of the JobStore contract: the same filter as latest().
	 *
	 * @param string[] $job_types Job types.
	 * @param string[] $statuses  Statuses, every status when empty.
	 * @param int      $pair_id   Pair ID, every pair when 0.
	 */
	public function exists( array $job_types, array $statuses = array(), int $pair_id = 0 ): bool {
		if ( array() === $job_types ) {
			return false;
		}
		$wpdb  = $this->wpdb;
		$where = $this->latest_where( $job_types, $statuses, $pair_id );

		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live job state, never cached; the optional pair and status filters add only placeholders, and every value is a prepare() argument; IN() is kept for the job lookup index, which FIND_IN_SET cannot use.
			$wpdb->prepare( 'SELECT id FROM %i' . $where[0] . ' LIMIT 1', ...array_merge( array( $this->jobs_table ), $where[1] ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The optional pair and status filters add only placeholders, and every value is a prepare() argument; IN() is kept for the job lookup index, which FIND_IN_SET cannot use.
		);
		return null !== $found;
	}

	/**
	 * How many jobs of some types (and statuses, and one pair) exist, counted along an index without loading a row.
	 *
	 * Not part of the JobStore contract: the same filter as latest().
	 *
	 * @param string[] $job_types Job types.
	 * @param string[] $statuses  Statuses, every status when empty.
	 * @param int      $pair_id   Pair ID, every pair when 0.
	 */
	public function count( array $job_types, array $statuses = array(), int $pair_id = 0 ): int {
		if ( array() === $job_types ) {
			return 0;
		}
		$wpdb  = $this->wpdb;
		$where = $this->latest_where( $job_types, $statuses, $pair_id );

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live job state, never cached; the optional pair and status filters add only placeholders, and every value is a prepare() argument; IN() is kept for the job lookup index, which FIND_IN_SET cannot use.
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i' . $where[0], ...array_merge( array( $this->jobs_table ), $where[1] ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The optional pair and status filters add only placeholders, and every value is a prepare() argument; IN() is kept for the job lookup index, which FIND_IN_SET cannot use.
		);
	}

	/**
	 * IDs of every job of some types (and statuses), oldest first, read along an index without loading a row.
	 *
	 * Not part of the JobStore contract: the same filter as latest(), with no limit.
	 *
	 * @param string[] $job_types Job types.
	 * @param string[] $statuses  Statuses, every status when empty.
	 * @return list<int>
	 */
	public function ids( array $job_types, array $statuses = array() ): array {
		if ( array() === $job_types ) {
			return array();
		}
		$wpdb  = $this->wpdb;
		$where = $this->latest_where( $job_types, $statuses, 0 );

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live job state, never cached; the optional status filter adds only placeholders, and every value is a prepare() argument; IN() is kept for the job lookup index, which FIND_IN_SET cannot use.
			$wpdb->prepare( 'SELECT id FROM %i' . $where[0] . ' ORDER BY id', ...array_merge( array( $this->jobs_table ), $where[1] ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The optional status filter adds only placeholders, and every value is a prepare() argument; IN() is kept for the job lookup index, which FIND_IN_SET cannot use.
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * The WHERE clause of latest() and exists(): placeholders only, so no SQL is assembled from the lists.
	 *
	 * @param string[] $job_types Job types.
	 * @param string[] $statuses  Statuses.
	 * @param int      $pair_id   Pair ID, 0 for every pair.
	 * @return array{0: string, 1: list<mixed>} The clause and the values of its placeholders.
	 */
	private function latest_where( array $job_types, array $statuses, int $pair_id ): array {
		$args  = array();
		$where = '';
		if ( $pair_id > 0 ) {
			$where .= ' pair_id = %d AND';
			$args[] = $pair_id;
		}
		$where .= ' job_type IN (' . implode( ', ', array_fill( 0, count( $job_types ), '%s' ) ) . ')';
		$args   = array_merge( $args, array_map( 'strval', array_values( $job_types ) ) );
		if ( array() !== $statuses ) {
			$where .= ' AND status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$args   = array_merge( $args, array_map( 'strval', array_values( $statuses ) ) );
		}
		return array( ' WHERE' . $where, $args );
	}

	/**
	 * Save a job's mutable fields. Saving fields that did not change is fine.
	 *
	 * @param Job $job Job.
	 * @throws \RuntimeException When the database refuses the write, so no caller goes on as if its state were stored.
	 */
	public function save( Job $job ): void {
		if ( false === $this->save_unpacked( $job ) ) {
			throw new \RuntimeException( 'The job could not be saved.' );
		}
	}

	/**
	 * Save only while the stored status still matches.
	 *
	 * @param Job    $job New fields.
	 * @param string $status Required status.
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function save_if_status( Job $job, string $status ): bool {
		$result = $this->save_unpacked( $job, $status );
		if ( false === $result ) {
			throw new \RuntimeException( 'The job could not be saved.' );
		}
		return 1 === $result;
	}

	/**
	 * Set some metrics, writing only the metrics column and only if it still
	 * holds what was just read, so a newer request's metrics are never overwritten.
	 * (No SQL JSON functions: MySQL 5.5 has none.)
	 *
	 * @param int                       $job_id Job ID.
	 * @param array<string, int|string> $values Metric names to scalar values.
	 * @param string                    $status Status the job must have.
	 */
	public function merge_metrics( int $job_id, array $values, string $status ): bool {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT metrics FROM %i WHERE id = %d AND status = %s', $this->jobs_table, $job_id, $status ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One small read for a compare and set.
		if ( ! is_array( $row ) ) {
			// No such job in that status.
			return false;
		}
		// A NULL column is an empty set of metrics.
		$old     = $row[0];
		$metrics = self::decode( $old );
		foreach ( $values as $name => $value ) {
			$metrics[ $name ] = $value;
		}
		$json = wp_json_encode( $metrics );
		if ( ! is_string( $json ) || '' === $json || '[]' === $json ) {
			// A note that cannot be encoded must never wipe what the job holds.
			return false;
		}
		$guard  = null === $old ? 'metrics IS NULL' : $wpdb->prepare( 'metrics = %s', (string) $old ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared on this line.
		$result = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET metrics = %s WHERE id = %d AND status = %s AND ' . $guard, $this->jobs_table, $json, $job_id, $status ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Metrics only, guarded by status and by what was read; the guard is prepared above.
		return 1 === $result;
	}

	/**
	 * Legacy job saves cannot cross the packed writer admission boundary.
	 *
	 * The predicate and UPDATE are one statement, closing the race with the
	 * first guarded generation claim. Packed callers use RequestGuard::save().
	 *
	 * @param Job         $job Mutable fields.
	 * @param string|null $status Optional required status.
	 * @return int|false Affected rows or database failure.
	 * @throws \RuntimeException When a packed cursor requires its request guard.
	 */
	private function save_unpacked( Job $job, ?string $status = null ) {
		if ( array_key_exists( '_pack_attempt', $job->cursor ) ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'A packed job must be saved under its current request guard.', 'stagebridge' ) : 'A packed job must be saved under its current request guard.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the caller.
		}
		// A job that ended: what the listener adds is part of this write.
		JobEnds::ending( $job );

		$wpdb = $this->wpdb;
		$sets = array();
		$args = array( $this->jobs_table );
		$row  = $this->job_row( $job, null !== $job->stored_scope && $job->scope === $job->stored_scope );
		if ( array_key_exists( 'scope', $row ) ) {
			// Before the write, whose answer may never come: from here only a new read tells what the row holds.
			$job->stored_scope = null;
		}
		foreach ( $row as $column => $value ) {
			$sets[] = null === $value ? '%i = NULL' : '%i = %s';
			$args[] = $column;
			if ( null !== $value ) {
				$args[] = $value;
			}
		}
		$args[] = $job->id;
		// The packed writer always stores its marker as the first key. Ordinary cursor content
		// cannot start that way, and a plain prefix works on every supported MySQL and MariaDB.
		$args[] = $wpdb->esc_like( '{"_pack_attempt":' ) . '%';
		$sql    = 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE `id` = %d AND (job_cursor IS NULL OR job_cursor NOT LIKE %s)';
		if ( null !== $status ) {
			$sql   .= ' AND status = %s';
			$args[] = $status;
		}
		$result = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The SET list holds one column placeholder and one value placeholder per job field, and every value is a prepare() argument.
		if ( 0 === $result ) {
			// Nothing changed: an unchanged row, another status, a missing row, or a packed cursor.
			// Only the packed case differs from before this guard, so only it is refused.
			$cursor = $wpdb->get_var( $wpdb->prepare( 'SELECT job_cursor FROM %i WHERE id = %d', $this->jobs_table, $job->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Readback of a write that changed nothing, never cached.
			if ( '' !== $wpdb->last_error ) {
				return false;
			}
			if ( is_string( $cursor ) && 0 === strpos( $cursor, '{"_pack_attempt":' ) ) {
				throw new \RuntimeException( function_exists( '__' ) ? __( 'A packed job must be saved under its current request guard.', 'stagebridge' ) : 'A packed job must be saved under its current request guard.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the caller.
			}
			// Without a status condition, zero rows is success only when the row already holds this cursor.
			if ( null === $status && $cursor !== $row['job_cursor'] ) {
				return false;
			}
			return 0;
		}
		if ( false !== $result ) {
			JobEnds::ended( $job );
		}
		return $result;
	}

	/**
	 * Store a new item, or return the existing item with the same operation ID.
	 *
	 * @param JobItem $item Item without an ID.
	 * @throws \RuntimeException When the row cannot be written.
	 */
	public function add_item( JobItem $item ): JobItem {
		$wpdb = $this->wpdb;

		$existing = $this->find_item_by_operation( $item->operation_id );
		if ( null !== $existing ) {
			return $existing;
		}

		$now                  = UtcDatetime::format( (int) $this->clock->now() );
		$row                  = $this->item_row( $item );
		$row['job_id']        = $item->job_id;
		$row['operation_id']  = $item->operation_id;
		$row['resource_uuid'] = $item->uuid;
		$row['resource_type'] = $item->type;
		$row['created_at']    = $now;

		if ( false === $wpdb->insert( $this->items_table, $row ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
			$existing = $this->find_item_by_operation( $item->operation_id );
			if ( null === $existing ) {
				throw new \RuntimeException( 'The job item could not be stored.' );
			}
			return $existing;
		}

		$item->id = (int) $wpdb->insert_id;
		return $item;
	}

	/**
	 * Items read per page by summarize_items().
	 */
	private const SUMMARY_PAGE = 500;

	/**
	 * Sample items kept per group by summarize_items().
	 */
	public const SUMMARY_SAMPLES = 5;

	/**
	 * Groups of summarize_items() that carry samples: the first ones in their order.
	 */
	public const SUMMARY_SAMPLE_GROUPS = 20;

	/**
	 * Items per multi row insert.
	 */
	private const INSERT_ROWS = 100;

	/**
	 * Items whose seq one UPDATE statement sets.
	 */
	private const RENUMBER_ROWS = 500;

	/**
	 * Most bytes of one multi row insert, well below the smallest max_allowed_packet (1 MB).
	 */
	private const INSERT_BYTES = 262144;

	/**
	 * Store new items with multi row INSERT IGNORE statements.
	 *
	 * The unique operation ID keeps a retry from storing an item twice, as
	 * add_item() does. When a statement fails, its items are stored one by one.
	 *
	 * @param JobItem[] $items Items without IDs.
	 * @throws \RuntimeException When an item cannot be stored.
	 */
	public function add_items( array $items ): void {
		$wpdb    = $this->wpdb;
		$now     = UtcDatetime::format( (int) $this->clock->now() );
		$prefix  = $wpdb->prepare( 'INSERT IGNORE INTO %i (job_id, operation_id, resource_uuid, resource_type, item_action, status, seq, payload_ref, plan_data, result, conflict_type, conflict_data, error_message, attempts, created_at, updated_at) VALUES ', $this->items_table );
		$rows    = array();
		$bytes   = 0;
		$pending = array();
		foreach ( $items as $item ) {
			if ( ! self::fits( $item ) ) {
				// INSERT IGNORE would shorten or replace what does not fit; add_item() refuses it instead.
				$this->insert_items( $prefix, $rows, $pending );
				$rows    = array();
				$bytes   = 0;
				$pending = array();
				$this->add_item( $item );
				continue;
			}
			$row = $wpdb->prepare(
				'(%d, %s, %s, %s, %s, %s, %d, %s, %s, %s, %s, %s, %s, %d, %s, %s)',
				$item->job_id,
				$item->operation_id,
				$item->uuid,
				$item->type,
				$item->action,
				$item->status,
				$item->seq,
				$item->payload_ref,
				self::encode( $item->plan ),
				self::encode( $item->result ),
				$item->conflict_type,
				self::encode( $item->conflict_data ),
				$item->error,
				$item->attempts,
				$now,
				$now
			);
			if ( array() !== $rows && ( count( $rows ) >= self::INSERT_ROWS || $bytes + strlen( $row ) > self::INSERT_BYTES ) ) {
				$this->insert_items( $prefix, $rows, $pending );
				$rows    = array();
				$bytes   = 0;
				$pending = array();
			}
			$rows[]    = $row;
			$pending[] = $item;
			$bytes    += strlen( $row );
		}
		$this->insert_items( $prefix, $rows, $pending );
	}

	/**
	 * Run one multi row insert, or store its items one by one when it fails.
	 *
	 * @param string    $prefix  Prepared INSERT IGNORE ... VALUES.
	 * @param string[]  $rows    Prepared row tuples.
	 * @param JobItem[] $pending Items of those rows.
	 * @throws \RuntimeException When an item cannot be stored.
	 */
	private function insert_items( string $prefix, array $rows, array $pending ): void {
		if ( array() === $rows ) {
			return;
		}
		if ( false === $this->wpdb->query( $prefix . implode( ', ', $rows ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Every row tuple was built with prepare() in add_items(); one multi row INSERT is the batching.
			foreach ( $pending as $item ) {
				$this->add_item( $item );
			}
		}
	}

	/**
	 * Whether every text of an item fits its column as valid UTF-8, so a multi row INSERT IGNORE stores it exactly.
	 *
	 * @param JobItem $item Item.
	 */
	private static function fits( JobItem $item ): bool {
		$limits = array(
			array( $item->operation_id, 36 ),
			array( $item->uuid, 36 ),
			array( $item->type, 64 ),
			array( $item->action, 20 ),
			array( $item->status, 20 ),
			array( $item->payload_ref, 191 ),
			array( $item->conflict_type, 32 ),
			array( $item->error, 16000 ),
		);
		foreach ( $limits as $limit ) {
			if ( strlen( $limit[0] ) > $limit[1] || 1 !== preg_match( '//u', $limit[0] ) ) {
				return false;
			}
		}
		return $item->seq >= 0 && $item->attempts >= 0 && $item->attempts <= 65535;
	}

	/**
	 * Remove the items of one type that a job in planning stored without a run order.
	 *
	 * @param int    $job_id   Job ID, in planning.
	 * @param string $type     Resource type.
	 * @param int    $after_id Only items with a larger ID, 0 for the whole type.
	 */
	public function discard_planned( int $job_id, string $type, int $after_id = 0 ): void {
		$wpdb           = $this->wpdb;
		$this->refused += false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE job_id = %d AND resource_type = %s AND seq = 0 AND id > %d', $this->items_table, $job_id, $type, $after_id ) ) ? 1 : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Planning state of one job, never cached.
	}

	/**
	 * Remove skipped items of a job, a few hundred per statement. Any item that is not skipped is left as it
	 * is. Used for rows a finished plan will never list or run (DeploymentService::drop_never_listed()).
	 *
	 * @param int   $job_id Job ID.
	 * @param int[] $ids    Item IDs.
	 * @return int How many were removed.
	 */
	public function drop_skipped( int $job_id, array $ids ): int {
		$wpdb    = $this->wpdb;
		$ids     = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$removed = 0;
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$removed += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Items of one job, never cached.
				$wpdb->prepare(
					'DELETE FROM %i WHERE job_id = %d AND status = %s AND id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only placeholders are added; arguments match them.
					array_merge( array( $this->items_table, $job_id, ItemStatus::SKIPPED ), $chunk )
				)
			);
		}
		return $removed;
	}

	/**
	 * Remove every item of a job in planning.
	 *
	 * @param int $job_id Job ID, in planning.
	 */
	public function discard_all( int $job_id ): void {
		$wpdb           = $this->wpdb;
		$this->refused += false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE job_id = %d', $this->items_table, $job_id ) ) ? 1 : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Planning state of one job, never cached.
	}

	/**
	 * A page of stored items without their plan, result or conflict data.
	 *
	 * @param int      $job_id   Job ID.
	 * @param string[] $types    Resource types.
	 * @param int      $after_id Only items with a larger ID.
	 * @param int      $limit    Most items.
	 * @return list<JobItem>
	 */
	public function planned_outline( int $job_id, array $types, int $after_id, int $limit ): array {
		if ( array() === $types ) {
			return array();
		}
		$wpdb = $this->wpdb;
		// Planning state of one job, read in pages. Only placeholders are added; arguments match them.
		$rows = $this->rows_by_id(
			'id, operation_id, resource_uuid, resource_type, item_action, status, conflict_type',
			' AND resource_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ')',
			$job_id,
			array_values( $types ),
			$after_id,
			$limit
		);
		// A page can end early too: the last read of rows_by_id() is the one that got no answer.
		Answered::check( $wpdb );
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			// Types, actions, statuses and conflicts repeat across thousands of items: each item shares one copy.
			$item                = new JobItem( $job_id, (string) $row['operation_id'], (string) $row['resource_uuid'], $this->shared( (string) $row['resource_type'] ), $this->shared( (string) $row['item_action'] ), $this->shared( (string) $row['status'] ), 0, array() );
			$item->id            = (int) $row['id'];
			$item->conflict_type = $this->shared( (string) $row['conflict_type'] );
			$items[]             = $item;
		}
		// Rows of a large job are not kept twice.
		$wpdb->flush();
		return $items;
	}

	/**
	 * One shared copy of a short value that repeats across items.
	 *
	 * @param string $value Value.
	 */
	private function shared( string $value ): string {
		if ( ! isset( $this->shared_values[ $value ] ) ) {
			if ( count( $this->shared_values ) >= 1000 ) {
				$this->shared_values = array();
			}
			$this->shared_values[ $value ] = $value;
		}
		return $this->shared_values[ $value ];
	}

	/**
	 * Whole items of a job by ID.
	 *
	 * @param int   $job_id Job ID.
	 * @param int[] $ids    Item IDs.
	 * @return list<JobItem>
	 */
	public function planned_items( int $job_id, array $ids ): array {
		$wpdb  = $this->wpdb;
		$items = array();
		foreach ( array_chunk( array_values( array_map( 'intval', $ids ) ), self::RENUMBER_ROWS ) as $chunk ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Planning state of one job.
				$wpdb->prepare(
					'SELECT * FROM %i WHERE job_id = %d AND id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY id', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only placeholders are added; arguments match them.
					array_merge( array( $this->items_table, $job_id ), $chunk )
				),
				ARRAY_A
			);
			if ( array() === (array) $rows ) {
				Answered::check( $wpdb );
			}
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$items[] = $this->item( $row );
			}
		}
		return $items;
	}

	/**
	 * Set the run order of stored items, a few hundred rows per statement.
	 *
	 * @param int               $job_id Job ID.
	 * @param array<string,int> $seq    Item operation ID to its seq.
	 */
	public function renumber( int $job_id, array $seq ): void {
		$wpdb = $this->wpdb;
		foreach ( array_chunk( $seq, self::RENUMBER_ROWS, true ) as $chunk ) {
			$cases = '';
			$args  = array( $this->items_table );
			foreach ( $chunk as $operation_id => $value ) {
				$cases .= ' WHEN %s THEN %d';
				$args[] = (string) $operation_id;
				$args[] = (int) $value;
			}
			$args[] = $job_id;
			foreach ( array_keys( $chunk ) as $operation_id ) {
				$args[] = (string) $operation_id;
			}
			$this->refused += false === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET seq = CASE operation_id' . $cases . ' ELSE seq END WHERE job_id = %d AND operation_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')', $args ) ) ? 1 : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- One WHEN placeholder pair per item and one placeholder per IN() value, all prepare() arguments.
		}
	}

	/**
	 * Save only the plan of items, many with one statement: the names the Undo list read.
	 *
	 * @param JobItem[] $items Stored items.
	 */
	public function save_plans( array $items ): void {
		$rows  = array();
		$bytes = 0;
		foreach ( $items as $item ) {
			$plan = self::encode( $item->plan );
			if ( array() !== $rows && ( count( $rows ) >= self::INSERT_ROWS || $bytes + strlen( $plan ) > self::INSERT_BYTES ) ) {
				$this->update_plans( $rows );
				$rows  = array();
				$bytes = 0;
			}
			$rows[ $item->id ] = $plan;
			$bytes            += strlen( $plan );
		}
		$this->update_plans( $rows );
	}

	/**
	 * Hash of the plan of an item as the table holds it, for save_names().
	 *
	 * @param JobItem $item Item.
	 */
	public static function plan_hash( JobItem $item ): string {
		return md5( self::encode( $item->plan ) );
	}

	/**
	 * Save only the plan of items whose stored plan is still the one they were read with, many with one statement.
	 *
	 * The review names its rows without the job's lease, so a tick can be saved meanwhile. Such an item keeps
	 * what the tick wrote and stays without a name until the next read. A plan that did not change is not written.
	 *
	 * @param list<array{JobItem, string}> $items Stored items, each with plan_hash() before its plan was changed.
	 */
	public function save_names( array $items ): void {
		$rows   = array();
		$hashes = array();
		$bytes  = 0;
		foreach ( $items as list( $item, $read_as ) ) {
			$plan = self::encode( $item->plan );
			if ( md5( $plan ) === $read_as ) {
				continue;
			}
			if ( array() !== $rows && ( count( $rows ) >= self::INSERT_ROWS || $bytes + strlen( $plan ) > self::INSERT_BYTES ) ) {
				$this->update_names( $rows, $hashes );
				$rows   = array();
				$hashes = array();
				$bytes  = 0;
			}
			$rows[ $item->id ]   = $plan;
			$hashes[ $item->id ] = $read_as;
			$bytes              += strlen( $plan );
		}
		$this->update_names( $rows, $hashes );
	}

	/**
	 * Run one update of save_names().
	 *
	 * @param array<int, string> $plans  Encoded plans by item ID.
	 * @param array<int, string> $hashes Hash of the plan each item was read with, by item ID.
	 */
	private function update_names( array $plans, array $hashes ): void {
		if ( array() === $plans ) {
			return;
		}
		$wpdb = $this->wpdb;
		$when = str_repeat( ' WHEN %d THEN %s', count( $plans ) );
		$args = array( $this->items_table );
		foreach ( $plans as $id => $plan ) {
			$args[] = $id;
			$args[] = $plan;
		}
		$args[] = UtcDatetime::format( (int) $this->clock->now() );
		$args   = array_merge( $args, array_keys( $plans ) );
		foreach ( $hashes as $id => $hash ) {
			$args[] = $id;
			$args[] = $hash;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET plan_data = CASE id' . $when . ' ELSE plan_data END, updated_at = %s WHERE id IN (' . implode( ', ', array_fill( 0, count( $plans ), '%d' ) ) . ') AND MD5(plan_data) = CASE id' . $when . ' END', $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Two WHEN placeholder pairs per item and one placeholder per IN() value, all prepare() arguments.
	}

	/**
	 * Run one update of many plans.
	 *
	 * @param array<int, string> $plans Encoded plans by item ID.
	 */
	private function update_plans( array $plans ): void {
		if ( array() === $plans ) {
			return;
		}
		$wpdb = $this->wpdb;
		$args = array( $this->items_table );
		foreach ( $plans as $id => $plan ) {
			$args[] = $id;
			$args[] = $plan;
		}
		$args[] = UtcDatetime::format( (int) $this->clock->now() );
		$args   = array_merge( $args, array_keys( $plans ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET plan_data = CASE id' . str_repeat( ' WHEN %d THEN %s', count( $plans ) ) . ' ELSE plan_data END, updated_at = %s WHERE id IN (' . implode( ', ', array_fill( 0, count( $plans ), '%d' ) ) . ')', $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- One WHEN placeholder pair per item and one placeholder per IN() value, all prepare() arguments.
	}

	/**
	 * Save an item's mutable fields.
	 *
	 * @param JobItem $item Item.
	 */
	public function save_item( JobItem $item ): void {
		$wpdb = $this->wpdb;
		if ( isset( $this->held[ $item->uuid ] ) && $this->held[ $item->uuid ]->id === $item->id ) {
			$this->held_saves[ $item->uuid ] = $this->held_saves[ $item->uuid ] ?? $this->item_row( $this->held[ $item->uuid ] );
			$this->held[ $item->uuid ]       = clone $item;
			$this->last_save_stored          = true;
			return;
		}

		$this->last_save_stored = false;
		$saved                  = $wpdb->update( $this->items_table, $this->item_row( $item ), array( 'id' => $item->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$this->last_save_stored = false !== $saved && '' === $wpdb->last_error;
		$this->refused         += $this->last_save_stored ? 0 : 1;
	}

	/**
	 * Do some work on items that are read before it and saved after it (SavesTogether).
	 *
	 * @param int      $job_id Job ID.
	 * @param string[] $uuids  Resource UUIDs.
	 * @param callable $work   The work.
	 * @throws \LogicException When called during another.
	 */
	public function together( int $job_id, array $uuids, callable $work ): void {
		if ( null !== $this->held ) {
			throw new \LogicException( 'Items are held already.' );
		}
		$this->held       = array();
		$this->held_job   = $job_id;
		$this->held_saves = array();
		try {
			$this->read_more( $uuids );
			$work();
			$this->write_held();
		} finally {
			$this->held       = null;
			$this->held_saves = array();
		}
	}

	/**
	 * Read more items during together().
	 *
	 * @param string[] $uuids Resource UUIDs.
	 */
	public function read_more( array $uuids ): void {
		$new = array();
		foreach ( null === $this->held ? array() : $uuids as $uuid ) {
			if ( ! array_key_exists( (string) $uuid, $this->held ) ) {
				$new[ (string) $uuid ] = null;
			}
		}
		if ( array() !== $new ) {
			$this->held = array_merge( (array) $this->held, $new, $this->items_by_uuids( $this->held_job, array_map( 'strval', array_keys( $new ) ) ) );
		}
	}

	/** Write what was saved during together(), up to 100 items with one statement. */
	private function write_held(): void {
		$group = array();
		$bytes = 0;
		foreach ( $this->held_saves as $uuid => $read ) {
			$item = $this->held[ $uuid ] ?? null;
			$row  = null === $item ? array() : $this->item_row( $item );
			$size = array_sum( array_map( 'strlen', array_map( 'strval', $row ) ) );
			if ( null === $item || array_diff_key( $row, array( 'updated_at' => '' ) ) === array_diff_key( $read, array( 'updated_at' => '' ) ) ) {
				continue;
			}
			if ( array() !== $group && ( count( $group ) >= self::INSERT_ROWS || $bytes + $size > self::INSERT_BYTES ) ) {
				$this->update_rows( $group );
				$group = array();
				$bytes = 0;
			}
			$group[ $item->id ] = array( $row, $read );
			$bytes             += $size;
		}
		$this->update_rows( $group );
	}

	/**
	 * Run one update of the columns that changed on some items.
	 *
	 * @param array<int, array{0: array<string, mixed>, 1: array<string, mixed>}> $rows Columns now and as they were read, by item ID.
	 */
	private function update_rows( array $rows ): void {
		if ( array() === $rows ) {
			return;
		}
		$wpdb = $this->wpdb;
		$set  = '';
		$args = array( $this->items_table );
		foreach ( array_keys( current( $rows )[0] ) as $column ) {
			$changed = 'updated_at' === $column ? array() : array_filter( $rows, static fn( array $row ): bool => $row[0][ $column ] !== $row[1][ $column ] );
			if ( array() === $changed ) {
				continue;
			}
			$set   .= '%i = CASE id' . str_repeat( ' WHEN %d THEN %s', count( $changed ) ) . ' ELSE %i END, ';
			$args[] = $column;
			foreach ( $changed as $id => $row ) {
				$args[] = $id;
				$args[] = $row[0][ $column ];
			}
			$args[] = $column;
		}
		$args[] = UtcDatetime::format( (int) $this->clock->now() );
		$args   = array_merge( $args, array_keys( $rows ) );
		$saved  = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . $set . 'updated_at = %s WHERE id IN (' . implode( ', ', array_fill( 0, count( $rows ), '%d' ) ) . ')', $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- One WHEN placeholder pair per changed value and one placeholder per IN() value, all prepare() arguments.

		$this->refused += false !== $saved && '' === $wpdb->last_error ? 0 : count( $rows );
	}

	/**
	 * Save the item as started only while its row has 0 attempts and the status read. Starting always takes
	 * attempts from 0 to 1, so a matched row is always a changed row: exactly one changed row means stored.
	 *
	 * @param JobItem $item        Item, already marked as started.
	 * @param string  $read_status Status the item had when it was read.
	 */
	public function start_unstarted( JobItem $item, string $read_status ): bool {
		$wpdb = $this->wpdb;
		if ( 1 !== $item->attempts ) {
			return false;
		}
		$changed                = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$this->items_table,
			$this->item_row( $item ),
			array(
				'id'       => $item->id,
				'attempts' => 0,
				'status'   => $read_status,
			)
		);
		$this->last_save_stored = 1 === $changed && '' === $wpdb->last_error;
		return $this->last_save_stored;
	}

	/**
	 * How many reads of a job (find()), saves of items (save_item()) and steps of planning (discard_planned(),
	 * discard_all(), renumber()) the database refused so far. Most callers go on without them: one that must not
	 * compares this before and after its work.
	 */
	public function refused(): int {
		return $this->refused;
	}

	/** Whether the last save_item() was stored: the database answered it without an error. */
	public function last_save_stored(): bool {
		return $this->last_save_stored;
	}

	/**
	 * A page of one job's items in ID order, read between the job's own first and last ID.
	 *
	 * No index orders one job's items by ID. Without bounds the database walks the primary key from the cursor
	 * through the items of every older job, and an index hint makes it sort all remaining items for every page
	 * (idle cost review of 23 December 2026). Between the bounds it only passes the items of this job, and those
	 * another job stored in the same period. So one very large job and many smaller ones both cost one walk.
	 *
	 * That walk is asked for by name when most of the span is the job's own, because a database without fresh
	 * statistics may still sort. A job whose few items lie far apart leaves the choice to the database.
	 *
	 * A read from the start asks for the bounds. Later pages reuse the last ID, and a page that is not full asks
	 * again, so items stored while a caller reads are returned as they were without bounds.
	 *
	 * @param string            $columns Columns, a fixed list.
	 * @param string            $where   More conditions, starting with AND, placeholders only.
	 * @param int               $job_id  Job ID.
	 * @param array<int, mixed> $args    Values of $where.
	 * @param int               $after   Only items with a larger ID.
	 * @param int               $limit   Most items.
	 * @return array<int, array<string, mixed>>|null Rows, null when the bounds could not be read.
	 */
	private function rows_by_id( string $columns, string $where, int $job_id, array $args, int $after, int $limit ): ?array {
		$wpdb  = $this->wpdb;
		$fresh = $after <= 0 || ! isset( $this->spans[ $job_id ] );
		if ( $fresh ) {
			$ahead = isset( $this->ahead[ $job_id ] );
			unset( $this->ahead[ $job_id ] );
			if ( ! $ahead && ! $this->id_span( $job_id ) ) {
				return null;
			}
			$after = max( $after, $this->spans[ $job_id ][0] - 1 );
		}
		$rows = array();
		do {
			list( , $last, $dense ) = $this->spans[ $job_id ];
			if ( $last > $after ) {
				$page = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . $columns . ' FROM %i' . ( $dense ? ' FORCE INDEX (PRIMARY)' : '' ) . ' WHERE job_id = %d' . $where . ' AND id > %d AND id <= %d ORDER BY id LIMIT %d', ...array_merge( array( $this->items_table, $job_id ), $args, array( $after, $last, $limit - count( $rows ) ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The callers' fixed columns and conditions; every value is a prepare() argument.
				if ( ! is_array( $page ) || '' !== (string) $wpdb->last_error ) {
					// The caller sees the error of this read, so nothing more is asked.
					return array() === $rows ? $page : $rows;
				}
				$rows = array() === $rows ? $page : array_merge( $rows, $page );
			}
			if ( $fresh || count( $rows ) >= $limit ) {
				return $rows;
			}
			$after = max( $after, $last );
			if ( ! $this->id_span( $job_id ) ) {
				return $rows;
			}
		} while ( $this->spans[ $job_id ][1] > $after );
		return $rows;
	}

	/**
	 * Read the first and last ID of a job's items, 0 and 0 when it has none.
	 *
	 * @param int $job_id Job ID.
	 * @return bool False when the read failed.
	 */
	private function id_span( int $job_id ): bool {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT MIN(id) AS first_id, MAX(id) AS last_id, COUNT(*) AS held FROM %i WHERE job_id = %d', $this->items_table, $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live job state, never cached.
		if ( ! is_array( $row ) ) {
			unset( $this->spans[ $job_id ] );
			return false;
		}
		$this->spans[ $job_id ] = self::span( $row );
		return true;
	}

	/**
	 * Read the first and last item ID of several jobs in one query, before each job's items are read from the start.
	 *
	 * Only for jobs that ended: the next read from the start of each uses what was found here, and an item stored
	 * in between would be missed.
	 *
	 * @param int[] $job_ids Job IDs.
	 */
	public function read_spans( array $job_ids ): void {
		$wpdb = $this->wpdb;
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $job_ids ) ) ), 500 ) as $chunk ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live job state, never cached. Only generated placeholders are concatenated.
				$wpdb->prepare( 'SELECT job_id, MIN(id) AS first_id, MAX(id) AS last_id, COUNT(*) AS held FROM %i WHERE job_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ') GROUP BY job_id', ...array_merge( array( $this->items_table ), $chunk ) ),
				ARRAY_A
			);
			// A job without a row here, or a failed read, is asked on its own later.
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$this->spans[ (int) $row['job_id'] ] = self::span( $row );
				$this->ahead[ (int) $row['job_id'] ] = true;
			}
		}
	}

	/**
	 * A span from its row.
	 *
	 * @param array<string, mixed> $row first_id, last_id and held.
	 * @return array{0: int, 1: int, 2: bool}
	 */
	private static function span( array $row ): array {
		$first = (int) $row['first_id'];
		$last  = (int) $row['last_id'];
		return array( $first, $last, $last - $first < self::DENSE_SPAN * (int) $row['held'] );
	}

	/**
	 * Whether a job actually wrote destination data, reading bounded candidate batches.
	 *
	 * @param int $job_id Job ID.
	 */
	public function has_applied( int $job_id ): bool {
		$cursor = 0;
		do {
			// Bounded job finalization check.
			$rows = $this->rows_by_id(
				'id, plan_data',
				' AND status = %s AND item_action IN (%s, %s, %s, %s)',
				$job_id,
				array( ItemStatus::COMMITTED, Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ),
				$cursor,
				100
			);
			if ( ! is_array( $rows ) ) {
				// A failed read must not prevent destination cache clearing.
				return true;
			}
			foreach ( $rows as $row ) {
				$plan = json_decode( $row['plan_data'], true );
				if ( ! is_array( $plan ) || 'already_restored' !== ( $plan['reason'] ?? null ) ) {
					return true;
				}
				$cursor = (int) $row['id'];
			}
			$count = count( $rows );
		} while ( 100 === $count );
		return false;
	}

	/**
	 * Count real destination changes and read at most the requested number of names.
	 *
	 * The count and sample share one query, including jobs with no changes.
	 * CheckpointEntry owns which actions qualify with and without a recovery copy.
	 *
	 * @param int $job_id Job ID.
	 * @param int $limit Maximum items to read.
	 * @return array{count: int, items: list<JobItem>}
	 */
	public function real_changes( int $job_id, int $limit ): array {
		$wpdb = $this->wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The condition is built from placeholders only (real_change_condition()).
		list( $qualifies, $args ) = $this->real_change_condition();
		$args                     = array_merge( array( $job_id ), self::changed_values(), $args );
		$rows                     = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live summary. $qualifies holds placeholders only.
			$wpdb->prepare(
				'SELECT totals.change_count, sample.* FROM (SELECT COUNT(*) AS change_count FROM %i WHERE job_id = %d AND (status = %s OR (status = %s AND (result LIKE %s OR result LIKE %s))) AND ' . $qualifies . ') AS totals LEFT JOIN (SELECT * FROM %i WHERE job_id = %d AND (status = %s OR (status = %s AND (result LIKE %s OR result LIKE %s))) AND ' . $qualifies . ' ORDER BY seq, id LIMIT %d) AS sample ON 1 = 1 ORDER BY sample.seq, sample.id',
				...array_merge( array( $this->items_table ), $args, array( $this->items_table ), $args, array( max( 1, $limit ) ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$items = array();
		foreach ( $rows as $row ) {
			if ( null !== $row['id'] ) {
				$items[] = $this->item( $row );
			}
		}
		return array(
			'count' => (int) ( $rows[0]['change_count'] ?? 0 ),
			'items' => $items,
		);
	}

	/**
	 * The counts of real_changes() for many jobs, in one query for each 50.
	 *
	 * @param int[] $job_ids Job IDs.
	 * @return array<int, int> Count by job ID, 0 for a job without one. Without the jobs whose read was refused.
	 */
	public function real_change_counts( array $job_ids ): array {
		$wpdb                     = $this->wpdb;
		$counts                   = array();
		list( $qualifies, $args ) = $this->real_change_condition();
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $job_ids ) ) ), 50 ) as $chunk ) {
			// One count for each job, as real_changes() asks it. A GROUP BY over the jobs was slower on MySQL 8.
			$part   = 'SELECT %d AS job_id, COUNT(*) AS change_count FROM %i WHERE job_id = %d AND (status = %s OR (status = %s AND (result LIKE %s OR result LIKE %s))) AND ' . $qualifies;
			$values = array();
			foreach ( $chunk as $id ) {
				$values = array_merge( $values, array( $id, $this->items_table, $id ), self::changed_values(), $args );
			}
			$rows = $wpdb->get_results( $wpdb->prepare( implode( ' UNION ALL ', array_fill( 0, count( $chunk ), $part ) ), ...$values ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live summary. The query is built from placeholders only.
			if ( ! is_array( $rows ) || '' !== DbError::of( $wpdb ) ) {
				continue;
			}
			foreach ( $rows as $row ) {
				$counts[ (int) $row['job_id'] ] = (int) $row['change_count'];
			}
		}
		return $counts;
	}

	/**
	 * The samples of real_changes() for many jobs in one query. The caller keeps the number of jobs times the
	 * limit small, as all of them are held together.
	 *
	 * @param int[] $job_ids Job IDs.
	 * @param int   $limit   Maximum items to read for each job.
	 * @return array<int, list<JobItem>> Items by job ID, in sequence order. Empty when the read was refused.
	 */
	public function real_change_samples( array $job_ids, int $limit ): array {
		$wpdb = $this->wpdb;
		$ids  = array_values( array_unique( array_map( 'intval', $job_ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		list( $qualifies, $args ) = $this->real_change_condition();
		$parts                    = array();
		$values                   = array();
		foreach ( $ids as $number => $id ) {
			$parts[] = 'SELECT * FROM (SELECT * FROM %i WHERE job_id = %d AND (status = %s OR (status = %s AND (result LIKE %s OR result LIKE %s))) AND ' . $qualifies . ' ORDER BY seq, id LIMIT %d) AS sample_' . $number;
			$values  = array_merge( $values, array( $this->items_table, $id ), self::changed_values(), $args, array( max( 1, $limit ) ) );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( implode( ' UNION ALL ', $parts ), ...$values ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live summary. The query is built from placeholders only.
		if ( ! is_array( $rows ) || '' !== DbError::of( $wpdb ) ) {
			return array();
		}
		$items = array_fill_keys( $ids, array() );
		foreach ( $rows as $number => $row ) {
			$items[ (int) $row['job_id'] ][] = $this->item( $row );
			// The text of a row is not held twice.
			unset( $rows[ $number ] );
		}
		foreach ( $items as $id => $held ) {
			// A union promises no order of its own.
			usort(
				$held,
				static function ( JobItem $a, JobItem $b ): int {
					return array( $a->seq, $a->id ) <=> array( $b->seq, $b->id );
				}
			);
			$items[ $id ] = $held;
		}
		return $items;
	}

	/**
	 * Exact count of the real changes whose path lies under a folder, such as one plugin.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $folder Folder below the content folder.
	 */
	public function real_changes_in( int $job_id, string $folder ): int {
		$wpdb = $this->wpdb;
		// Paths are stored as compact wp_json_encode() output, which escapes the slashes.
		$under = '%' . $wpdb->esc_like( str_replace( '/', '\\/', $folder . '/' ) ) . '%';
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The condition is built from placeholders only (real_change_condition()).
		list( $qualifies, $args ) = $this->real_change_condition();
		$args                     = array_merge( array( $this->items_table, $job_id ), self::changed_values(), $args, array( $under ) );
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live summary. $qualifies holds placeholders only.
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE job_id = %d AND (status = %s OR (status = %s AND (result LIKE %s OR result LIKE %s))) AND ' . $qualifies . ' AND plan_data LIKE %s',
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	}

	/**
	 * Values that select items with a change of their own on the destination, as CheckpointEntry::changed() reads
	 * them: status = %s OR (status = %s AND (result LIKE %s OR result LIKE %s)).
	 *
	 * @return array{0: string, 1: string, 2: string, 3: string}
	 */
	private static function changed_values(): array {
		return array( ItemStatus::COMMITTED, ItemStatus::FAILED, '%"' . addcslashes( TakenAddress::LEFT, '_%\\' ) . '":"%', '%"' . addcslashes( CheckpointEntry::PART_WRITTEN, '_%\\' ) . '":true%' );
	}

	/**
	 * The condition and its arguments that select the items shown to people as real changes.
	 *
	 * Mirrors CheckpointEntry::of(). item_row() stores compact wp_json_encode() output: only a string
	 * recovery reference counts as a copy, and an item without one that is flagged already the same
	 * (the destination held it, StageBridge wrote nothing) is not a change.
	 *
	 * @return array{0: string, 1: list<string>} SQL condition, then its arguments.
	 */
	private function real_change_condition(): array {
		$wpdb         = $this->wpdb;
		$with_copy    = array_keys( CheckpointEntry::actions( true ) );
		$without_copy = array_keys( CheckpointEntry::actions( false ) );
		$condition    = '((item_action IN (' . implode( ', ', array_fill( 0, count( $without_copy ), '%s' ) ) . ') AND result NOT LIKE %s) OR (item_action IN (' . implode( ', ', array_fill( 0, count( $with_copy ), '%s' ) ) . ') AND result LIKE %s))';
		$args         = array_merge(
			$without_copy,
			array( '%' . $wpdb->esc_like( '"' . CheckpointEntry::ALREADY_SAME . '":true' ) . '%' ),
			$with_copy,
			array( '%' . $wpdb->esc_like( '"recovery_ref":"' ) . '%' )
		);
		return array( $condition, $args );
	}

	/**
	 * Read only checkpoint candidates, stopping when the caller has enough.
	 *
	 * @param int $job_id Deployment job ID.
	 * @return \Generator<int, array{uuid: string, reference: ?string, follows_owner: ?string}>
	 */
	public function undo_candidates( int $job_id ): \Generator {
		$cursor                                   = 0;
		list( $committed, $failed, $left, $part ) = self::changed_values();
		do {
			// Bounded History availability check.
			$rows = $this->rows_by_id(
				'id, resource_uuid, item_action, conflict_type, result, plan_data',
				" AND (status = %s OR (status = %s AND (result LIKE %s OR result LIKE %s))) AND (item_action IN (%s, %s, %s, %s) OR (item_action IN (%s, %s) AND conflict_type <> ''))",
				$job_id,
				array( $committed, $failed, $left, $part, Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE, Action::ADOPT, Action::TOMBSTONE ),
				$cursor,
				100
			);
			foreach ( (array) $rows as $row ) {
				$cursor    = (int) $row['id'];
				$result    = self::decode( $row['result'] );
				$reference = is_string( $result['recovery_ref'] ?? null ) ? $result['recovery_ref'] : null;
				$plan      = self::decode( $row['plan_data'] );
				if ( CheckpointEntry::reopens( (string) $row['item_action'], (string) $row['conflict_type'], $plan, $result ) ) {
					// A Keep choice: its undo needs no kept copy.
					yield array(
						'uuid'          => (string) $row['resource_uuid'],
						'reference'     => null,
						'follows_owner' => null,
					);
					continue;
				}
				$actions = CheckpointEntry::actions( null !== $reference );
				if ( ! isset( $actions[ $row['item_action'] ] ) || ( null === $reference && ! empty( $result[ CheckpointEntry::ALREADY_SAME ] ) ) ) {
					// Already the same: put there by something else, so it has no undo (CheckpointEntry::of()).
					continue;
				}
				yield array(
					'uuid'          => (string) $row['resource_uuid'],
					'reference'     => $reference,
					'follows_owner' => is_string( $plan['follows_owner'] ?? null ) ? $plan['follows_owner'] : null,
				);
			}
			$count = count( (array) $rows );
		} while ( 100 === $count );
	}

	/**
	 * Results for only the requested resources of one job and type.
	 *
	 * @param int      $job_id Job ID.
	 * @param string   $type Resource type.
	 * @param string[] $uuids Resource UUIDs.
	 * @return array<string,array<string,mixed>>
	 */
	public function results_for_resources( int $job_id, string $type, array $uuids ): array {
		if ( array() === $uuids ) {
			return array();
		}
		$wpdb = $this->wpdb;
		$out  = array();
		foreach ( array_chunk( $uuids, 500 ) as $batch ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded live baseline results.
				$wpdb->prepare(
					'SELECT resource_uuid, result FROM %i WHERE job_id = %d AND resource_type = %s AND resource_uuid IN (' . implode( ', ', array_fill( 0, count( $batch ), '%s' ) ) . ')',
					array_merge( array( $this->items_table, $job_id, $type ), $batch )
				),
				ARRAY_A
			);
			if ( array() === (array) $rows ) {
				Answered::check( $wpdb );
			}
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$out[ $row['resource_uuid'] ] = (array) json_decode( $row['result'], true );
			}
		}
		return $out;
	}

	/**
	 * Items of a job ordered by sequence.
	 *
	 * @param int      $job_id   Job ID.
	 * @param string[] $statuses Only these statuses, all when empty.
	 * @param int      $limit    Maximum number, 0 for all.
	 * @param string[] $types    Resource types, all when empty.
	 * @return list<JobItem>
	 */
	public function items( int $job_id, array $statuses = array(), int $limit = 0, array $types = array() ): array {
		$wpdb = $this->wpdb;

		// MySQL needs a LIMIT value, so "all" is the largest one.
		$limit = $limit > 0 ? $limit : PHP_INT_MAX;

		$where = '';
		$args  = array( $this->items_table, $job_id );
		foreach ( array(
			'status'        => $statuses,
			'resource_type' => $types,
		) as $column => $values ) {
			if ( array() !== $values ) {
				$where .= ' AND ' . $column . ' IN (' . implode( ', ', array_fill( 0, count( $values ), '%s' ) ) . ')';
				$args   = array_merge( $args, array_values( $values ) );
			}
		}
		$args[] = $limit;
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live job state; optional status and type filters add only placeholders, and every value is a prepare() argument; IN() is kept for the indexed lookups.
			$wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d' . $where . ' ORDER BY seq, id LIMIT %d', $args ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Optional status and type filters add only placeholders, and every value is a prepare() argument; IN() is kept for the indexed lookups.
			ARRAY_A
		);

		if ( array() === (array) $rows ) {
			Answered::check( $wpdb );
		}
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = $this->item( $row );
		}
		return $items;
	}

	/**
	 * Every item of a job in run order, read a page at a time along the job_seq index, so a job with
	 * many thousands of items is never held twice in memory (a statement with no limit returned every
	 * row at once). The rows are whole items, so one read back can be saved as it is.
	 *
	 * The position is the item's (seq, id), so saving an item that keeps its seq while the loop runs is safe.
	 * Do not renumber the job or change an item's seq inside the loop.
	 *
	 * @param int      $job_id         Job ID.
	 * @param string[] $plan_keys      Only items whose plan holds one of these keys (a cheap pre-filter; the caller still checks its value).
	 * @param bool     $conflicts_only Only items with a conflict type.
	 * @param int      $page           Rows per statement.
	 * @return \Generator<int, JobItem>
	 */
	public function each_item( int $job_id, array $plan_keys = array(), bool $conflicts_only = false, int $page = 500 ): \Generator {
		$wpdb  = $this->wpdb;
		$seq   = -1;
		$id    = 0;
		$where = '';
		$extra = array();
		if ( array() !== $plan_keys ) {
			$where .= ' AND (' . implode( ' OR ', array_fill( 0, count( $plan_keys ), 'plan_data LIKE %s' ) ) . ')';
			foreach ( $plan_keys as $key ) {
				$extra[] = '%' . $wpdb->esc_like( '"' . $key . '":' ) . '%';
			}
		}
		if ( $conflicts_only ) {
			$where .= " AND conflict_type <> ''";
		}
		$page = max( 1, $page );
		do {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live job state, read in pages; optional plan key and conflict filters add only fixed text and placeholders, and every value is a prepare() argument.
				$wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d AND (seq > %d OR (seq = %d AND id > %d))' . $where . ' ORDER BY seq, id LIMIT %d', ...array_merge( array( $this->items_table, $job_id, $seq, $seq, $id ), $extra, array( $page ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Optional plan key and conflict filters add only fixed text and placeholders, and every value is a prepare() argument.
				ARRAY_A
			);
			if ( array() === (array) $rows ) {
				Answered::check( $wpdb );
			}
			$rows  = is_array( $rows ) ? $rows : array();
			$count = count( $rows );
			$wpdb->flush();
			foreach ( $rows as $row ) {
				$seq = (int) $row['seq'];
				$id  = (int) $row['id'];
				yield $this->item( $row );
			}
		} while ( $count >= $page );
	}

	/**
	 * Items of a job with these statuses and types in run order, a page at a time along (seq, id).
	 *
	 * @param int      $job_id   Job ID.
	 * @param string[] $statuses Only these statuses, all when empty.
	 * @param string[] $types    Only these resource types, all when empty.
	 * @param int      $page     Rows per statement.
	 * @param bool     $strict   Whether a read that fails throws instead of ending the items there.
	 * @return \Generator<int, JobItem>
	 * @throws \StageBridge\Recovery\Packed\DatabaseUnavailable When strict and a read failed.
	 */
	public function each_of( int $job_id, array $statuses = array(), array $types = array(), int $page = 500, bool $strict = false ): \Generator {
		$wpdb  = $this->wpdb;
		$where = '';
		$extra = array();
		foreach ( array(
			'status'        => $statuses,
			'resource_type' => $types,
		) as $column => $values ) {
			if ( array() !== $values ) {
				$where .= ' AND ' . $column . ' IN (' . implode( ', ', array_fill( 0, count( $values ), '%s' ) ) . ')';
				$extra  = array_merge( $extra, array_map( 'strval', array_values( $values ) ) );
			}
		}
		$seq  = -1;
		$id   = 0;
		$page = max( 1, $page );
		do {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live job state, read in pages; optional status and type filters add only placeholders, and every value is a prepare() argument.
				$wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d AND (seq > %d OR (seq = %d AND id > %d))' . $where . ' ORDER BY seq, id LIMIT %d', ...array_merge( array( $this->items_table, $job_id, $seq, $seq, $id ), $extra, array( $page ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Optional filters add only fixed text and placeholders, and every value is a prepare() argument.
				ARRAY_A
			);
			if ( $strict && ( ! is_array( $rows ) || '' !== $wpdb->last_error ) ) {
				throw new \StageBridge\Recovery\Packed\DatabaseUnavailable( 'The items of the job could not be read.' );
			}
			if ( array() === (array) $rows ) {
				Answered::check( $wpdb );
			}
			$rows  = is_array( $rows ) ? $rows : array();
			$count = count( $rows );
			$wpdb->flush();
			foreach ( $rows as $row ) {
				$seq = (int) $row['seq'];
				$id  = (int) $row['id'];
				yield $this->item( $row );
			}
		} while ( $count >= $page );
	}

	/**
	 * Items of a job from a position in run order, forward or backward by seq, a page at a time.
	 *
	 * @param int      $job_id   Job ID.
	 * @param int      $seq      Seq of the last item already handled.
	 * @param int      $id       ID of the last item already handled.
	 * @param bool     $backward Whether later items come first (items of one seq still by id).
	 * @param int      $page     Rows per statement.
	 * @param string[] $uuids    Only items of these resources, all when empty.
	 * @return \Generator<int, JobItem>
	 */
	public function each_from( int $job_id, int $seq, int $id, bool $backward = false, int $page = 500, array $uuids = array() ): \Generator {
		$wpdb = $this->wpdb;
		$page = max( 1, $page );
		// Seq is an unsigned int column: a start beyond it is its largest value.
		$seq   = min( $seq, 4294967295 );
		$uuids = array_values( array_unique( array_map( 'strval', $uuids ) ) );
		// Only some resources: a short IN list that only ever holds placeholders.
		$only = array() === $uuids ? '' : ' AND resource_uuid IN (' . implode( ', ', array_fill( 0, count( $uuids ), '%s' ) ) . ')';
		do {
			if ( $backward ) {
				$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live job state, read in pages. Only placeholders are added to the statement.
					$wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d AND (seq < %d OR (seq = %d AND id > %d))' . $only . ' ORDER BY seq DESC, id ASC LIMIT %d', ...array_merge( array( $this->items_table, $job_id, $seq, $seq, $id ), $uuids, array( $page ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are added; arguments match them.
					ARRAY_A
				);
			} else {
				$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live job state, read in pages. Only placeholders are added to the statement.
					$wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d AND (seq > %d OR (seq = %d AND id > %d))' . $only . ' ORDER BY seq, id LIMIT %d', ...array_merge( array( $this->items_table, $job_id, $seq, $seq, $id ), $uuids, array( $page ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are added; arguments match them.
					ARRAY_A
				);
			}
			if ( array() === (array) $rows ) {
				Answered::check( $wpdb );
			}
			$rows  = is_array( $rows ) ? $rows : array();
			$count = count( $rows );
			$wpdb->flush();
			foreach ( $rows as $row ) {
				$seq = (int) $row['seq'];
				$id  = (int) $row['id'];
				yield $this->item( $row );
			}
		} while ( $count >= $page );
	}

	/**
	 * Status of the items of a job for some resources, two short columns each, in one statement for each 500.
	 *
	 * @param int      $job_id Job ID.
	 * @param string[] $uuids  Resource UUIDs.
	 * @return array<string, string> Status by resource UUID.
	 */
	public function statuses_of( int $job_id, array $uuids ): array {
		$wpdb = $this->wpdb;
		$out  = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $uuids ) ) ), 500 ) as $chunk ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live job state.
				$wpdb->prepare( 'SELECT resource_uuid, status FROM %i WHERE job_id = %d AND resource_uuid IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')', ...array_merge( array( $this->items_table, $job_id ), $chunk ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are added; arguments match them.
				ARRAY_A
			);
			if ( array() === (array) $rows ) {
				Answered::check( $wpdb );
			}
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$out[ (string) $row['resource_uuid'] ] = (string) $row['status'];
			}
		}
		return $out;
	}

	/**
	 * Items of a job by resource UUID, in one statement for each 500.
	 *
	 * @param int      $job_id Job ID.
	 * @param string[] $uuids  Resource UUIDs.
	 * @return array<string, JobItem> By resource UUID; a UUID the job has no item for is missing.
	 */
	public function items_by_uuids( int $job_id, array $uuids ): array {
		$wpdb = $this->wpdb;
		$out  = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $uuids ) ) ), 500 ) as $chunk ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live job state.
				$wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d AND resource_uuid IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')', ...array_merge( array( $this->items_table, $job_id ), $chunk ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are added; arguments match them.
				ARRAY_A
			);
			if ( array() === (array) $rows ) {
				Answered::check( $wpdb );
			}
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$out[ (string) $row['resource_uuid'] ] = $this->item( $row );
			}
		}
		return $out;
	}

	/**
	 * Status of each item of a job, two short columns per item.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, string> Status by resource UUID.
	 */
	public function item_statuses( int $job_id ): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
			$wpdb->prepare( 'SELECT resource_uuid, status FROM %i WHERE job_id = %d', $this->items_table, $job_id ),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['resource_uuid'] ] = (string) $row['status'];
		}
		return $out;
	}

	/**
	 * Applying and pending items after a position in run order, read along the job_seq index.
	 *
	 * @param int $job_id Job ID.
	 * @param int $seq    Run order position to start after.
	 * @param int $id     Item ID at that position to start after.
	 * @param int $limit  Most items.
	 * @return list<JobItem>
	 */
	public function runnable_after( int $job_id, int $seq, int $id, int $limit ): array {
		$wpdb = $this->wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live job state.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE job_id = %d AND (seq > %d OR (seq = %d AND id > %d)) AND status IN (%s, %s) ORDER BY seq, id LIMIT %d',
				$this->items_table,
				$job_id,
				$seq,
				$seq,
				$id,
				ItemStatus::APPLYING,
				ItemStatus::PENDING,
				max( 1, $limit )
			),
			ARRAY_A
		);

		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = $this->item( $row );
		}
		return $items;
	}

	/**
	 * Committed create, update and merge items of some types after an item ID, in ID order.
	 *
	 * @param int      $job_id Job ID.
	 * @param string[] $types  Resource types. None returns nothing.
	 * @param int      $after  Item ID to start after.
	 * @param int      $limit  Most items.
	 * @return list<JobItem>
	 */
	public function changed_after( int $job_id, array $types, int $after, int $limit ): array {
		$types = array_values( array_map( 'strval', $types ) );
		if ( array() === $types ) {
			return array();
		}
		// Live job state. Only placeholders are added; arguments match them.
		$rows = $this->rows_by_id(
			'*',
			' AND status = %s AND item_action IN (%s, %s, %s) AND resource_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ')',
			$job_id,
			array_merge( array( ItemStatus::COMMITTED, Action::CREATE, Action::UPDATE, Action::MERGE ), $types ),
			$after,
			max( 1, $limit )
		);

		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = $this->item( $row );
		}
		return $items;
	}

	/**
	 * The item as it is stored now, by its ID.
	 *
	 * @param JobItem $item Item read earlier.
	 */
	public function reload_item( JobItem $item ): ?JobItem {
		$wpdb = $this->wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND job_id = %d', $this->items_table, $item->id, $item->job_id ),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			Answered::check( $wpdb );
		}
		return is_array( $row ) ? $this->item( $row ) : null;
	}

	/**
	 * Item of a job by resource UUID.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $uuid   Resource UUID.
	 */
	public function find_item( int $job_id, string $uuid ): ?JobItem {
		$wpdb = $this->wpdb;
		if ( null !== $this->held && $job_id === $this->held_job ) {
			$this->read_more( array( $uuid ) );
			return null === $this->held[ $uuid ] ? null : clone $this->held[ $uuid ];
		}

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
			$wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d AND resource_uuid = %s', $this->items_table, $job_id, $uuid ),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			Answered::check( $wpdb );
		}
		return is_array( $row ) ? $this->item( $row ) : null;
	}

	/**
	 * Failed items and conflicts found while the job ran, the changes it did not apply, with those it could not
	 * read back afterwards (FailedReads). A conflict the
	 * review listed and nobody decided ("Decide later") is no such change: it waits for the next check.
	 *
	 * @param int $job_id Job ID.
	 * @phpstan-impure
	 */
	public function count_unapplied( int $job_id ): int {
		$wpdb = $this->wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE job_id = %d AND ( status = %s OR ( status = %s AND conflict_data LIKE %s ) OR ( status = %s AND error_message = %s ) )', $this->items_table, $job_id, ItemStatus::FAILED, ItemStatus::CONFLICT, self::late_pattern( $wpdb ), ItemStatus::COMMITTED, FailedReads::ERROR )
		);
	}

	/**
	 * Items recorded as done although what they left could not be read back (FailedReads), and those left as they
	 * were because of a conflict found while the job ran, not one the review left to decide later.
	 *
	 * @param int $job_id Job ID.
	 * @param int $limit  Most items.
	 * @return list<JobItem>
	 */
	public function not_confirmed( int $job_id, int $limit ): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
			$wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d AND ( ( status = %s AND error_message = %s ) OR ( status = %s AND conflict_data LIKE %s ) ) ORDER BY seq, id LIMIT %d', $this->items_table, $job_id, ItemStatus::COMMITTED, FailedReads::ERROR, ItemStatus::CONFLICT, self::late_pattern( $wpdb ), max( 1, $limit ) ),
			ARRAY_A
		);
		return array_map( array( $this, 'item' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * LIKE pattern of the conflict data of a conflict found while a job ran (Executor, Rollback mark it late).
	 *
	 * @param \wpdb $wpdb Database.
	 */
	private static function late_pattern( \wpdb $wpdb ): string {
		return '%' . $wpdb->esc_like( '"late":true' ) . '%';
	}

	/**
	 * Number of items per status.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, int>
	 */
	public function count_items( int $job_id ): array {
		$wpdb = $this->wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
			$wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i WHERE job_id = %d GROUP BY status', $this->items_table, $job_id ),
			ARRAY_A
		);

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['total'];
		}
		return $counts;
	}

	/**
	 * The items of a job by status and its changes not applied, or null when an item still waits to run or the
	 * database did not answer.
	 *
	 * @param int $job_id Job ID.
	 * @return array{items: array<string, int>, unapplied: int}|null
	 */
	public function counts_at_end( int $job_id ): ?array {
		$items = $this->count_items( $job_id );
		if ( '' !== $this->wpdb->last_error || array() !== array_intersect_key( $items, array_flip( ItemStatus::RUNNABLE ) ) ) {
			return null;
		}
		$unapplied = $this->count_unapplied( $job_id );
		if ( '' !== $this->wpdb->last_error ) {
			return null;
		}
		return array(
			'items'     => $items,
			'unapplied' => $unapplied,
		);
	}

	/**
	 * Failed items, and conflicts found while the job ran by conflict type, counted without loading their rows.
	 * A conflict the review left to decide later is not counted (count_unapplied()).
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, int> Counts keyed by "failed" or the conflict type.
	 */
	public function unapplied_counts( int $job_id ): array {
		$wpdb = $this->wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
			$wpdb->prepare( 'SELECT status, conflict_type, COUNT(*) AS total FROM %i WHERE job_id = %d AND ( status = %s OR ( status = %s AND conflict_data LIKE %s ) OR ( status = %s AND error_message = %s ) ) GROUP BY status, conflict_type ORDER BY MIN(seq), MIN(id)', $this->items_table, $job_id, ItemStatus::FAILED, ItemStatus::CONFLICT, self::late_pattern( $wpdb ), ItemStatus::COMMITTED, FailedReads::ERROR ),
			ARRAY_A
		);

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$key            = ItemStatus::CONFLICT === (string) $row['status'] ? (string) $row['conflict_type'] : 'failed';
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + (int) $row['total'];
		}
		return $counts;
	}

	/**
	 * The counts of unapplied_counts() for many jobs in one query for each 500.
	 *
	 * @param int[] $job_ids Job IDs.
	 * @return array<int, array<string, int>> Counts by job ID, then "failed" or the conflict type. A job with none has no entry.
	 */
	public function unapplied_counts_many( array $job_ids ): array {
		$wpdb   = $this->wpdb;
		$counts = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $job_ids ) ) ), 500 ) as $chunk ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live job state, never cached. Only generated placeholders are concatenated.
				$wpdb->prepare( 'SELECT job_id, status, conflict_type, COUNT(*) AS total FROM %i WHERE job_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND ( status = %s OR ( status = %s AND conflict_data LIKE %s ) OR ( status = %s AND error_message = %s ) ) AND resource_type <> %s GROUP BY job_id, status, conflict_type ORDER BY job_id, MIN(seq), MIN(id)', ...array_merge( array( $this->items_table ), $chunk, array( ItemStatus::FAILED, ItemStatus::CONFLICT, self::late_pattern( $wpdb ), ItemStatus::COMMITTED, FailedReads::ERROR, 'file' ) ) ),
				ARRAY_A
			);
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$key = ItemStatus::CONFLICT === (string) $row['status'] ? (string) $row['conflict_type'] : 'failed';
				$id  = (int) $row['job_id'];

				$counts[ $id ][ $key ] = ( $counts[ $id ][ $key ] ?? 0 ) + (int) $row['total'];
			}
			$this->add_unapplied_files( $chunk, $counts );
		}
		return $counts;
	}

	/**
	 * Add the files that were not applied to the counts of unapplied_counts_many(), one change for each plugin or theme.
	 *
	 * The files of one plugin or theme are one row in the review and one change in History. A file no package owns counts alone.
	 * Read in batches of 500 files so a plugin with thousands of files costs a few small reads, not one large one.
	 *
	 * @param int[]                          $chunk  Job IDs.
	 * @param array<int, array<string, int>> $counts Counts by job ID, which this adds to.
	 */
	private function add_unapplied_files( array $chunk, array &$counts ): void {
		$wpdb   = $this->wpdb;
		$cursor = 0;
		$seen   = array();
		do {
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live job state, never cached. Only generated placeholders are concatenated.
				$wpdb->prepare( 'SELECT id, job_id, status, conflict_type, plan_data FROM %i WHERE job_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND ( status = %s OR ( status = %s AND conflict_data LIKE %s ) OR ( status = %s AND error_message = %s ) ) AND resource_type = %s AND id > %d ORDER BY id LIMIT %d', ...array_merge( array( $this->items_table ), $chunk, array( ItemStatus::FAILED, ItemStatus::CONFLICT, self::late_pattern( $wpdb ), ItemStatus::COMMITTED, FailedReads::ERROR, 'file', $cursor, 500 ) ) ),
				ARRAY_A
			);
			$rows  = is_array( $rows ) ? $rows : array();
			$count = count( $rows );
			foreach ( $rows as $row ) {
				$cursor  = (int) $row['id'];
				$reason  = ItemStatus::CONFLICT === (string) $row['status'] ? (string) $row['conflict_type'] : 'failed';
				$id      = (int) $row['job_id'];
				$plan    = self::decode( $row['plan_data'] );
				$path    = (string) ( $plan['destination_key'] ?? $plan['source_key'] ?? '' );
				$package = '' !== $path && '#' !== $path[0] ? \StageBridge\Files\Packages::of( $path ) : '';
				if ( '' !== $package ) {
					if ( isset( $seen[ $id ][ $reason ][ $package ] ) ) {
						continue;
					}
					$seen[ $id ][ $reason ][ $package ] = true;
				}
				$counts[ $id ][ $reason ] = ( $counts[ $id ][ $reason ] ?? 0 ) + 1;
			}
		} while ( 500 === $count );
	}

	/**
	 * Which of these jobs committed any deletion, asked in one query before their items are read for the removed list.
	 *
	 * After a failed read every job is named, so their items are read as if it had not been asked.
	 *
	 * @param int[] $job_ids Job IDs.
	 * @return list<int> Job IDs.
	 */
	public function jobs_with_removals( array $job_ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $job_ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$wpdb  = $this->wpdb;
		$found = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live job state, never cached. Only generated placeholders are concatenated.
			$wpdb->prepare( 'SELECT DISTINCT job_id FROM %i WHERE job_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND status = %s AND item_action = %s', ...array_merge( array( $this->items_table ), $ids, array( ItemStatus::COMMITTED, Action::DELETE ) ) )
		);
		return '' !== $wpdb->last_error ? $ids : array_map( 'intval', $found );
	}

	/**
	 * How many removed items of finished jobs an undo could bring back, counted without reading the items.
	 *
	 * Counts committed deletions that kept a copy or follow an owner, apart from plugins and themes switched on or off.
	 * It does not compare any item with the site, so it is the most there can be.
	 *
	 * @param int[] $job_ids Job IDs.
	 */
	public function removed_item_count( array $job_ids ): int {
		$wpdb  = $this->wpdb;
		$total = 0;
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $job_ids ) ) ), 500 ) as $chunk ) {
			$total += (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live job state, never cached. Only generated placeholders are concatenated.
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE job_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND status = %s AND item_action = %s AND resource_type NOT IN (%s, %s) AND (result LIKE %s OR plan_data LIKE %s)', ...array_merge( array( $this->items_table ), $chunk, array( ItemStatus::COMMITTED, Action::DELETE, \StageBridge\WordPress\Adapters\PluginStateAdapter::TYPE, \StageBridge\WordPress\Adapters\ThemeStateAdapter::TYPE, '%' . $wpdb->esc_like( '"recovery_ref":"' ) . '%', '%' . $wpdb->esc_like( '"follows_owner":"' ) . '%' ) ) )
			);
		}
		return $total;
	}

	/**
	 * Items of a job grouped by kind, for testers: resource type, action, status, the plan's reason, whether it is a
	 * no-op or only teaches the baseline, and whether both sites had the same fingerprint, with a count per group.
	 * Each of the first SUMMARY_SAMPLE_GROUPS groups also lists up to SUMMARY_SAMPLES samples: the item's resource UUID
	 * and the local keys its plan recorded, if any. Nothing else of an item is returned. Read a page of narrow rows at
	 * a time by ID and summed in PHP, so it works on servers without JSON functions and memory stays bounded.
	 *
	 * @param int $job_id Job ID.
	 * @return list<array{resource_type: string, item_action: string, status: string, reason: string, no_op: bool, baseline_only: bool, same_fingerprints: bool, count: int, samples?: list<array{uuid: string, source_key: ?string, destination_key: ?string}>}>
	 */
	public function summarize_items( int $job_id ): array {
		$wpdb   = $this->wpdb;
		$groups = array();
		$after  = 0;
		do {
			// Live job state, read in pages.
			$rows  = $this->rows_by_id( 'id, resource_uuid, resource_type, item_action, status, plan_data', '', $job_id, array(), $after, self::SUMMARY_PAGE );
			$rows  = is_array( $rows ) ? $rows : array();
			$count = count( $rows );
			$wpdb->flush();
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				$plan  = json_decode( (string) $row['plan_data'], true );
				$plan  = is_array( $plan ) ? $plan : array();
				$group = array(
					'resource_type'     => (string) $row['resource_type'],
					'item_action'       => (string) $row['item_action'],
					'status'            => (string) $row['status'],
					'reason'            => is_string( $plan['reason'] ?? null ) ? $plan['reason'] : '',
					'no_op'             => ! empty( $plan['no_op'] ),
					'baseline_only'     => ! empty( $plan['baseline_only'] ),
					'same_fingerprints' => isset( $plan['source_fingerprint'], $plan['destination_fingerprint'] ) && $plan['destination_fingerprint'] === $plan['source_fingerprint'],
				);
				$key   = (string) wp_json_encode( $group );
				if ( ! isset( $groups[ $key ] ) ) {
					$groups[ $key ] = $group + array(
						'count'   => 0,
						'samples' => array(),
					);
				}
				++$groups[ $key ]['count'];
				if ( count( $groups[ $key ]['samples'] ) < self::SUMMARY_SAMPLES ) {
					$groups[ $key ]['samples'][] = array(
						'uuid'            => (string) $row['resource_uuid'],
						'source_key'      => self::sample_key( $plan['source_key'] ?? null ),
						'destination_key' => self::sample_key( $plan['destination_key'] ?? null ),
					);
				}
			}
			unset( $rows );
		} while ( $count >= self::SUMMARY_PAGE );
		ksort( $groups, SORT_STRING );
		$groups = array_values( $groups );
		foreach ( $groups as $at => $group ) {
			if ( $at >= self::SUMMARY_SAMPLE_GROUPS ) {
				unset( $groups[ $at ]['samples'] );
			}
		}
		return $groups;
	}

	/**
	 * The last local keys another job of the same pair recorded for a resource, by site, for the samples
	 * of a baseline only item whose own plan and identities no longer hold one. One indexed read of the
	 * newest earlier item that recorded a key. A push reads staging (source) and writes live; a pull the
	 * other way round.
	 *
	 * @param int    $pair_id Pair.
	 * @param int    $job_id  Job whose samples are read, left out.
	 * @param string $uuid    Resource UUID.
	 * @return array{live: ?string, staging: ?string}
	 */
	public function last_known_keys( int $pair_id, int $job_id, string $uuid ): array {
		$wpdb = $this->wpdb;
		$keys = array(
			'live'    => null,
			'staging' => null,
		);
		$row  = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Diagnosis of a few samples, by the resource_uuid index.
			$wpdb->prepare(
				'SELECT i.plan_data, j.direction FROM %i i INNER JOIN %i j ON j.id = i.job_id WHERE i.resource_uuid = %s AND j.pair_id = %d AND i.job_id <> %d AND ( i.plan_data LIKE %s OR i.plan_data LIKE %s ) ORDER BY i.id DESC LIMIT 1',
				$this->items_table,
				$this->jobs_table,
				$uuid,
				$pair_id,
				$job_id,
				'%' . $wpdb->esc_like( '"source_key":"' ) . '%',
				'%' . $wpdb->esc_like( '"destination_key":"' ) . '%'
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return $keys;
		}
		$plan        = self::decode( $row['plan_data'] ?? null );
		$source      = self::sample_key( $plan['source_key'] ?? null );
		$destination = self::sample_key( $plan['destination_key'] ?? null );
		if ( 'pull' === $row['direction'] ) {
			$keys['live']    = $source;
			$keys['staging'] = $destination;
		} elseif ( 'push' === $row['direction'] ) {
			$keys['live']    = $destination;
			$keys['staging'] = $source;
		}
		return $keys;
	}

	/**
	 * A local key a plan recorded, as a short string.
	 *
	 * @param mixed $key Recorded key.
	 */
	private static function sample_key( $key ): ?string {
		return is_string( $key ) || is_int( $key ) ? substr( (string) $key, 0, 200 ) : null;
	}

	/**
	 * Item counts per resource type and status, for progress.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, array<string, int>> Counts keyed by resource type, then status.
	 */
	public function count_items_by_type( int $job_id ): array {
		$wpdb = $this->wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
			$wpdb->prepare( 'SELECT resource_type, status, COUNT(*) AS total FROM %i WHERE job_id = %d GROUP BY resource_type, status', $this->items_table, $job_id ),
			ARRAY_A
		);

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['resource_type'] ][ (string) $row['status'] ] = (int) $row['total'];
		}
		return $counts;
	}

	/**
	 * Item by operation ID.
	 *
	 * @param string $operation_id Operation ID.
	 */
	private function find_item_by_operation( string $operation_id ): ?JobItem {
		$wpdb = $this->wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
			$wpdb->prepare( 'SELECT * FROM %i WHERE operation_id = %s', $this->items_table, $operation_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->item( $row ) : null;
	}

	/**
	 * Mutable job columns.
	 *
	 * @param Job  $job           Job.
	 * @param bool $without_scope Whether to leave the scope out, because the row holds it already.
	 * @return array<string, mixed>
	 */
	private function job_row( Job $job, bool $without_scope = false ): array {
		$row = array(
			'status'        => $job->status,
			'phase'         => $job->phase,
			'scope'         => $without_scope ? null : self::encode( $job->scope ),
			'job_cursor'    => self::encode( $job->cursor ),
			'metrics'       => self::encode( $job->metrics ),
			'error_message' => self::valid_utf8( $job->error ),
			'updated_at'    => UtcDatetime::format( (int) $this->clock->now() ),
			'started_at'    => null === $job->started_at ? null : UtcDatetime::format( $job->started_at ),
			'finished_at'   => null === $job->finished_at ? null : UtcDatetime::format( $job->finished_at ),
		);
		if ( $without_scope ) {
			unset( $row['scope'] );
		}
		return $row;
	}

	/**
	 * Job from a row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private function job( array $row ): Job {
		$job              = new Job( (string) $row['operation_id'], (int) $row['pair_id'], (string) $row['direction'], (int) UtcDatetime::parse( (string) $row['created_at'] ) );
		$job->id          = (int) $row['id'];
		$job->job_type    = (string) $row['job_type'];
		$job->status      = (string) $row['status'];
		$job->phase       = (string) $row['phase'];
		$job->scope       = self::decode( $row['scope'] );
		$job->cursor      = self::decode( $row['job_cursor'] );
		$job->metrics     = self::decode( $row['metrics'] );
		$job->error       = (string) $row['error_message'];
		$job->started_at  = UtcDatetime::parse( isset( $row['started_at'] ) ? (string) $row['started_at'] : null );
		$job->finished_at = UtcDatetime::parse( isset( $row['finished_at'] ) ? (string) $row['finished_at'] : null );

		// The same array, not a second copy of it in memory.
		$job->stored_scope = $job->scope;
		return $job;
	}

	/**
	 * Mutable item columns.
	 *
	 * @param JobItem $item Item.
	 * @return array<string, mixed>
	 */
	private function item_row( JobItem $item ): array {
		return array(
			'item_action'   => $item->action,
			'status'        => $item->status,
			'seq'           => $item->seq,
			'payload_ref'   => $item->payload_ref,
			'plan_data'     => self::encode( $item->plan ),
			'result'        => self::encode( $item->result ),
			'conflict_type' => $item->conflict_type,
			'conflict_data' => self::encode( $item->conflict_data ),
			'error_message' => $item->error,
			'attempts'      => $item->attempts,
			'updated_at'    => UtcDatetime::format( (int) $this->clock->now() ),
		);
	}

	/**
	 * Item from a row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private function item( array $row ): JobItem {
		$item                = new JobItem(
			(int) $row['job_id'],
			(string) $row['operation_id'],
			(string) $row['resource_uuid'],
			(string) $row['resource_type'],
			(string) $row['item_action'],
			(string) $row['status'],
			(int) $row['seq'],
			self::decode( $row['plan_data'] )
		);
		$item->id            = (int) $row['id'];
		$item->result        = self::decode( $row['result'] );
		$item->conflict_type = (string) $row['conflict_type'];
		$item->conflict_data = self::decode( $row['conflict_data'] );
		$item->error         = (string) $row['error_message'];
		$item->attempts      = (int) $row['attempts'];
		$item->payload_ref   = (string) $row['payload_ref'];
		return $item;
	}

	/**
	 * JSON for a longtext column.
	 *
	 * @param array<mixed> $value Value.
	 */
	private static function encode( array $value ): string {
		return (string) wp_json_encode( $value );
	}

	/**
	 * Array from a longtext JSON column.
	 *
	 * @param mixed $value Column value.
	 * @return array<string, mixed>
	 */
	private static function decode( $value ): array {
		$decoded = is_string( $value ) ? json_decode( $value, true ) : null;
		return is_array( $decoded ) ? $decoded : array();
	}
}
