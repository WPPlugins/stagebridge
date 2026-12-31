<?php
/**
 * Copies the tables of a plugin that is new to the destination.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Database\CheckRules;
use StageBridge\Database\ColumnKinds;

defined( 'ABSPATH' ) || exit;

/**
 * A plugin new to the destination arrives with its tables (Daniel,
 * 2026-10-19). Only tables the destination does not have are created, so a
 * table that already exists there, which may hold live data, is never
 * written.
 *
 * Only tables with a primary key or a unique key on columns that cannot be
 * NULL are copied. Rows are read in chunks ordered by that key and each
 * chunk starts after the last key copied (keyset paging), so the order is
 * stable and a chunk repeated after a crash adds nothing twice: INSERT
 * IGNORE skips rows whose key is already there. A table without such a key
 * is left out and named in the review.
 *
 * Crash safety and ownership: rows go into a temporary table whose name
 * belongs to this job alone ({prefix}stagebridge_tmp_ plus a short hash of
 * the job's operation ID and the table name), so a table found under that
 * name is always this job's. When every row is in, the temporary table is
 * renamed to the final name, which fails if the final name exists. If
 * something else created the final table in the meantime, that table is
 * left exactly as it is and the job's temporary table is dropped. A table
 * the destination has under the final name is never written.
 *
 * The queue is saved through a callback before every change on the
 * destination: before the temporary table is created ("copying"), after
 * every chunk (with the last key copied), before the rename ("publishing")
 * and before a drop ("skipped"). When a save fails the callback throws and
 * the destination is not touched again.
 *
 * A temporary table left by an abandoned job holds a copy of staging rows
 * under a StageBridge name no plugin reads. Staging copies and plugin
 * table discovery skip names that start with stagebridge.
 *
 * Table and column names never come from a person: they come from staging's
 * record of what each plugin created and are checked against a strict
 * pattern, every column before the destination table is created.
 */
final class PluginTables {

	/**
	 * Rows per chunk.
	 */
	private const CHUNK = 200;

	/**
	 * Most rows one INSERT writes.
	 */
	private const GROUP_ROWS = 100;

	/**
	 * Most bytes of an INSERT that writes several rows, less where the server takes less (group_bytes()). A larger row goes alone.
	 */
	private const GROUP_BYTES = 262144;

	/**
	 * Allowed table name, with or without the site prefix. Written into SQL as an identifier only (%i, or
	 * quoted in a definition), where none of these characters can end it.
	 */
	private const TABLE = '/^[A-Za-z0-9_$-]{1,64}$/D';

	/**
	 * Allowed column name.
	 */
	private const NAME = '/^[A-Za-z0-9_]{1,64}$/D';

	/**
	 * Start of a foreign key in SHOW CREATE TABLE, up to the table it points at. Each has a line of its own, so the
	 * same text in a column's comment or default is no key.
	 */
	private const KEY_LINE = '^  CONSTRAINT `(?:[^`]|``)+` FOREIGN KEY \([^)]*\) \K';

	/**
	 * Queue states.
	 */
	public const PENDING    = 'pending';
	public const COPYING    = 'copying';
	public const PUBLISHING = 'publishing';
	public const DONE       = 'done';
	public const SKIPPED    = 'skipped';
	public const NO_KEY     = 'no_key';
	public const CYCLE      = 'cycle';

	/**
	 * Queue entry fields that count rows and passes of a scratch copy.
	 */
	private const COUNTS = array( 'orphans', 'refused', 'refused_before', 'pass', 'secrets' );

	/**
	 * Column names, lower case, that hold a setting's name in a plugin's own settings table, such as
	 * Wordfence's wfconfig (name, val). The column must also be unique on its own (settings_columns()):
	 * a meta table, many rows per key, holds records and is copied whole.
	 */
	private const SETTING_NAME_COLUMNS = array( 'name', 'key', 'option_name', 'setting', 'setting_name', 'setting_key', 'option_key', 'config_key', 'config_name', 'meta_key' );

	/**
	 * Column names, lower case, that hold a setting's value in such a table.
	 */
	private const SETTING_VALUE_COLUMNS = array( 'val', 'value', 'option_value', 'setting_value', 'config_value', 'meta_value' );

	/**
	 * Most setting names read for the review.
	 */
	private const SETTING_NAMES_READ = 10000;

	/**
	 * Start of the name of a temporary copy table, after the site prefix.
	 */
	public const TEMPORARY = 'stagebridge_tmp_';

	/**
	 * Tables of a list that the destination does not have.
	 *
	 * @param string[] $tables Table names without prefix.
	 * @param \wpdb    $to     Destination database with its prefix set.
	 * @return list<string>
	 */
	public static function missing( array $tables, \wpdb $to ): array {
		$tables = self::portable( $tables );
		$out    = array();
		foreach ( $tables as $table ) {
			if ( 1 === preg_match( self::TABLE, $table ) && ! self::exists( $to, $to->prefix . $table ) ) {
				$out[] = $table;
			}
		}
		return $out;
	}

	/**
	 * Tables of a list that have no key StageBridge can copy them by, so they are not copied.
	 *
	 * @param string[] $tables Table names without prefix.
	 * @param \wpdb    $from   Source database with its prefix set.
	 * @return list<string>
	 */
	public static function without_key( array $tables, \wpdb $from ): array {
		$tables = self::portable( $tables );
		$out    = array();
		foreach ( $tables as $table ) {
			if ( 1 === preg_match( self::TABLE, $table ) && array() === self::key( $from, $from->prefix . $table ) ) {
				$out[] = $table;
			}
		}
		return $out;
	}

	/**
	 * A new copy queue.
	 *
	 * @param string[] $tables Table names without prefix.
	 * @param string   $job    Operation ID of the job that copies them.
	 * @return list<array{table: string, state: string, last: list<string>|null, job: string}>
	 */
	public static function queue( array $tables, string $job ): array {
		$tables = self::portable( $tables );
		$out    = array();
		foreach ( $tables as $table ) {
			$out[] = array(
				'table' => (string) $table,
				'state' => self::PENDING,
				'last'  => null,
				'job'   => $job,
			);
		}
		return $out;
	}

	/**
	 * Name of the temporary table a job copies a table into, without the site prefix.
	 *
	 * @param string $job   Operation ID of the job.
	 * @param string $table Table name without prefix.
	 */
	public static function temporary( string $job, string $table ): string {
		return self::TEMPORARY . substr( hash( 'sha256', $job . '|' . $table ), 0, 12 );
	}

	/**
	 * Work on the copy queue until it is done or the time is up.
	 *
	 * @param \wpdb                            $from     Source database with its prefix set.
	 * @param \wpdb                            $to       Destination database with its prefix set.
	 * @param array<int, array<string, mixed>> $queue    Copy queue, updated in place.
	 * @param float                            $deadline Unix time with microseconds when to stop.
	 * @param string                           $job      Operation ID of the job.
	 * @param callable                         $save     Persists the queue; called with it before every change on the destination. Throws when it could not.
	 * @param int                              $chunk    Rows per chunk.
	 * @return int Rows copied.
	 * @throws \RuntimeException When a table cannot be created, read or published.
	 */
	public static function copy( \wpdb $from, \wpdb $to, array &$queue, float $deadline, string $job, callable $save, int $chunk = self::CHUNK ): int {
		$rows  = 0;
		$chunk = max( 1, $chunk );
		// A table the destination has already is never written, so it is
		// settled first and takes no part in a cycle.
		foreach ( $queue as $index => $entry ) {
			$table = (string) ( $entry['table'] ?? '' );
			if ( self::PENDING === (string) ( $entry['state'] ?? self::PENDING ) && 1 === preg_match( self::TABLE, $table ) && (string) ( $entry['job'] ?? '' ) === $job && self::exists( $to, $to->prefix . $table ) ) {
				self::mark( $queue, (int) $index, self::SKIPPED, $save );
			}
		}
		$parents = self::parents( $from, $queue );
		// Tables of the queue that point at each other in a cycle, and tables
		// that point at those, cannot be copied yet: they are left out before
		// anything is created for them.
		foreach ( self::blocked_by_cycles( $parents ) as $index ) {
			if ( self::PENDING === (string) ( $queue[ $index ]['state'] ?? self::PENDING ) ) {
				self::mark( $queue, $index, self::CYCLE, $save );
			}
		}
		foreach ( self::order( $queue, $parents ) as $index ) {
			$entry = $queue[ $index ];
			$state = (string) ( $entry['state'] ?? self::PENDING );
			if ( self::is_finished( $state ) ) {
				continue;
			}
			$table = (string) ( $entry['table'] ?? '' );
			if ( 1 !== preg_match( self::TABLE, $table ) || (string) ( $entry['job'] ?? '' ) !== $job ) {
				// An unusable name, or another job's entry: never touched.
				self::mark( $queue, $index, self::SKIPPED, $save );
				continue;
			}
			if ( array() === self::portable( array( $table ) ) ) {
				self::mark( $queue, $index, self::SKIPPED, $save );
				continue;
			}
			$source      = $from->prefix . $table;
			$destination = $to->prefix . $table;
			$temporary   = $to->prefix . self::temporary( $job, $table );
			if ( 1 !== preg_match( self::TABLE, $temporary ) || 1 !== preg_match( self::TABLE, $destination ) ) {
				throw new \RuntimeException( sprintf( 'Table %s has a name too long to copy.', $destination ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}

			if ( self::PENDING === $state ) {
				if ( self::exists( $to, $destination ) || ! self::exists( $from, $source ) ) {
					// It is there already, maybe with live data, or it is gone on the source.
					self::mark( $queue, $index, self::SKIPPED, $save );
					continue;
				}
				if ( array() === self::key( $from, $source ) ) {
					self::mark( $queue, $index, self::NO_KEY, $save );
					continue;
				}
				self::columns( $from, $source );
				$queue[ $index ]['last'] = null;
				self::mark( $queue, $index, self::COPYING, $save );
				$state = self::COPYING;
			}

			if ( self::COPYING === $state ) {
				if ( self::exists( $to, $destination ) ) {
					// Something else created the final table meanwhile: it is left alone.
					self::abandon( $to, $queue, $index, $temporary, $save );
					continue;
				}
				if ( ! self::exists( $to, $temporary ) ) {
					// A new scratch copy starts from the first row with no rows counted, saved before it is made.
					$stale = null !== ( $queue[ $index ]['last'] ?? null ) || array() !== array_intersect_key( $queue[ $index ], array_flip( self::COUNTS ) );
					if ( $stale ) {
						$queue[ $index ]['last'] = null;
						self::restart_count( $queue, $index );
						$save( $queue );
					}
					self::columns( $from, $source );
					self::create( $from, $to, $source, $temporary, $destination );
				}
				// Rows are always inserted with foreign key checks on. A row that
				// points at a row the destination lacks is refused; in a table that
				// points at itself, a refused row may point at a row that comes
				// later, so the table is read again while each pass gets fewer
				// rows refused. What the last pass refuses is counted as left out.
				$itself = self::points_at_itself( $from, $source );
				$key    = self::key( $from, $source );
				if ( array() === $key ) {
					throw new \RuntimeException( sprintf( 'Table %s lost its key while it was copied.', $source ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
				}
				$metadata   = self::column_metadata( $from, $source );
				$setting    = self::settings_columns( $from, $source );
				$charsets   = $metadata['results'];
				$collations = $metadata['collations'];
				// A row of a table that points at itself can be the parent of the next one, so those are written one by one.
				$most = $itself ? 0 : self::group_bytes( $to );
				$metadata['kinds']->page_by( $key );
				while ( self::COPYING === $queue[ $index ]['state'] && microtime( true ) < $deadline ) {
					// Older cursors may already contain JSON-damaged bytes: safely replay them.
					$last = isset( $queue[ $index ]['last'] ) && is_array( $queue[ $index ]['last'] ) ? ( ! empty( $queue[ $index ]['last_hex'] ) ? array_map( 'hex2bin', $queue[ $index ]['last'] ) : null ) : null;
					if ( null !== $last && $metadata['kinds']->vague( $key, $last ) ) {
						// A position saved by an older version, which kept no exact time: the rows are read again and those that are there stay.
						$last = null;
					}
					$batch = $metadata['kinds']->read(
						$from,
						static function () use ( $from, $source, $key, $last, $chunk, $charsets, $collations, $metadata ): array {
							return self::chunk( $from, $source, $key, $last, $chunk, $charsets, $collations, $metadata['charsets'], $metadata['kinds'] );
						}
					);
					$later = (int) ( $queue[ $index ]['pass'] ?? 1 ) > 1;
					// A later pass only tries the rows not in the scratch copy yet, and counts none as copied again.
					$tried = ! $later ? $batch : $metadata['kinds']->read(
						$to,
						static function () use ( $to, $temporary, $key, $batch, $charsets, $collations, $metadata ): array {
							return self::not_copied_yet( $to, $temporary, $key, $batch, $charsets, $collations, $metadata['charsets'], $metadata['kinds'] );
						}
					);
					// A settings table's rows that look secret are never copied (standing list item 33).
					$kept = self::without_secrets( $tried, $setting );
					if ( ! $later && count( $kept ) < count( $tried ) ) {
						$queue[ $index ]['secrets'] = (int) ( $queue[ $index ]['secrets'] ?? 0 ) + count( $tried ) - count( $kept );
					}
					$queue[ $index ]['refused'] = (int) ( $queue[ $index ]['refused'] ?? 0 ) + self::insert_all( $to, $temporary, $kept, $charsets, $metadata['kinds'], $most );
					$rows                      += $later ? 0 : count( $batch );
					if ( array() !== $batch ) {
						$end = $batch[ count( $batch ) - 1 ];
						$at  = array();
						foreach ( $key as $column ) {
							$at[] = bin2hex( (string) ( $end[ $column ] ?? '' ) );
						}
						$queue[ $index ]['last']     = $at;
						$queue[ $index ]['last_hex'] = true;
					}
					if ( count( $batch ) < $chunk ) {
						$refused = (int) $queue[ $index ]['refused'];
						$before  = $queue[ $index ]['refused_before'] ?? null;
						if ( $itself && $refused > 0 && ( null === $before || $refused < (int) $before ) ) {
							// Another pass: rows inserted in this one may be the parents of refused rows.
							$queue[ $index ]['refused_before'] = $refused;
							$queue[ $index ]['refused']        = 0;
							$queue[ $index ]['pass']           = (int) ( $queue[ $index ]['pass'] ?? 1 ) + 1;
							$queue[ $index ]['last']           = null;
							$save( $queue );
							continue;
						}
						$queue[ $index ]['orphans'] = $refused;
						self::mark( $queue, $index, self::PUBLISHING, $save );
						break;
					}
					$save( $queue );
				}
				if ( self::PUBLISHING !== $queue[ $index ]['state'] ) {
					return $rows;
				}
				$state = self::PUBLISHING;
			}

			if ( self::PUBLISHING === $state ) {
				self::publish( $to, $queue, $index, $temporary, $destination, $save );
				if ( ! self::is_finished( (string) $queue[ $index ]['state'] ) ) {
					return $rows;
				}
			}
		}
		return $rows;
	}

	/**
	 * Tables of the queue each unfinished table points at through a foreign
	 * key, other than itself, as queue indexes by queue index.
	 *
	 * @param \wpdb                            $from  Source database with its prefix set.
	 * @param array<int, array<string, mixed>> $queue Copy queue.
	 * @return array<int, list<int>>
	 */
	private static function parents( \wpdb $from, array $queue ): array {
		$names  = array();
		$tables = array();
		foreach ( $queue as $index => $entry ) {
			$table = (string) ( $entry['table'] ?? '' );
			if ( ! self::is_finished( (string) ( $entry['state'] ?? self::PENDING ) ) && 1 === preg_match( self::TABLE, $table ) ) {
				// Names may come back in another case where the server ignores case.
				$names[ strtolower( $from->prefix . $table ) ] = (int) $index;
				$tables[]                                      = $from->prefix . $table;
			}
		}
		$parents = array();
		if ( count( $names ) > 1 ) {
			$rows = $from->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Foreign keys of the tables still to copy, read once per request.
				$from->prepare(
					'SELECT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND UNIQUE_CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode( ', ', array_fill( 0, count( $tables ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder per table.
					...$tables
				),
				ARRAY_N
			);
			foreach ( (array) $rows as $row ) {
				$child  = $names[ strtolower( (string) $row[0] ) ] ?? null;
				$parent = $names[ strtolower( (string) $row[1] ) ] ?? null;
				if ( null !== $child && null !== $parent && $child !== $parent && ! in_array( $parent, $parents[ $child ] ?? array(), true ) ) {
					$parents[ $child ][] = $parent;
				}
			}
		}
		return $parents;
	}

	/**
	 * Queue indexes of tables that reach themselves through other tables.
	 *
	 * @param array<int, list<int>> $parents Tables each table points at.
	 * @return list<int>
	 */
	private static function in_cycles( array $parents ): array {
		$out = array();
		foreach ( array_keys( $parents ) as $start ) {
			$seen  = array();
			$stack = $parents[ $start ];
			while ( array() !== $stack ) {
				$node = (int) array_pop( $stack );
				if ( $node === $start ) {
					$out[] = (int) $start;
					break;
				}
				if ( isset( $seen[ $node ] ) ) {
					continue;
				}
				$seen[ $node ] = true;
				foreach ( $parents[ $node ] ?? array() as $next ) {
					$stack[] = $next;
				}
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Queue indexes of tables in a cycle and of tables that reach one
	 * through the tables they point at.
	 *
	 * @param array<int, list<int>> $parents Tables each table points at.
	 * @return list<int>
	 */
	private static function blocked_by_cycles( array $parents ): array {
		$blocked = array_fill_keys( self::in_cycles( $parents ), true );
		do {
			$grown = false;
			foreach ( $parents as $child => $list ) {
				if ( isset( $blocked[ $child ] ) ) {
					continue;
				}
				foreach ( $list as $parent ) {
					if ( isset( $blocked[ $parent ] ) ) {
						$blocked[ $child ] = true;
						$grown             = true;
						break;
					}
				}
			}
		} while ( $grown );
		$out = array_map( 'intval', array_keys( $blocked ) );
		sort( $out );
		return $out;
	}

	/**
	 * Rows of a chunk whose key is not in the scratch copy yet, found with one prepared query.
	 *
	 * @param \wpdb                      $to              Destination database.
	 * @param string                     $temporary       Full scratch table name.
	 * @param string[]                   $key             Key columns.
	 * @param list<array<string, mixed>> $batch           Rows read from the source.
	 * @param array<string, string>      $charsets        Results charsets by column.
	 * @param array<string, string>      $collations      Collations by column.
	 * @param array<string, string>      $column_charsets Column charsets by column.
	 * @param ColumnKinds                $kinds           Columns that need care.
	 * @return list<array<string, mixed>>
	 * @throws \RuntimeException When the scratch copy cannot be read.
	 */
	private static function not_copied_yet( \wpdb $to, string $temporary, array $key, array $batch, array $charsets, array $collations, array $column_charsets, ColumnKinds $kinds ): array {
		if ( array() === $batch ) {
			return array();
		}
		$parts = array();
		$args  = array();
		foreach ( $batch as $n => $row ) {
			$match  = array();
			$args[] = (int) $n;
			$args[] = $temporary;
			foreach ( $key as $column ) {
				$args[]  = $column;
				$match[] = '%i = ' . self::bound_placeholder( $kinds, (string) $column, (string) ( $row[ $column ] ?? '' ), $charsets[ $column ] ?? '', $collations[ $column ] ?? '', $column_charsets[ $column ] ?? '', $args );
			}
			$parts[] = 'SELECT %d AS n FROM %i WHERE ' . implode( ' AND ', $match );
		}
		$found = $to->get_col( $to->prepare( implode( ' UNION ALL ', $parts ), $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL with placeholders for every name and value.
		if ( '' !== $to->last_error ) {
			throw new \RuntimeException( sprintf( 'Table %s could not be read.', $temporary ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$present = array_fill_keys( array_map( 'intval', (array) $found ), true );
		$out     = array();
		foreach ( $batch as $n => $row ) {
			if ( ! isset( $present[ (int) $n ] ) ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * Queue entries in the order to copy them: a table after the tables of
	 * the queue it points at, so they are published first and its rows are
	 * checked against them. Otherwise queue order.
	 *
	 * @param array<int, array<string, mixed>> $queue   Copy queue.
	 * @param array<int, list<int>>            $parents Tables each table points at.
	 * @return list<int> Queue indexes.
	 */
	private static function order( array $queue, array $parents ): array {
		$order = array();
		$state = array();
		$visit = static function ( int $index ) use ( &$visit, &$order, &$state, $parents ): void {
			if ( isset( $state[ $index ] ) ) {
				return;
			}
			$state[ $index ] = true;
			foreach ( $parents[ $index ] ?? array() as $parent ) {
				$visit( $parent );
			}
			$order[] = $index;
		};
		foreach ( array_keys( $queue ) as $index ) {
			$visit( (int) $index );
		}
		return $order;
	}

	/**
	 * Forget the rows counted for an entry, when its scratch copy starts again.
	 *
	 * @param array<int, array<string, mixed>> $queue Queue.
	 * @param int                              $index Entry.
	 */
	private static function restart_count( array &$queue, int $index ): void {
		foreach ( self::COUNTS as $count ) {
			unset( $queue[ $index ][ $count ] );
		}
	}

	/**
	 * Whether a source table has a foreign key to itself.
	 *
	 * @param \wpdb  $from   Source database.
	 * @param string $source Full source table name.
	 */
	private static function points_at_itself( \wpdb $from, string $source ): bool {
		return '0' !== (string) $from->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Keys of one table, once per table per request.
			$from->prepare( 'SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND UNIQUE_CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = %s AND REFERENCED_TABLE_NAME = %s', $source, $source )
		);
	}

	/**
	 * Give the temporary table its final name, which fails if that name exists.
	 *
	 * @param \wpdb                            $to          Destination database.
	 * @param array<int, array<string, mixed>> $queue       Queue.
	 * @param int                              $index       Entry.
	 * @param string                           $temporary   Full temporary table name.
	 * @param string                           $destination Full final table name.
	 * @param callable                         $save        Persists the queue.
	 * @throws \RuntimeException When the rename fails for another reason.
	 */
	private static function publish( \wpdb $to, array &$queue, int $index, string $temporary, string $destination, callable $save ): void {
		if ( ! self::exists( $to, $temporary ) ) {
			if ( self::exists( $to, $destination ) ) {
				// Renamed before the request stopped. Nothing else removes the job's own temporary table.
				self::mark( $queue, $index, self::DONE, $save );
				return;
			}
			// Gone without a trace: copy again.
			$queue[ $index ]['last'] = null;
			self::restart_count( $queue, $index );
			self::mark( $queue, $index, self::COPYING, $save );
			return;
		}
		if ( self::exists( $to, $destination ) ) {
			self::abandon( $to, $queue, $index, $temporary, $save );
			return;
		}
		if ( false === $to->query( $to->prepare( 'RENAME TABLE %i TO %i', $temporary, $destination ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Publishes the job's own table; fails if the final name exists.
			if ( self::exists( $to, $destination ) ) {
				self::abandon( $to, $queue, $index, $temporary, $save );
				return;
			}
			throw new \RuntimeException( sprintf( 'Table %s could not be published.', $destination ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		self::mark( $queue, $index, self::DONE, $save );
	}

	/**
	 * Leave a table out because the destination has it, and drop the job's own temporary copy.
	 *
	 * Saved as skipped first, so a crash leaves at most an unused temporary table.
	 *
	 * @param \wpdb                            $to        Destination database.
	 * @param array<int, array<string, mixed>> $queue     Queue.
	 * @param int                              $index     Entry.
	 * @param string                           $temporary Full temporary table name.
	 * @param callable                         $save      Persists the queue.
	 */
	private static function abandon( \wpdb $to, array &$queue, int $index, string $temporary, callable $save ): void {
		self::mark( $queue, $index, self::SKIPPED, $save );
		if ( 0 === strpos( $temporary, $to->prefix . self::TEMPORARY ) && 1 === preg_match( self::TABLE, $temporary ) ) {
			$to->query( $to->prepare( 'DROP TABLE IF EXISTS %i', $temporary ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Only the job's own temporary table.
		}
	}

	/**
	 * Whether every table of a queue is done.
	 *
	 * @param array<int, array<string, mixed>> $queue Copy queue.
	 */
	public static function finished( array $queue ): bool {
		foreach ( $queue as $entry ) {
			if ( ! self::is_finished( (string) ( $entry['state'] ?? '' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Tables of a queue that were left out because they have no key.
	 *
	 * @param array<int, array<string, mixed>> $queue Copy queue.
	 * @return list<string>
	 */
	public static function not_copied( array $queue ): array {
		$out = array();
		foreach ( $queue as $entry ) {
			if ( self::NO_KEY === ( $entry['state'] ?? '' ) ) {
				$out[] = (string) $entry['table'];
			}
		}
		return $out;
	}

	/**
	 * Whether a queue state is final.
	 *
	 * @param string $state State.
	 */
	private static function is_finished( string $state ): bool {
		return in_array( $state, array( self::DONE, self::SKIPPED, self::NO_KEY, self::CYCLE ), true );
	}

	/**
	 * Set the state of an entry and save the queue.
	 *
	 * @param array<int, array<string, mixed>> $queue Queue.
	 * @param int                              $index Entry.
	 * @param string                           $state State.
	 * @param callable                         $save  Persists the queue.
	 */
	private static function mark( array &$queue, int $index, string $state, callable $save ): void {
		$queue[ $index ]['state'] = $state;
		$save( $queue );
	}

	/**
	 * Whether a table exists now. Another process may create one at any time.
	 *
	 * @phpstan-impure
	 *
	 * @param \wpdb  $db    Database.
	 * @param string $table Full table name.
	 */
	private static function exists( \wpdb $db, string $table ): bool {
		$found = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table list.
		self::check_read( $db, $table );
		return null !== $found;
	}

	/**
	 * Check every column name of a table.
	 *
	 * @param \wpdb  $db    Database.
	 * @param string $table Full table name.
	 * @throws \RuntimeException When a column has a name StageBridge does not copy, or none can be read.
	 */
	private static function columns( \wpdb $db, string $table ): void {
		$columns = $db->get_col( $db->prepare( 'SHOW COLUMNS FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table definition.
		if ( '' !== $db->last_error || array() === $columns ) {
			throw new \RuntimeException( sprintf( 'Table %s could not be read.', $table ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		foreach ( $columns as $column ) {
			if ( 1 !== preg_match( self::NAME, (string) $column ) ) {
				throw new \RuntimeException( sprintf( 'Table %s has a column StageBridge cannot copy.', $table ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
		}
	}

	/**
	 * Columns of the key to copy a table by: the primary key, or else the
	 * first usable unique key whose columns cannot be NULL. ENUM/SET columns
	 * are unusable: ORDER BY uses their numeric value, while cursor bounds
	 * compare text. Empty when no complete, usable key exists.
	 *
	 * @param \wpdb  $db    Database.
	 * @param string $table Full table name.
	 * @return list<string>
	 */
	private static function key( \wpdb $db, string $table ): array {
		$unsupported = array();
		$types       = $db->get_results( $db->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Source key types.
		self::check_read( $db, $table );
		foreach ( (array) $types as $type ) {
			if ( 1 === preg_match( '/^(enum|set)\(/i', (string) $type['Type'] ) ) {
				$unsupported[ (string) $type['Field'] ] = true;
			}
		}
		$keys = array();
		$rows = $db->get_results( $db->prepare( 'SHOW KEYS FROM %i', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table definition.
		self::check_read( $db, $table );
		foreach ( (array) $rows as $row ) {
			$row = (array) $row;
			if ( 0 !== (int) ( $row['Non_unique'] ?? 1 ) ) {
				continue;
			}
			$name = (string) ( $row['Key_name'] ?? '' );
			if ( ! isset( $keys[ $name ] ) ) {
				$keys[ $name ] = array(
					'columns'  => array(),
					'nullable' => false,
					'partial'  => false,
				);
			}
			$keys[ $name ]['columns'][ (int) ( $row['Seq_in_index'] ?? 0 ) ] = (string) ( $row['Column_name'] ?? '' );
			$keys[ $name ]['nullable']                                       = $keys[ $name ]['nullable'] || '' !== (string) ( $row['Null'] ?? '' );
			$keys[ $name ]['partial']                                        = $keys[ $name ]['partial'] || null !== ( $row['Sub_part'] ?? null );
		}
		if ( isset( $keys['PRIMARY'] ) ) {
			$keys = array( 'PRIMARY' => $keys['PRIMARY'] ) + $keys;
		}
		foreach ( $keys as $key ) {
			if ( $key['nullable'] || $key['partial'] ) {
				continue;
			}
			ksort( $key['columns'] );
			$columns = array_values( $key['columns'] );
			$valid   = true;
			foreach ( $columns as $column ) {
				$valid = $valid && ! isset( $unsupported[ $column ] ) && 1 === preg_match( self::NAME, $column );
			}
			if ( $valid ) {
				return $columns;
			}
		}
		return array();
	}

	/**
	 * The next rows after a key, in key order.
	 *
	 * @param \wpdb                 $db    Source database.
	 * @param string                $table Full table name.
	 * @param string[]              $key   Key columns, checked names.
	 * @param string[]|null         $after Last key copied, or null for the start.
	 * @param int                   $limit Rows.
	 * @param array<string, string> $charsets Text results charsets by column, empty for binary.
	 * @param array<string, string> $collations Column collations.
	 * @param array<string, string> $column_charsets Column character sets.
	 * @param ColumnKinds           $kinds Columns that need care.
	 * @return list<array<string, mixed>>
	 * @throws \RuntimeException When the table cannot be read.
	 */
	private static function chunk( \wpdb $db, string $table, array $key, ?array $after, int $limit, array $charsets, array $collations, array $column_charsets, ColumnKinds $kinds ): array {
		$where = '';
		$args  = array();
		$list  = $kinds->select( array_keys( $column_charsets ), $args );
		$args  = array_merge( $args, array( $table ) );
		if ( null !== $after && count( $after ) === count( $key ) ) {
			// (k1 > a) OR (k1 = a AND k2 > b) OR ...: rows after the last key, in the same order.
			$any = array();
			foreach ( $key as $i => $column ) {
				$all = array();
				for ( $j = 0; $j < $i; $j++ ) {
					$args[] = $key[ $j ];
					$all[]  = '%i = ' . self::bound_placeholder( $kinds, (string) $key[ $j ], $after[ $j ], $charsets[ $key[ $j ] ] ?? '', $collations[ $key[ $j ] ] ?? '', $column_charsets[ $key[ $j ] ] ?? '', $args );
				}
				$args[] = $column;
				$all[]  = '%i > ' . self::bound_placeholder( $kinds, (string) $column, $after[ $i ], $charsets[ $column ] ?? '', $collations[ $column ] ?? '', $column_charsets[ $column ] ?? '', $args );
				$any[]  = '(' . implode( ' AND ', $all ) . ')';
			}
			$where = ' WHERE ' . implode( ' OR ', $any );
		}
		$order  = $kinds->order( $table, $key, $args );
		$args[] = $limit;
		$sql    = 'SELECT ' . $list . ' FROM %i' . $where . ' ORDER BY ' . $order . ' LIMIT %d';
		$batch  = $db->get_results( $db->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Key names and values prepared together.
		if ( '' !== $db->last_error || ! is_array( $batch ) ) {
			throw new \RuntimeException( sprintf( 'Table %s could not be read.', $table ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$out = array();
		foreach ( $batch as $row ) {
			$out[] = (array) $row;
		}
		return $out;
	}

	/**
	 * Create the destination table with the source table's definition.
	 *
	 * @param \wpdb  $from        Source database.
	 * @param \wpdb  $to          Destination database.
	 * @param string $source      Full source table name.
	 * @param string $destination Full temporary table name to create.
	 * @param string $published   Full final destination table name.
	 * @throws \RuntimeException When the definition cannot be read or used.
	 */
	private static function create( \wpdb $from, \wpdb $to, string $source, string $destination, string $published ): void {
		$row = $from->get_row( $from->prepare( 'SHOW CREATE TABLE %i', $source ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table definition.
		$sql = is_array( $row ) && isset( $row[1] ) ? (string) $row[1] : '';
		$out = (string) preg_replace( '/^CREATE TABLE `' . preg_quote( $source, '/' ) . '`/', 'CREATE TABLE `' . $destination . '`', $sql, 1, $count );
		if ( 1 !== $count ) {
			throw new \RuntimeException( sprintf( 'Table %s could not be copied.', $source ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		// Keys pointing at other tables of the source point at the destination's.
		// One followed by a point names another database, which stays.
		$out = (string) preg_replace( '/' . self::KEY_LINE . 'REFERENCES `' . preg_quote( $from->prefix, '/' ) . '(?=(?:[^`]|``)*` \\()/m', 'REFERENCES `' . $to->prefix, $out );
		// A key of the table to itself points at its own scratch copy, which
		// is renamed together with it, carrying the key to the final name. No
		// key ever points at another table's scratch copy.
		$out = (string) preg_replace_callback(
			'/' . self::KEY_LINE . 'REFERENCES `([A-Za-z0-9_$-]{1,64})` \(/m',
			static function ( array $m ) use ( $published, $destination ): string {
				return 'REFERENCES `' . ( 0 === strcasecmp( $m[1], $published ) ? $destination : $m[1] ) . '` (';
			},
			$out
		);
		// Constraint names are unique per database, and the source may share the destination's database.
		$out = (string) preg_replace_callback(
			'/^  \KCONSTRAINT `([A-Za-z0-9_$-]{1,64})` FOREIGN KEY /m',
			static function ( array $m ) use ( $source, $destination ): string {
				return 'CONSTRAINT `' . self::constraint_name( $m[1], $source, $destination ) . '` FOREIGN KEY ';
			},
			$out
		);
		if ( array() !== CheckRules::of( $out ) && CheckRules::named_by_database( $to ) ) {
			$out = CheckRules::rename(
				$out,
				static function ( string $name ) use ( $source, $destination ): string {
					return CheckRules::with_table( $name, $source, $destination ) ?? self::constraint_name( $name, $source, $destination );
				}
			);
		}
		// A table it points at may not be there (one left out, for example a
		// table of a cycle), so foreign key checks are off for this statement only, on
		// this connection only. Rows are always inserted with checks on, so a
		// row pointing at a row the destination lacks is left out.
		$checks = (string) $to->get_var( 'SELECT @@SESSION.foreign_key_checks' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Session setting.
		if ( '0' !== $checks ) {
			$to->query( 'SET SESSION foreign_key_checks = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Session setting, put back below.
		}
		try {
			// SHOW CREATE TABLE returns SQL syntax, which cannot be supplied as a prepare placeholder.
			$created = $to->query( $out ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared -- Definition read from the source table, name checked.
		} finally {
			if ( '0' !== $checks ) {
				$to->query( 'SET SESSION foreign_key_checks = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Puts the session setting back.
			}
		}
		if ( false === $created ) {
			throw new \RuntimeException( sprintf( 'Table %s could not be created.', $destination ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
	}

	/**
	 * Name of a copied foreign key constraint on the destination.
	 *
	 * The table is created under the job's own temporary name, so every
	 * name made here belongs to that job and a temporary table left by a
	 * stopped job never holds a name a later job needs. A name in the
	 * server's own form ("{table}_ibfk_1") becomes "{temporary}_ibfk_1",
	 * which MySQL and MariaDB rename along with the table when it is
	 * published, so it ends up "{destination}_ibfk_1", the name the
	 * destination's plugin would have given it. Any other name gets a
	 * prefix made from the temporary table's name, and keeps it after
	 * publishing.
	 *
	 * Known limits: such names differ from the source's and gain one more
	 * prefix on each copy back and forth (cut at 64 characters); a name
	 * with characters outside A-Z, a-z, 0-9, _, $ and - is copied unchanged,
	 * so it can collide in a shared database; a key pointing at a table in
	 * another database is copied unchanged.
	 *
	 * @param string $name      Constraint name on the source.
	 * @param string $source    Full source table name.
	 * @param string $temporary Full temporary table name of the job.
	 */
	private static function constraint_name( string $name, string $source, string $temporary ): string {
		if ( 0 === strpos( $name, $source . '_ibfk_' ) ) {
			$renamed = $temporary . substr( $name, strlen( $source ) );
			if ( strlen( $renamed ) <= 64 ) {
				return $renamed;
			}
		}
		return substr( 'sb' . substr( hash( 'sha256', $temporary . "\n" . $name ), 0, 12 ) . '_' . $name, 0, 64 );
	}

	/**
	 * Insert rows with foreign key checks on, ignoring a row whose key is already there.
	 *
	 * Rows go in groups. A group the server refuses, or of which it leaves out a row, is written again row by row:
	 * the rows that are there stay as they are, and each other row is counted or refused on its own.
	 *
	 * @param \wpdb                      $to       Destination database.
	 * @param string                     $table    Full table name.
	 * @param list<array<string, mixed>> $rows     Rows.
	 * @param array<string, string>      $charsets Text results charsets by column, empty for binary.
	 * @param ColumnKinds                $kinds    Columns that need care.
	 * @param int                        $most     Most bytes of a group, 0 to write row by row.
	 * @return int Rows refused because they point at a row the destination does not have.
	 * @throws \RuntimeException When a row cannot be written.
	 */
	private static function insert_all( \wpdb $to, string $table, array $rows, array $charsets, ColumnKinds $kinds, int $most ): int {
		$refused = 0;
		$runs    = array();
		$apart   = null;
		foreach ( $rows as $row ) {
			$exact = $kinds->is_exact( $row );
			if ( array() === $runs || ( null !== $exact && null !== $apart && $apart !== $exact ) ) {
				$runs[] = array();
			}
			$apart                        = $exact ?? $apart;
			$runs[ count( $runs ) - 1 ][] = $row;
		}
		foreach ( $runs as $run ) {
			$kinds->write(
				$to,
				$run,
				static function () use ( $to, $table, $run, $charsets, $kinds, $most, &$refused ): void {
					foreach ( self::groups( $run, $most ) as $group ) {
						if ( 1 < count( $group ) && count( $group ) === self::insert_rows( $to, $table, $group, $charsets, $kinds ) ) {
							continue;
						}
						foreach ( $group as $row ) {
							if ( 0 === self::insert( $to, $table, $row, $charsets, $kinds ) && self::refused_by_key( $to ) ) {
								++$refused;
							}
						}
					}
				}
			);
		}
		return $refused;
	}

	/**
	 * Rows in groups that one statement can write.
	 *
	 * @param list<array<string, mixed>> $rows Rows of one table.
	 * @param int                        $most Most bytes of a group, 0 for one row in each.
	 * @return \Generator<int, non-empty-list<array<string, mixed>>>
	 */
	private static function groups( array $rows, int $most ): \Generator {
		$group = array();
		// The table and column names.
		$start = 1024;
		$bytes = $start;
		foreach ( $rows as $row ) {
			$size = 0;
			foreach ( $row as $column => $value ) {
				// Two bytes for each byte, as in hexadecimal or with every quote escaped, and room for the longest expression around it.
				// A percent sign is 66 bytes long until wpdb sends the statement, which counts for memory.
				$size += strlen( (string) $column ) + 160 + 2 * strlen( (string) $value ) + 64 * substr_count( (string) $value, '%' );
			}
			if ( array() !== $group && ( count( $group ) >= self::GROUP_ROWS || $bytes + $size > $most ) ) {
				yield $group;
				$group = array();
				$bytes = $start;
			}
			$group[] = $row;
			$bytes  += $size;
		}
		if ( array() !== $group ) {
			yield $group;
		}
	}

	/**
	 * Most bytes of an INSERT that writes several rows: half of what the server takes in one statement, and never more than GROUP_BYTES.
	 *
	 * @param \wpdb $to Destination database.
	 * @return int 0 when the server did not say, so rows are written one by one.
	 */
	private static function group_bytes( \wpdb $to ): int {
		return min( self::GROUP_BYTES, intdiv( (int) $to->get_var( 'SELECT @@max_allowed_packet' ), 2 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Server setting.
	}

	/**
	 * Whether the last INSERT IGNORE left its row out because a foreign key found no parent row.
	 *
	 * @param \wpdb $to Destination database.
	 */
	private static function refused_by_key( \wpdb $to ): bool {
		foreach ( (array) $to->get_results( 'SHOW WARNINGS', ARRAY_A ) as $warning ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Warnings of the last statement.
			if ( in_array( (int) ( $warning['Code'] ?? 0 ), array( 1216, 1452 ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The name and value columns of a table when it is a plugin's settings table, read from its definition:
	 * a name column that is a unique key on its own, and a value column. Null for any other table.
	 *
	 * @param \wpdb  $db     Database.
	 * @param string $source Full table name.
	 * @return array{name: string, value: string}|null
	 * @throws \RuntimeException When the table cannot be read.
	 */
	private static function settings_columns( \wpdb $db, string $source ): ?array {
		$columns = $db->get_col( $db->prepare( 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION', $source ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Source column names.
		self::check_read( $db, $source );
		if ( array() === (array) $columns ) {
			return null;
		}
		$keys = $db->get_results( $db->prepare( 'SHOW KEYS FROM %i', $source ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table definition.
		self::check_read( $db, $source );
		$parts = array();
		foreach ( (array) $keys as $key ) {
			$key = (array) $key;
			if ( 0 === (int) ( $key['Non_unique'] ?? 1 ) ) {
				$parts[ (string) ( $key['Key_name'] ?? '' ) ][] = (string) ( $key['Column_name'] ?? '' );
			}
		}
		$unique = array();
		foreach ( $parts as $columns_of_key ) {
			if ( 1 === count( $columns_of_key ) ) {
				$unique[ $columns_of_key[0] ] = true;
			}
		}
		return self::setting_columns( array_map( 'strval', (array) $columns ), $unique );
	}

	/**
	 * The name and value columns of a plugin's settings table, such as Wordfence's wfconfig (name, val), or
	 * null when the columns are not those of a settings table.
	 *
	 * @param string[]            $columns Column names.
	 * @param array<string, true> $unique  Columns that are a unique key on their own, by name.
	 * @return array{name: string, value: string}|null
	 */
	private static function setting_columns( array $columns, array $unique ): ?array {
		$name  = null;
		$value = null;
		foreach ( $columns as $column ) {
			$lower = strtolower( (string) $column );
			if ( null === $name && isset( $unique[ (string) $column ] ) && in_array( $lower, self::SETTING_NAME_COLUMNS, true ) ) {
				$name = (string) $column;
			} elseif ( null === $value && in_array( $lower, self::SETTING_VALUE_COLUMNS, true ) ) {
				$value = (string) $column;
			}
		}
		return null === $name || null === $value ? null : array(
			'name'  => $name,
			'value' => $value,
		);
	}

	/**
	 * Rows of a chunk without the settings that look secret, when the chunk is of a settings table.
	 *
	 * A row is left out when its setting's name looks like a key, password, token or licence, or its value
	 * holds one, by the rule for plugin settings (ContentPolicy::is_secret_setting()). Rows of other tables
	 * are kept as they are.
	 *
	 * @param list<array<string, mixed>>              $rows    Rows as read.
	 * @param array{name: string, value: string}|null $columns The table's setting columns (settings_columns()), null for a table of records.
	 * @return list<array<string, mixed>>
	 */
	private static function without_secrets( array $rows, ?array $columns ): array {
		if ( array() === $rows || null === $columns ) {
			return $rows;
		}
		$kept = array();
		foreach ( $rows as $row ) {
			if ( ! \StageBridge\WordPress\ContentPolicy::is_secret_setting( (string) ( $row[ $columns['name'] ] ?? '' ), $row[ $columns['value'] ] ?? null ) ) {
				$kept[] = $row;
			}
		}
		return $kept;
	}

	/**
	 * Names of the settings of a plugin's settings table whose names look like keys, passwords, tokens or
	 * licences, for the review, or null when the table is not a settings table. Reads the names only, so a
	 * setting whose value alone holds a key is found when the table is copied, not here.
	 *
	 * @param \wpdb  $db    Source database with its prefix set.
	 * @param string $table Table name without prefix.
	 * @return list<string>|null
	 * @throws \RuntimeException When the table cannot be read.
	 */
	public static function secret_setting_names( \wpdb $db, string $table ): ?array {
		if ( 1 !== preg_match( self::TABLE, $table ) ) {
			return null;
		}
		$source = $db->prefix . $table;
		$found  = self::settings_columns( $db, $source );
		if ( null === $found || 1 !== preg_match( self::NAME, $found['name'] ) ) {
			return null;
		}
		$names = $db->get_col( $db->prepare( 'SELECT %i FROM %i ORDER BY %i LIMIT %d', $found['name'], $source, $found['name'], self::SETTING_NAMES_READ ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Names only, for the review.
		self::check_read( $db, $source );
		$out = array();
		foreach ( (array) $names as $name ) {
			if ( is_string( $name ) && \StageBridge\WordPress\ContentPolicy::is_secret_name( $name ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * Notes for the person about rows left out, one per table.
	 *
	 * @param array<int, array<string, mixed>> $queue Copy queue.
	 * @param \wpdb                            $to    Destination database with its prefix set.
	 * @return list<string>
	 */
	public static function notes( array $queue, \wpdb $to ): array {
		$out    = array();
		$cycles = array();
		foreach ( $queue as $entry ) {
			if ( self::CYCLE === ( $entry['state'] ?? '' ) ) {
				$cycles[] = $to->prefix . (string) $entry['table'];
			}
		}
		if ( array() !== $cycles ) {
			/* translators: %s: comma separated database table names. */
			$out[] = sprintf( __( 'The tables %s were not copied, because they point at each other in a loop, or at tables that do, which StageBridge cannot copy yet. The plugin may create them again when it is switched on.', 'stagebridge' ), implode( ', ', $cycles ) );
		}
		foreach ( $queue as $entry ) {
			$count = (int) ( $entry['secrets'] ?? 0 );
			if ( $count > 0 ) {
				/* translators: 1: number of settings, 2: database table name. */
				$out[] = sprintf( _n( '%1$s setting in %2$s was not copied, because it looks like a key, password, token or licence. Enter it on this site if the plugin needs it.', '%1$s settings in %2$s were not copied, because they look like keys, passwords, tokens or licences. Enter them on this site if the plugin needs them.', $count, 'stagebridge' ), number_format_i18n( $count ), $to->prefix . (string) $entry['table'] );
			}
		}
		foreach ( $queue as $entry ) {
			$count = (int) ( $entry['orphans'] ?? 0 );
			if ( $count > 0 ) {
				/* translators: 1: number of rows, 2: database table name. */
				$out[] = sprintf( _n( '%1$s row of %2$s was not copied, because it points at a row the destination does not have.', '%1$s rows of %2$s were not copied, because they point at rows the destination does not have.', $count, 'stagebridge' ), number_format_i18n( $count ), $to->prefix . (string) $entry['table'] );
			}
		}
		return $out;
	}

	/**
	 * Insert one row, ignoring a row whose key is already there.
	 *
	 * @param \wpdb                 $db    Destination database.
	 * @param string                $table Full table name.
	 * @param array<string, mixed>  $row   Row.
	 * @param array<string, string> $charsets Text results charsets by column, empty for binary.
	 * @param ColumnKinds           $kinds Columns that need care.
	 * @return int Rows written: 0 when the row was left out.
	 * @throws \RuntimeException When a column name is unusable or the insert fails.
	 */
	private static function insert( \wpdb $db, string $table, array $row, array $charsets, ColumnKinds $kinds ): int {
		$written = self::insert_rows( $db, $table, array( $row ), $charsets, $kinds );
		if ( null === $written ) {
			throw new \RuntimeException( sprintf( 'A row could not be copied into %s.', $table ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $written;
	}

	/**
	 * Insert rows with one statement, ignoring those whose key is already there.
	 *
	 * @param \wpdb                                $db       Destination database.
	 * @param string                               $table    Full table name.
	 * @param non-empty-list<array<string, mixed>> $rows     Rows with the same columns.
	 * @param array<string, string>                $charsets Text results charsets by column, empty for binary.
	 * @param ColumnKinds                          $kinds    Columns that need care.
	 * @return int|null Rows written, null when the server refused the statement.
	 * @throws \RuntimeException When a column name is unusable.
	 */
	private static function insert_rows( \wpdb $db, string $table, array $rows, array $charsets, ColumnKinds $kinds ): ?int {
		$columns = array();
		foreach ( array_keys( $rows[0] ) as $column ) {
			if ( $kinds->is_computed( (string) $column ) ) {
				continue;
			}
			if ( 1 !== preg_match( self::NAME, (string) $column ) ) {
				throw new \RuntimeException( sprintf( 'Table %s has a column StageBridge cannot copy.', $table ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
			$columns[] = (string) $column;
		}
		if ( array() === $columns ) {
			return 0;
		}
		$args   = array_merge( array( $table ), $columns );
		$tuples = array();
		foreach ( $rows as $row ) {
			$values = array();
			foreach ( $columns as $column ) {
				$value    = $row[ $column ];
				$cell     = null === $value ? null : $kinds->cell( $column, (string) $value, $args );
				$values[] = $cell ?? self::value_placeholder( null === $value ? null : (string) $value, $charsets[ $column ] ?? '', $args );
			}
			$tuples[] = '(' . implode( ', ', $values ) . ')';
		}
		$sql = 'INSERT IGNORE INTO %i (' . implode( ', ', array_fill( 0, count( $columns ), '%i' ) ) . ') VALUES ' . implode( ', ', $tuples );
		// WordPress writes a failed statement to the server's error log, and this one holds the values of the rows.
		$previous = $db->suppress_errors( true );
		try {
			$written = $db->query( $db->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Column names and values prepared together.
		} finally {
			$db->suppress_errors( $previous );
		}
		return false === $written ? null : (int) $written;
	}

	/**
	 * Results encodings and actual column charsets/collations from one schema read.
	 *
	 * @param \wpdb  $db Source database.
	 * @param string $table Full table name.
	 * @return array{results: array<string, string>, charsets: array<string, string>, collations: array<string, string>, kinds: ColumnKinds}
	 */
	private static function column_metadata( \wpdb $db, string $table ): array {
		$charset = strtolower( (string) $db->get_var( 'SELECT @@character_set_results' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Source connection encoding.
		$charset = 1 === preg_match( '/^[a-z0-9]+$/', $charset ) && 'binary' !== $charset ? $charset : '';
		self::check_read( $db, $table );
		$columns = $db->get_results( $db->prepare( 'SELECT COLUMN_NAME, CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_TYPE, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Source column metadata.
		self::check_read( $db, $table );
		$out = array(
			'results'    => array(),
			'charsets'   => array(),
			'collations' => array(),
			'kinds'      => new ColumnKinds(),
		);
		foreach ( (array) $columns as $column ) {
			$name = (string) $column['COLUMN_NAME'];
			$out['kinds']->add( $name, (string) $column['COLUMN_TYPE'], (string) $column['EXTRA'] );
			$out['charsets'][ $name ]   = (string) ( $column['CHARACTER_SET_NAME'] ?? '' );
			$out['collations'][ $name ] = (string) ( $column['COLLATION_NAME'] ?? '' );
			$out['results'][ $name ]    = '' === $out['charsets'][ $name ] && ColumnKinds::TEXT !== $out['kinds']->kind( $name ) ? '' : $charset;
		}
		return $out;
	}

	/**
	 * Stop on metadata read failures as well as row read failures.
	 *
	 * @param \wpdb  $db Database.
	 * @param string $table Table.
	 * @throws \RuntimeException When the read failed.
	 */
	private static function check_read( \wpdb $db, string $table ): void {
		if ( '' !== $db->last_error ) {
			throw new \RuntimeException( sprintf( 'Table %s could not be read.', $table ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing.
		}
	}

	/**
	 * Interpret result bytes, then compare in the column's charset and collation.
	 *
	 * @param ColumnKinds      $kinds Columns that need care.
	 * @param string           $column Column.
	 * @param string           $value Bound.
	 * @param string           $charset Results charset.
	 * @param string           $collation Column collation.
	 * @param string           $column_charset Column character set.
	 * @param list<int|string> $args Arguments.
	 */
	private static function bound_placeholder( ColumnKinds $kinds, string $column, string $value, string $charset, string $collation, string $column_charset, array &$args ): string {
		$cell = $kinds->cell( $column, $value, $args );
		if ( null !== $cell ) {
			return $cell;
		}
		if ( '' === $collation || 'binary' === $collation ) {
			return self::value_placeholder( $value, '', $args );
		}
		$args[] = bin2hex( $value );
		$args[] = '' === $charset ? $column_charset : $charset;
		$args[] = $column_charset;
		$args[] = $collation;
		return 'CONVERT(CONVERT(UNHEX(%s) USING %i) USING %i) COLLATE %i';
	}

	/**
	 * Placeholder expression preserving bytes through wpdb's UTF-8 checks.
	 *
	 * @param string|null      $value Value.
	 * @param string           $charset Results charset for text, empty for binary.
	 * @param list<int|string> $args Receives placeholder arguments.
	 */
	private static function value_placeholder( ?string $value, string $charset, array &$args ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		if ( 1 === preg_match( '/^[\x20-\x5B\x5D-\x7E]*$/', $value ) ) {
			$args[] = $value;
			return '%s';
		}
		$args[] = bin2hex( $value );
		if ( '' !== $charset ) {
			$args[] = $charset;
			return 'CONVERT(UNHEX(%s) USING %i)';
		}
		return 'UNHEX(%s)';
	}

	/**
	 * Check the combined module and filter claims before deployment starts.
	 *
	 * @throws \LogicException When a filter or module supplies invalid ownership.
	 */
	public static function validate_classifications(): void {
		$claims = (array) apply_filters( 'stagebridge_adapter_table_classifications', array() );
		foreach ( $claims as $table => $kind ) {
			if ( ! is_string( $table ) || 1 !== preg_match( self::TABLE, $table ) || ! in_array( $kind, array( 'derived', 'transactional', 'definitions' ), true ) ) {
				throw new \LogicException( 'Adapter table ownership must be exclusive and classified.' );
			}
		}
	}

	/**
	 * Leave adapter-owned derived and live data to destination plugin provisioning.
	 *
	 * @param string[] $tables Recorded tables without prefix.
	 * @return list<string>
	 */
	private static function portable( array $tables ): array {
		$claims = (array) apply_filters( 'stagebridge_adapter_table_classifications', array() );
		return array_values( array_diff( $tables, array_keys( $claims ) ) );
	}
}
