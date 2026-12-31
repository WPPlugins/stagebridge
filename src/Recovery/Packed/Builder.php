<?php
/** Restore point construction on the stage-one pack writer.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Files\FileRights;
use StageBridge\Files\FileSite;
use StageBridge\Files\SourceChanged;
use StageBridge\Files\WorkBudget;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Database\LeftOutTables;
use StageBridge\Kernel\SystemClock;
use StageBridge\Recovery\LocalDatabase;
use StageBridge\Recovery\RestorePoints;
use StageBridge\Recovery\SiteState;
use StageBridge\Storage\Packs\BlockDigest;
use StageBridge\Storage\Packs\Format;
use StageBridge\Storage\Packs\PackWriter;
use StageBridge\Storage\Packs\RequestGuard;

defined( 'ABSPATH' ) || exit;

/** Collection rows and receipts, never growing root or cursor inventories. */
final class Builder {
	/** Replayable units between cursor saves. */
	private const SAVE_UNITS = 250;
	/** Seconds between cursor saves of replayable work. */
	private const SAVE_SECONDS = 2.0;
	/** Smallest per-row admission guard for keyed batches. */
	private const MIN_GUARD = 2048;
	/** Most staged rows in one batch. */
	private const BATCH_ROWS = 2000;
	/**
	 * Most staged rows in one batch of a table read by offset. A row added before the offset makes the next batch begin
	 * with a row that was read already, and that shows only inside a chunk. So a batch must not end where a chunk ends.
	 */
	private const OFFSET_BATCH_ROWS = 250;
	/**
	 * Most values in one batch of more than WIDE_BATCH_ROWS rows. In PHP each value takes far more memory than its bytes,
	 * so many rows of a table with many columns would not fit in a request of 128 MB.
	 */
	private const BATCH_VALUES = 40000;
	/** Rows of a batch however many columns there are, as long as their bytes allow. */
	private const WIDE_BATCH_ROWS = 250;
	/** Secondary row ceiling of one database chunk. */
	public const CHUNK_ROWS = 200;

	/**
	 * Most encoded bytes of small rows staged together in one work row (pieces()), well below WorkRows::STATEMENT_BYTES.
	 */
	private const PIECE_BYTES = 196608;
	/** Most rows, and most stored bytes, of earlier chunks compared with one statement. */
	private const COMPARE_ROWS  = 4000;
	private const COMPARE_BYTES = 8388608;
	/** Most earlier chunks compared with one statement. */
	private const COMPARE_CHUNKS = 64;
	/** Fresh captures of one big row after its values changed while they were read, before the build stops. */
	private const LARGE_RESTARTS = 3;
	/** Points.
	 *
	 * @var RestorePoints
	 */
	private $points;
	/** Files.
	 *
	 * @var FileSite
	 */
	private $files;
	/** Database.
	 *
	 * @var LocalDatabase
	 */
	private $database;
	/** Guard.
	 *
	 * @var RequestGuard
	 */
	private $guard;
	/** Budget.
	 *
	 * @var WorkBudget
	 */
	private $budget;
	/** Rows.
	 *
	 * @var WorkRows
	 */
	private $rows;
	/** Writer.
	 *
	 * @var PackWriter
	 */
	private $writer;
	/** Walk.
	 *
	 * @var SourceWalk
	 */
	private $walk;
	/** What the walk could not take.
	 *
	 * @var LeftOutFiles
	 */
	private $left_out;
	/** Memory.
	 *
	 * @var int
	 */
	private $memory;
	/** Request-local definition of the current table only.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private $definitions = array();
	/** What the previous list says of the files that come next, by path. Null for a file it does not name.
	 *
	 * @var array<string,array<string,mixed>|null>
	 */
	private $before = array();
	/** Entries of the previous list already chosen for files that come next, by path. Null when the file needs its own copy.
	 *
	 * @var array<string,array<string,mixed>|null>
	 */
	private $chosen = array();
	/** New files read before their turn, by path: signature, SHA-256, and whether a change since would show. Null for one that waits for its turn.
	 *
	 * @var array<string,array{0:array<int,int>,1:string,2:bool}|null>|null
	 */
	private $ahead;
	/** Contents of those files that no backup holds, by content ID, and the pack that was being written when that was asked.
	 *
	 * @var array{0:string,1:array<string,true>}
	 */
	private $absent = array( '', array() );
	/** How the server proves the rows of the current table, false when it cannot, by table.
	 *
	 * @var array<string,array{sql:string,context:string}|false>
	 */
	private $proofs = array();
	/** The last page of the previous backup's table list read in this request: its locator and entries.
	 *
	 * @var array{0:string,1:list<array<string,mixed>>,2:array<string,mixed>|null}|null
	 */
	private $prior_page;
	/** Request-local staged rows of held batches, by batch row.
	 *
	 * @var array<int,list<array<string,mixed>>>
	 */
	private $staged = array();
	/** Request-local receipts of held batches, by batch row. A complete one never changes.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $receipts = array();
	/** The folder of the last listed file, and the rights of the closed folders on the way to it.
	 *
	 * @var array{0: string, 1: list<array{int, int}>}
	 */
	private $folder = array( '', array() );
	/** The last slice of a big value read in this request: source, offset and bytes.
	 *
	 * @var array{0:string,1:int,2:string}|null
	 */
	private $slice_cache;
	/** Units since the last cursor save.
	 *
	 * @var int
	 */
	private $units = 0;
	/** Time of the last cursor save.
	 *
	 * @var float
	 */
	private $saved_at;
	/** Whether the current unit needs its cursor durable before the next one.
	 *
	 * @var bool
	 */
	private $force = false;
	/** The building point's row.
	 *
	 * @var array<string,mixed>
	 */
	private $point;
	/** Seconds of skew a file's change times must precede a listing by before stat reuse (shared with FullRestore's skip). */
	public const LISTED_MARGIN = 5;
	/** Largest file read before its turn, and most bytes and seconds of one group of them: a request that ends there loses little. */
	private const AHEAD_FILE    = 262144;
	private const AHEAD_BYTES   = 2097152;
	private const AHEAD_SECONDS = 0.5;
	/** Entries read at most from the top of a folder to estimate a first backup's progress. */
	private const TOP_ENTRIES = 20000;
	/** Whether a pack file was on disk with its full size when this request looked, by UUID.
	 *
	 * @var array<string,bool>
	 */
	private $present = array();
	/**
	 * Bind the registered dependencies.
	 *
	 * @param RestorePoints $points Restore point ownership.
	 * @param FileSite      $files Registered file source.
	 * @param LocalDatabase $database Registered database source.
	 * @param Job           $job Owning job.
	 * @param RequestGuard  $guard Held request.
	 * @param WorkBudget    $budget Shared request allowance.
	 * @param int           $memory Memory ceiling.
	 */
	public function __construct( RestorePoints $points, FileSite $files, LocalDatabase $database, Job $job, RequestGuard $guard, WorkBudget $budget, int $memory = 0 ) {
		$this->points   = $points;
		$this->files    = $files;
		$this->database = $database;
		$this->guard    = $guard;
		$this->budget   = $budget;
		$this->memory   = $memory;
		$this->rows     = $points->work( $job );
		$this->rows->bind( $guard );
		$this->writer = $points->writer( $job, $guard );
		// A list entry is never written before the bytes it names are on disk and in the saved pack.
		$this->rows->before_flush( array( $this->writer, 'settle' ) );
		$point = $points->for_job( $job->id );
		Format::check( null !== $point );
		$this->point    = $point;
		$this->left_out = new LeftOutFiles( $this->rows );
		$this->walk     = new SourceWalk( $files, $this->rows, '', $this->left_out );
		$this->saved_at = microtime( true );
	}
	/**
	 * One replayable bounded unit, saving worker and pack fields together.
	 *
	 * @param Job $job Current mutable job.
	 * @throws \RuntimeException When integrity, ownership or the bounded operation fails.
	 */
	public function unit( Job $job ): void {
		// The working cursor may be newer than the last save; pack fields always come from the guard.
		$cursor      = $this->merged( $job->cursor );
		$before      = $cursor;
		$phase       = $job->phase;
		$this->force = false;
		$finished    = false;
		$began       = microtime( true );
		try {
			if ( ! isset( $cursor['manifest'] ) ) {
				$parts              = array_values( array_intersect( RestorePoints::PARTS, (array) ( $job->scope['parts'] ?? array() ) ) );
				$cursor['manifest'] = array(
					'format'        => 2,
					'label'         => (string) ( $job->scope['label'] ?? '' ),
					'created_at'    => $job->created_at,
					'parts'         => $parts,
					'prefix'        => $this->database->prefix(),
					'versions'      => SiteState::versions( $this->database ),
					'activation'    => SiteState::activation( $this->database ),
					// Options other plugins keep out of backups and options whose name holds a plugin's keys,
					// left out of this one: a restore keeps the site's own.
					'kept_options'  => in_array( 'database', $parts, true ) ? LocalDatabase::option_names( array_merge( LocalDatabase::kept_options(), $this->database->key_options() ) ) : LocalDatabase::kept_options(),
					// What of the database StageBridge does not back up, so the backup says so (LeftOutTables).
					'left_out'      => in_array( RestorePoints::DATABASE, $parts, true ) ? $this->database->left_out() : array(),
					'file_count'    => 0,
					'table_count'   => 0,
					'database_size' => 0,
					'size'          => 0,
				);
				$expected           = $this->expected( $parts );
				// How much the last backup held of each chosen folder, so the progress of this one can follow its files and bytes.
				if ( is_array( $expected ) ) {
					$cursor['expected_parts'] = $expected;
				} elseif ( is_int( $expected ) ) {
					$cursor['expected'] = $expected;
				}
				$database = in_array( RestorePoints::DATABASE, $parts, true ) ? $this->expected_database() : 0;
				if ( $database > 0 ) {
					// The last backup's exported database, so the database step moves with bytes, not only whole tables.
					$cursor['expected_database'] = $database;
				}
				$cursor    += array(
					'after_table'       => '',
					'table'             => 0,
					'location'          => 0,
					'file_pages'        => 0,
					'catalogue_pages'   => 0,
					'file_entries'      => 0,
					'catalogue_entries' => 0,
					'tables_by'         => \StageBridge\Plugin::VERSION,
				);
				$job->phase = RestorePoints::DATABASE;
			}
			// Only the files of the site share a flush: their list is deferred and settles the writer first.
			$this->writer->group_small( 'files' === $job->phase );
			switch ( $job->phase ) {
				case RestorePoints::DATABASE:
					$this->database( $job, $cursor );
					break;
				case 'files':
					$this->files( $job, $cursor );
					break;
				case 'collect_catalogue':
				case 'collect_files':
					$this->collect( $job, $cursor, 'collect_files' === $job->phase ? 'file' : 'catalogue' );
					break;
				case 'seal_catalogue':
				case 'seal_files':
					$this->pages( $job, $cursor, 'seal_files' === $job->phase ? 'file' : 'catalogue' );
					break;
				case 'root':
					$ref = $this->json( 4, $cursor['manifest'] );
					if ( null !== $ref ) {
						$cursor['root'] = $ref;
						$job->phase     = 'seal';
					}
					break;
				case 'cleanup':
					if ( $this->rows->cleanup() ) {
						$job->status = JobStatus::COMPLETED;
						$job->phase  = 'done';
					}
					break;
				default:
					// Nothing to seal when every byte of this backup, its root too, was in earlier backups already.
					if ( null !== $this->writer->seal( $this->budget ) || $this->writer->is_empty() ) {
						// The last unit's own time is part of the report: the finally block below adds it after the metrics are written.
						$cursor['build_ms'][ $phase ] = (int) ( $cursor['build_ms'][ $phase ] ?? 0 ) + (int) round( ( microtime( true ) - $began ) * 1000 );
						$row                          = $this->points->for_job( $job->id );
						Format::check( null !== $row );
						$this->guard->check();
						$this->points->complete_packed( $row['id'], $cursor['manifest'], $cursor['root'], ! empty( $row['summary']['beside'] ) );
						$job->metrics = array(
							'restore_point'       => $row['id'],
							'size'                => $cursor['manifest']['size'],
							'files'               => $cursor['manifest']['file_count'],
							'files_hashed'        => (int) ( $cursor['files_hashed'] ?? 0 ),
							'files_reused'        => (int) ( $cursor['files_reused'] ?? 0 ),
							'chunks_reused'       => (int) ( $cursor['chunks_reused'] ?? 0 ),
							'previous_page_reads' => (int) ( $cursor['previous']['reads'] ?? 0 ),
							'build_ms'            => (array) ( $cursor['build_ms'] ?? array() ),
							'build_units'         => (array) ( $cursor['build_units'] ?? array() ),
						);
						foreach ( (array) ( $cursor['duplicates'] ?? array() ) as $name => $count ) {
							$job->metrics['duplicates'][ (string) $name ] = (int) $count;
							/* translators: 1: number of rows, 2: table name. */
							$job->metrics['warnings'][] = sprintf( _n( '%1$d row of %2$s was read twice while the backup was made and was saved once.', '%1$d rows of %2$s were read twice while the backup was made and were saved once.', (int) $count, 'stagebridge' ), (int) $count, (string) $name );
						}
						foreach ( LeftOutTables::backup_notes( (array) ( $cursor['manifest']['left_out'] ?? array() ) ) as $note ) {
							$job->metrics['warnings'][] = $note;
						}
						foreach ( LeftOutFiles::notes( LeftOutFiles::summary( (array) ( $cursor['manifest']['left_out_files'] ?? array() ) ) ) as $note ) {
							$job->metrics['warnings'][] = $note;
						}
						$job->phase = 'cleanup';
					}
			}
			$finished = true;
		} finally {
			if ( ! $finished ) {
				// Whatever was thrown, also a PHP Error of another plugin's filter: the unit is done again from where it began,
				// as after a killed request. Half of its progress would leave out what it had not stored yet.
				$cursor     = $before;
				$job->phase = $phase;
			}
			// Where the time of this build goes, per phase, like finish_ms: milliseconds and units (reported in the job's metrics).
			$spent                           = (array) ( $cursor['build_ms'] ?? array() );
			$spent[ $phase ]                 = (int) ( $spent[ $phase ] ?? 0 ) + (int) round( ( microtime( true ) - $began ) * 1000 );
			$cursor['build_ms']              = $spent;
			$cursor['build_units']           = (array) ( $cursor['build_units'] ?? array() );
			$cursor['build_units'][ $phase ] = (int) ( $cursor['build_units'][ $phase ] ?? 0 ) + 1;
			$job->cursor                     = $this->merged( $cursor );
			++$this->units;
			// Replayable work saves on the design cadence; phase boundaries, non-replayable steps and failures at once.
			if ( ! $finished || $this->force || $phase !== $job->phase || JobStatus::RUNNING !== $job->status || $this->units >= self::SAVE_UNITS || microtime( true ) - $this->saved_at >= self::SAVE_SECONDS ) {
				$this->save( $job );
			}
		}
	}
	/**
	 * Save the working cursor under the guard, keeping the writer's newer pack fields.
	 *
	 * @param Job $job Current mutable job.
	 */
	public function save( Job $job ): void {
		// Pack bytes first, then deferred list entries and done marks, then the cursor that counts them.
		// Settling saves the job too, with the cursor of the last save, so the newer one is taken aside first.
		$cursor = $job->cursor;
		$this->writer->settle();
		$this->rows->flush();
		$this->guard->save( $this->merged( $cursor ) );
		$job->cursor    = $this->guard->cursor();
		$this->units    = 0;
		$this->saved_at = microtime( true );
	}
	/**
	 * Drop what is not stored yet, because the job ends as failed or cancelled.
	 *
	 * A disk that refuses the waiting files refuses them again in the save that ends the job, and the job would never end.
	 */
	public function give_up(): void {
		$this->rows->forget_deferred();
		$this->writer->forget();
	}
	/**
	 * Guard-owned fields replace any stale copy in a working cursor.
	 *
	 * @param array<string,mixed> $cursor Working cursor.
	 * @return array<string,mixed>
	 */
	private function merged( array $cursor ): array {
		$current                            = $this->guard->cursor();
		$cursor[ RequestGuard::CURSOR_KEY ] = $current[ RequestGuard::CURSOR_KEY ];
		if ( isset( $current[ PackWriter::CURSOR_KEY ] ) ) {
			$cursor[ PackWriter::CURSOR_KEY ] = $current[ PackWriter::CURSOR_KEY ];
		} else {
			unset( $cursor[ PackWriter::CURSOR_KEY ] );
		}
		return $cursor;
	}
	/**
	 * Stage a complete admitted batch before emitting any of its rows.
	 *
	 * Staged rows live in job_items only while their batch has rows in the
	 * pending chunk or is being drained. After a chunk receipt the cursor is
	 * saved, and only then are the fully emitted batches released, so a request
	 * dying between those steps repeats an idempotent release, never a row.
	 *
	 * @param Job                 $job Job.
	 * @param array<string,mixed> $cursor Mutable bounded progress.
	 * @throws \RuntimeException When the bounded operation cannot continue safely.
	 */
	private function database( Job $job, array &$cursor ): void {
		if ( ! in_array( RestorePoints::DATABASE, $cursor['manifest']['parts'], true ) ) {
			$job->phase = 'files';
			return;
		}
		if ( \StageBridge\Plugin::VERSION !== ( $cursor['tables_by'] ?? '' ) ) {
			$this->tables_again( $cursor );
			return;
		}
		if ( ! empty( $cursor['release'] ) ) {
			$this->release( $cursor );
			return;
		}
		if ( 0 === $cursor['table'] && ! $this->prior_tables( $cursor ) ) {
			return;
		}
		if ( ! isset( $cursor['table_total'] ) ) {
			// Only for the progress line: one SHOW FULL TABLES, once per build.
			$cursor['table_total'] = count( $this->database->tables() );
		}
		if ( 0 === $cursor['table'] ) {
			$table = $this->database->next_table( $cursor['after_table'] );
			if ( null === $table ) {
				$this->prior_page = null;
				$job->phase       = 'files';
				return;
			}
			$cursor['after_table'] = $table;
			if ( ! $this->database->owns( $table ) ) {
				return;
			}
			$data       = array(
				'type'    => 'table',
				'table'   => $table,
				'create'  => $this->database->create_statement( $table ),
				'ordinal' => 0,
			);
			$definition = $this->definition( $table );
			$proof      = $this->proof( $table, $definition );
			if ( null !== $proof ) {
				// Within which context the proofs of its chunks count (LocalDatabase::row_proof()).
				$data['proof'] = $proof['context'];
			}
			Format::check( strlen( Catalogue::encode( $data ) ) < Format::PACK_METADATA_PAGE_BYTES - 1024 );
			$row = $this->list_entry( 'table:' . $table, $data );
			unset( $cursor['range'], $cursor['range_end'], $cursor['batch'], $cursor['flush_chunk'], $cursor['table_done'], $cursor['digest'], $cursor['prior'], $cursor['until'] );
			$cursor['table']       = $row['id'];
			$cursor['table_name']  = $table;
			$cursor['integer_key'] = $definition['integer_key'];
			$cursor['position']    = self::start( $definition );
			$cursor['guard']       = self::MIN_GUARD;
			$cursor['chunk']       = 0;
			$cursor['segments']    = array();
			$cursor['chunk_rows']  = 0;
			$cursor['chunk_bytes'] = self::envelope( $table );
			++$cursor['manifest']['table_count'];
			$prior = null === $proof || empty( $cursor['prior_tables']['usable'] ) ? array() : $this->rows->find_many( 'previous_table', array( $table ) );
			if ( isset( $prior[ $table ] ) && $prior[ $table ]['data']['proof'] === $proof['context'] ) {
				$cursor['prior'] = array(
					'ref'    => $prior[ $table ]['data']['ref'],
					'at'     => $prior[ $table ]['data']['at'],
					'window' => 1,
				);
			}
			return;
		}
		$table      = $cursor['table_name'];
		$definition = $this->definition( $table );
		if ( ! empty( $cursor['flush_chunk'] ) ) {
			$this->chunk( $table, $cursor );
			return;
		}
		if ( isset( $cursor['large'] ) ) {
			$this->large( $table, $definition, $cursor );
			return;
		}
		if ( isset( $cursor['prior'] ) && ! isset( $cursor['until'] ) ) {
			$this->unchanged( $table, $definition, $cursor );
			return;
		}
		if ( '' !== $cursor['integer_key'] && ! isset( $cursor['range'] ) && ! isset( $cursor['until'] ) ) {
			$cursor['range'] = $this->database->next_range( $table, $cursor['integer_key'], $cursor['range_end'] ?? null );
			if ( null === $cursor['range'] ) {
				unset( $cursor['range'], $cursor['range_end'] );
				$this->end_table( $cursor );
				return;
			}
			// A range may begin before the place read up to: the first after the chunks of the last backup, and one of a
			// backup that an older version began in smaller ranges.
			$cursor['position'] = isset( $cursor['range_end'] ) ? array( 'after' => array( (string) $cursor['range_end'] ) ) : self::start( $definition );
		}
		if ( ! isset( $cursor['batch'] ) ) {
			$this->stage( $table, $definition, $cursor );
			return;
		}
		$batch = $this->receipt( $cursor['batch'] );
		$rows  = $this->staged_rows( $batch );
		$count = count( $rows );
		// Drain the batch in memory until the pending chunk is full or the batch ends.
		while ( $cursor['batch_pos'] < $count ) {
			$stretch = isset( $cursor['range'] ) ? self::stretch( (string) $rows[ $cursor['batch_pos'] ][ $cursor['integer_key'] ] ) : 0;
			if ( 0 === $cursor['chunk_rows'] ) {
				$cursor['stretch'] = $stretch;
			}
			$bytes = strlen( Catalogue::encode( $rows[ $cursor['batch_pos'] ] ) ) + ( 0 === $cursor['chunk_rows'] ? 0 : 1 );
			if ( $cursor['chunk_bytes'] + $bytes > Format::PACK_DATABASE_CHUNK_BYTES || $cursor['chunk_rows'] >= self::CHUNK_ROWS || ( $cursor['stretch'] ?? $stretch ) !== $stretch ) {
				Format::check( $cursor['chunk_rows'] > 0 );
				$cursor['flush_chunk'] = true;
				return;
			}
			$last = count( $cursor['segments'] ) - 1;
			if ( $last >= 0 && $cursor['segments'][ $last ][0] === $batch['id'] && $cursor['segments'][ $last ][2] === $cursor['batch_pos'] ) {
				++$cursor['segments'][ $last ][2];
			} else {
				$cursor['segments'][] = array( $batch['id'], $cursor['batch_pos'], $cursor['batch_pos'] + 1 );
			}
			++$cursor['chunk_rows'];
			$cursor['chunk_bytes'] += $bytes;
			++$cursor['batch_pos'];
		}
		// Every row of the batch is in the pending chunk: continue after it.
		$cursor['position'] = $batch['data']['next'];
		unset( $cursor['batch'], $cursor['batch_pos'] );
		if ( 0 === $batch['data']['count'] ) {
			$cursor['release'] = array( $batch['id'] );
			$this->force       = true;
		}
		if ( ! $batch['data']['last'] ) {
			return;
		}
		if ( isset( $cursor['until'] ) ) {
			// The changed stretch is read. What follows is compared with the last backup again.
			$cursor['position'] = array( 'after' => $cursor['until'] );
			unset( $cursor['until'] );
			if ( 0 !== $cursor['chunk_rows'] ) {
				$cursor['flush_chunk'] = true;
			}
			return;
		}
		if ( isset( $cursor['range'] ) ) {
			$cursor['range_end'] = $cursor['range']['end'];
			unset( $cursor['range'] );
			if ( 0 !== $cursor['chunk_rows'] ) {
				$cursor['flush_chunk'] = true;
			}
			return;
		}
		$this->end_table( $cursor );
	}
	/**
	 * Finish the table, flushing its last pending chunk first.
	 *
	 * @param array<string,mixed> $cursor Cursor.
	 */
	private function end_table( array &$cursor ): void {
		if ( 0 !== $cursor['chunk_rows'] ) {
			$cursor['flush_chunk'] = true;
			$cursor['table_done']  = true;
			return;
		}
		$this->finish_table( $cursor );
	}
	/**
	 * Forget the finished table's request-local state.
	 *
	 * @param array<string,mixed> $cursor Cursor.
	 */
	private function finish_table( array &$cursor ): void {
		$cursor['table'] = 0;
		unset( $cursor['table_name'], $cursor['position'], $cursor['guard'], $cursor['segments'], $cursor['chunk_rows'], $cursor['chunk_bytes'], $cursor['stretch'], $cursor['table_done'], $cursor['range_end'], $cursor['digest'], $cursor['prior'], $cursor['until'] );
		$this->definitions = array();
		$this->proofs      = array();
	}
	/**
	 * Which stretch of CHUNK_ROWS numbers a key belongs to, counted from 1 as LocalDatabase::next_range() counts.
	 *
	 * Many stretches are read at once, but a chunk never holds rows of two. So a row that is added, removed or changed
	 * changes one small chunk and moves no other, and the chunks are the ones that backups had when each stretch was
	 * read alone.
	 *
	 * @param string $key Whole number as text, up to the 20 digits of an unsigned bigint, which PHP cannot count with.
	 */
	public static function stretch( string $key ): int {
		if ( '-' === $key[0] ) {
			// Towards the lower number, below zero too: the number itself is one more than what is divided.
			return intdiv( (int) $key, self::CHUNK_ROWS ) - 1;
		}
		// A thousand holds whole stretches, so the last three digits and what stands before them can be counted apart.
		$last = (int) substr( $key, -3 );
		return intdiv( 1000, self::CHUNK_ROWS ) * (int) substr( $key, 0, -3 ) + ( 0 === $last ? -1 : intdiv( $last - 1, self::CHUNK_ROWS ) );
	}
	/**
	 * Start position of a table or integer range.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @return array<string,mixed>
	 */
	public static function start( array $definition ): array {
		return array() !== $definition['keys'] && $definition['keyset'] ? array( 'after' => null ) : array( 'offset' => 0 );
	}
	/**
	 * The current table's definition, read once per request.
	 *
	 * @param string $table Table.
	 * @return array<string,mixed>
	 */
	private function definition( string $table ): array {
		if ( ! isset( $this->definitions[ $table ] ) ) {
			$this->definitions = array( $table => $this->database->definition( $table ) );
		}
		return $this->definitions[ $table ];
	}
	/**
	 * Row guard and row limit of the next batch of a table.
	 *
	 * @param array<string,mixed> $definition Definition.
	 * @param int                 $guard Guard the last batch asked for, or 0.
	 * @return array{0:int,1:int}
	 */
	public static function batch_size( array $definition, int $guard ): array {
		if ( array() === $definition['keys'] ) {
			return array( Format::PACK_DATABASE_CHUNK_BYTES, Format::PACK_DATABASE_BATCH_ROWS );
		}
		$guard = min( Format::PACK_DATABASE_CHUNK_BYTES, max( self::MIN_GUARD, $guard ) );
		$rows  = empty( $definition['keyset'] ) ? self::OFFSET_BATCH_ROWS : min( self::BATCH_ROWS, max( self::WIDE_BATCH_ROWS, intdiv( self::BATCH_VALUES, max( 1, count( $definition['columns'] ) ) ) ) );
		return array( $guard, max( 1, min( $rows, intdiv( Format::PACK_DATABASE_KEYED_BATCH_BYTES, $guard ) ) ) );
	}
	/**
	 * Refuse a batch the request has no memory for.
	 *
	 * @param int $bytes Most bytes of the batch.
	 * @param int $memory Memory ceiling of the request, or 0.
	 * @throws \RuntimeException When the request cannot reserve the bounded batch.
	 */
	public static function admit_memory( int $bytes, int $memory ): void {
		// Reserve raw + encoded batch, chunk and query metadata before a buffered query.
		$reserve = 2 * $bytes + 2 * Format::PACK_DATABASE_CHUNK_BYTES;
		$used    = memory_get_usage( true );
		if ( $memory > $used && $used + $reserve > $memory ) {
			throw new \RuntimeException( __( 'There is not enough request memory for the bounded database batch.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail.
		}
		// An already exhausted soft ceiling still admits the runner's one bounded unit.
		// The physical PHP limit must accommodate the complete batch, including keyless rows.
		$hard = (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $hard > 0 && $used + $reserve > $hard ) {
			throw new \RuntimeException( __( 'There is not enough request memory for the bounded database batch.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail, escaped by its consumer.
		}
	}
	/**
	 * Fetch and durably stage one admitted batch; a partial staging is replaced on retry.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $definition Definition.
	 * @param array<string,mixed> $cursor Cursor.
	 * @throws \StageBridge\Recovery\DatabaseFailure When an older version read part of the table in another order.
	 */
	private function stage( string $table, array $definition, array &$cursor ): void {
		// A key of which only the first letters count is read in the order of a digest since 2.3.1. A position an
		// older version saved is one in another order, so reading on from it would pass over rows without a word.
		$digest = array() !== $definition['lengths'];
		if ( $digest && empty( $cursor['digest'] ) ) {
			if ( self::start( $definition ) !== $cursor['position'] ) {
				/* translators: %s: table name. */
				throw new \StageBridge\Recovery\DatabaseFailure( sprintf( __( 'StageBridge was updated while this backup was reading the table %s, so the backup stopped. Nothing on your site was changed. Make the backup again.', 'stagebridge' ), $table ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report, escaped by its consumer.
			}
			$cursor['digest'] = true;
		}
		$keyless               = array() === $definition['keys'];
		list( $guard, $limit ) = self::batch_size( $definition, (int) $cursor['guard'] );
		self::admit_memory( $limit * $guard, $this->memory );
		// Named by both ends of the range: what an older version staged for 200 numbers is not the 2,000 that begin there.
		$key   = $table . ':' . ( isset( $cursor['range'] ) ? $cursor['range']['start'] . '-' . $cursor['range']['end'] : '' ) . ':' . Catalogue::encode( $cursor['position'] ) . ( isset( $cursor['until'] ) ? ':' . Catalogue::encode( $cursor['until'] ) : '' );
		$batch = $this->rows->put( 'database_batch', hash( 'sha256', $key ), array( 'complete' => false ), $cursor['table'] );
		// A batch an older version staged, whose request died before it saved the position, is read again too.
		if ( empty( $batch['data']['complete'] ) || ( $digest && empty( $batch['data']['digest'] ) ) ) {
			while ( $this->rows->remove( 'database_row', $batch['id'] ) >= Format::PACK_INDEX_BATCH ) {
				continue;
			}
			// The options the backup records as left out, whatever the filter says in a later request.
			$this->database->leave_out( LocalDatabase::option_names( $cursor['manifest']['kept_options'] ?? array() ) );
			$proof = $this->proof( $table, $definition );
			$found = $this->database->admitted_batch( $table, $definition, $cursor['position'], $limit, $guard, Format::PACK_DATABASE_CHUNK_BYTES, $cursor['range'] ?? null, $cursor['until'] ?? null, null === $proof ? '' : $proof['sql'] );
			if ( null !== $found['large'] ) {
				// The first row is too big to read inline: save its big values in parts first.
				// Nothing is staged until its row record is complete.
				$cursor['large'] = array(
					'batch'    => $batch['id'],
					'key'      => $found['large'],
					'restarts' => 0,
				);
				$this->force     = true;
				return;
			}
			if ( array() === $found['rows'] && $found['over'] > 0 ) {
				// The first row needs a larger guard: retry with fewer rows. Nothing was staged.
				$cursor['guard'] = min( Format::PACK_DATABASE_CHUNK_BYTES, self::power( $found['over'] ) );
				return;
			}
			$this->rows->put_many( 'database_row', $batch['id'], self::pieces( $batch['id'], $found['rows'] ) );
			$count = count( $found['rows'] );
			if ( ! array_key_exists( 'after', $cursor['position'] ) ) {
				$next = array( 'offset' => (int) $cursor['position']['offset'] + $count );
			} else {
				// Keyset paging continues after the exact key of the last staged row, also for a
				// character key that is not UTF-8, so rows added or removed before it never shift it.
				$next = 0 === $count ? $cursor['position'] : array( 'after' => $found['after'] );
			}
			// The receipt comes only after every admitted row is staged.
			$this->rows->save(
				$batch['id'],
				array(
					'complete' => true,
					'count'    => $count,
					'last'     => $found['last'],
					'next'     => $next,
				) + ( $digest ? array( 'digest' => true ) : array() ) + ( null === $proof || in_array( null, $found['proofs'], true ) ? array() : array(
					'proofs'  => implode( '', $found['proofs'] ),
					'context' => $proof['context'],
				) )
			);
			$batch = $this->rows->get( $batch['id'] );
			if ( ! $keyless ) {
				$cursor['guard'] = max( self::MIN_GUARD, self::power( $found['max'] ) );
			}
		}
		$cursor['batch']     = $batch['id'];
		$cursor['batch_pos'] = 0;
	}
	/**
	 * A batch's rows as work rows: small rows together, up to PIECE_BYTES in the statement, so a batch costs a few work rows
	 * instead of one per table row. A piece of one row keeps the form a row always had ('o' and 'r'), so a row
	 * as large as a work row allows stays as large as before; a piece of several holds them in order ('rs').
	 *
	 * @param int                       $batch Batch work row.
	 * @param list<array<string,mixed>> $rows  Admitted rows, in order.
	 * @return array<string,array<string,mixed>> Work row key => data.
	 */
	private static function pieces( int $batch, array $rows ): array {
		$pieces = array();
		$run    = array();
		$first  = 0;
		$bytes  = 0;
		foreach ( $rows as $ordinal => $row ) {
			// As its statement holds it: a % takes six bytes there, and quotes and backslashes are escaped once more.
			$json = WorkRows::without_percent( Catalogue::encode( $row ) );
			$size = strlen( $json ) + substr_count( $json, '\\' ) + substr_count( $json, '"' ) + substr_count( $json, "'" ) + 1;
			if ( array() !== $run && $bytes + $size > self::PIECE_BYTES ) {
				$pieces[ $batch . ':' . $first ] = self::piece( $first, $run );
				$run                             = array();
				$bytes                           = 0;
			}
			if ( array() === $run ) {
				$first = $ordinal;
			}
			$run[]  = $row;
			$bytes += $size;
		}
		if ( array() !== $run ) {
			$pieces[ $batch . ':' . $first ] = self::piece( $first, $run );
		}
		return $pieces;
	}

	/**
	 * One piece: its first ordinal and its rows.
	 *
	 * @param int                       $first Ordinal of its first row.
	 * @param list<array<string,mixed>> $run   Rows.
	 * @return array<string,mixed>
	 */
	private static function piece( int $first, array $run ): array {
		return 1 === count( $run ) ? array(
			'o' => $first,
			'r' => $run[0],
		) : array(
			'o'  => $first,
			'rs' => $run,
		);
	}

	/**
	 * Receipt of one batch, read once per request: it holds a proof of every row, and several chunks are cut from a batch.
	 *
	 * @param int $id Batch row.
	 * @return array<string,mixed>
	 */
	private function receipt( int $id ): array {
		if ( isset( $this->receipts[ $id ] ) ) {
			return $this->receipts[ $id ];
		}
		$batch = $this->rows->get( $id );
		if ( ! empty( $batch['data']['complete'] ) ) {
			$this->receipts[ $id ] = $batch;
		}
		return $batch;
	}

	/**
	 * Staged rows of one complete batch, read once per request and verified by ordinal.
	 *
	 * @param array<string,mixed> $batch Batch receipt.
	 * @return list<array<string,mixed>>
	 */
	private function staged_rows( array $batch ): array {
		if ( ! isset( $this->staged[ $batch['id'] ] ) ) {
			Format::check( ! empty( $batch['data']['complete'] ) );
			$rows  = array();
			$after = 0;
			$read  = 0;
			do {
				$found = $this->rows->batch( 'database_row', $after, self::BATCH_ROWS, false, $batch['id'] );
				foreach ( $found as $row ) {
					Format::check( $read === $row['data']['o'] );
					// A piece of several rows (pieces()), or one row as every row was staged before.
					foreach ( isset( $row['data']['rs'] ) ? (array) $row['data']['rs'] : array( $row['data']['r'] ) as $one ) {
						Format::check( is_array( $one ) );
						$rows[] = $one;
						++$read;
					}
					$after = $row['id'];
				}
			} while ( array() !== $found && $read < $batch['data']['count'] );
			Format::check( $read === $batch['data']['count'] );
			$this->staged[ $batch['id'] ] = $rows;
		}
		return $this->staged[ $batch['id'] ];
	}
	/**
	 * Remove batches whose rows are all in published chunks; the cursor saying so is already durable.
	 *
	 * @param array<string,mixed> $cursor Cursor.
	 */
	private function release( array &$cursor ): void {
		foreach ( $cursor['release'] as $id ) {
			while ( $this->rows->remove( 'database_row', $id ) >= Format::PACK_INDEX_BATCH ) {
				continue;
			}
			$this->rows->delete( $id );
			unset( $this->staged[ $id ], $this->receipts[ $id ] );
		}
		unset( $cursor['release'] );
	}
	/**
	 * Publish the source position only with its complete chunk receipt.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $cursor Cursor.
	 * @throws \RuntimeException When integrity, ownership or the bounded operation fails.
	 */
	private function chunk( string $table, array &$cursor ): void {
		$definition = $this->definition( $table );
		$keyed      = array() !== $definition['keys'];
		// A keyset-paged table can never read a key twice: a repeat is a bug, and the backup stops
		// (Chunk). A table paged by offset (keys that cannot be compared exactly, such as datetime or
		// decimal) can, when rows are inserted while it is read: the later row is kept and counted.
		$chunk = new Chunk( $table, Format::PACK_DATABASE_CHUNK_BYTES, $keyed && $definition['keyset'] ? $definition['keys'] : array() );
		$held  = array();
		$read  = array();
		// The proofs of its rows, when every one of them came with one and in one context.
		$proofs  = '';
		$context = null;
		foreach ( $cursor['segments'] as $segment ) {
			list( $id, $from, $to ) = $segment;
			$batch                  = $this->receipt( $id );
			$rows                   = $this->staged_rows( $batch );
			$context                = $context ?? ( $batch['data']['context'] ?? '' );
			$context                = ( $batch['data']['context'] ?? '' ) === $context ? $context : '';
			$proofs                .= '' === $context ? '' : substr( $batch['data']['proofs'], 64 * $from, 64 * ( $to - $from ) );
			for ( $i = $from; $i < $to; ++$i ) {
				$read[] = $rows[ $i ];
			}
			$held[ $id ] = true;
		}
		Format::check( count( $read ) === $cursor['chunk_rows'] );
		$dropped = 0;
		if ( $keyed && ! $definition['keyset'] ) {
			$kept    = LocalDatabase::without_repeated_keys( $read, $definition['keys'] );
			$dropped = count( $read ) - count( $kept );
			$read    = $kept;
		}
		foreach ( $read as $row ) {
			Format::check( $chunk->admit( $row ) );
		}
		if ( $keyed && $definition['keyset'] && LocalDatabase::folds_keys( $definition ) && count( $this->database->distinct_rows( $definition, $read ) ) !== count( $read ) ) {
			// Two keys the server calls equal in one chunk: never write a copy that cannot be restored as it was.
			throw new \RuntimeException( __( 'The same table row was read twice while the backup was made, so the backup was stopped instead of saving a damaged copy. Try again.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		Format::check( $chunk->count() === count( $read ) );
		$ref = $this->bytes( 2, $chunk->bytes() );
		if ( null === $ref ) {
			return;
		}
		$data = $ref + array(
			'type'    => 'chunk',
			'table'   => $table,
			'ordinal' => $cursor['chunk'],
			'rows'    => $chunk->count(),
		);
		if ( $keyed && $definition['keyset'] && array() === $definition['lengths'] ) {
			// Where it ends, so the next backup can compare this stretch of the table alone.
			$data['to'] = LocalDatabase::row_key( $definition, $read[ count( $read ) - 1 ] );
			if ( '' !== (string) $context && 0 === $chunk->large() && strlen( $proofs ) === 64 * count( $read ) ) {
				$data['proof'] = self::chunk_proof( (string) $context, $proofs );
			}
		}
		if ( $chunk->large() > 0 ) {
			// Restore and download read only the chunks that hold value references for their parts.
			$data['large'] = $chunk->large();
		}
		if ( $dropped > 0 ) {
			$cursor['duplicates'][ $table ] = (int) ( $cursor['duplicates'][ $table ] ?? 0 ) + $dropped;
		}
		$this->list_entry( 'chunk:' . $table . ':' . $cursor['chunk'], $data );
		$cursor['manifest']['database_size'] += $ref['size'];
		$cursor['manifest']['size']          += $ref['size'];
		++$cursor['chunk'];
		$cursor['segments']    = array();
		$cursor['chunk_rows']  = 0;
		$cursor['chunk_bytes'] = self::envelope( $table );
		unset( $cursor['flush_chunk'], $held[ $cursor['batch'] ?? 0 ] );
		// Release only after this receipt is durable.
		$cursor['release'] = array_keys( $held );
		$this->force       = true;
		if ( ! empty( $cursor['table_done'] ) ) {
			$this->finish_table( $cursor );
		}
	}
	/**
	 * Put a table or a chunk in the list of the backup, in place of what stands there under the same name.
	 *
	 * A request can die after it listed a chunk and before it saved its place. The next one makes that chunk again, and
	 * from other rows when those of the first group were deleted meanwhile. The older entry would hide them.
	 *
	 * @param string              $key  Name of the entry.
	 * @param array<string,mixed> $data Entry.
	 * @return array<string,mixed> Its work row.
	 */
	private function list_entry( string $key, array $data ): array {
		$row = $this->rows->put( 'catalogue_entry', $key, $data );
		if ( Catalogue::encode( $row['data'] ) !== Catalogue::encode( $data ) ) {
			$this->rows->save( $row['id'], $data );
		}
		return $row;
	}
	/**
	 * Begin the tables anew, because another version of StageBridge began them.
	 *
	 * What it staged and listed can mean something else to this version, and a wrong guess leaves rows out. So all of it
	 * goes. Its bytes stay in the pack, where the same bytes are found again. The files come after the tables, so no work
	 * of theirs is here yet, and a backup that is past its tables is not touched.
	 *
	 * @param array<string,mixed> $cursor Cursor.
	 */
	private function tables_again( array &$cursor ): void {
		$pack = $cursor[ PackWriter::CURSOR_KEY ] ?? null;
		if ( isset( $pack['entry'] ) ) {
			$this->writer->abandon( (string) $pack['entry']['source'] );
		}
		$this->force = true;
		if ( ! $this->rows->cleanup() ) {
			return;
		}
		unset( $cursor['release'], $cursor['large'], $cursor['prior_tables'], $cursor['table_total'], $cursor['duplicates'], $cursor['chunks_reused'] );
		$cursor['table']                     = 0;
		$cursor['after_table']               = '';
		$cursor['manifest']['table_count']   = 0;
		$cursor['manifest']['database_size'] = 0;
		$cursor['manifest']['size']          = 0;
		$cursor['tables_by']                 = \StageBridge\Plugin::VERSION;
	}
	/**
	 * How the server proves the rows of the current table, asked once per request.
	 *
	 * @param string              $table      Table.
	 * @param array<string,mixed> $definition Definition.
	 * @return array{sql:string,context:string}|null
	 */
	private function proof( string $table, array $definition ): ?array {
		if ( ! isset( $this->proofs[ $table ] ) ) {
			$this->proofs = array( $table => $this->database->row_proof( $table, $definition ) ?? false );
		}
		return $this->proofs[ $table ] ? $this->proofs[ $table ] : null;
	}
	/**
	 * The proof of a chunk from the proofs of its rows, in their order.
	 *
	 * @param string $context Context they were made in.
	 * @param string $proofs  Hexadecimal proofs, one after the other.
	 */
	private static function chunk_proof( string $context, string $proofs ): string {
		return hash( 'sha256', $context . ':' . $proofs );
	}
	/**
	 * Find where each table begins in the table list of the newest backup that holds a database, one page per unit.
	 *
	 * Without one, or when a page of it cannot be read, every table is read whole.
	 *
	 * @param array<string,mixed> $cursor Cursor.
	 * @return bool Whether this is done.
	 * @throws DatabaseUnavailable When the index cannot be read; the build retries.
	 */
	private function prior_tables( array &$cursor ): bool {
		if ( ! isset( $cursor['prior_tables'] ) ) {
			$cursor['prior_tables'] = array( 'usable' => false );
			foreach ( $this->points->all() as $point ) {
				if ( $point['id'] === $this->point['id'] || 2 !== ( $point['summary']['format'] ?? null ) || ! empty( $point['summary']['damage'] ) || ! empty( $point['moved'] ) || ! in_array( RestorePoints::DATABASE, (array) ( $point['summary']['parts'] ?? array() ), true ) ) {
					continue;
				}
				try {
					$root = $this->points->manifest( $point['id'] );
				} catch ( DatabaseUnavailable $e ) {
					throw $e;
				} catch ( \RuntimeException $e ) {
					continue;
				}
				$cursor['prior_tables'] = array(
					'usable' => true,
					'point'  => $point['id'],
					'ref'    => $root['catalogue']['first'],
				);
				break;
			}
			$this->force = true;
		}
		$prior = &$cursor['prior_tables'];
		if ( ! $prior['usable'] || null === $prior['ref'] ) {
			return true;
		}
		try {
			list( , $entries, $next ) = $this->prior_page( $prior['point'], $prior['ref'] );
			$tables                   = array();
			foreach ( $entries as $at => $entry ) {
				if ( 'table' === ( $entry['type'] ?? '' ) && is_string( $entry['proof'] ?? null ) ) {
					$tables[ (string) $entry['table'] ] = array(
						'proof' => $entry['proof'],
						'ref'   => $prior['ref'],
						'at'    => $at + 1,
					);
				}
			}
			$this->rows->put_many( 'previous_table', 0, $tables );
			$prior['ref'] = $next;
		} catch ( DatabaseUnavailable $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			$prior['usable'] = false;
		}
		unset( $prior );
		$this->force = true;
		return false;
	}
	/**
	 * One page of an earlier backup's table list, kept for the request.
	 *
	 * @param int                 $point Backup it belongs to.
	 * @param array<string,mixed> $ref   Locator of the page.
	 * @return array{0:string,1:list<array<string,mixed>>,2:array<string,mixed>|null} Locator, entries and the locator of the next page.
	 */
	private function prior_page( int $point, array $ref ): array {
		$key = Catalogue::encode( $ref );
		if ( null === $this->prior_page || $this->prior_page[0] !== $key ) {
			$this->points->packed()->bind_point( $point );
			$page = $this->points->packed()->json( $ref, 7 );
			Format::check( is_array( $page['entries'] ?? null ) && ( ! isset( $page['next'] ) || is_array( $page['next'] ) ) );
			$this->prior_page = array( $key, array_values( $page['entries'] ), $page['next'] ?? null );
		}
		return $this->prior_page;
	}
	/**
	 * Take over the chunks of the last backup whose rows the server proves to be the same, and find the next that differs.
	 *
	 * The chunks of a table follow each other: each holds every row after the end of the one before it, up to its own
	 * last row. So the next rows of the table, in the order of the key, must have the proofs of the next chunk, no row
	 * more or less. A chunk whose rows differ in any way is not judged further: its whole stretch is read again, and the
	 * comparison goes on after it. Rows after the last chunk are read like those of a new table.
	 *
	 * What is taken over is decided first and saved with the cursor, and only then written to the list of this backup.
	 * A request that dies in between writes the same again, never another decision under the same number.
	 *
	 * @param string              $table      Table.
	 * @param array<string,mixed> $definition Definition.
	 * @param array<string,mixed> $cursor     Cursor.
	 * @throws DatabaseUnavailable When the index cannot be read; the build retries.
	 */
	private function unchanged( string $table, array $definition, array &$cursor ): void {
		$prior = $cursor['prior'];
		if ( isset( $prior['take'] ) ) {
			// Decided and saved. The last backup may be deleted by now, its bytes are held for this one.
			$list  = array();
			$taken = $this->rows->get( (int) $prior['take'] )['data']['entries'];
			foreach ( $taken as $entry ) {
				$entry['ordinal']                                   = $cursor['chunk'];
				$list[ 'chunk:' . $table . ':' . $cursor['chunk'] ] = $entry;
				++$cursor['chunk'];
				$cursor['manifest']['database_size'] += $entry['size'];
				$cursor['manifest']['size']          += $entry['size'];
				$cursor['position']                   = array( 'after' => $entry['to'] );
			}
			$this->rows->put_many( 'catalogue_entry', 0, $list );
			$cursor['chunks_reused'] = (int) ( $cursor['chunks_reused'] ?? 0 ) + count( $list );
			$cursor['prior']['at']  += count( $list );
			unset( $cursor['prior']['take'] );
			return;
		}
		try {
			list( , $entries, $next ) = $this->prior_page( $cursor['prior_tables']['point'], $prior['ref'] );
		} catch ( DatabaseUnavailable $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			// The list cannot be read any more: read the rest of the table.
			$this->rest( $cursor );
			return;
		}
		$group = array();
		$rows  = 0;
		$bytes = 0;
		$count = count( $entries );
		for ( $at = $prior['at']; $at < $count; ++$at ) {
			$entry = $entries[ $at ];
			if ( 'chunk' !== ( $entry['type'] ?? '' ) || $entry['table'] !== $table ) {
				break;
			}
			if ( array() !== $group && ( ! is_string( $entry['proof'] ?? null ) || count( $group ) >= $prior['window'] || $rows + $entry['rows'] > self::COMPARE_ROWS || $bytes + $entry['size'] > self::COMPARE_BYTES ) ) {
				break;
			}
			$group[] = $entry;
			$rows   += $entry['rows'];
			$bytes  += $entry['size'];
		}
		if ( array() === $group ) {
			if ( $at === $count && null !== $next ) {
				$cursor['prior']['ref'] = $next;
				$cursor['prior']['at']  = 0;
				return;
			}
			$this->rest( $cursor );
			return;
		}
		// The table's last chunk, as far as this page tells.
		$last  = $at < $count ? ( 'chunk' !== ( $entries[ $at ]['type'] ?? '' ) || $entries[ $at ]['table'] !== $table ) : null === $next;
		$proof = $this->proof( $table, $definition );
		$same  = array();
		$more  = false;
		$began = microtime( true );
		if ( null !== $proof && empty( $prior['differs'] ) && is_string( $group[0]['proof'] ?? null ) ) {
			// The options this backup leaves out are left out here too.
			$this->database->leave_out( LocalDatabase::option_names( $cursor['manifest']['kept_options'] ?? array() ) );
			$found = $this->database->row_proofs( $table, $definition, $proof['sql'], $cursor['position'], $rows + 1 );
			$more  = count( $found ) > $rows;
			$from  = 0;
			foreach ( $group as $entry ) {
				$these = array_slice( $found, $from, $entry['rows'] );
				if ( count( $these ) !== $entry['rows'] || in_array( null, $these, true ) || ! is_array( $entry['to'] ?? null ) || ! hash_equals( $entry['proof'], self::chunk_proof( $proof['context'], implode( '', $these ) ) ) ) {
					break;
				}
				$same[] = $entry;
				$from  += $entry['rows'];
			}
		}
		$differs = count( $same ) < count( $group );
		if ( ! $differs && $last && $more && $same[ count( $same ) - 1 ]['rows'] < intdiv( self::CHUNK_ROWS, 2 ) ) {
			// New rows follow a small last chunk: read them together, or every backup would add a small chunk to the last.
			array_pop( $same );
			$differs = true;
		}
		// Twice as many at once while the server answers quickly, fewer when it does not.
		$window = microtime( true ) - $began > 1.0 ? max( 1, intdiv( $prior['window'], 2 ) ) : min( self::COMPARE_CHUNKS, 2 * $prior['window'] );
		$usable = $this->stored( $same, $stopped );
		if ( $usable > 0 ) {
			$taken = array( 'entries' => array_slice( $same, 0, $usable ) );
			// Kept under its own content, so another decision after a request that died never finds this one.
			$cursor['prior']['take']   = $this->rows->put( 'taken', hash( 'sha256', $table . ':' . $cursor['chunk'] . ':' . Catalogue::encode( $taken ) ), $taken, $cursor['table'] )['id'];
			$cursor['prior']['window'] = $differs ? 1 : $window;
			if ( ! $stopped && ( $differs || $usable < count( $same ) ) ) {
				$cursor['prior']['differs'] = true;
			}
			$this->force = true;
			return;
		}
		unset( $cursor['prior']['differs'] );
		$cursor['prior']['window'] = 1;
		if ( ! is_array( $group[0]['to'] ?? null ) || ( $last && 1 === count( $group ) ) ) {
			$this->rest( $cursor );
			return;
		}
		$cursor['until'] = $group[0]['to'];
		++$cursor['prior']['at'];
		$this->force = true;
	}
	/**
	 * Read what is left of the table, after the chunks taken over from the last backup.
	 *
	 * @param array<string,mixed> $cursor Cursor.
	 */
	private function rest( array &$cursor ): void {
		unset( $cursor['prior'] );
		$after = $cursor['position']['after'] ?? null;
		if ( '' !== $cursor['integer_key'] && null !== $after ) {
			$cursor['range_end'] = (string) $after[0];
		}
		$this->force = true;
	}
	/**
	 * How many of these chunks, from the first, can be used from where they are stored.
	 *
	 * Their stored bytes are read and compared with their digest, as for every chunk that is found again, so a copy the
	 * disk damaged is written anew while the site still has the rows.
	 *
	 * @param list<array<string,mixed>> $chunks  Chunk entries of the last backup.
	 * @param bool|null                 $stopped Set when the request has no time left for the next one. The first is always read.
	 * @param-out bool $stopped
	 */
	private function stored( array $chunks, ?bool &$stopped ): int {
		$stopped = false;
		$wanted  = array();
		foreach ( $chunks as $index => $entry ) {
			$wanted[ 'c' . $index ] = array(
				'id'     => (string) $entry['id'],
				'kind'   => 2,
				'length' => (int) $entry['size'],
				'pack'   => (string) $entry['pack'],
			);
		}
		$chosen = $this->shared_many( $wanted, true );
		$count  = 0;
		foreach ( array_keys( $wanted ) as $key ) {
			if ( ! isset( $chosen[ $key ] ) ) {
				$stopped = array_key_exists( $key, $chosen );
				break;
			}
			++$count;
		}
		return $count;
	}
	/**
	 * Save the big values of a row too big to read inline, then stage its row record.
	 *
	 * Each big value becomes its own pack entry, read in slices by its exact
	 * key and written in content blocks like a large file: one hash pass over
	 * the slices, resumable at block boundaries, then the writer's own
	 * resumable payload copy and readback verify. The hashed bytes are proven
	 * to be one real version of the value by the block fold (one MD5 per
	 * block, folded), computed by the server over the stored value in one
	 * statement and compared once the hash pass ends. Every slice must also
	 * keep the value's length, and the writer rechecks length and CRC32
	 * before and after its copy, which only stops a capture earlier. When the
	 * value changed, any unfinished entry is abandoned and the row is captured
	 * again from the start, so slices of two versions are never put together.
	 * After LARGE_RESTARTS the build stops. The row record is staged last,
	 * from one statement that reads the small columns inline and proves the
	 * fold of every big value again. It holds a reference per big value,
	 * never the value, so no staged work row is ever larger than an ordinary row.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $definition Definition.
	 * @param array<string,mixed> $cursor Cursor.
	 * @throws \RuntimeException When integrity, ownership or the bounded operation fails.
	 */
	private function large( string $table, array $definition, array &$cursor ): void {
		$large = $cursor['large'];
		if ( ! isset( $large['values'] ) ) {
			$plan = $this->database->large_plan( $table, $definition, $large['key'] );
			if ( null === $plan ) {
				// The row was deleted since it was found: it is not in the point, like any deleted row.
				$this->large_done( $cursor, array() );
				return;
			}
			$large['values'] = $plan;
			$large['index']  = 0;
			$large['refs']   = array();
			$cursor['large'] = $large;
			$this->force     = true;
			return;
		}
		if ( $large['index'] < count( $large['values'] ) ) {
			$value    = $large['values'][ $large['index'] ];
			$key      = $large['key'];
			$identity = Catalogue::encode( array( 'database', $table, $key, $value['column'], $value['length'], $value['crc'] ) );
			try {
				if ( ! isset( $value['sha256'] ) ) {
					// The one capture hash: whole native blocks, resumable at block boundaries, with
					// one native MD5 per block for the fold that proves the bytes against the value.
					$hash   = new BlockDigest( $value['length'], $value['hash'] ?? null );
					$md5s   = (string) ( $value['md5s'] ?? '' );
					$worked = false;
					while ( ! $hash->done() ) {
						if ( $worked && $this->budget->exhausted() ) {
							$cursor['large']['values'][ $large['index'] ]['hash'] = $hash->state();
							$cursor['large']['values'][ $large['index'] ]['md5s'] = $md5s;
							return;
						}
						$take  = $hash->take();
						$bytes = $this->slice( $table, $definition, $key, $value, $hash->offset(), $take );
						$hash->update( $bytes );
						$md5s .= md5( $bytes );
						$this->budget->charge( $take );
						$worked = true;
					}
					// Slices are read across requests: prove the bytes hashed are the value as stored now.
					if ( ! $this->folds( $table, $definition, $key, $value, $md5s ) ) {
						$this->large_restart( $table, $cursor, '' );
						return;
					}
					$value['sha256'] = $hash->digest();
					$value['md5s']   = $md5s;
					unset( $value['hash'] );
					$cursor['large']['values'][ $large['index'] ] = $value;
				}
				$entry = $this->writer->append(
					1,
					Format::restore_id( 1, $value['sha256'] ),
					$value['length'],
					$identity,
					function ( int $offset, int $length ) use ( $table, $definition, $key, $value ): string {
						return $this->slice( $table, $definition, $key, $value, $offset, $length );
					},
					function () use ( $table, $definition, $key, $value ): bool {
						$now = $this->database->large_signature( $table, $definition, $key, $value['column'] );
						return null !== $now && $now['length'] === $value['length'] && $now['crc'] === $value['crc'];
					},
					$this->budget,
					$value['sha256']
				);
			} catch ( SourceChanged $changed ) {
				$this->large_restart( $table, $cursor, $identity );
				return;
			} catch ( \RuntimeException $error ) {
				// The writer's readback differs from the hashed bytes when the value changed between
				// the two reads while keeping its length and CRC32. Only then is it captured again.
				if ( isset( $value['md5s'] ) && ! $this->folds( $table, $definition, $key, $value, $value['md5s'] ) ) {
					$this->large_restart( $table, $cursor, $identity );
					return;
				}
				throw $error;
			}
			if ( null === $entry ) {
				return;
			}
			$cursor['large']['refs'][ $value['column'] ] = Store::locator( $entry );
			++$cursor['large']['index'];
			// The entry is published in the pack; keep its reference with the cursor at once.
			$this->force = true;
			return;
		}
		$lengths = array_column( $large['values'], 'length', 'column' );
		$sealed  = $this->database->large_seal( $table, $definition, $large['key'], $lengths );
		if ( null === $sealed ) {
			$this->large_done( $cursor, array() );
			return;
		}
		$row = $sealed['row'];
		foreach ( $large['values'] as $value ) {
			$now = $sealed['values'][ $value['column'] ];
			// The fold of the stored value, from this statement, must be the fold of the bytes in the entry.
			if ( null === $row || $now['length'] !== $value['length'] || ! is_string( $now['fold'] ) || ! hash_equals( LocalDatabase::fold( $value['md5s'] ), $now['fold'] ) || ! is_string( $now['md5'] ) ) {
				// The row changed after its big values were read: capture it again as it is now.
				$this->large_restart( $table, $cursor, '' );
				return;
			}
			$row[ $value['column'] ] = array( 'l' => $cursor['large']['refs'][ $value['column'] ] + array( 'md5' => $now['md5'] ) );
		}
		$ordered = array();
		foreach ( $definition['columns'] as $column ) {
			Format::check( array_key_exists( $column, (array) $row ) );
			$ordered[ $column ] = $row[ $column ];
		}
		// The point's export size counts the big values once, with the row that holds them.
		$bytes                                = array_sum( array_column( $large['values'], 'length' ) );
		$cursor['manifest']['database_size'] += $bytes;
		$cursor['manifest']['size']          += $bytes;
		$this->large_done( $cursor, array( $ordered ) );
	}
	/**
	 * Whether bytes captured with these block MD5s are the value as stored now.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $definition Definition.
	 * @param array<int,mixed>    $key Row key.
	 * @param array<string,mixed> $value Planned value.
	 * @param string              $md5s Hex MD5 of each captured block, in order.
	 */
	private function folds( string $table, array $definition, array $key, array $value, string $md5s ): bool {
		$now = $this->database->large_fold( $table, $definition, $key, $value['column'], $value['length'] );
		return null !== $now && $now['length'] === $value['length'] && is_string( $now['fold'] ) && hash_equals( LocalDatabase::fold( $md5s ), $now['fold'] );
	}
	/**
	 * Exact bytes of one range of a big value, read in slices sized from max_allowed_packet.
	 *
	 * The last slice is kept for the request, so the pack writer's smaller
	 * reads of the same block cost no more statements. Every slice must keep
	 * the value's length; the bytes themselves are proven by the block fold.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $definition Definition.
	 * @param array<int,mixed>    $key Row key.
	 * @param array<string,mixed> $value Planned value with its signature.
	 * @param int                 $offset Byte offset.
	 * @param int                 $length Bytes.
	 * @throws SourceChanged When the value's length changed or the row disappeared since its capture started.
	 */
	private function slice( string $table, array $definition, array $key, array $value, int $offset, int $length ): string {
		$source = Catalogue::encode( array( $table, $key, $value['column'], $value['length'] ) );
		$bytes  = '';
		$read   = 0;
		while ( $read < $length ) {
			$at = $offset + $read;
			if ( null === $this->slice_cache || $this->slice_cache[0] !== $source || $at < $this->slice_cache[1] || $at >= $this->slice_cache[1] + strlen( $this->slice_cache[2] ) ) {
				$this->slice_cache = null;
				$take              = min( $this->database->slice_bytes(), $value['length'] - $at );
				$found             = $take > 0 ? $this->database->large_slice( $table, $definition, $key, $value['column'], $at, $take ) : null;
				if ( null === $found || $found['length'] !== $value['length'] || strlen( $found['bytes'] ) !== $take ) {
					throw new SourceChanged( 'A large database value changed while it was read.' );
				}
				$this->slice_cache = array( $source, $at, $found['bytes'] );
			}
			$part   = substr( $this->slice_cache[2], $at - $this->slice_cache[1], $length - $read );
			$bytes .= $part;
			$read  += strlen( $part );
		}
		return $bytes;
	}
	/**
	 * Capture a changed big row again from the start, or stop after too many changes.
	 *
	 * @param string              $table Table.
	 * @param array<string,mixed> $cursor Cursor.
	 * @param string              $identity Source identity of an unfinished entry, or empty.
	 * @throws \StageBridge\Recovery\DatabaseFailure When the row keeps changing.
	 */
	private function large_restart( string $table, array &$cursor, string $identity ): void {
		if ( '' !== $identity ) {
			// The writer truncates an unpublished tail of this value; published entries stay unused.
			$this->writer->abandon( $identity );
		}
		$this->slice_cache = null;
		$restarts          = (int) $cursor['large']['restarts'] + 1;
		if ( $restarts > self::LARGE_RESTARTS ) {
			/* translators: %s: table name. */
			throw new \StageBridge\Recovery\DatabaseFailure( sprintf( __( 'A large value in the table %s kept changing while it was saved, so the backup stopped. Nothing was skipped. Try again when the site is less busy.', 'stagebridge' ), $table ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report, escaped by its consumer.
		}
		$cursor['large'] = array(
			'batch'    => $cursor['large']['batch'],
			'key'      => $cursor['large']['key'],
			'restarts' => $restarts,
		);
		$this->force     = true;
	}
	/**
	 * Stage the big row's record, or nothing when it is gone, and complete its batch receipt.
	 *
	 * The batch then drains like any other: its one row joins the pending chunk.
	 *
	 * @param array<string,mixed>       $cursor Cursor.
	 * @param list<array<string,mixed>> $rows The row record, or none.
	 */
	private function large_done( array &$cursor, array $rows ): void {
		$id  = (int) $cursor['large']['batch'];
		$key = $cursor['large']['key'];
		while ( $this->rows->remove( 'database_row', $id ) >= Format::PACK_INDEX_BATCH ) {
			continue;
		}
		$staged = array();
		foreach ( $rows as $ordinal => $row ) {
			$staged[ $id . ':' . $ordinal ] = array(
				'o' => $ordinal,
				'r' => $row,
			);
		}
		$this->rows->put_many( 'database_row', $id, $staged );
		// The next batch continues after this row's exact key, whether or not it was staged.
		$this->rows->save(
			$id,
			array(
				'complete' => true,
				'count'    => count( $rows ),
				'last'     => false,
				'next'     => array( 'after' => $key ),
			) + ( empty( $cursor['digest'] ) ? array() : array( 'digest' => true ) )
		);
		unset( $cursor['large'], $this->staged[ $id ], $this->receipts[ $id ] );
		$cursor['batch']     = $id;
		$cursor['batch_pos'] = 0;
		$this->force         = true;
	}
	/**
	 * Encoded bytes of an empty chunk.
	 *
	 * @param string $table Table.
	 */
	private static function envelope( string $table ): int {
		return strlen(
			Catalogue::encode(
				array(
					'table' => $table,
					'rows'  => array(),
				)
			)
		);
	}
	/**
	 * Smallest power of two at least the bound.
	 *
	 * @param int $bytes Bound.
	 */
	public static function power( int $bytes ): int {
		$power = self::MIN_GUARD;
		while ( $power < $bytes && $power < Format::PACK_DATABASE_CHUNK_BYTES ) {
			$power *= 2;
		}
		return $power;
	}
	/**
	 * Files.
	 *
	 * @param Job                 $job Job.
	 * @param array<string,mixed> $cursor Cursor.
	 * @throws SourceChanged When the bounded operation cannot continue safely.
	 * @throws \RuntimeException When a capture fails for a file that still exists.
	 */
	private function files( Job $job, array &$cursor ): void {
		$locations = array_values( array_diff( $cursor['manifest']['parts'], array( RestorePoints::DATABASE ) ) );
		if ( $cursor['location'] >= count( $locations ) ) {
			// The backup itself says what it does not hold, so a restore never takes that for a file made since.
			$record = (array) ( $cursor['manifest']['left_out_files'] ?? LeftOutFiles::none() );
			$after  = (int) ( $cursor['left_out_after'] ?? 0 );
			$whole  = $this->left_out->collect( $record, $after );

			$cursor['manifest']['left_out_files'] = $record;
			$cursor['left_out_after']             = $after;
			if ( ! $whole ) {
				return;
			}
			$job->phase = 'collect_catalogue';
			return;
		}
		$location = $locations[ $cursor['location'] ];
		if ( isset( $cursor['file'] ) && in_array( $this->rows->get( $cursor['file']['id'] )['status'], array( 'done', 'ignored' ), true ) ) {
			unset( $cursor['file'] );
		}
		if ( null === $this->files->locations()->get( $location ) ) {
			++$cursor['location'];
			return;
		}
		if ( ! $this->previous( $cursor ) ) {
			return;
		}
		if ( ! isset( $cursor['walk'] ) ) {
			// Stat reuse by a later point compares change times with when this listing began.
			$cursor['manifest']['listed_at'][ $location ] = time();
			if ( 'mu-plugins' === $location && null === $this->files->fs()->stat( $this->files->locations()->get( $location )->root() ) ) {
				// WordPress does not make this folder until something needs it: a site without it has no must use plugins.
				++$cursor['location'];
				return;
			}
			if ( ! isset( $cursor['expected_parts'][ $location ] ) && ! isset( $cursor['expected'] ) ) {
				// No earlier backup says how big this folder is: the progress counts its top level entries instead.
				$cursor['top'] = array(
					'location' => $location,
					'total'    => $this->top_entries( $location ),
					'done'     => 0,
					'name'     => '',
				);
			}
		}
		$cursor['walk'] = $cursor['walk'] ?? array();
		$row            = $this->walk->next( $location, $cursor['walk'], $this->budget );
		if ( null === $row ) {
			if ( ! empty( $cursor['walk']['done'] ) ) {
				++$cursor['location'];
				unset( $cursor['walk'] );
			}
			return;
		}
		$path      = $row['data']['path'];
		$fs        = $this->files->fs();
		$source    = $this->files->locations()->absolute( $path, $fs );
		$signature = $row['data']['signature'];
		$identity  = Catalogue::encode( array( $path, $signature ) );
		$stat      = $fs->stat( $source );
		if ( self::vanished_source( $stat ) ) {
			$this->vanished( $cursor, $row, $identity );
			return;
		}
		if ( $stat->signature() !== $signature ) {
			throw new SourceChanged( SourceWalk::changed( $path ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail, escaped by its consumer.
		}
		if ( ! isset( $cursor['file'] ) ) {
			$reused = $this->stat_reuse( $cursor, $location, $path, $stat );
			if ( null !== $reused ) {
				$this->listed( $cursor, $row, $reused, $path, $signature, $stat->size() );
				$cursor['files_reused'] = (int) ( $cursor['files_reused'] ?? 0 ) + 1;
				return;
			}
			$cursor['file'] = array(
				'id'   => $row['id'],
				'hash' => ( new BlockDigest( $stat->size() ) )->state(),
			);
			$sha            = $this->read_before( $path, $stat );
			if ( null !== $sha ) {
				$cursor['file']['sha256'] = $sha;
			}
		}
		Format::check( $cursor['file']['id'] === $row['id'] );
		$read = static function ( int $offset, int $length ) use ( $fs, $source, $path ): string {
			try {
				return $fs->read( $source, $offset, $length );
			} catch ( \RuntimeException $error ) {
				throw UnreadableSource::unreadable( $path, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		};
		try {
			if ( ! isset( $cursor['file']['sha256'] ) ) {
				// The one capture hash: whole native blocks, resumable at block boundaries.
				$hash   = new BlockDigest( $stat->size(), $cursor['file']['hash'] );
				$worked = false;
				while ( ! $hash->done() ) {
					if ( $worked && $this->budget->exhausted() ) {
						return;
					}
					$take  = $hash->take();
					$bytes = $read( $hash->offset(), $take );
					Format::check( strlen( $bytes ) === $take );
					$hash->update( $bytes );
					$cursor['file']['hash'] = $hash->state();
					$this->budget->charge( $take );
					$worked = true;
				}
				$cursor['file']['sha256'] = $hash->digest();
			}
			$sha    = $cursor['file']['sha256'];
			$verify = $cursor['file']['verify'] ?? array();
			$shared = $this->is_absent( Format::restore_id( 1, $sha ) ) ? null : $this->shared( 1, Format::restore_id( 1, $sha ), $stat->size(), null, $verify );
			if ( false === $shared ) {
				$cursor['file']['verify'] = $verify;
				return;
			}
			if ( null === $shared && $this->writer->would_rotate( $stat->size() ) ) {
				// Deferred entries name the active pack. Make them durable before it is sealed,
				// so a replay of any of them finds its entry in the pack still being written.
				$this->rows->flush();
			}
			$entry = $shared ?? $this->writer->append(
				1,
				Format::restore_id( 1, $sha ),
				$stat->size(),
				$identity,
				$read,
				static function () use ( $fs, $source, $signature ): bool {
					$now = $fs->stat( $source );
					return null !== $now && $now->signature() === $signature;
				},
				$this->budget,
				$sha
			);
		} catch ( \RuntimeException $error ) {
			// A file deleted or no longer a regular file mid capture is skipped, by the same rule as above.
			// Any other failure, including a changed file, stops the build.
			if ( ! self::vanished_source( $fs->stat( $source ) ) ) {
				throw $error;
			}
			$this->vanished( $cursor, $row, $identity );
			return;
		}
		if ( null === $entry ) {
			return;
		}
		$this->listed( $cursor, $row, Store::locator( $entry ), $path, $signature, $stat->size() );
		$cursor['files_hashed'] = (int) ( $cursor['files_hashed'] ?? 0 ) + 1;
	}
	/**
	 * Publish one file's list descriptor and mark its inventory row done.
	 *
	 * @param array<string,mixed> $cursor Cursor.
	 * @param array<string,mixed> $row Inventory row.
	 * @param array<string,mixed> $locator Chosen entry.
	 * @param string              $path Portable path.
	 * @param array<int,int>      $signature Size, mtime, ctime and inode.
	 * @param int                 $size Bytes.
	 */
	private function listed( array &$cursor, array $row, array $locator, string $path, array $signature, int $size ): void {
		$descriptor = \StageBridge\Files\PortableName::mark(
			$locator + array(
				'path'  => $path,
				'mtime' => $signature[1],
				'ctime' => $signature[2],
				'inode' => $signature[3],
			)
		);
		// The file's rights, for a restore that has to make it again. The same for its folders.
		$file = $this->files->locations()->absolute( $path, $this->files->fs() );
		$mode = FileRights::of( $file );
		if ( null !== $mode ) {
			$descriptor['mode'] = $mode;
		}
		$dir = dirname( $file );
		if ( $dir !== $this->folder[0] ) {
			// Up to the uploads, plugins or themes folder. The files of a folder come one after the other.
			$this->folder = array( $dir, FileRights::closed_folders( $dir, substr_count( $path, '/' ) - 1 ) );
		}
		if ( array() !== $this->folder[1] ) {
			$descriptor['folders'] = $this->folder[1];
		}
		// Deferred and written in batches. A replay from the saved cursor lists the file again
		// and finds the same entry: in the active pack's index, or the same shared entry.
		$this->rows->defer_put( 'file_entry', $path, $descriptor );
		$this->rows->defer_save( $row, 'done' );
		++$cursor['manifest']['file_count'];
		$cursor['manifest']['size'] += $size;
		unset( $cursor['file'] );
		// Progress of the folder: files and bytes so far, and which of its top level entries the walk is in.
		$segments                         = explode( '/', $path, 3 );
		$walked                           = (array) ( $cursor['walked'][ $segments[0] ] ?? array() );
		$cursor['walked'][ $segments[0] ] = array(
			'files' => (int) ( $walked['files'] ?? 0 ) + 1,
			'bytes' => (int) ( $walked['bytes'] ?? 0 ) + $size,
		);
		if ( isset( $cursor['top'] ) && $cursor['top']['location'] === $segments[0] ) {
			if ( 2 === count( $segments ) ) {
				// A file directly in the folder is one of its entries, done.
				++$cursor['top']['done'];
			} elseif ( $segments[1] !== $cursor['top']['name'] ) {
				// The walk finishes one folder before it starts the next, so the one before is done.
				$cursor['top']['done'] += '' === $cursor['top']['name'] ? 0 : 1;
				$cursor['top']['name']  = $segments[1];
			}
		}
	}

	/**
	 * Entries directly in a folder, up to a bound, leaving out the excluded ones: what its first backup's progress counts.
	 *
	 * @param string $location Location.
	 * @return int Entries, or 0 when the folder cannot be read or holds more than the bound.
	 */
	private function top_entries( string $location ): int {
		$registered = $this->files->locations()->get( $location );
		if ( null === $registered ) {
			return 0;
		}
		$stream = @opendir( $registered->root() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unreadable folder only leaves the estimate out; the walk reports it.
		if ( ! is_resource( $stream ) ) {
			return 0;
		}
		$count = 0;
		$seen  = 0;
		try {
			while ( false !== ( $name = readdir( $stream ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition,Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Native directory stream.
				if ( ++$seen > self::TOP_ENTRIES ) {
					return 0;
				}
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$portable = $location . '/' . \StageBridge\Files\PortableName::encode( $name );
				if ( null === $this->files->exclusions()->match( $portable, true ) && null === $this->files->exclusions()->match( $portable, false ) ) {
					++$count;
				}
			}
		} finally {
			closedir( $stream );
		}
		return $count;
	}

	/**
	 * Bytes of the database the newest complete backup with a database exported, or 0 when unknown.
	 */
	private function expected_database(): int {
		try {
			$points = $this->points->all();
		} catch ( \RuntimeException $e ) {
			return 0;
		}
		foreach ( $points as $point ) {
			$summary = (array) $point['summary'];
			if ( empty( $summary['damage'] ) && in_array( RestorePoints::DATABASE, (array) ( $summary['parts'] ?? array() ), true ) && (int) ( $summary['database'] ?? 0 ) > 0 ) {
				return (int) $summary['database'];
			}
		}
		return 0;
	}

	/**
	 * What the newest complete backup held of each chosen folder: its files and bytes.
	 *
	 * Backups made before the folders were counted give the file count of all folders, when they chose the same folders.
	 *
	 * @param string[] $parts Chosen parts.
	 * @return array<string,array{files:int,bytes:int}>|int|null Per folder, a total file count, or null when nothing is known.
	 */
	private function expected( array $parts ) {
		$folders = array_values( array_diff( $parts, array( RestorePoints::DATABASE ) ) );
		if ( array() === $folders ) {
			return null;
		}
		try {
			$points = $this->points->all();
		} catch ( \RuntimeException $e ) {
			return null;
		}
		foreach ( $points as $point ) {
			$summary = (array) $point['summary'];
			if ( ! empty( $summary['damage'] ) ) {
				continue;
			}
			if ( isset( $summary['part_sizes'] ) && is_array( $summary['part_sizes'] ) ) {
				$known = array();
				foreach ( $folders as $folder ) {
					if ( in_array( $folder, (array) ( $summary['parts'] ?? array() ), true ) ) {
						$counted          = (array) ( $summary['part_sizes'][ $folder ] ?? array() );
						$known[ $folder ] = array(
							'files' => (int) ( $counted['files'] ?? 0 ),
							'bytes' => (int) ( $counted['bytes'] ?? 0 ),
						);
					}
				}
				if ( array() !== $known ) {
					return $known;
				}
				continue;
			}
			$theirs = array_values( array_diff( (array) ( $summary['parts'] ?? array() ), array( RestorePoints::DATABASE ) ) );
			sort( $theirs );
			$ours = $folders;
			sort( $ours );
			if ( $theirs === $ours && (int) ( $summary['files'] ?? 0 ) > 0 ) {
				return (int) $summary['files'];
			}
		}
		return null;
	}
	/**
	 * Choose an existing instance of some content instead of writing it again.
	 *
	 * Only a sealed, undamaged entry is chosen, and only while its pack file is
	 * on disk with its full size. One in another point's pack is
	 * used in place only while that pack is densely used; otherwise the new
	 * point writes its own copy, which is how sparse old packs are copied
	 * forward. The reference is recorded before any descriptor names the entry.
	 * A newly hashed source that selects an entry also authenticates its stored
	 * bytes, and a damaged entry is never chosen again.
	 *
	 * @param int                 $kind Kind.
	 * @param string              $id Full content ID.
	 * @param int                 $length Payload length.
	 * @param string|null         $pack Pack a previous list names, for stat reuse.
	 * @param array<string,mixed> $verify Resumable verification state; null skips verification.
	 * @return array<string,mixed>|false|null Chosen verified entry, false for a budget yield, null to write a copy.
	 */
	private function shared( int $kind, string $id, int $length, ?string $pack, ?array &$verify ) {
		$references = $this->points->references();
		$found      = $references->candidate( $id, $kind, $length, $pack );
		if ( null === $found ) {
			return null;
		}
		if ( $found['creator'] !== $this->point['id'] && ! $references->dense( $found ) ) {
			return null;
		}
		// One look at each pack file per request, however many entries it gives.
		$uuid                   = (string) $found['pack']['uuid'];
		$this->present[ $uuid ] = $this->present[ $uuid ] ?? $references->present( $found['pack'] );
		if ( ! $this->present[ $uuid ] ) {
			return null;
		}
		$this->guard->hold();
		if ( ! $references->register( $this->point['id'], $this->point['uuid'], $found ) ) {
			return null;
		}
		if ( null !== $verify ) {
			$checked = $references->verify( $found, $verify, $this->budget );
			if ( null === $checked ) {
				return false;
			}
			if ( false === $checked ) {
				return null;
			}
		}
		return $found['entry'];
	}
	/**
	 * Stage the newest complete point's file list once, one authenticated page per unit.
	 *
	 * Its entries are staged in job_items by path, so each file needs one indexed
	 * lookup and each previous page is read once per build. A page that fails to
	 * authenticate disables stat reuse for the whole build.
	 *
	 * @param array<string,mixed> $cursor Cursor.
	 * @return bool Whether staging is finished.
	 * @throws DatabaseUnavailable When the index cannot be read; the build retries.
	 */
	private function previous( array &$cursor ): bool {
		if ( ! isset( $cursor['previous'] ) ) {
			$cursor['previous'] = array(
				'usable' => false,
				'done'   => true,
				'reads'  => 0,
			);
			// The newest point that holds every folder of this build, so a backup made after a partial one,
			// such as the safety backup of a themes only restore, still reuses the full backup before it
			// (a real site, rc.10: 485 of 43,902 files reused). Without one, the newest point, as before.
			$folders = array_values( array_diff( (array) $cursor['manifest']['parts'], array( RestorePoints::DATABASE ) ) );
			$chosen  = null;
			foreach ( $this->points->all() as $point ) {
				if ( $point['id'] === $this->point['id'] || 2 !== ( $point['summary']['format'] ?? null ) || ! empty( $point['summary']['damage'] ) || ! empty( $point['moved'] ) ) {
					continue;
				}
				$holds = array() === array_diff( $folders, (array) ( $point['summary']['parts'] ?? array() ) );
				if ( null !== $chosen && ! $holds ) {
					continue;
				}
				try {
					$root = $this->points->manifest( $point['id'] );
				} catch ( DatabaseUnavailable $e ) {
					throw $e;
				} catch ( \RuntimeException $e ) {
					if ( null === $chosen ) {
						break;
					}
					continue;
				}
				$usable = is_array( $root['listed_at'] ?? null ) && $root['files']['pages'] > 0;
				if ( null === $chosen ) {
					$chosen = $usable ? array( $point['id'], $root ) : false;
				} elseif ( $usable ) {
					$chosen = array( $point['id'], $root );
				}
				if ( $holds ) {
					break;
				}
			}
			if ( is_array( $chosen ) ) {
				list( $id, $root )  = $chosen;
				$cursor['previous'] = array(
					'point'     => $id,
					'listed_at' => $root['listed_at'],
					'ref'       => $root['files']['first'],
					'page'      => 0,
					'pages'     => $root['files']['pages'],
					'usable'    => true,
					'done'      => false,
					'reads'     => 0,
				);
			}
			$this->force = true;
		}
		$previous = &$cursor['previous'];
		if ( $previous['done'] ) {
			return true;
		}
		try {
			Format::check( is_array( $previous['ref'] ) && $previous['page'] < $previous['pages'] );
			$this->points->packed()->bind_point( $previous['point'] );
			++$previous['reads'];
			$page = $this->points->packed()->json( $previous['ref'], 3 );
			Format::check( ( $page['ordinal'] ?? null ) === $previous['page'] && is_array( $page['entries'] ?? null ) );
			$staged = array();
			foreach ( $page['entries'] as $entry ) {
				Format::check( is_array( $entry ) && is_string( $entry['path'] ?? null ) );
				$entry                    = \StageBridge\Files\PortableName::entry( $entry );
				$staged[ $entry['path'] ] = $entry;
			}
			$this->rows->put_many( 'previous_file', 0, $staged );
			++$previous['page'];
			$previous['ref'] = $page['next'] ?? null;
			if ( $previous['page'] >= $previous['pages'] ) {
				Format::check( null === $previous['ref'] );
				$previous['done'] = true;
			}
		} catch ( DatabaseUnavailable $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			// A damaged previous list: hash every file of this build instead.
			$previous['usable'] = false;
			$previous['done']   = true;
		}
		unset( $previous );
		$this->force = true;
		return $cursor['previous']['done'];
	}
	/**
	 * The previous point's entry for an unchanged file, without hashing it.
	 *
	 * The size and all three change fields must equal the previous list, both
	 * change times must precede that listing by the skew margin and be nonzero,
	 * the indexed entry must exist with that size, and the pack file that holds
	 * it must be there with its full size. Payload bytes are not hashed: restore
	 * verifies them.
	 *
	 * @param array<string,mixed>         $cursor Cursor.
	 * @param string                      $location Location.
	 * @param string                      $path Portable path.
	 * @param \StageBridge\Files\FileStat $stat Current metadata.
	 * @return array<string,mixed>|null
	 */
	private function stat_reuse( array &$cursor, string $location, string $path, \StageBridge\Files\FileStat $stat ): ?array {
		$previous  = $cursor['previous'] ?? array();
		$listed_at = (int) ( $previous['listed_at'][ $location ] ?? 0 );
		if ( empty( $previous['usable'] ) || $listed_at <= 0 ) {
			return null;
		}
		$old  = $this->listed_before( $path, $listed_at );
		$want = self::same_file( $old, $stat->signature(), $listed_at );
		if ( null === $want ) {
			return null;
		}
		if ( ! array_key_exists( $path, $this->chosen ) ) {
			// Seen differently when its folder was listed: chosen on its own.
			$this->chosen = $this->shared_many( array( $path => $want ) ) + array( $path => null );
		}
		return null === $this->chosen[ $path ] ? null : Store::locator( $this->chosen[ $path ] );
	}
	/**
	 * The entry an earlier list names for a file that is still the same, or null.
	 *
	 * @param array<string,mixed>|null $old       What the list says of the file.
	 * @param array<int,int>|null      $signature Size, mtime, ctime and inode now.
	 * @param int                      $listed_at When that listing began.
	 * @return array{id:string,kind:int,length:int,pack:string}|null
	 */
	private static function same_file( ?array $old, ?array $signature, int $listed_at ): ?array {
		if ( null === $old || null === $signature ) {
			return null;
		}
		list( $size, $mtime, $ctime, $inode ) = $signature;
		if ( 0 === $mtime || 0 === $ctime || 0 === $inode || $mtime >= $listed_at - self::LISTED_MARGIN || $ctime >= $listed_at - self::LISTED_MARGIN ) {
			return null;
		}
		if ( array( $old['size'] ?? null, $old['mtime'] ?? null, $old['ctime'] ?? null, $old['inode'] ?? null ) !== $signature || ! is_string( $old['sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $old['sha256'] ) || ! is_string( $old['pack'] ?? null ) ) {
			return null;
		}
		return array(
			'id'     => Format::restore_id( 1, $old['sha256'] ),
			'kind'   => 1,
			'length' => $size,
			'pack'   => $old['pack'],
		);
	}
	/**
	 * Choose the entries earlier lists name for several contents at once, by the rules of shared(), without reading their bytes.
	 *
	 * @param array<string,array{id:string,kind:int,length:int,pack:string}> $wanted What is wanted, by any key.
	 * @param bool                                                           $verify Read their stored bytes too, up to the first that cannot be used.
	 * @return array<string,array<string,mixed>|null> Chosen entries by the same keys. One that is missing needs a new copy. Null when there was no time to read it.
	 */
	private function shared_many( array $wanted, bool $verify = false ): array {
		if ( array() === $wanted ) {
			return array();
		}
		$references = $this->points->references();
		$found      = $references->candidates( $wanted );
		foreach ( $found as $key => $one ) {
			if ( $one['creator'] !== $this->point['id'] && ! $references->dense( $one ) ) {
				unset( $found[ $key ] );
				continue;
			}
			$uuid                   = (string) $one['pack']['uuid'];
			$this->present[ $uuid ] = $this->present[ $uuid ] ?? $references->present( $one['pack'] );
			if ( ! $this->present[ $uuid ] ) {
				unset( $found[ $key ] );
			}
		}
		if ( array() === $found ) {
			return array();
		}
		$this->guard->hold();
		$chosen = array();
		foreach ( $references->register_many( $this->point['id'], $this->point['uuid'], $found ) as $key => $used ) {
			if ( ! $used ) {
				continue;
			}
			if ( $verify ) {
				$state = array();
				// A chunk is one bounded read. The first is made in any case, so every request gets further.
				$whole = $references->verify( $found[ $key ], $state, array() === $chosen ? new WorkBudget( new SystemClock() ) : $this->budget );
				if ( true !== $whole ) {
					if ( null === $whole ) {
						$chosen[ $key ] = null;
					}
					break;
				}
			}
			$chosen[ $key ] = $found[ $key ]['entry'];
		}
		return $chosen;
	}
	/**
	 * What the previous list says of a file, read together with what it says of the files that come next.
	 *
	 * The rows of the previous list were all staged before the walk began and never change, so reading some
	 * of them earlier gives the same answer. The entries of those that were the same when their folder was listed are
	 * chosen here too. Each file is still looked at itself before its entry is used.
	 *
	 * @param string $path      Portable path.
	 * @param int    $listed_at When the previous listing of its folder began.
	 * @return array<string,mixed>|null
	 */
	private function listed_before( string $path, int $listed_at ): ?array {
		if ( ! array_key_exists( $path, $this->before ) ) {
			$files  = $this->rows->files_ahead();
			$files  = array_key_exists( $path, $files ) ? $files : array( $path => null );
			$found  = $this->rows->find_many( 'previous_file', array_map( 'strval', array_keys( $files ) ) );
			$before = array();
			$wanted = array();
			foreach ( $files as $one => $signature ) {
				$before[ $one ] = $found[ $one ]['data'] ?? null;
				$want           = self::same_file( $before[ $one ], $signature, $listed_at );
				if ( null !== $want ) {
					$wanted[ $one ] = $want;
				}
			}
			$this->chosen = $this->shared_many( $wanted ) + array_fill_keys( array_keys( $wanted ), null );
			// Last, so files whose entries could not be looked up are asked for again.
			$this->before = $before;
		}
		return $this->before[ $path ];
	}
	/**
	 * The SHA-256 of a new file that was read together with the files next to it, or null when it must be read now.
	 *
	 * Reading some small files first lets one question ask for all of them whether a backup holds their content. The first
	 * file of a request is read and stored alone, so that every request gets further.
	 *
	 * @param string                      $path Portable path.
	 * @param \StageBridge\Files\FileStat $stat Current metadata.
	 */
	private function read_before( string $path, \StageBridge\Files\FileStat $stat ): ?string {
		if ( null === $this->ahead ) {
			$this->ahead = array();
			return null;
		}
		if ( ! array_key_exists( $path, $this->ahead ) ) {
			$this->read_ahead( $path );
		}
		$read = $this->ahead[ $path ] ?? null;
		return null !== $read && $read[2] && $read[0] === $stat->signature() ? $read[1] : null;
	}
	/**
	 * Read and hash the small new files from this one on, and ask which of their contents no backup holds.
	 *
	 * Nothing is decided for a file here: at its turn it is looked at again, and one that changed is read again. A change
	 * within the second of the change before it would not show, so a file changed just now is read again in any case.
	 *
	 * @param string $path Portable path of the file whose turn it is.
	 */
	private function read_ahead( string $path ): void {
		$fs    = $this->files->fs();
		$began = $this->budget->now();
		$total = 0;
		$files = $this->rows->files_ahead();
		$ahead = array( $path => null );
		foreach ( array_keys( array_key_exists( $path, $files ) ? $files : array( $path => null ) ) as $one ) {
			$one = (string) $one;
			if ( $path !== $one && ( $total >= self::AHEAD_BYTES || $this->budget->exhausted() || $this->budget->now() - $began >= self::AHEAD_SECONDS ) ) {
				break;
			}
			$ahead[ $one ] = null;
			if ( isset( $this->chosen[ $one ] ) ) {
				continue;
			}
			try {
				$source = $this->files->locations()->absolute( $one, $fs );
				$stat   = $fs->stat( $source );
				if ( null === $stat || ! $stat->is_file() || $stat->size() > self::AHEAD_FILE ) {
					continue;
				}
				$bytes = 0 === $stat->size() ? '' : $fs->read( $source, 0, $stat->size() );
			} catch ( \RuntimeException $error ) {
				// Whatever is wrong with it is said at its turn.
				continue;
			}
			$this->budget->charge( $stat->size() );
			$total += $stat->size();
			if ( strlen( $bytes ) !== $stat->size() ) {
				continue;
			}
			list( , $mtime, $ctime ) = $stat->signature();
			$ahead[ $one ]           = array( $stat->signature(), BlockDigest::of( $bytes ), max( $mtime, $ctime ) < time() - self::LISTED_MARGIN );
		}
		$this->ahead = $ahead;
		$this->ask_absent();
	}
	/** Ask which contents of the files read ahead no backup holds. */
	private function ask_absent(): void {
		$ids = array();
		foreach ( array_filter( (array) $this->ahead ) as $read ) {
			$ids[ Format::restore_id( 1, $read[1] ) ] = true;
		}
		$this->absent = array( $this->active_pack(), array_diff_key( $ids, $this->points->references()->known( array_map( 'strval', array_keys( $ids ) ) ) ) );
	}
	/**
	 * Whether it is known that no backup holds this content. The pack being written looks for itself.
	 *
	 * @param string $id Full content ID.
	 */
	private function is_absent( string $id ): bool {
		if ( isset( $this->absent[1][ $id ] ) && $this->absent[0] !== $this->active_pack() ) {
			// A pack was finished since. What it holds counts too.
			$this->ask_absent();
		}
		return isset( $this->absent[1][ $id ] );
	}
	/** UUID of the pack being written, or empty. */
	private function active_pack(): string {
		return (string) ( $this->guard->cursor()[ PackWriter::CURSOR_KEY ]['uuid'] ?? '' );
	}
	/**
	 * The one vanished rule: the path is gone or is no longer a regular file.
	 *
	 * @param \StageBridge\Files\FileStat|null $stat Current metadata, without following symlinks.
	 */
	private static function vanished_source( ?\StageBridge\Files\FileStat $stat ): bool {
		return null === $stat || ! $stat->is_file();
	}
	/**
	 * Skip a file that disappeared or is no longer a regular file, abandoning any unpublished partial entry it started.
	 *
	 * @param array<string,mixed> $cursor Cursor.
	 * @param array<string,mixed> $row Inventory row.
	 * @param string              $identity Capture source identity.
	 */
	private function vanished( array &$cursor, array $row, string $identity ): void {
		$this->writer->abandon( $identity );
		unset( $cursor['file'] );
		$this->left_out->add( array( $row['data']['path'] => array( 'file', LeftOutFiles::GONE ) ) );
		$this->rows->save( $row['id'], $row['data'], 'ignored' );
		// The writer truncated its unpublished tail; make the skip durable with it.
		$this->force = true;
	}
	/**
	 * Stage bounded page batches in forward order, then seal in reverse.
	 *
	 * @param Job                 $job Job.
	 * @param array<string,mixed> $cursor Cursor.
	 * @param string              $domain File or catalogue.
	 */
	private function collect( Job $job, array &$cursor, string $domain ): void {
		$after = $cursor['collect_after'] ?? 0;
		$rows  = $this->rows->batch( $domain . '_entry', $after );
		if ( array() === $rows ) {
			if ( 'file' === $domain ) {
				$cursor['manifest']['file_count'] = $cursor['file_entries'];
				$cursor['manifest']['size']       = $cursor['manifest']['database_size'] + (int) ( $cursor['collected_file_size'] ?? 0 );
				// What each part holds, so the backup's size says where it comes from and the next backup can estimate its progress.
				$cursor['manifest']['part_sizes'] = (array) ( $cursor['collected_parts'] ?? array() );
			}
			unset( $cursor['collect_after'] );
			$job->phase = 'seal_' . ( 'file' === $domain ? 'files' : 'catalogue' );
			return;
		}
		$entries = array();
		$bytes   = 0;
		foreach ( $rows as $row ) {
			$length = strlen( Catalogue::encode( $row['data'] ) ) + 1;
			Format::check( $length < Format::PACK_METADATA_PAGE_BYTES - 1024 );
			if ( $bytes + $length > Format::PACK_METADATA_PAGE_BYTES - 1024 ) {
				break;
			}
			$entries[] = $row['data'];
			if ( 'file' === $domain ) {
				$cursor['collected_file_size']      = (int) ( $cursor['collected_file_size'] ?? 0 ) + $row['data']['size'];
				$part                               = explode( '/', (string) $row['data']['path'] )[0];
				$counted                            = (array) ( $cursor['collected_parts'][ $part ] ?? array() );
				$cursor['collected_parts'][ $part ] = array(
					'files' => (int) ( $counted['files'] ?? 0 ) + 1,
					'bytes' => (int) ( $counted['bytes'] ?? 0 ) + (int) $row['data']['size'],
				);
			}
			$bytes += $length;
			$after  = $row['id'];
		}
		$ordinal = $cursor[ $domain . '_pages' ];
		$this->rows->put(
			$domain . '_page',
			(string) $ordinal,
			array(
				'ordinal' => $ordinal,
				'entries' => $entries,
			)
		);
		$cursor['collect_after'] = $after;
		++$cursor[ $domain . '_pages' ];
		$cursor[ $domain . '_entries' ] += count( $entries );
	}
	/**
	 * Pages.
	 *
	 * @param Job                 $job Job.
	 * @param array<string,mixed> $cursor Cursor.
	 * @param string              $domain File or catalogue.
	 */
	private function pages( Job $job, array &$cursor, string $domain ): void {
		$rows = $this->rows->batch( $domain . '_page', $cursor['seal_before'] ?? 0, 1, true );
		if ( array() === $rows ) {
			$cursor['manifest'][ 'file' === $domain ? 'files' : 'catalogue' ] = array(
				'first' => $cursor['next_page'] ?? null,
				'pages' => $cursor[ $domain . '_pages' ],
				'count' => $cursor[ $domain . '_entries' ],
			);
			unset( $cursor['seal_before'], $cursor['next_page'] );
			$job->phase = 'file' === $domain ? 'root' : 'collect_files';
			return;
		}
		$page = $rows[0];
		$ref  = $this->json( 'file' === $domain ? 3 : 7, $page['data'] + array( 'next' => $cursor['next_page'] ?? null ) );
		if ( null !== $ref ) {
			$cursor['next_page']   = $ref;
			$cursor['seal_before'] = $page['id'];
		}
	}
	/**
	 * Json.
	 *
	 * @param int                 $kind JSON kind.
	 * @param array<string,mixed> $data Bounded payload.
	 * @return array<string,mixed>|null
	 */
	private function json( int $kind, array $data ): ?array {
		return $this->bytes( $kind, Catalogue::encode( $data ) );
	}
	/**
	 * Bytes.
	 *
	 * @param int    $kind Entry kind.
	 * @param string $bytes Admitted bounded bytes.
	 * @return array<string,mixed>|null
	 */
	private function bytes( int $kind, string $bytes ): ?array {
		$sha    = hash( 'sha256', $bytes );
		$verify = array();
		$shared = $this->shared( $kind, Format::restore_id( $kind, $sha ), strlen( $bytes ), null, $verify );
		if ( is_array( $shared ) ) {
			return Store::locator( $shared );
		}
		if ( false === $shared ) {
			// A bounded JSON entry is verified within one unit, so a yield only defers it.
			return null;
		}
		$entry = $this->writer->append(
			$kind,
			Format::restore_id( $kind, $sha ),
			strlen( $bytes ),
			$sha,
			static function ( int $offset, int $length ) use ( $bytes ): string {
				return substr( $bytes, $offset, $length );
			},
			static function (): bool {
				return true;
			},
			$this->budget,
			$sha
		);
		return null === $entry ? null : Store::locator( $entry );
	}
}
