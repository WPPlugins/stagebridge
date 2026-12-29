<?php
/**
 * Resumable copy of the live tables into the staging database.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Cloning;

use StageBridge\Database\CheckRules;
use StageBridge\Database\ColumnKinds;
use StageBridge\Database\LeftOutTables;
use StageBridge\Database\SiteTables;
use StageBridge\Staging\Database\DbError;
use StageBridge\Staging\Database\MadeTables;
use StageBridge\Staging\Database\SchemaGuard;
use StageBridge\Staging\StagingFailure;
use StageBridge\Staging\StagingTarget;
use StageBridge\Staging\StepBudget;

defined( 'ABSPATH' ) || exit;

/**
 * Copies every live table with the live prefix, except StageBridge's own,
 * into staging tables with the staging prefix, rewriting URLs and paths on
 * the way. Live is only read, through the live connection; staging is only
 * written, through its own connection.
 *
 * Rows are copied in batches in primary key order. The position is taken
 * from the staging table itself (its highest key, or its row count for a
 * table without a primary key), so a request that died after inserting a
 * batch but before saving its cursor simply continues after that batch:
 * nothing is copied twice.
 *
 * Tables are recreated from SHOW CREATE TABLE. Foreign keys are pointed at
 * the staging tables and renamed when staging shares the live database.
 * Values that are not plain ASCII are sent through UNHEX placeholders, so binary data
 * and any character set survive unchanged.
 *
 * Prefix bound names are renamed: the "<prefix>user_roles" option and user
 * meta keys starting with the live prefix, such as "<prefix>capabilities".
 *
 * Batches shrink when rows are large and grow again when they are small,
 * so memory stays flat on tables such as postmeta with huge values. Each
 * INSERT statement stays below the staging server's max_allowed_packet,
 * read once per job. A row that cannot fit in one statement stops the job
 * with a message naming the table and the limit.
 *
 * When a read, CREATE or INSERT fails, the failure carries the table name and
 * the database error code and message, with quoted values removed.
 *
 * Live options and user meta already named with the staging prefix (left,
 * for example, by an earlier staging tool) are left out when the prefix
 * differs from live: they would collide with the renamed roles option or
 * give staging users other capabilities. They are counted in "skipped".
 *
 * A table that is already there is only made again when this copy recorded making it and it holds no
 * row yet, as after a request that died. Any other one is someone else's: the copy stops and leaves it.
 *
 * Cursor keys: made (staging tables this copy made and when, see MadeTables, saved before each is made), tables, index, created, size, limit, attempt, rows, packet, after, skipped, finished.
 */
final class DatabaseCloner {

	/**
	 * Most rows per batch.
	 */
	private const BATCH_ROWS = 1000;

	/**
	 * Most bytes per INSERT statement, whatever max_allowed_packet allows, so memory stays flat.
	 */
	private const MAX_STATEMENT_BYTES = 16777216;

	/**
	 * Packet limit assumed when the server does not report max_allowed_packet: the MySQL 5.x default.
	 */
	private const DEFAULT_PACKET = 1048576;

	/**
	 * Bytes of rows one batch reads, measured before the rows are read in full.
	 * PHP holds a batch about five times over while it is read, escaped and
	 * sent, so 2 MB of rows stays near 10 MB, well inside a 64 MB host.
	 * A single row larger than this is still read on its own.
	 */
	private const BATCH_MEMORY = 2097152;

	/**
	 * Batches one size query reads ahead, and the most rows it reads sizes of. The sizes are
	 * exact lengths of the rows that follow, so a batch is cut the same way as when it was
	 * measured on its own, but one query serves several batches.
	 */
	private const LOOKAHEAD_BATCHES = 8;
	private const LOOKAHEAD_ROWS    = 4096;

	/**
	 * Live database.
	 *
	 * @var \wpdb
	 */
	private $live;

	/**
	 * Staging database.
	 *
	 * @var \wpdb
	 */
	private $staging;

	/**
	 * Live table prefix.
	 *
	 * @var string
	 */
	private $live_prefix;

	/**
	 * Staging site.
	 *
	 * @var StagingTarget
	 */
	private $target;

	/**
	 * URL and path rewriting.
	 *
	 * @var Replacements
	 */
	private $replacements;

	/**
	 * Primary key and writable columns of each live table, read once per request.
	 *
	 * @var array<string, array{keys: list<string>, columns: array<string, array{charset: string, collation: string}>, kinds: ColumnKinds, row_bytes: int}>
	 */
	private $schemas = array();

	/**
	 * Key of the last live row each staging table received in this request.
	 * The first batch of a table in a request reads it from staging instead.
	 *
	 * @var array<string, list<string|null>>
	 */
	private $positions = array();

	/**
	 * Row sizes read ahead of the batches of a live table in this request: the
	 * sizes of the rows after the last batch, so one size query serves several batches.
	 *
	 * @var array<string, array{sizes: list<int>, at: int, end: bool}>
	 */
	private $lookahead = array();

	/**
	 * Rows the last size query found room for in the batch memory.
	 *
	 * @var int
	 */
	private $fitted = 0;

	/**
	 * Character set of text from the live connection, read when first needed.
	 *
	 * @var string|null
	 */
	private $results_charset;

	/**
	 * Constructor.
	 *
	 * @param \wpdb         $live         Live database.
	 * @param string        $live_prefix  Live table prefix.
	 * @param \wpdb         $staging      Staging database.
	 * @param StagingTarget $target       Staging site.
	 * @param Replacements  $replacements URL and path rewriting.
	 * @throws StagingFailure When the live table prefix is empty.
	 */
	public function __construct( \wpdb $live, string $live_prefix, \wpdb $staging, StagingTarget $target, Replacements $replacements ) {
		if ( '' === $live_prefix ) {
			throw new StagingFailure( __( 'Your site\'s database tables have no prefix. StageBridge needs a table prefix (for example wp_) to keep staging apart from your live site.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$this->live         = $live;
		$this->live_prefix  = $live_prefix;
		$this->staging      = $staging;
		$this->target       = $target;
		$this->replacements = $replacements;
	}

	/**
	 * Live tables to copy: base tables with the live prefix, without StageBridge's own.
	 *
	 * Tables of another install under a longer prefix with its own options
	 * table (an old site at wp_sb_1a2b3c_ next to wp_) are left out, by the
	 * same rule restore points use (see SiteTables).
	 *
	 * @return list<string>
	 */
	public function live_tables(): array {
		return self::tables_to_copy( $this->live, $this->live_prefix, $this->target );
	}

	/**
	 * Live tables a staging site gets: the list the copy works through, readable without a staging connection.
	 *
	 * @param \wpdb         $live        Live database.
	 * @param string        $live_prefix Live table prefix.
	 * @param StagingTarget $target     Staging site.
	 * @return list<string>
	 */
	public static function tables_to_copy( \wpdb $live, string $live_prefix, StagingTarget $target ): array {
		$rows  = $live->get_results( $live->prepare( 'SHOW FULL TABLES WHERE Table_type = %s', 'BASE TABLE' ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live schema.
		$names = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$names[] = (string) $row[0];
		}
		$tables = array();
		foreach ( SiteTables::of( $names, $live_prefix ) as $table ) {
			if ( 0 === strpos( $table, $live_prefix . 'stagebridge_' ) || ! self::can_copy( $table ) ) {
				continue;
			}
			if ( $target->shares_live_database() && 0 === strpos( $table, $target->prefix() ) ) {
				continue;
			}
			$tables[] = $table;
		}
		sort( $tables, SORT_STRING );
		return $tables;
	}

	/**
	 * Sentences for what of the live database a staging site does not get.
	 *
	 * @param \wpdb  $live        Live database.
	 * @param string $live_prefix Live table prefix.
	 * @return list<string>
	 */
	public static function left_out_notes( \wpdb $live, string $live_prefix ): array {
		return LeftOutTables::staging_notes( LeftOutTables::find( LeftOutTables::read( $live ), $live_prefix, array( self::class, 'can_copy' ) ) );
	}

	/**
	 * Whether WordPress runs queries on a table with this name.
	 *
	 * It looks for the table in every query that holds other than English letters, and its pattern knows only
	 * letters of one or two bytes. With any other, such as Chinese or Japanese, it refuses the query, so one such
	 * table would stop the whole copy.
	 *
	 * @param string $table Table name.
	 */
	public static function can_copy( string $table ): bool {
		return 1 === preg_match( '/^(?:[\x20-\x7E]|[\xC2-\xDF][\x80-\xBF])+$/D', $table );
	}

	/**
	 * Staging name of a live table.
	 *
	 * @param string $table Live table.
	 */
	public function staging_name( string $table ): string {
		return $this->target->prefix() . substr( $table, strlen( $this->live_prefix ) );
	}

	/**
	 * Copy until the budget is spent. A batch of rows is one unit.
	 *
	 * Before each batch, a marker naming where the batch starts and how many
	 * rows it asks for is saved through $save. If PHP dies during the batch
	 * (memory or time), that marker is the last thing saved, so the next
	 * request finds it at its own start position: it asks for half as many
	 * rows, and never again as many on this table. A batch of one row is tried
	 * once more, since a table with a single row dies there whatever the reason,
	 * and the row may be on staging already. When that dies too, the job stops
	 * with a message naming the table instead of trying the same row forever.
	 * This costs at most one job save per batch.
	 *
	 * @param array<string, mixed>                        $cursor Cursor from the last request, empty to start.
	 * @param StepBudget                                  $budget Budget of this request.
	 * @param (callable(array<string, mixed>): void)|null $save Saves a cursor with the job before each batch.
	 * @return array<string, mixed> Cursor to store.
	 * @throws StagingFailure When a table cannot be created or written, or staging may be the live database.
	 */
	public function copy( array $cursor, StepBudget $budget, ?callable $save = null ): array {
		// Credentials stored earlier may lead elsewhere now. Check before any row is written.
		SchemaGuard::check_connection( $this->target, $this->staging, $this->live );
		// Each request reads every staging position and table definition again, once.
		$this->positions = array();
		$this->schemas   = array();
		$this->lookahead = array();

		$c = array_merge(
			array(
				'made'     => array(),
				'tables'   => null,
				'index'    => 0,
				'created'  => false,
				'size'     => self::BATCH_ROWS,
				'rows'     => 0,
				'packet'   => 0,
				'after'    => null,
				'skipped'  => array(),
				'finished' => false,
			),
			$cursor
		);
		if ( null === $c['tables'] ) {
			$c['tables'] = $this->live_tables();
		}
		if ( (int) $c['packet'] <= 0 ) {
			$packet      = (int) $this->staging->get_var( 'SELECT @@max_allowed_packet' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read once per job and kept in the cursor.
			$c['packet'] = $packet > 0 ? $packet : self::DEFAULT_PACKET;
		}

		// Tables are copied one by one, so a row can arrive before the row it
		// points at. Checks are off on the staging connection while rows are
		// copied, then put back, since the connection is kept for the request.
		$checks = (string) $this->staging->get_var( 'SELECT @@SESSION.foreign_key_checks' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging session setting.
		$this->staging->query( 'SET SESSION foreign_key_checks = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging session setting.
		try {
			while ( ! $c['finished'] && ! $budget->exhausted() ) {
				if ( $c['index'] >= count( $c['tables'] ) ) {
					$c['finished'] = true;
					break;
				}

				$table   = (string) $c['tables'][ $c['index'] ];
				$staging = $this->staging_name( $table );

				if ( ! $c['created'] ) {
					$again = $this->claim( $staging, $c, $save );
					$this->create( $table, $staging, $again );
					$c['created'] = true;
					// A new table starts with at most as many rows as its average row size lets fit in the batch memory.
					$c['size']  = min( (int) $c['size'], max( 1, intdiv( self::BATCH_MEMORY, max( 1, $this->schema( $table )['row_bytes'] ) ) ) );
					$c['limit'] = self::BATCH_ROWS;
					unset( $c['attempt'] );
				}

				$limit   = max( 1, min( self::BATCH_ROWS, (int) ( $c['limit'] ?? self::BATCH_ROWS ) ) );
				$size    = max( 1, min( $limit, (int) $c['size'] ) );
				$retried = false;
				if ( null !== $save ) {
					$start   = self::start_of( $c );
					$attempt = is_array( $c['attempt'] ?? null ) ? $c['attempt'] : null;
					if ( null !== $attempt && ( $attempt['start'] ?? null ) === $start ) {
						// The request before this one died in the batch that starts here.
						$died    = max( 1, (int) ( $attempt['size'] ?? $size ) );
						$retried = 1 === $died;
						if ( $retried && ! empty( $attempt['retried'] ) ) {
							throw new StagingFailure(
								sprintf(
									/* translators: %s: table name. */
									__( 'A row of the table %s could not be copied within the memory or time this server allows one request. Ask your host to raise memory_limit or max_execution_time, then clean up and create staging again.', 'stagebridge' ), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
									$table
								)
							);
						}
						$limit      = $retried ? $limit : intdiv( $died, 2 );
						$size       = $retried ? 1 : min( $size, $limit );
						$c['limit'] = $limit;
						$c['size']  = $size;
					}
				}
				$before  = null === $save ? null : static function ( int $rows ) use ( &$c, $save, $retried ): void {
					// Durable before the rows are read: if this request dies in the batch, the next one knows.
					$c['attempt'] = array(
						'start' => self::start_of( $c ),
						'size'  => $rows,
					);
					if ( $retried ) {
						$c['attempt']['retried'] = true;
					}
					$save( $c );
				};
				$read    = 0;
				$after   = isset( $c['after'] ) && is_scalar( $c['after'] ) ? (string) $c['after'] : null;
				$skipped = 0;
				try {
					$copied = $this->batch_in_order( $table, $staging, $size, (int) $c['packet'], $read, $after, $skipped, $before );
				} catch ( StagingFailure $e ) {
					// What reached staging is unknown now: the next batch reads the position again.
					unset( $this->positions[ $staging ], $this->lookahead[ $table ] );
					throw $e;
				}
				$c['rows'] += $copied - $skipped;
				$c['after'] = $after;
				unset( $c['attempt'] );
				if ( $skipped > 0 ) {
					$suffix                  = substr( $table, strlen( $this->live_prefix ) );
					$c['skipped']            = (array) $c['skipped'];
					$c['skipped'][ $suffix ] = (int) ( $c['skipped'][ $suffix ] ?? 0 ) + $skipped;
				}
				$budget->done();
				if ( $copied < $size ) {
					++$c['index'];
					$c['created'] = false;
					$c['after']   = null;
				}
				if ( $read > self::BATCH_MEMORY ) {
					$c['size'] = max( 1, intdiv( $size, 2 ) );
				} elseif ( $read < self::BATCH_MEMORY / 8 ) {
					$c['size'] = min( $limit, $size * 2 );
				}
			}
		} finally {
			if ( '0' !== $checks ) {
				$this->staging->query( 'SET SESSION foreign_key_checks = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Puts the staging session setting back.
			}
		}

		return $c;
	}

	/**
	 * Where the next batch starts, from the saved cursor alone.
	 *
	 * @param array<string, mixed> $c Cursor.
	 */
	private static function start_of( array $c ): string {
		$skipped = array_sum( array_map( 'intval', (array) ( $c['skipped'] ?? array() ) ) );
		return (int) $c['index'] . ':' . (int) $c['rows'] . ':' . $skipped . ':' . ( isset( $c['after'] ) && is_scalar( $c['after'] ) ? (string) $c['after'] : '' );
	}

	/**
	 * Record that this copy makes a staging table, unless someone else's table already has the name.
	 *
	 * @param string                                      $staging Staging table.
	 * @param array<string, mixed>                        $c       Cursor, changed in place.
	 * @param (callable(array<string, mixed>): void)|null $save    Saves the cursor with the job.
	 * @return bool Whether an earlier request of this copy made the table and left it empty.
	 * @throws StagingFailure When the table is not this copy's to make again.
	 */
	private function claim( string $staging, array &$c, ?callable $save ): bool {
		$db    = $this->staging;
		$own   = isset( $c['made'][ $staging ] );
		$there = null !== $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $staging ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
		if ( $there
			&& ( ! $own || null !== $db->get_var( $db->prepare( 'SELECT 1 FROM %i LIMIT 1', $staging ) ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether the table holds a row.
		) {
			throw self::prefix_taken( $staging ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		// Recorded again for a table that is made again: its time is the time it is made.
		$c['made'][ $staging ] = MadeTables::now( $db );
		if ( null !== $save ) {
			$save( $c );
		}
		return $there;
	}

	/**
	 * Why the copy stops when a table it did not make is in its way.
	 *
	 * @param string $table Table found.
	 */
	public static function prefix_taken( string $table ): StagingFailure {
		/* translators: %s: database table name. */
		return new StagingFailure( sprintf( __( 'StageBridge cannot tell whether the table %s belongs to this staging site, so it stopped and left the table alone. Clean up this unfinished staging site, then create staging again. If you typed a table prefix yourself, choose another one.', 'stagebridge' ), $table ) );
	}

	/**
	 * Why a creation that goes on stops when a table it made is gone.
	 *
	 * @param string $table Table that is missing.
	 */
	public static function table_gone( string $table ): StagingFailure {
		/* translators: %s: database table name. */
		return new StagingFailure( sprintf( __( 'The table %s that StageBridge made in the staging database is gone, so this staging site cannot be finished. Clean it up, then create staging again.', 'stagebridge' ), $table ) );
	}

	/**
	 * Recreate one table on staging, empty.
	 *
	 * @param string $table   Live table.
	 * @param string $staging Staging table.
	 * @param bool   $again   Whether an empty one of an earlier request is there. Otherwise nothing is dropped: a
	 *                        table that appears now is another site's, and stops the copy.
	 * @throws StagingFailure When the table cannot be created, or staging may be the live database.
	 */
	private function create( string $table, string $staging, bool $again ): void {
		$this->guard( $staging );

		$live = $this->live;
		$row  = $live->get_row( $live->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live schema.
		if ( ! is_array( $row ) || ! isset( $row[1] ) ) {
			throw new StagingFailure( __( 'A live table definition could not be read.', 'stagebridge' ), self::detail( $table, $live ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$sql = $this->staging_definition( (string) $row[1], $table, $staging );

		$db = $this->staging;
		if ( $again ) {
			$this->guard( $staging );
			$db->query( $db->prepare( 'DROP TABLE IF EXISTS %i', $staging ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Recreates a staging table this job owns.
		}
		$this->guard( $staging );
		// SHOW CREATE TABLE returns SQL syntax, which cannot be supplied as a prepare placeholder.
		if ( false === $db->query( $sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared -- Definition read from live; names rewritten and checked.
			throw new StagingFailure( __( 'A staging table could not be created.', 'stagebridge' ), self::detail( $staging, $db ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * The live CREATE TABLE statement rewritten for staging.
	 *
	 * @param string $sql     Live statement.
	 * @param string $table   Live table.
	 * @param string $staging Staging table.
	 * @throws StagingFailure When the statement is not the expected shape.
	 */
	private function staging_definition( string $sql, string $table, string $staging ): string {
		$sql = self::rewrite_definition( $sql, $table, $staging, $this->live_prefix, $this->target->prefix(), $this->target->shares_live_database() );
		if ( ! $this->target->shares_live_database() || array() === CheckRules::of( $sql ) || ! CheckRules::named_by_database( $this->staging ) ) {
			return $sql;
		}
		return CheckRules::rename(
			$sql,
			static function ( string $name ) use ( $table, $staging ): string {
				return CheckRules::with_table( $name, $table, $staging ) ?? self::constraint_name( $name, $staging );
			}
		);
	}

	/**
	 * Rewrite a live CREATE TABLE statement for a staging table.
	 *
	 * Every name written into the statement is quoted with quote_name(), so a
	 * back quote in a live table name can never end the identifier early.
	 *
	 * @param string $sql            Live statement.
	 * @param string $table          Live table.
	 * @param string $staging        Staging table.
	 * @param string $live_prefix    Live table prefix.
	 * @param string $staging_prefix Staging table prefix.
	 * @param bool   $shared         Whether staging shares the live database, so constraint names must differ.
	 * @throws StagingFailure When the statement is not the expected shape.
	 */
	public static function rewrite_definition( string $sql, string $table, string $staging, string $live_prefix, string $staging_prefix, bool $shared ): string {
		$head = 'CREATE TABLE ' . self::quote_name( $table );
		if ( 0 !== strpos( $sql, $head ) ) {
			throw new StagingFailure( __( 'A live table definition has an unexpected form.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$sql = 'CREATE TABLE ' . self::quote_name( $staging ) . substr( $sql, strlen( $head ) );

		// Point foreign keys at the staging tables, and give their constraints unique names in a shared database.
		// Each one has a line of its own, so the same text in a column's comment or default is left alone.
		$sql = (string) preg_replace_callback(
			'/^  \KCONSTRAINT `((?:[^`]|``)+)` FOREIGN KEY (\([^)]*\)) REFERENCES ((?:`(?:[^`]|``)+`\.)?)`((?:[^`]|``)+)`/m',
			static function ( array $m ) use ( $live_prefix, $staging_prefix, $shared, $staging ): string {
				$referenced = str_replace( '``', '`', $m[4] );
				// A table of another database is not copied, so a key to it stays as it is.
				if ( '' === $m[3] && 0 === strpos( $referenced, $live_prefix ) ) {
					$referenced = $staging_prefix . substr( $referenced, strlen( $live_prefix ) );
				}
				$name = str_replace( '``', '`', $m[1] );
				if ( $shared ) {
					$name = self::constraint_name( $name, $staging );
				}
				return 'CONSTRAINT ' . self::quote_name( $name ) . ' FOREIGN KEY ' . $m[2] . ' REFERENCES ' . $m[3] . self::quote_name( $referenced );
			},
			$sql
		);

		return $sql;
	}

	/**
	 * A constraint name of its own for staging in the live database.
	 *
	 * @param string $name    Live name.
	 * @param string $staging Staging table.
	 */
	private static function constraint_name( string $name, string $staging ): string {
		return substr( 'sb' . substr( md5( $staging . "\n" . $name ), 0, 12 ) . '_' . $name, 0, 64 );
	}

	/**
	 * Copy the next batch of one table. Both sides are read in UTC when the table is read in the order of a date.
	 *
	 * @param string                     $table   Live table.
	 * @param string                     $staging Staging table.
	 * @param int                        $size    See batch().
	 * @param int                        $packet  See batch().
	 * @param int                        $read    See batch().
	 * @param string|null                $after   See batch().
	 * @param int                        $skipped See batch().
	 * @param (callable(int): void)|null $before  See batch().
	 * @return int Rows read, written or left out.
	 */
	private function batch_in_order( string $table, string $staging, int &$size, int $packet, int &$read, ?string &$after, int &$skipped, ?callable $before = null ): int {
		$schema = $this->schema( $table );
		$kinds  = $schema['kinds'];
		$kinds->page_by( $schema['keys'] );
		return $kinds->read(
			$this->live,
			function () use ( $kinds, $table, $staging, &$size, $packet, &$read, &$after, &$skipped, $before ): int {
				return $kinds->read(
					$this->staging,
					function () use ( $table, $staging, &$size, $packet, &$read, &$after, &$skipped, $before ): int {
						return $this->batch( $table, $staging, $size, $packet, $read, $after, $skipped, $before );
					}
				);
			}
		);
	}

	/**
	 * Copy the next batch of rows after what staging already holds.
	 *
	 * Reads of the staging position are checked: a failed read must never
	 * restart the table from its first row, which would copy rows twice.
	 *
	 * @param string                     $table   Live table.
	 * @param string                     $staging Staging table.
	 * @param int                        $size    Rows to read.
	 * @param int                        $packet  The staging server's max_allowed_packet.
	 * @param int                        $read    Receives the bytes read.
	 * @param string|null                $after   Key of the last row read in options or user meta, where skipped rows leave staging behind live.
	 * @param int                        $skipped Receives the rows left out.
	 * @param (callable(int): void)|null $before Told how many rows the batch reads, before it reads them.
	 * @return int Rows read, written or left out.
	 * @throws StagingFailure When the rows cannot be read or written, or a row cannot fit in one statement.
	 */
	private function batch( string $table, string $staging, int &$size, int $packet, int &$read, ?string &$after, int &$skipped, ?callable $before = null ): int {
		$limit   = self::statement_limit( $packet );
		$live    = $this->live;
		$db      = $this->staging;
		$schema  = $this->schema( $table );
		$keys    = $schema['keys'];
		$text    = $schema['columns'];
		$kinds   = $schema['kinds'];
		$columns = array_keys( $text );
		if ( array() === $columns ) {
			return 0;
		}
		// The row start and end of system versioning are written by the server, so they cannot order the copy.
		$keys   = array_values( array_intersect( $keys, $columns ) );
		$select = implode( ', ', array_fill( 0, count( $columns ), '%i' ) );
		$skips  = false;
		$list   = array();
		$exact  = $kinds->select( $columns, $list );
		$args   = array_merge( $list, array( $table ) );

		if ( array() !== $keys ) {
			$order = implode( ', ', array_fill( 0, count( $keys ), '%i' ) );
			$by    = array();
			$sort  = $kinds->order( $table, $keys, $by );
			if ( array_key_exists( $staging, $this->positions ) ) {
				// This request wrote the rows before: staging ends at the last live row it read.
				$last = $this->positions[ $staging ];
			} else {
				$picked = array();
				$back   = array();
				$desc   = $kinds->order( $staging, $keys, $back, true );
				$last   = $db->get_row( $db->prepare( 'SELECT ' . $kinds->select( $keys, $picked ) . ' FROM %i ORDER BY ' . $desc . ' LIMIT %d', array_merge( $picked, array( $staging ), $back, array( 1 ) ) ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the staging position.
				$this->check_read( $db, $staging );
			}
			// Left out rows are never on staging, so continue after the last row read when that is further.
			$skips = $this->can_skip( $table, $keys );
			if ( $skips && null !== $after && is_numeric( $after ) && ( ! is_array( $last ) || ( is_numeric( $last[0] ) && (float) $after > (float) $last[0] ) ) ) {
				$last = array( $after );
			}
			$where = '';
			if ( is_array( $last ) ) {
				$bounds = array();
				$args   = array_merge( $args, $keys );
				foreach ( $last as $i => $value ) {
					$bounds[] = $kinds->cell( $keys[ $i ], (string) $value, $args ) ?? $this->bound_placeholder( (string) $value, $text[ $keys[ $i ] ]['collation'] ?? '', $text[ $keys[ $i ] ]['charset'] ?? '', $args );
				}
				$where = ' WHERE (' . $order . ') > (' . implode( ', ', $bounds ) . ')';
			}
			$size = $this->fitting( $table, $columns, ' FROM %i' . $where . ' ORDER BY ' . $sort . ' LIMIT %d', array_merge( array_slice( $args, count( $list ) ), $by ), $size );
			$sql  = 'SELECT ' . $exact . ' FROM %i' . $where . ' ORDER BY ' . $sort . ' LIMIT %d';
			$args = array_merge( $args, $by, array( $size ) );
		} else {
			$offset = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM %i', $staging ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the staging position.
			$this->check_read( $db, $staging );
			$count = (int) $live->get_var( $live->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live count.
			$this->check_read( $live, $table );
			if ( $offset >= $count ) {
				return 0;
			}
			$size = $this->fitting( $table, $columns, ' FROM %i ORDER BY ' . $select . ' LIMIT ' . $offset . ', %d', array_merge( array( $table ), $columns ), $size );
			$sort = array();
			foreach ( $columns as $index => $column ) {
				// A date is sorted as it is stored, not as it is read.
				$time   = ColumnKinds::TIME === $kinds->kind( $column );
				$sort[] = $time ? '%i.%i' : '%d';
				$args   = array_merge( $args, $time ? array( $table, $column ) : array( $index + 1 ) );
			}
			$sql  = 'SELECT ' . $exact . ' FROM %i ORDER BY ' . implode( ', ', $sort ) . ' LIMIT %d, %d';
			$args = array_merge( $args, array( $offset, $size ) );
		}

		if ( null !== $before ) {
			// The rows about to be read, known before they are.
			$before( max( 1, $this->fitted ) );
		}
		$rows = $live->get_results( $live->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Copies the live batch.
		if ( '' !== $live->last_error ) {
			throw new StagingFailure( __( 'Rows of a live table could not be read.', 'stagebridge' ), self::detail( $table, $live ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		// The next batch starts right after these rows; if fewer came than were measured, what was measured is stale.
		$this->advance( $table, count( $rows ), $size );
		if ( array() === $rows ) {
			return 0;
		}
		// wpdb keeps its own copy of the rows read until the next query; drop it now.
		$live->flush();

		$head       = 'INSERT INTO %i (' . $select . ') VALUES ';
		$names      = array_merge( array( $staging ), $columns );
		$groups     = array();
		$head_bytes = strlen( $db->remove_placeholder_escape( $db->prepare( $head, $names ) ) );
		$values     = array();
		$together   = array();
		$bytes      = $head_bytes;
		foreach ( $rows as $row ) {
			foreach ( $row as $value ) {
				$read += null === $value ? 0 : strlen( $value );
			}
			if ( $skips ) {
				$after = (string) $row[ $keys[0] ];
				if ( $this->collides( $table, $row ) ) {
					++$skipped;
					continue;
				}
			}
			$placeholders = array();
			$row_args     = array();
			foreach ( $this->transform( $table, $row ) as $column => $value ) {
				$cell           = null === $value ? null : $kinds->cell( $column, $value, $row_args );
				$placeholders[] = $cell ?? $this->value_placeholder( $value, ! empty( $text[ $column ]['charset'] ) || ColumnKinds::TEXT === $kinds->kind( $column ), $row_args );
			}
			$tuple = '(' . implode( ', ', $placeholders ) . ')';
			// Render only to measure bytes; never embed a prepared fragment in SQL.
			$tuple_bytes = array() === $row_args ? strlen( $tuple ) : strlen( $db->remove_placeholder_escape( $db->prepare( $tuple, $row_args ) ) );
			if ( $head_bytes + $tuple_bytes > $limit ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
				throw new StagingFailure(
					sprintf(
						/* translators: 1: table name, 2: size such as "1 MB". */
						__( 'A row of the table %1$s is too large for the database server, which accepts at most %2$s in one statement (max_allowed_packet). Ask your host to raise max_allowed_packet, then clean up and create staging again.', 'stagebridge' ),
						$staging,
						size_format( $packet )
					)
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			// Two bytes for the ", " between tuples.
			if ( array() !== $values && ( $bytes + 2 + $tuple_bytes > $limit || $kinds->is_exact( $row ) !== $kinds->is_exact( $together[0] ) ) ) {
				$this->insert( $staging, $head, $values, array_merge( $names, ...$groups ), $kinds, $together );
				$values   = array();
				$groups   = array();
				$together = array();
				$bytes    = $head_bytes;
			}
			$values[]   = $tuple;
			$together[] = $row;
			$groups[]   = $row_args;
			$bytes     += ( count( $values ) > 1 ? 2 : 0 ) + $tuple_bytes;
		}
		if ( array() !== $values ) {
			$this->insert( $staging, $head, $values, array_merge( $names, ...$groups ), $kinds, $together );
		}
		if ( array() !== $keys ) {
			// Every row of the batch is on staging or left out on purpose: the next batch starts after the last one.
			$end                         = end( $rows );
			$this->positions[ $staging ] = array_map(
				static function ( string $key ) use ( $end ): ?string {
					return null === $end[ $key ] ? null : (string) $end[ $key ];
				},
				$keys
			);
		}

		return count( $rows );
	}

	/**
	 * How many of the next rows fit the batch memory, read from their sizes
	 * before any row is read in full. Always at least one row. When the table
	 * has fewer rows left than asked, the size stays as asked, so the caller
	 * still sees the end of the table.
	 *
	 * @param string           $table   Live table.
	 * @param string[]         $columns Columns the batch reads.
	 * @param string           $tail    FROM, WHERE, ORDER BY and LIMIT %d of the batch read, with placeholders.
	 * @param list<int|string> $args    Placeholder arguments of the tail, without the limit.
	 * @param int              $size    Rows asked for.
	 * @throws StagingFailure When the sizes cannot be read.
	 */
	private function fitting( string $table, array $columns, string $tail, array $args, int $size ): int {
		$ahead = $this->lookahead[ $table ] ?? null;
		if ( null === $ahead || ( count( $ahead['sizes'] ) - $ahead['at'] < $size && ! $ahead['end'] ) ) {
			$live    = $this->live;
			$window  = max( $size, min( self::LOOKAHEAD_ROWS, $size * self::LOOKAHEAD_BATCHES ) );
			$lengths = implode( ' + ', array_fill( 0, count( $columns ), 'COALESCE(LENGTH(%i), 0)' ) );
			$sizes   = $live->get_col( $live->prepare( 'SELECT ' . $lengths . $tail, array_merge( $columns, $args, array( $window ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Sizes of the next live rows, prepared; only fixed placeholders and an integer offset are concatenated.
			$this->check_read( $live, $table );
			$ahead                     = array(
				'sizes' => array_map( 'intval', $sizes ),
				'at'    => 0,
				'end'   => count( $sizes ) < $window,
			);
			$this->lookahead[ $table ] = $ahead;
		}

		$bytes = 0;
		$fit   = 0;
		foreach ( array_slice( $ahead['sizes'], $ahead['at'], $size ) as $length ) {
			// A little more per row for the column values PHP keeps around each one.
			$bytes += $length + 64 * count( $columns );
			if ( $fit > 0 && $bytes > self::BATCH_MEMORY ) {
				$this->fitted = $fit;
				return $fit;
			}
			++$fit;
		}
		$this->fitted = $fit;
		return $size;
	}

	/**
	 * Move the sizes read ahead past the rows a batch read, or forget them when the batch found other rows than were measured.
	 *
	 * @param string $table Live table.
	 * @param int    $rows  Rows the batch read.
	 * @param int    $asked Rows it asked for.
	 */
	private function advance( string $table, int $rows, int $asked ): void {
		if ( ! isset( $this->lookahead[ $table ] ) ) {
			return;
		}
		if ( $rows !== $asked || $rows > count( $this->lookahead[ $table ]['sizes'] ) - $this->lookahead[ $table ]['at'] ) {
			unset( $this->lookahead[ $table ] );
			return;
		}
		$this->lookahead[ $table ]['at'] += $rows;
	}

	/**
	 * Whether rows of a live table may be left out: options and user meta with a one column key, when the prefix changes.
	 *
	 * @param string   $table Live table.
	 * @param string[] $keys  Primary key columns.
	 */
	private function can_skip( string $table, array $keys ): bool {
		$suffix = substr( $table, strlen( $this->live_prefix ) );
		return $this->live_prefix !== $this->target->prefix() && 1 === count( $keys ) && in_array( $suffix, array( 'options', 'usermeta' ), true );
	}

	/**
	 * Whether a live row is already named with the staging prefix, so it would collide with a renamed row.
	 *
	 * @param string                     $table Live table.
	 * @param array<string, string|null> $row   Row.
	 */
	private function collides( string $table, array $row ): bool {
		$suffix  = substr( $table, strlen( $this->live_prefix ) );
		$staging = $this->target->prefix();
		if ( 'options' === $suffix ) {
			return isset( $row['option_name'] ) && $staging . 'user_roles' === $row['option_name'];
		}
		if ( 'usermeta' === $suffix && isset( $row['meta_key'] ) ) {
			$key = (string) $row['meta_key'];
			return 0 === strpos( $key, $staging ) && 0 !== strpos( $key, $this->live_prefix );
		}
		return false;
	}

	/**
	 * Run one INSERT on staging.
	 *
	 * @param string                           $staging Staging table.
	 * @param string                           $head    INSERT INTO ... VALUES.
	 * @param string[]                         $values  Row placeholder tuples.
	 * @param list<int|string>                 $args    Placeholder arguments.
	 * @param ColumnKinds                      $kinds   Columns that need care.
	 * @param list<array<string, string|null>> $rows Rows of the batch.
	 * @throws StagingFailure When it fails.
	 */
	private function insert( string $staging, string $head, array $values, array $args, ColumnKinds $kinds, array $rows ): void {
		$db     = $this->staging;
		$result = false;
		$detail = '';
		$kinds->write(
			$db,
			$rows,
			static function () use ( $db, $staging, $head, $values, $args, &$result, &$detail ): void {
				$result = $db->query( $db->prepare( $head . implode( ', ', $values ), $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared staging rows.
				$detail = false === $result ? self::detail( $staging, $db ) : '';
			}
		);
		if ( false === $result ) {
			throw new StagingFailure( __( 'Rows could not be written to the staging database.', 'stagebridge' ), $detail ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * Stop when a read failed, so a failed read never counts as "no rows yet".
	 *
	 * @param \wpdb  $db    Connection that ran the read.
	 * @param string $table Table read.
	 * @throws StagingFailure When the read failed.
	 */
	private function check_read( \wpdb $db, string $table ): void {
		if ( '' !== $db->last_error ) {
			throw new StagingFailure( __( 'The copy position could not be read, so StageBridge stopped before copying any row twice.', 'stagebridge' ), self::detail( $table, $db ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * Table name and the connection's last error, without quoted values.
	 *
	 * @param string $table Table.
	 * @param \wpdb  $db    Connection.
	 */
	private static function detail( string $table, \wpdb $db ): string {
		$error = DbError::of( $db );
		/* translators: 1: table name, 2: database error such as "MySQL 1153: Got a packet bigger than 'max_allowed_packet' bytes". */
		return '' === $error ? $table : sprintf( __( 'Table %1$s: %2$s', 'stagebridge' ), $table, $error );
	}

	/**
	 * Most bytes one INSERT statement may have: below max_allowed_packet with room for the protocol.
	 *
	 * @param int $packet max_allowed_packet in bytes.
	 */
	public static function statement_limit( int $packet ): int {
		$margin = max( 1024, min( 65536, intdiv( $packet, 8 ) ) );
		return max( 1024, min( self::MAX_STATEMENT_BYTES, $packet - $margin ) );
	}

	/**
	 * Rewrite URLs, paths and prefix bound names in one row.
	 *
	 * @param string                     $table Live table.
	 * @param array<string, string|null> $row   Row.
	 * @return array<string, string|null>
	 */
	private function transform( string $table, array $row ): array {
		$suffix = substr( $table, strlen( $this->live_prefix ) );
		$prefix = $this->live_prefix;

		foreach ( $row as $column => $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$row[ $column ] = $this->replacements->apply( $value );
			}
		}

		if ( $prefix !== $this->target->prefix() ) {
			if ( 'options' === $suffix && isset( $row['option_name'] ) && $prefix . 'user_roles' === $row['option_name'] ) {
				$row['option_name'] = $this->target->prefix() . 'user_roles';
			}
			if ( 'usermeta' === $suffix && isset( $row['meta_key'] ) && 0 === strpos( (string) $row['meta_key'], $prefix ) ) {
				$row['meta_key'] = $this->target->prefix() . substr( (string) $row['meta_key'], strlen( $prefix ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Row data, not a query.
			}
		}

		return $row;
	}

	/**
	 * Interpret result bytes, then compare in the column's charset and collation.
	 *
	 * @param string           $value Bound.
	 * @param string           $collation Column collation.
	 * @param string           $column_charset Column character set.
	 * @param list<int|string> $args Arguments.
	 */
	private function bound_placeholder( string $value, string $collation, string $column_charset, array &$args ): string {
		if ( '' === $collation || 'binary' === $collation ) {
			return $this->value_placeholder( $value, false, $args );
		}
		$charset = $this->results_charset();
		$args[]  = bin2hex( $value );
		$args[]  = '' === $charset ? $column_charset : $charset;
		$args[]  = $column_charset;
		$args[]  = $collation;
		return 'CONVERT(CONVERT(UNHEX(%s) USING %i) USING %i) COLLATE %i';
	}

	/**
	 * Placeholder expression and arguments preserving binary and text bytes.
	 *
	 * Hex travels through prepare as ASCII, avoiding wpdb's invalid UTF-8 stripping.
	 * CONVERT interprets text in the live results charset before column conversion.
	 *
	 * @param string|null      $value Value.
	 * @param bool             $text Whether the column holds text.
	 * @param list<int|string> $args Receives placeholder arguments.
	 */
	private function value_placeholder( ?string $value, bool $text, array &$args ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		if ( 1 === preg_match( '/^[\x20-\x5B\x5D-\x7E]*$/', $value ) ) {
			$args[] = $value;
			return '%s';
		}
		$args[]  = bin2hex( $value );
		$charset = $text ? $this->results_charset() : '';
		if ( '' !== $charset ) {
			$args[] = $charset;
			return 'CONVERT(UNHEX(%s) USING %i)';
		}
		return 'UNHEX(%s)';
	}

	/**
	 * Character set the live connection returns text in, empty when it returns raw bytes.
	 */
	private function results_charset(): string {
		if ( null === $this->results_charset ) {
			$charset               = strtolower( (string) $this->live->get_var( 'SELECT @@character_set_results' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read once per request.
			$this->results_charset = 1 === preg_match( '/^[a-z0-9]+$/', $charset ) && 'binary' !== $charset ? $charset : '';
		}
		return $this->results_charset;
	}

	/**
	 * Key, writable columns and average row size of a live table, read once per request.
	 *
	 * @param string $table Live table.
	 * @return array{keys: list<string>, columns: array<string, array{charset: string, collation: string}>, kinds: ColumnKinds, row_bytes: int}
	 */
	private function schema( string $table ): array {
		if ( ! isset( $this->schemas[ $table ] ) ) {
			$live  = $this->live;
			$bytes = (int) $live->get_var( $live->prepare( 'SELECT AVG_ROW_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live schema once per request.
			$this->check_read( $live, $table );
			$kinds                   = new ColumnKinds();
			$this->schemas[ $table ] = array(
				'keys'      => $this->primary_key( $table ),
				'columns'   => $this->insertable_columns( $table, $kinds ),
				'kinds'     => $kinds,
				'row_bytes' => max( 0, $bytes ),
			);
		}
		return $this->schemas[ $table ];
	}

	/**
	 * Primary key columns of a live table, in key order.
	 *
	 * @param string $table Live table.
	 * @return list<string>
	 */
	private function primary_key( string $table ): array {
		$live = $this->live;
		$rows = $live->get_results( $live->prepare( 'SHOW KEYS FROM %i WHERE Key_name = %s', $table, 'PRIMARY' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live schema.
		$this->check_read( $live, $table );
		$keys = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$keys[ (int) $row['Seq_in_index'] ] = (string) $row['Column_name'];
		}
		$types = $live->get_results( $live->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Source key types.
		$this->check_read( $live, $table );
		foreach ( (array) $types as $type ) {
			// ENUM/SET order numerically, but string cursor bounds compare text.
			if ( in_array( (string) $type['Field'], $keys, true ) && 1 === preg_match( '/^(enum|set)\(/i', (string) $type['Type'] ) ) {
				return array();
			}
		}
		ksort( $keys );
		return array_values( $keys );
	}

	/**
	 * Columns of a live table that can be written, with their charset and collation.
	 *
	 * Generated columns, including the row start and end of system versioning,
	 * are computed by the database. Invisible columns are listed and so copied.
	 *
	 * @param string      $table Live table.
	 * @param ColumnKinds $kinds Receives the columns that need care.
	 * @return array<string, array{charset: string, collation: string}>
	 */
	private function insertable_columns( string $table, ColumnKinds $kinds ): array {
		$live = $this->live;
		$rows = $live->get_results( $live->prepare( 'SELECT COLUMN_NAME, COLUMN_TYPE, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live schema.
		$this->check_read( $live, $table );
		$columns = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$kinds->add( (string) $row['COLUMN_NAME'], (string) $row['COLUMN_TYPE'], (string) $row['EXTRA'] );
			if ( ! $kinds->is_computed( (string) $row['COLUMN_NAME'] ) ) {
				$columns[ (string) $row['COLUMN_NAME'] ] = array(
					'charset'   => (string) ( $row['CHARACTER_SET_NAME'] ?? '' ),
					'collation' => (string) ( $row['COLLATION_NAME'] ?? '' ),
				);
			}
		}
		return $columns;
	}

	/**
	 * Back quoted identifier.
	 *
	 * @param string $name Identifier.
	 */
	public static function quote_name( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Refuse a schema change on a table this staging site does not own, or on the live database.
	 *
	 * @param string $staging Staging table.
	 * @throws StagingFailure When the change could touch live.
	 */
	private function guard( string $staging ): void {
		SchemaGuard::check( $this->target, $this->staging, $this->live, $this->live_prefix, $staging );
	}
}
