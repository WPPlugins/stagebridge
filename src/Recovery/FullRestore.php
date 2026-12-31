<?php
/**
 * Restores a local restore point request by request.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Database\CheckRules;
use StageBridge\Database\LeftOutTables;
use StageBridge\Files\FileRights;
use StageBridge\Files\FileSite;
use StageBridge\Files\Packages;
use StageBridge\Files\UnsafePath;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\FailureDetails;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Recovery\CorruptRecoveryCopy;

defined( 'ABSPATH' ) || exit;

/**
 * Puts the database and files of a restore point back (section 19.2).
 *
 * Phases, one unit of work at a time:
 *
 * 1. verify: every chunk and file list is checked against the manifest and
 *    every kept file must exist with its size. A damaged restore point is
 *    refused here, before anything changes.
 * 2. safety: a restore point of the current state is made first, so the
 *    restore itself can be undone.
 * 3. files: changed files are copied back from their blobs through a
 *    verified partial file and moved into place. Inside a plugin, theme or
 *    the must use plugins that the restore point holds, files added later
 *    are removed so the package matches its old version exactly. Uploads
 *    added later and packages installed later are kept and reported.
 * 4. database: each table is rebuilt in a working table next to it. The
 *    live tables are not touched yet, so an interrupted restore leaves the
 *    site as it was.
 * 5. swap: StageBridge's own settings, the activation state, the site
 *    address and login sessions are copied from the live tables into the
 *    working tables, then one atomic RENAME TABLE swaps them all in.
 * 6. changes: the replaced tables are compared with the safety backup.
 *    When the site saved something in between, they stay as a full
 *    backup and the result names it. Then they are dropped.
 * 7. finish: caches are flushed and differences in activation are
 *    reported. Nothing is ever activated or deactivated.
 */
final class FullRestore {

	/**
	 * Rows inserted per statement.
	 */
	private const INSERT_ROWS = 50;

	/**
	 * The StageBridge version whose capture orders keyed tables the way it pages them.
	 */
	public const FIXED_IN = '2.0.0-beta.5';

	/**
	 * Bytes read at a time.
	 */

	/**
	 * Options always kept from the live site.
	 */
	public const KEPT_OPTIONS = array( 'active_plugins', 'template', 'stylesheet', 'siteurl', 'home', 'recently_activated' );

	/**
	 * Options of the site's own options table whose current values a restore keeps, besides StageBridge's own.
	 *
	 * KEPT_OPTIONS, and the options other plugins keep out of backups (LocalDatabase::KEPT_OPTIONS_FILTER):
	 * those named now, and those the backup recorded as left out, so the site keeps its own keys even when
	 * the plugin that named them is not active during the restore. A row the site no longer has is not
	 * brought back from a backup that holds it. $also adds more names, such as the options of the site and
	 * of the restored copy whose name holds a plugin's keys (LocalDatabase::key_options()).
	 *
	 * @param array<string, mixed> $manifest Authenticated root of the restore point.
	 * @param string[]             $also     More option names to keep.
	 * @return list<string>
	 */
	public static function kept_options( array $manifest, array $also = array() ): array {
		return array_values( array_unique( array_merge( self::KEPT_OPTIONS, LocalDatabase::kept_options(), LocalDatabase::option_names( $manifest['kept_options'] ?? array() ), LocalDatabase::option_names( $also ) ) ) );
	}

	/**
	 * Requests that try to give foreign keys back their names before the restore fails.
	 */
	public const KEY_ATTEMPTS = 3;

	/**
	 * Most unchanged files one unit hashes before it saves its cursor.
	 */
	public const FILE_BATCH = 100;

	/**
	 * Entries of the backup's lists checked per unit, within the request budget.
	 */
	public const VERIFY_BATCH = 200;

	/**
	 * Seconds to wait after a failed try before the next.
	 */
	public const KEY_RETRY_SECONDS = 10;

	/**
	 * Kept files the result names one by one.
	 */
	public const KEPT_NAMES = 100;

	/**
	 * Restore points.
	 *
	 * @var RestorePoints
	 */
	private $points;

	/**
	 * Local files.
	 *
	 * @var FileSite
	 */
	private $files;

	/**
	 * Local tables.
	 *
	 * @var LocalDatabase
	 */
	private $database;

	/**
	 * Makes and runs the safety restore point: returns true once it is complete.
	 *
	 * @var callable(Job): bool
	 */
	private $safety;

	/**
	 * Does one unit of the backup of the replaced tables: returns its restore point once it is complete, else 0.
	 *
	 * @var (callable(Job, LocalDatabase): int)|null
	 */
	private $replaced;

	/**
	 * The replaced tables, as this request found them.
	 *
	 * @var LocalDatabase|null
	 */
	private $view = null;

	/**
	 * Tries of a unit that looks for changes, before the restore goes on without it.
	 */
	private const CHANGES_ATTEMPTS = 3;

	/**
	 * Safety backup rows of the paths of the next batch, by path, for the unit that read them.
	 *
	 * @var array<string, array<string,mixed>>
	 */
	private $safety_rows = array();

	/**
	 * Files of the backup that this batch checked, by path, not noted yet.
	 *
	 * @var array<string, array{path: string}>
	 */
	private $members = array();

	/**
	 * Packages those files belong to, by path, not noted yet.
	 *
	 * @var array<string, array{path: string}>
	 */
	private $packages = array();

	/**
	 * Constructor.
	 *
	 * @param RestorePoints $points   Restore points.
	 * @param FileSite      $files    Local files.
	 * @param LocalDatabase $database Local tables.
	 * @param callable      $safety   Does one unit of the safety restore point of a job, true once complete.
	 * @param callable|null $replaced Does one unit of the backup of the replaced tables. Null keeps none.
	 * @param Clock|null    $clock    Time of the end of a restore. Null leaves it to the caller.
	 * @phpstan-param callable(Job): bool $safety
	 * @phpstan-param (callable(Job, LocalDatabase): int)|null $replaced
	 */
	public function __construct( RestorePoints $points, FileSite $files, LocalDatabase $database, callable $safety, ?callable $replaced = null, ?Clock $clock = null ) {
		$this->clock    = $clock;
		$this->replaced = $replaced;
		$this->points   = $points;
		$this->files    = $files;
		$this->database = $database;
		$this->safety   = $safety;
	}

	/** Clock.
	 *
	 * @var Clock|null
	 */
	private $clock;
	/** Guard.
	 *
	 * @var \StageBridge\Storage\Packs\RequestGuard|null
	 */
	private $guard;
	/** Budget.
	 *
	 * @var \StageBridge\Files\WorkBudget
	 */
	private $budget;
	/** Work.
	 *
	 * @var Packed\WorkRows
	 */
	private $work;
	/** Job.
	 *
	 * @var Job
	 */
	private $job;
	/** One walker per inventory purpose per request, so a directory replays at most once.
	 *
	 * @var array<string,Packed\SourceWalk>
	 */
	private $walkers = array();
	/** Request-local bounded table names after preflight completes.
	 *
	 * @var list<string>|null
	 */
	private $names_cache;
	/**
	 * Bind.
	 *
	 * @param Job                                     $job Owning restore.
	 * @param \StageBridge\Storage\Packs\RequestGuard $guard Current request.
	 * @param \StageBridge\Files\WorkBudget           $budget Shared request allowance.
	 */
	public function bind( Job $job, \StageBridge\Storage\Packs\RequestGuard $guard, \StageBridge\Files\WorkBudget $budget ): void {
		$this->job    = $job;
		$this->guard  = $guard;
		$this->budget = $budget;
		$this->work   = $this->points->work( $job );
		$this->work->bind( $guard );
		$this->names_cache = null;
		$this->view        = null;
		$this->walkers     = array();
		$this->points->packed()->bind_reads( $budget );
	}
	/**
	 * Save persistent file progress even when a helper yields before returning.
	 *
	 * @param array<string,mixed> $cursor Worker state.
	 */
	private function save_cursor( array $cursor ): void {
		\StageBridge\Storage\Packs\Format::check( null !== $this->guard );
		$current = $this->guard->cursor();
		$cursor[ \StageBridge\Storage\Packs\RequestGuard::CURSOR_KEY ] = $current[ \StageBridge\Storage\Packs\RequestGuard::CURSOR_KEY ];
		$this->guard->save( $cursor );
		$this->job->cursor = $this->guard->cursor();
	}
	/** Table names are request-local for the existing atomic rename statement.
	 *
	 * @return list<string>
	 */
	private function table_names(): array {
		if ( null !== $this->names_cache ) {
			return $this->names_cache;
		}
		$names = array();
		$after = 0;
		$bytes = 0;
		do {
			$batch = $this->work->batch( 'table', $after );
			foreach ( $batch as $row ) {
				$names[] = $row['data']['table'];
				$bytes  += strlen( $row['data']['table'] ) + 1;
				\StageBridge\Storage\Packs\Format::check( $bytes <= \StageBridge\Storage\Packs\Format::PACK_METADATA_PAGE_BYTES );
				$after = $row['id'];
			}
			$count = count( $batch );
		} while ( $count > 0 );
		$this->names_cache = $names;
		return $names;
	}

	/**
	 * Do one unit of work and move the job on.
	 *
	 * @param Job $job Full restore job.
	 * @throws CorruptRecoveryCopy When the restore point is damaged.
	 * @throws UnsafePath When a path is unsafe, for example a symlink.
	 * @throws \RuntimeException When the restore cannot continue.
	 */
	public function unit( Job $job ): void {
		$phase = $job->phase;
		$saved = false;
		try {
			$this->do_unit( $job );
			$saved = true;
		} finally {
			if ( ! $saved && in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true ) ) {
				// The end was not saved, so the job is still open: nothing after this may answer that it is over.
				$job->status      = JobStatus::RUNNING;
				$job->phase       = $phase;
				$job->finished_at = null;
			}
		}
	}

	/**
	 * The unit itself.
	 *
	 * @param Job $job Full restore job.
	 * @throws \RuntimeException When the restore cannot continue.
	 */
	private function do_unit( Job $job ): void {
		if ( null !== $this->guard ) {
			$this->guard->check();
		}
		$this->job = $job;
		$id        = (int) ( $job->scope['restore_point'] ?? 0 );
		$cursor    = $job->cursor;
		$phase     = $job->phase;

		switch ( $job->phase ) {
			case 'cleanup':
				if ( $this->work->cleanup() ) {
					$this->points->triggers( $this->database )->forget();
					$job->status = $cursor['completion_status'];
					$job->phase  = 'done';
					// In the same save as the state: how long backups stay is counted from it.
					$job->finished_at = null === $this->clock ? null : (int) $this->clock->now();
				}
				break;
			case 'verify':
				$cursor = $this->verify_unit( $job, $id, $cursor );
				break;
			case 'safety':
				if ( ( $this->safety )( $job ) ) {
					// The site changes from here on: every pair of it sets aside the older baselines of the restored parts, even if this restore fails.
					RestoreMarker::record( $job );
					$job->phase = 'files';
				}
				$cursor = $job->cursor;
				break;
			case 'files':
				$cursor = $this->files_unit( $id, $cursor );
				if ( ! empty( $cursor['files_done'] ) ) {
					$job->phase = RestorePoints::DATABASE;
				}
				break;
			case RestorePoints::DATABASE:
				$operation = $job->operation_id;
				$this->database->without_foreign_key_checks(
					function () use ( $id, $operation, &$cursor ): void {
						$cursor = $this->database_unit( $id, $cursor, $operation );
					}
				);
				if ( ! empty( $cursor['tables_done'] ) ) {
					$job->phase = 'swap';
				}
				break;
			case 'swap':
				$kept = null;
				$this->database->without_foreign_key_checks(
					function () use ( $id, $cursor, $job, &$kept ): void {
						$kept = $this->swap( $id, $cursor, (int) ( $job->scope['user'] ?? 0 ) );
					}
				);
				if ( null !== $kept ) {
					$cursor['kept_user'] = $kept;
				}
				$cursor['swapped'] = true;
				// StageBridge's own tables kept what the restored tables no longer hold. Settled here, in the request
				// that swapped them, so no request in between can hand out one of those ids first.
				// The note is technical, for administrators: why some types' rows were left as they were.
				try {
					$cursor['settled']   = RestoredIdentities::settle( $this->database, $this->table_names() );
					$cursor['unsettled'] = RestoredIdentities::unsettled();
				} catch ( \Exception $e ) {
					// The restore itself is sound: it goes on, says so in its warnings, and creates retire any stale mapping they meet (Executor::map_written()).
					$cursor['settled']       = 0;
					$cursor['settle_failed'] = true;
				}
				$job->phase = 'changes';
				break;
			case 'changes':
				if ( empty( $cursor['changes']['done'] ) ) {
					$cursor = $this->changes_unit( $job, $cursor );
				} else {
					// What was found is saved by now, so a request that dies in here never looks into half of the tables.
					$this->drop_replaced( (array) $cursor['changes'] );
					$job->phase = 'keys';
				}
				break;
			case 'keys':
				$cursor = $this->constraints_unit( $id, $cursor, $job->operation_id );
				if ( ! empty( $cursor['keys_done'] ) ) {
					$job->phase = 'finish';
				}
				break;
			default:
				wp_cache_flush();
				$manifest = $this->points->manifest( $id );
				$restored = (array) ( $manifest['activation'] ?? array() );
				try {
					$current = SiteState::activation( $this->database );
				} catch ( Packed\DatabaseUnavailable $e ) {
					// Only for the report. Everything is restored, so an unread option never fails the restore here.
					$current = $restored;
				}
				$job->metrics = array(
					'restore_point' => $id,
					'report'        => array(
						'restored_files' => (int) ( $cursor['restored'] ?? 0 ),
						'trusted_files'  => (int) ( $cursor['files_trusted'] ?? 0 ),
						'checked_files'  => (int) ( $cursor['files_checked'] ?? 0 ),
						'removed_files'  => (int) ( $cursor['removed'] ?? 0 ),
						'kept_packages'  => $this->kept_packages(),
						'kept_files'     => $this->kept( 'kept_file' ),
						'tables'         => count( $this->table_names() ),
						'kept_user'      => $cursor['kept_user'] ?? null,
						'duplicates'     => (array) ( $cursor['duplicates'] ?? array() ),
						'settled'        => (int) ( $cursor['settled'] ?? 0 ),
						'unsettled'      => (string) ( $cursor['unsettled'] ?? '' ),
						'parts'          => array_values( (array) ( $cursor['parts'] ?? array() ) ),
						'message'        => self::finished_message( $job, (array) ( $cursor['parts'] ?? array() ), $this->points->get( $id ) ),
						'activation'     => array(
							'restore_point' => $restored,
							'current'       => $current,
							'differs'       => $restored !== $current,
						),
					),
				);
				$job->status  = JobStatus::COMPLETED;
				foreach ( (array) ( $cursor['duplicates'] ?? array() ) as $name => $count ) {
					/* translators: 1: number of rows, 2: table name. */
					$job->metrics['warnings'][] = sprintf( _n( '%1$d duplicated row in the backup was resolved (%2$s).', '%1$d duplicated rows in the backup were resolved (%2$s).', (int) $count, 'stagebridge' ), (int) $count, (string) $name );
				}
				foreach ( (array) ( $cursor['unsure_bits'] ?? array() ) as $name => $count ) {
					/* translators: 1: number of values, 2: table name. */
					$job->metrics['warnings'][] = sprintf( _n( '%1$d value of the type BIT in %2$s may differ from the original, because an older StageBridge did not save it exactly. StageBridge kept what the backup holds. Please check it.', '%1$d values of the type BIT in %2$s may differ from the original, because an older StageBridge did not save them exactly. StageBridge kept what the backup holds. Please check them.', (int) $count, 'stagebridge' ), (int) $count, (string) $name );
				}
				if ( in_array( RestorePoints::DATABASE, (array) ( $cursor['parts'] ?? array() ), true ) ) {
					// Added since the backup, or never in it: the restore does not remove them, and says so.
					try {
						$kept = $this->database->others_than( $this->table_names() );
						if ( array() !== $kept ) {
							$job->metrics['warnings'][] = LeftOutTables::kept_note( $kept );
						}
					} catch ( \RuntimeException $e ) {
						$job->metrics['warnings'][] = __( 'The restore is complete, but StageBridge could not check for tables that are not in the backup. They were left as they are.', 'stagebridge' );
					}
				}
				if ( ! empty( $cursor['ruled_out'] ) ) {
					$job->metrics['warnings'][] = Packed\LeftOutFiles::ruled_out_note( (array) ( $cursor['ruled_out_paths'] ?? array() ), (int) $cursor['ruled_out'] );
				}
				if ( ! empty( $cursor['kept_files'] ) ) {
					$job->metrics['warnings'][] = self::kept_files_message( (int) $cursor['kept_files'], $this->kept( 'kept_file' ) );
				}
				if ( ! empty( $cursor['settle_failed'] ) ) {
					$job->metrics['warnings'][] = __( 'The restore is complete, but StageBridge could not tidy its own list of pages and categories afterwards. Pages and categories created in the next pull or push are recorded as they are made.', 'stagebridge' );
				}
				if ( isset( $cursor['ci_table'] ) && self::made_before_fix( $manifest ) ) {
					$job->metrics['warnings'][] = sprintf(
						/* translators: 1: version, 2: table name. */
						__( 'This backup was made before %1$s and may be missing rows in tables like %2$s. Make a fresh backup.', 'stagebridge' ),
						self::FIXED_IN,
						(string) $cursor['ci_table']
					);
				}
				if ( ! empty( $cursor['keys_warning'] ) ) {
					// Done with a problem: the person sees the sentence, administrators the server's error.
					$job->metrics['warnings']     = array_merge( (array) ( $job->metrics['warnings'] ?? array() ), array( __( 'The restore is complete, but StageBridge could not give some database keys back their names, so they keep temporary names. The restored site works.', 'stagebridge' ) ) );
					$job->metrics['detail_admin'] = FailureDetails::clean( (string) ( $cursor['key_detail'] ?? '' ) );
					$job->status                  = JobStatus::PARTIAL;
				}
				RestoreChanges::report( $job, (array) ( $cursor['changes'] ?? array() ), $this->points );
				$this->report_triggers( $job );
				if ( ! empty( $cursor['restored'] ) || ! empty( $cursor['removed'] ) || array() !== $this->table_names() ) {
					\StageBridge\Elementor\AfterChanges::run( $job );
				}
				$cursor['completion_status'] = $job->status;
				$job->status                 = JobStatus::RUNNING;
				$job->phase                  = 'cleanup';
		}
		if ( in_array( $phase, array( 'safety', 'changes' ), true ) && $phase === $job->phase && $cursor === $this->guard->cursor() ) {
			// The safety backup keeps its place in its own job. Here only its percentage is kept, and that did not move.
			return;
		}
		$this->save_cursor( $cursor );
	}


	/**
	 * Say which database triggers the restore could not put back, or that it could not look for any.
	 *
	 * @param Job $job Full restore job, with its report.
	 */
	private function report_triggers( Job $job ): void {
		$triggers = $this->points->triggers( $this->database )->result();
		if ( $triggers['unread'] ) {
			$job->metrics['warnings'][] = __( 'The database user of this site may not read database triggers, so StageBridge could not check for any. If this site uses triggers, make them again.', 'stagebridge' );
		}
		if ( array() === $triggers['lost'] ) {
			return;
		}
		$detail = (string) ( $job->metrics['detail_admin'] ?? '' );
		$names  = array();
		foreach ( $triggers['lost'] as $trigger ) {
			$names[] = $trigger['name'] . ' (' . $trigger['table'] . ')';
			$detail .= ( '' === $detail ? '' : "\n" ) . $trigger['name'] . ': ' . $trigger['error'];
		}
		$job->metrics['report']['lost_triggers'] = $triggers['lost'];
		/* translators: %s: names of database triggers, each with its table in brackets. */
		$job->metrics['warnings'][]   = sprintf( __( 'The restore is complete, but StageBridge could not put these database triggers back: %s. Make them again.', 'stagebridge' ), implode( ', ', $names ) );
		$job->metrics['detail_admin'] = FailureDetails::clean( $detail );
		$job->status                  = JobStatus::PARTIAL;
	}

	/**
	 * What the person reads when the restore has finished: what was put back, from which backup.
	 *
	 * @param Job                       $job   Full restore job.
	 * @param string[]                  $parts Parts restored.
	 * @param array<string, mixed>|null $point Restore point row.
	 */
	private static function finished_message( Job $job, array $parts, ?array $point ): string {
		$name = SafetyName::display( (string) ( $job->scope['label'] ?? '' ) );
		if ( '' === $name && null !== $point ) {
			$name = (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), (int) $point['created_at'] );
		}
		/* translators: 1: name or date of the backup, 2: the parts put back, such as "Themes only" or "Database, plugins and uploads". */
		return sprintf( __( 'Restore finished. Put back from the backup %1$s: %2$s.', 'stagebridge' ), $name, PartNames::phrase( $parts ) );
	}

	/**
	 * Check one part of the restore point before anything changes.
	 *
	 * @param Job                  $job    Job.
	 * @param int                  $id     Restore point.
	 * @param array<string, mixed> $cursor Cursor.
	 * @return array<string, mixed>
	 * @throws DatabaseFailure When the bounded operation cannot continue safely.
	 */
	private function verify_unit( Job $job, int $id, array $cursor ): array {
		$manifest = $this->points->manifest( $id );
		$parts    = array_values( array_intersect( $manifest['parts'], (array) ( $job->scope['parts'] ?? array() ) ) );
		if ( ! isset( $cursor['verify_phase'] ) ) {
			$cursor['parts']         = $parts;
			$cursor['verify_phase']  = 'catalogue';
			$cursor['catalogue']     = array();
			$cursor['verify_table']  = '';
			$cursor['verify_chunk']  = 0;
			$cursor['verify_tables'] = 0;
			// How many files of the backup were noted, compared with the notes before anything is removed by them.
			$cursor['verify_members'] = 0;
			// The bytes of the listed rows, and of the last chunk of each table, see lacks_rows().
			$cursor['verify_bytes'] = 0;
			$cursor['verify_tails'] = array();
			// What the check has to go through, so the progress shows how far it is. A restore that started before
			// this was recorded has no totals: its bar shows the start of the stage it is in, never a wrong share.
			$database               = in_array( RestorePoints::DATABASE, $parts, true );
			$cursor['verify_total'] = array(
				'catalogue' => $database ? (int) ( $manifest['catalogue']['count'] ?? 0 ) : 0,
				'files'     => (int) ( $manifest['file_count'] ?? 0 ),
			);
			if ( ! $database ) {
				// Nothing of the database is restored, so its list is not read (a real site, rc.10: a 6 MB
				// themes restore first checked the whole 10 GB backup). Every file list page is still read
				// and checked, and every file that will be restored is located, before anything changes.
				$cursor['verify_phase'] = 'files';
				$cursor['verify_files'] = array();
			}
			if ( in_array( RestorePoints::DATABASE, $parts, true ) ) {
				if ( $manifest['prefix'] !== $this->database->prefix() ) {
					throw new DatabaseFailure( __( 'This full backup was made with another table prefix, so StageBridge cannot restore its database here.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report, escaped by its consumer.
				}
				if ( (int) ( $manifest['versions']['db_version'] ?? 0 ) > (int) $this->database->option( 'db_version' ) ) {
					throw new DatabaseFailure( __( 'This full backup comes from a newer version of WordPress than the one installed. Update WordPress first.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report, escaped by its consumer.
				}
			}
		}
		// Entries are checked in batches within the request budget, saving the cursor once per batch:
		// every check is repeatable, so a request that dies repeats at most one batch.
		// The files are noted together, always before the cursor that passed them is saved.
		$this->members  = array();
		$this->packages = array();
		$batch          = 0;
		do {
			$more   = false;
			$cursor = $this->verify_entry( $job, $manifest, $parts, $cursor, $more );
			++$batch;
		} while ( $more && $batch < self::VERIFY_BATCH && ! $this->budget->exhausted() );
		$this->note_members();
		return $cursor;
	}

	/**
	 * Store the files and packages this batch checked, and read back that every one of them is there.
	 */
	private function note_members(): void {
		$this->work->put_many( 'member', 0, $this->members, array(), true );
		$this->work->put_many( 'package', 0, $this->packages, array(), true );
		$this->members  = array();
		$this->packages = array();
	}

	/**
	 * Stop when the list of the backup's files is not complete: a file it lacks looks like one that came later, and
	 * would be removed. A restore that started before the files were counted has no number to compare with.
	 *
	 * @param array<string,mixed> $cursor Worker state.
	 */
	private function check_members( array $cursor ): void {
		if ( isset( $cursor['verify_members'] ) ) {
			\StageBridge\Storage\Packs\Format::check( $this->work->count( 'member' ) === $cursor['verify_members'] );
		}
	}

	/**
	 * Check one entry of the backup's lists.
	 *
	 * @param Job                  $job      Job.
	 * @param array<string, mixed> $manifest Restore point root.
	 * @param string[]             $parts    Parts restored.
	 * @param array<string, mixed> $cursor   Cursor.
	 * @param bool                 $more     Set when another entry of the same list may follow in this request.
	 * @return array<string, mixed>
	 * @throws CorruptRecoveryCopy When the bounded operation cannot continue safely.
	 */
	private function verify_entry( Job $job, array $manifest, array $parts, array $cursor, bool &$more ): array {
		if ( 'catalogue' === $cursor['verify_phase'] ) {
			$iterator = $this->points->iterator( $manifest, 'catalogue' );
			$entry    = $iterator->next( $manifest['catalogue'], $cursor['catalogue'] );
			if ( null === $entry ) {
				if ( $cursor['verify_tables'] !== $manifest['table_count'] ) {
					throw new CorruptRecoveryCopy( 'The restore catalogue table count is inconsistent.' );
				}
				$this->refuse_outside_references( $this->table_names() );
				$cursor['verify_phase'] = empty( $job->scope['accept_missing_rows'] ) && self::lacks_rows( $manifest, $cursor ) ? 'missing_rows' : 'files';
				$cursor['verify_files'] = array();
				return $cursor;
			}
			if ( 'table' === ( $entry['type'] ?? '' ) ) {
				if ( ! $this->database->owns( $entry['table'] ) || strcmp( $entry['table'], $cursor['verify_table'] ) <= 0 ) {
					throw new CorruptRecoveryCopy( 'The restore catalogue table order or ownership is invalid.' );
				}
				$cursor['verify_table'] = $entry['table'];
				$cursor['verify_chunk'] = 0;
				++$cursor['verify_tables'];
				if ( in_array( RestorePoints::DATABASE, $parts, true ) ) {
					$this->try_other_databases( $entry, $job->operation_id );
					$this->work->put( 'table', $entry['table'], $entry );
				}
			} else {
				if ( 'chunk' !== ( $entry['type'] ?? '' ) || $entry['table'] !== $cursor['verify_table'] || $entry['ordinal'] !== $cursor['verify_chunk'] ) {
					throw new CorruptRecoveryCopy( 'The restore catalogue chunk order is invalid.' );
				}
				++$cursor['verify_chunk'];
				if ( in_array( RestorePoints::DATABASE, $parts, true ) ) {
					$bytes = $entry['size'] + $this->verify_large( $entry, $this->points->database_chunk( $entry, $manifest['prefix'] ) );
					if ( isset( $cursor['verify_bytes'] ) ) {
						$cursor['verify_bytes']                            += $bytes;
						$cursor['verify_tails'][ $cursor['verify_tables'] ] = $bytes;
					}
				}
			}
			$more = true;
			return $cursor;
		}
		if ( 'missing_rows' === $cursor['verify_phase'] ) {
			$this->ask_about_missing_rows( $job, $manifest );
		}
		$entry = $this->points->iterator( $manifest, 'files' )->next( $manifest['files'], $cursor['verify_files'] );
		if ( null === $entry ) {
			if ( $cursor['verify_files']['count'] !== $manifest['file_count'] ) {
				throw new CorruptRecoveryCopy( 'The restore file count is inconsistent.' );
			}
			$this->note_members();
			$this->check_members( $cursor );
			$cursor['verified'] = true;
			$job->phase         = 'safety';
			return $cursor;
		}
		$location = explode( '/', $entry['path'] )[0];
		if ( in_array( $location, $parts, true ) ) {
			$this->files->locations()->absolute( $entry['path'], $this->files->fs() );
			$this->points->packed()->resolve( $entry, 1 );
			$this->members[ $entry['path'] ] = array( 'path' => $entry['path'] );
			if ( isset( $cursor['verify_members'] ) ) {
				++$cursor['verify_members'];
			}
			$package = Packages::of( $entry['path'] );
			if ( '' !== $package ) {
				$this->packages[ $package ] = array( 'path' => $package );
			}
		}
		$more = true;
		return $cursor;
	}

	/**
	 * Whether the list of a backup shows that rows are missing. Before 2.5.0 a request killed right after it listed a
	 * chunk could leave the next one out of the list. Its bytes were still counted.
	 *
	 * When only the last chunk of a table is counted differently, that chunk is one too many and nothing is missing. A
	 * false answer never proves that a backup is whole: two chunks of the same size cannot be told apart.
	 *
	 * @param array<string, mixed> $manifest Restore point root.
	 * @param array<string, mixed> $cursor   Cursor after the whole list. A restore that started before this was counted has no numbers.
	 */
	private static function lacks_rows( array $manifest, array $cursor ): bool {
		$extra = (int) ( $cursor['verify_bytes'] ?? $manifest['database_size'] ) - $manifest['database_size'];
		return 0 !== $extra && ! in_array( $extra, $cursor['verify_tails'], true );
	}

	/**
	 * Stop before anything changes and leave the question whether to go on to the person.
	 *
	 * @param Job                  $job      Job.
	 * @param array<string, mixed> $manifest Restore point root.
	 * @throws DatabaseFailure Always, with the question.
	 */
	private function ask_about_missing_rows( Job $job, array $manifest ): void {
		$tables = $this->points->tables_left_out( (int) $job->scope['restore_point'], $manifest );
		$names  = implode( ', ', $tables );
		/* translators: %s: table name, or comma separated table names. */
		$text = array() === $tables ? __( 'Some rows may be missing from this backup. StageBridge cannot tell from which tables.', 'stagebridge' ) : sprintf( _n( 'Some rows of the database table %s may be missing from this backup.', 'Some rows of the database tables %s may be missing from this backup.', count( $tables ), 'stagebridge' ), $names );
		// The page that shows this offers to go on with the same choice.
		$job->metrics['missing_rows'] = array(
			'restore_point' => (int) $job->scope['restore_point'],
			'parts'         => $job->scope['parts'],
			'tables'        => $tables,
		);
		throw new DatabaseFailure( $text . ' ' . __( 'Nothing was changed. It is safest to stop here and restore another backup.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
	}

	/**
	 * Make sure a table that points at a table of another database can be made again, before anything changes.
	 *
	 * The server decides whether this site's database user may point at that table, so the empty working table is
	 * made once and dropped. The restore makes it again when its turn comes.
	 *
	 * @param array<string, mixed> $entry     Table entry of the backup.
	 * @param string               $operation Operation ID of the restore.
	 * @throws DatabaseFailure When the server does not make it.
	 */
	private function try_other_databases( array $entry, string $operation ): void {
		$others = LocalDatabase::other_databases( (string) $entry['create'] );
		if ( array() === $others ) {
			return;
		}
		list( $shadow ) = $this->database->working_names( $entry['table'] );
		try {
			$this->database->create_from( $entry['create'], $entry['table'], $shadow, array(), $operation );
		} catch ( DatabaseFailure $e ) {
			/* translators: 1: table name, 2: comma separated names of tables in other databases, each as database.table. */
			throw new DatabaseFailure( sprintf( __( 'Nothing was restored. The table %1$s in this backup is linked to a table in another database (%2$s), and the server did not let StageBridge make that link again. Ask your host to give this site\'s database user access to that database and check that the table is still there, or restore without the database.', 'stagebridge' ), (string) $entry['table'], implode( ', ', $others ) ), $e->detail() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} finally {
			$this->database->drop_working( $shadow );
		}
	}

	/**
	 * Restore one file, or remove the extra files of one package.
	 *
	 * @param int                  $id     Restore point.
	 * @param array<string, mixed> $cursor Cursor.
	 * @return array<string, mixed>
	 * @throws CorruptRecoveryCopy When the selected source entry fails its checksum.
	 */
	private function files_unit( int $id, array $cursor ): array {
		// One manifest read and one guard check for a whole batch of files. A file found unchanged is only hashed
		// and skipped, which is idempotent, so the cursor is saved once per batch and not per file: a request that
		// dies loses at most one batch of hashing, never a write. A file that is written, or a request that runs out
		// of budget, ends the batch (FileCopy saves its own checkpoint before it writes).
		$manifest = $this->points->manifest( $id );
		$settled  = ! empty( $cursor['safety_stage']['done'] );
		$staged   = $this->safety_staged( $cursor );
		if ( ! $settled ) {
			// Staging bound the safety backup for its reads: bind the restore point again for its own.
			$this->points->manifest( $id );
		}
		if ( ! $staged ) {
			// One page of the safety backup's list is staged per unit.
			return $cursor;
		}
		$this->peek_safety( $manifest, $cursor );
		$batch = 0;
		do {
			$more   = false;
			$cursor = $this->file_step( $manifest, $cursor, $more );
			++$batch;
		} while ( $more && $batch < self::FILE_BATCH && ! $this->budget->exhausted() );
		return $cursor;
	}

	/**
	 * Stage the safety backup made in this restore job, one page of its file list per call.
	 *
	 * The safety backup has just recorded each file's hash with the size and times it trusted it at. The files phase
	 * skips reading a file that still has them and whose recorded hash is the restore point's. That trust is the
	 * backup's own lazy hashing rule (Packed\Builder::stat_reuse(): size, mtime, ctime and inode equal, and both
	 * times older than the listing by a margin), so it is no stronger than what the safety backup itself trusts:
	 * the content of a file whose times were reused from the previous point was not read again there either.
	 *
	 * @param array<string,mixed> $cursor Worker state, updated.
	 * @return bool Whether staging is finished (or not possible, which means every file is read as before).
	 * @throws Packed\DatabaseUnavailable When the safety backup's list cannot be read now; the request is retried.
	 */
	private function safety_staged( array &$cursor ): bool {
		if ( ! isset( $cursor['safety_stage'] ) ) {
			$stage = array(
				'usable' => false,
				'done'   => true,
			);
			$child = (int) ( $cursor['safety_job'] ?? 0 );
			$row   = $child > 0 ? $this->points->for_job( $child ) : null;
			if ( null !== $row && RestorePoints::STATUS_COMPLETE === $row['status'] && 2 === ( $row['summary']['format'] ?? null ) && empty( $row['summary']['damage'] ) ) {
				try {
					$root = $this->points->manifest( (int) $row['id'] );
					if ( is_array( $root['listed_at'] ?? null ) && ( $root['files']['pages'] ?? 0 ) > 0 ) {
						$stage = array(
							'point'     => (int) $row['id'],
							'listed_at' => array_map( 'intval', $root['listed_at'] ),
							'ref'       => $root['files']['first'],
							'page'      => 0,
							'pages'     => (int) $root['files']['pages'],
							'usable'    => true,
							'done'      => false,
						);
					}
				} catch ( Packed\DatabaseUnavailable $e ) {
					throw $e;
				} catch ( \RuntimeException $e ) {
					unset( $e ); // Not usable: every file is read as before.
				}
			}
			$cursor['safety_stage'] = $stage;
			return $stage['done'];
		}
		$stage = $cursor['safety_stage'];
		if ( $stage['done'] ) {
			return true;
		}
		try {
			$this->points->manifest( (int) $stage['point'] );
			\StageBridge\Storage\Packs\Format::check( is_array( $stage['ref'] ) && $stage['page'] < $stage['pages'] );
			$page = $this->points->packed()->json( $stage['ref'], 3 );
			\StageBridge\Storage\Packs\Format::check( ( $page['ordinal'] ?? null ) === $stage['page'] && is_array( $page['entries'] ?? null ) );
			$rows = array();
			foreach ( $page['entries'] as $entry ) {
				\StageBridge\Storage\Packs\Format::check( is_array( $entry ) && is_string( $entry['path'] ?? null ) );
				$entry                  = \StageBridge\Files\PortableName::entry( $entry );
				$rows[ $entry['path'] ] = array(
					'sha256' => (string) ( $entry['sha256'] ?? '' ),
					'size'   => (int) ( $entry['size'] ?? -1 ),
					'mtime'  => (int) ( $entry['mtime'] ?? 0 ),
					'ctime'  => (int) ( $entry['ctime'] ?? 0 ),
					'inode'  => (int) ( $entry['inode'] ?? 0 ),
					'pack'   => (string) ( $entry['pack'] ?? '' ),
				);
			}
			$this->work->put_many( 'safety_file', 0, $rows );
			++$stage['page'];
			$stage['ref'] = $page['next'] ?? null;
			if ( $stage['page'] >= $stage['pages'] ) {
				$stage['done'] = true;
			}
		} catch ( Packed\DatabaseUnavailable $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			// A list that cannot be read is no evidence: read every file instead.
			$stage['usable'] = false;
			$stage['done']   = true;
		}
		$cursor['safety_stage'] = $stage;
		return $stage['done'];
	}

	/**
	 * Read the safety backup's rows of the next batch of paths with one statement per hundred, never one per file.
	 *
	 * @param array<string,mixed> $manifest Restore point manifest.
	 * @param array<string,mixed> $cursor   Worker state.
	 */
	private function peek_safety( array $manifest, array $cursor ): void {
		$this->safety_rows = array();
		if ( empty( $cursor['safety_stage']['usable'] ) || isset( $cursor['pending_file'] ) ) {
			return;
		}
		// A copy of the position: nothing is consumed here.
		$position = (array) ( $cursor['file_iterator'] ?? array() );
		$iterator = $this->points->iterator( $manifest, 'files' );
		$paths    = array();
		for ( $i = 0; $i < self::FILE_BATCH; ++$i ) {
			$entry = $iterator->next( $manifest['files'], $position );
			if ( null === $entry ) {
				break;
			}
			if ( in_array( explode( '/', $entry['path'] )[0], $cursor['parts'], true ) ) {
				$paths[] = $entry['path'];
			}
		}
		foreach ( $this->work->find_many( 'safety_file', $paths ) as $path => $row ) {
			$this->safety_rows[ (string) $path ] = (array) $row['data'];
		}
	}

	/**
	 * Whether the safety backup of this restore listed the file with the restore point's hash and the file still has
	 * the size, times, inode and type it was trusted at. The path is contained exactly as when it is copied.
	 *
	 * @param array<string,mixed> $entry  Restore point entry.
	 * @param array<string,mixed> $cursor Worker state.
	 * @throws \StageBridge\Files\UnsafePath When the path is not contained.
	 */
	private function trusted_unchanged( array $entry, array $cursor ): bool {
		$safety = $this->safety_rows[ $entry['path'] ] ?? null;
		if ( null === $safety || '' === $safety['sha256'] || (string) ( $entry['sha256'] ?? '' ) !== $safety['sha256'] || (int) ( $entry['size'] ?? -2 ) !== $safety['size'] ) {
			return false;
		}
		$listed_at = (int) ( $cursor['safety_stage']['listed_at'][ explode( '/', $entry['path'] )[0] ] ?? 0 );
		if ( $listed_at <= 0 || 0 === $safety['mtime'] || 0 === $safety['ctime'] || 0 === $safety['inode'] || $safety['mtime'] >= $listed_at - Packed\Builder::LISTED_MARGIN || $safety['ctime'] >= $listed_at - Packed\Builder::LISTED_MARGIN ) {
			return false;
		}
		$fs     = $this->files->fs();
		$target = $this->files->locations()->absolute( $entry['path'], $fs );
		$stat   = $fs->stat( $target );
		if ( null === $stat || ! $stat->is_file() || $stat->signature() !== array( $safety['size'], $safety['mtime'], $safety['ctime'], $safety['inode'] ) ) {
			return false;
		}
		// As for a file found matching after it was read: its rights stay as they are.
		FileRights::forget_code( $target );
		return true;
	}

	/**
	 * Check, and when needed write, the next file of the backup.
	 *
	 * @param array<string,mixed> $manifest Restore point manifest.
	 * @param array<string,mixed> $cursor   Worker state.
	 * @param bool                $more     Set to true when the file needed no write and the next one can follow at once.
	 * @return array<string,mixed>
	 * @throws CorruptRecoveryCopy When the backup's copy of the file is damaged.
	 */
	private function file_step( array $manifest, array $cursor, bool &$more ): array {
		$cursor['file_iterator'] = $cursor['file_iterator'] ?? array();
		if ( ! isset( $cursor['pending_file'] ) ) {
			$entry = $this->points->iterator( $manifest, 'files' )->next( $manifest['files'], $cursor['file_iterator'] );
			if ( null === $entry ) {
				if ( empty( $cursor['packages_listed'] ) ) {
					return $this->present_unit( $cursor ); }
				return $this->prune_unit( $manifest, $cursor );
			}
			if ( ! in_array( explode( '/', $entry['path'] )[0], $cursor['parts'], true ) ) {
				$more = true;
				return $cursor;
			}
			if ( null !== $this->files->exclusions()->reason( $entry['path'], false ) ) {
				// A rule added since the backup covers it. It stays as it is now, and the result says so.
				$cursor['ruled_out'] = (int) ( $cursor['ruled_out'] ?? 0 ) + 1;
				if ( $cursor['ruled_out'] <= Packed\LeftOutFiles::NAMED ) {
					$cursor['ruled_out_paths'][] = \StageBridge\Files\PortableName::shown( $entry['path'] );
				}
				$more = true;
				return $cursor;
			}
			if ( $this->trusted_unchanged( $entry, $cursor ) ) {
				// Not read: the safety backup just recorded this very content for it (see safety_staged()).
				$cursor['files_trusted'] = (int) ( $cursor['files_trusted'] ?? 0 ) + 1;
				$more                    = true;
				return $cursor;
			}
			$cursor['pending_file'] = $entry;
			$cursor['copy']         = array();
		}
		$entry    = $cursor['pending_file'];
		$resolved = $this->points->packed()->resolve( $entry, 1 );
		$copy     = new Packed\FileCopy( $this->files, $this->guard, $this->job->operation_id );
		try {
			$result = $copy->unit(
				$entry,
				$cursor['copy'],
				$this->budget,
				function ( int $offset, int $length ) use ( $resolved ): string {
					return $this->points->packed()->range( $resolved, $offset, $length );
				},
				function () use ( &$cursor ): void {
					$this->save_cursor( $cursor );
				}
			);
		} catch ( CorruptRecoveryCopy $error ) {
			$this->points->packed()->report_damage( $entry );
			throw $error;
		}
		if ( null === $result ) {
			return $cursor;
		}
		$cursor['files_checked'] = (int) ( $cursor['files_checked'] ?? 0 ) + 1;
		if ( $result ) {
			$cursor['restored'] = (int) ( $cursor['restored'] ?? 0 ) + 1;
		}
		$more = ! $result;
		unset( $cursor['pending_file'], $cursor['copy'] );
		return $cursor;
	}

	/**
	 * Inventory package names without loading or descending into unheld packages.
	 *
	 * @param array<string,mixed> $cursor Bounded inventory position.
	 * @return array<string,mixed>
	 */
	private function present_unit( array $cursor ): array {
		$locations = array_values( array_intersect( $cursor['parts'], array( 'plugins', 'themes', 'mu-plugins' ) ) );
		$position  = $cursor['present_location'] ?? 0;
		if ( $position >= count( $locations ) ) {
			$cursor['packages_listed'] = true;
			return $cursor; }
		$location   = $locations[ $position ];
		$registered = $this->files->locations()->get( $location );
		if ( null === $registered || null === $this->files->fs()->stat( $registered->root() ) ) {
			$cursor['present_location'] = $position + 1;
			return $cursor; }
		$cursor['present_walk'] = $cursor['present_walk'] ?? array();
		$row                    = $this->walker( 'present:' )->next( $location, $cursor['present_walk'], $this->budget, false );
		if ( null !== $row ) {
			$package = Packages::of( $row['data']['path'] );
			if ( 'index.php' !== \StageBridge\Files\PortableName::last( $row['data']['path'] ) && null === $this->work->lookup( 'package', $package ) ) {
				$this->work->put( 'kept_package', $package, array( 'path' => $package ) ); }
			$this->work->save( $row['id'], $row['data'], 'done' );
		}
		if ( ! empty( $cursor['present_walk']['done'] ) ) {
			$cursor['present_location'] = $position + 1;
			unset( $cursor['present_walk'] ); }
		return $cursor;
	}

	/**
	 * The request's walker for one inventory purpose.
	 *
	 * @param string $purpose Inventory domain.
	 */
	private function walker( string $purpose ): Packed\SourceWalk {
		if ( ! isset( $this->walkers[ $purpose ] ) ) {
			$this->walkers[ $purpose ] = new Packed\SourceWalk( $this->files, $this->work, $purpose );
		}
		return $this->walkers[ $purpose ];
	}

	/**
	 * Bounded report names; the durable index holds the complete package inventory.
	 *
	 * @return list<string>
	 */
	private function kept_packages(): array {
		return $this->kept( 'kept_package' );
	}

	/**
	 * The first paths kept, of packages or files.
	 *
	 * @param string $kind Work domain.
	 * @return list<string>
	 */
	private function kept( string $kind ): array {
		$names = array();
		foreach ( $this->work->batch( $kind, 0, 250 ) as $row ) {
			$names[] = \StageBridge\Files\PortableName::shown( $row['data']['path'] ); }
		return $names;
	}

	/**
	 * Fully inventory each held package before its first unlink.
	 *
	 * Only what came after the backup goes, and only with a copy in the safety backup (see came_later()).
	 *
	 * @param array<string,mixed> $manifest Restore point manifest.
	 * @param array<string,mixed> $cursor   Durable phase and candidate key.
	 * @return array<string,mixed>
	 * @throws UnsafePath When the bounded operation cannot continue safely.
	 * @throws \StageBridge\Files\SourceChanged When the bounded operation cannot continue safely.
	 */
	private function prune_unit( array $manifest, array $cursor ): array {
		$packages = $this->work->batch( 'package', $cursor['package_after'] ?? 0, 1 );
		if ( array() === $packages ) {
			$cursor['files_done'] = true;
			return $cursor;
		}
		$package  = $packages[0];
		$path     = $package['data']['path'];
		$absolute = false === strpos( $path, '/' ) ? $this->files->locations()->get( $path )->root() : $this->files->locations()->absolute( $path, $this->files->fs() );
		$stat     = $this->files->fs()->stat( $absolute );
		if ( null === $stat || ! $stat->is_dir() ) {
			$cursor['package_after'] = $package['id'];
			return $cursor;
		}
		if ( empty( $cursor['prune_inventory_done'] ) ) {
			if ( ! isset( $cursor['prune_walk'] ) ) {
				$this->check_members( $cursor );
			}
			$cursor['prune_walk'] = $cursor['prune_walk'] ?? array();
			$row                  = $this->walker( '' )->next( $path, $cursor['prune_walk'], $this->budget );
			if ( null !== $row ) {
				$this->work->put( 'prune_file', $row['data']['path'], $row['data'], $package['id'] );
				$this->work->save( $row['id'], $row['data'], 'done' );
			}
			if ( ! empty( $cursor['prune_walk']['done'] ) ) {
				$cursor['prune_inventory_done'] = true;
				// Every directory row of this package's walk was inserted after its root row.
				$cursor['prune_root'] = $cursor['prune_walk']['directory'];
			}
			return $cursor;
		}
		$rows = $this->work->batch( 'prune_file', $cursor['prune_after'] ?? 0, 1, false, $package['id'] );
		if ( array() === $rows ) {
			$directories = $this->work->batch( 'child', $cursor['prune_dir_before'] ?? 0, 1, true );
			if ( array() !== $directories && $directories[0]['id'] <= (int) ( $cursor['prune_root'] ?? 0 ) ) {
				// Earlier rows belong to other packages and inventories: this package's scan is complete.
				$directories = array();
			}
			if ( array() !== $directories ) {
				$directory = $directories[0];
				$portable  = $directory['data']['path'];
				if ( 'directory' === ( $directory['data']['kind'] ?? '' ) && Packages::of( $portable ) === $package['data']['path'] && null === $this->files->exclusions()->reason( $portable, true ) && null !== $this->work->lookup( 'pruned_dir', $portable ) ) {
					// Only a folder this restore took a file from. A folder that was empty before stays.
					$absolute = $this->files->locations()->absolute( $portable, $this->files->fs() );
					$stat     = $this->files->fs()->stat( $absolute );
					if ( null !== $stat && $stat->is_dir() ) {
						if ( $stat->signature()[3] !== $directory['data']['signature'][3] ) {
							throw new \StageBridge\Files\SourceChanged( 'A package directory changed identity after inventory.' );
						}
						$this->guard->check();
						$this->work->save( $directory['id'], $directory['data'], 'removing_dir' );
						$this->files->fs()->remove_empty_dir( $absolute );
						$this->work->save( $directory['id'], $directory['data'], 'done' );
					}
				}
				$cursor['prune_dir_before'] = $directory['id'];
				return $cursor;
			}
			if ( false !== strpos( $package['data']['path'], '/' ) ) {
				$this->guard->check();
				$this->files->fs()->remove_empty_dir( $this->files->locations()->absolute( $package['data']['path'], $this->files->fs() ) );
			}
			$cursor['package_after'] = $package['id'];
			unset( $cursor['prune_after'], $cursor['prune_walk'], $cursor['prune_inventory_done'], $cursor['prune_dir_before'], $cursor['prune_root'] );
			return $cursor;
		}
		$row    = $rows[0];
		$data   = $row['data'];
		$path   = $data['path'];
		$member = $this->work->lookup( 'member', $path );
		if ( null === $member && 'done' !== $row['status'] ) {
			if ( Packages::of( $path ) !== $package['data']['path'] || null !== $this->files->exclusions()->reason( $path, false ) ) {
				throw new UnsafePath( 'A prune candidate changed package or exclusion.' );
			}
			$file = $this->files->locations()->absolute( $path, $this->files->fs() );
			$now  = $this->files->fs()->stat( $file );
			if ( null === $now ) {
				\StageBridge\Storage\Packs\Format::check( 'deleting' === $row['status'] );
			} else {
				$later = $now->is_file() && $now->signature() === $data['signature'] ? $this->came_later( $manifest, $cursor, $path, $now ) : false;
				if ( null === $later ) {
					return $cursor; // More of the file is compared in the next step.
				}
				unset( $cursor['prune_compared'] );
				$again = $later ? $this->files->fs()->stat( $file ) : null;
				if ( null === $again || $again->signature() !== $now->signature() ) {
					// It was there before, has no copy in the safety backup, or changed meanwhile: it stays.
					$this->work->put( 'kept_file', $path, array( 'path' => $path ) );
					$cursor['kept_files']  = (int) ( $cursor['kept_files'] ?? 0 ) + 1;
					$cursor['prune_after'] = $row['id'];
					return $cursor;
				}
				$this->guard->check();
				$folders = array();
				$folder  = dirname( $path );
				while ( 0 === strpos( $folder, $package['data']['path'] . '/' ) ) {
					$folders[ $folder ] = array();
					$folder             = dirname( $folder );
				}
				// Before the file goes: a request that dies after it still finds its folders.
				$this->work->put_many( 'pruned_dir', 0, $folders );
				$this->work->save( $row['id'], $data, 'deleting' );
				$this->guard->check();
				$this->files->fs()->delete( $file );
				\StageBridge\Storage\Packs\Format::check( null === $this->files->fs()->stat( $file ) );
			}
			$this->work->save( $row['id'], $data, 'done' );
			$cursor['removed'] = (int) ( $cursor['removed'] ?? 0 ) + 1;
		}
		$cursor['prune_after'] = $row['id'];
		return $cursor;
	}

	/**
	 * Whether a file the backup does not hold may be removed: it arrived or changed after the backup listed its
	 * folder, and the safety backup of this restore holds the same bytes, compared here. A backup can also miss a
	 * file that was there, because its folder was away or could not be read, or because a filter left it out. Such a
	 * file stays, and so does one the backup names as left out, also when it changed since.
	 *
	 * @param array<string,mixed>         $manifest Restore point manifest.
	 * @param array<string,mixed>         $cursor   Worker state, updated.
	 * @param string                      $path     Portable path.
	 * @param \StageBridge\Files\FileStat $stat     Current metadata.
	 * @return bool|null Null when the comparison goes on in the next step.
	 * @throws Packed\DatabaseUnavailable When the safety backup cannot be read now; the request is retried.
	 */
	private function came_later( array $manifest, array &$cursor, string $path, \StageBridge\Files\FileStat $stat ): ?bool {
		if ( Packed\LeftOutFiles::names( (array) ( $manifest['left_out_files'] ?? array() ), $path ) || self::there_before( $manifest, $path, $stat ) || empty( $cursor['safety_stage']['usable'] ) ) {
			return false;
		}
		$safety = $this->work->find( 'safety_file', $path );
		$copy   = null === $safety ? array() : $safety['data'];
		if ( array() === $copy || $stat->signature() !== array( $copy['size'], $copy['mtime'], $copy['ctime'], $copy['inode'] ) ) {
			return false;
		}
		$fs   = $this->files->fs();
		$file = $this->files->locations()->absolute( $path, $fs );
		try {
			$this->points->manifest( (int) $cursor['safety_stage']['point'] );
			$held   = $this->points->packed()->resolve(
				array(
					'id'     => \StageBridge\Storage\Packs\Format::restore_id( 1, $copy['sha256'] ),
					'pack'   => (string) ( $copy['pack'] ?? '' ),
					'sha256' => $copy['sha256'],
					'size'   => $copy['size'],
				),
				1
			);
			$offset = (int) ( $cursor['prune_compared'] ?? 0 );
			$worked = false;
			while ( $offset < $copy['size'] ) {
				if ( $worked && $this->budget->exhausted() ) {
					$cursor['prune_compared'] = $offset;
					return null;
				}
				$take = min( \StageBridge\Storage\Packs\Format::PACK_CONTENT_BLOCK_BYTES, $copy['size'] - $offset );
				if ( $fs->read( $file, $offset, $take ) !== $this->points->packed()->range( $held, $offset, $take ) ) {
					return false;
				}
				$offset += $take;
				$worked  = true;
				$this->budget->charge( $take );
			}
			return true;
		} catch ( Packed\DatabaseUnavailable $e ) {
			throw $e;
		} catch ( CorruptRecoveryCopy $e ) {
			// No readable copy: the file stays.
			return false;
		} finally {
			$this->points->packed()->bind_point( (int) ( $this->job->scope['restore_point'] ?? 0 ) );
		}
	}

	/**
	 * Whether a file has not changed since before the backup listed its location. A server that reports no
	 * change time proves nothing, so there it counts as there before.
	 *
	 * @param array<string,mixed>         $manifest Restore point manifest.
	 * @param string                      $path     Portable path.
	 * @param \StageBridge\Files\FileStat $stat     Current metadata.
	 */
	private static function there_before( array $manifest, string $path, \StageBridge\Files\FileStat $stat ): bool {
		$listed_at = (int) ( $manifest['listed_at'][ explode( '/', $path )[0] ] ?? $manifest['created_at'] ?? 0 );
		$changed   = $stat->signature()[2];
		return $listed_at <= 0 || $changed <= 0 || $changed < $listed_at;
	}

	/**
	 * What the person reads about files that were kept, naming the first ones.
	 *
	 * @param int      $count Files kept.
	 * @param string[] $names Their paths, or the first of them.
	 */
	private static function kept_files_message( int $count, array $names ): string {
		$list = implode( ', ', array_slice( $names, 0, self::KEPT_NAMES ) );
		if ( $count > self::KEPT_NAMES ) {
			/* translators: 1: file names, 2: number of further files. */
			$list = sprintf( _n( '%1$s and %2$d more', '%1$s and %2$d more', $count - self::KEPT_NAMES, 'stagebridge' ), $list, $count - self::KEPT_NAMES );
		}
		/* translators: 1: number of files, 2: file names. */
		return sprintf( _n( '%1$d file that is not in the backup was kept, because StageBridge could not be sure that it was added after the backup or that it has a safe copy of it. It may belong to a newer version of the plugin or theme. Check it, and delete it if you do not need it: %2$s', '%1$d files that are not in the backup were kept, because StageBridge could not be sure that they were added after the backup or that it has a safe copy of them. They may belong to a newer version of the plugin or theme. Check them, and delete those you do not need: %2$s', $count, 'stagebridge' ), $count, $list );
	}

	/**
	 * Rebuild one chunk of one table in its working table.
	 *
	 * @param int                  $id        Restore point.
	 * @param array<string, mixed> $cursor    Cursor.
	 * @param string               $operation Operation ID of the restore.
	 * @return array<string, mixed>
	 * @throws CorruptRecoveryCopy When the bounded operation cannot continue safely.
	 * @throws DatabaseFailure When the rows cannot be written.
	 */
	private function database_unit( int $id, array $cursor, string $operation ): array {
		if ( ! in_array( RestorePoints::DATABASE, $cursor['parts'], true ) ) {
			$cursor['tables_done'] = true;
			return $cursor;
		}
		$manifest = $this->points->manifest( $id );
		if ( isset( $cursor['large_value'] ) ) {
			return $this->large_unit( $cursor, $manifest['prefix'] );
		}
		$cursor['database_iterator'] = $cursor['database_iterator'] ?? array();
		$before                      = $cursor['database_iterator'];
		$entry                       = $this->points->iterator( $manifest, 'catalogue' )->next( $manifest['catalogue'], $cursor['database_iterator'] );
		if ( null === $entry ) {
			$cursor['tables_done'] = true;
			return $cursor;
		}
		$table = $entry['table'];
		if ( ! $this->database->owns( $table ) ) {
			throw new CorruptRecoveryCopy( 'The catalogue contains another site table.' );
		}
		list( $shadow ) = $this->database->working_names( $table );
		if ( 'table' === $entry['type'] ) {
			$this->guard->check();
			$this->work->put( 'shadow', $table, array( 'table' => $table ) );
			$this->database->create_from( $entry['create'], $table, $shadow, $this->table_names(), $operation );
			$cursor['database_table_start'] = $before;
			$cursor['database_table']       = $table;
			$cursor['database_chunk']       = 0;
			$cursor['loaded']               = 0;
			// A table that starts again (a resume restarts it) counts its repeated rows afresh.
			unset( $cursor['duplicates'][ $table ], $cursor['unsure_bits'][ $table ] );
			if ( ! isset( $cursor['ci_table'] ) && LocalDatabase::folds_keys( $this->database->definition( $shadow ) ) ) {
				// A table whose text key an old capture could have paged wrongly: named in the note on an old backup.
				$cursor['ci_table'] = $table;
			}
		} else {
			if ( $table !== $cursor['database_table'] || $entry['ordinal'] !== $cursor['database_chunk'] ) {
				throw new CorruptRecoveryCopy( 'The catalogue changed table or chunk order.' );
			}
			if ( ! $this->database->exists( $shadow ) || $this->database->count( $shadow ) !== $cursor['loaded'] ) {
				$cursor['database_iterator'] = $cursor['database_table_start'];
				return $cursor;
			}
			$data  = $this->points->database_chunk( $entry, $manifest['prefix'] );
			$large = 0;
			$rows  = array();
			foreach ( $data['rows'] as $row ) {
				// A value saved as its own entry is inserted empty, then appended in parts.
				foreach ( array_keys( Packed\Chunk::references( (array) $row ) ) as $column ) {
					$row[ $column ] = '';
					++$large;
				}
				$rows[] = $row;
			}
			if ( (int) ( $entry['large'] ?? 0 ) !== $large ) {
				throw new CorruptRecoveryCopy( 'A database chunk does not hold the value references its catalogue entry counts.' );
			}
			// A backup made by an older version can hold one primary key twice in a chunk (the
			// capture paged in another order than it compared). The later copy was read later, so
			// it wins: earlier rows with the same key are dropped here, and a repeat across chunks
			// or on another unique key is merged by the INSERT itself.
			$definition = $this->database->definition( $shadow );
			if ( array() !== $definition['kinds']->bits() ) {
				$unsure = 0;
				$proof  = (string) ( $cursor['old_bits'] ?? '' );
				$rows   = OldBits::read( $definition['kinds'], $rows, (string) ( $manifest['versions']['mysql'] ?? '' ), $proof, $unsure );
				if ( '' !== $proof ) {
					$cursor['old_bits'] = $proof;
				}
				if ( $unsure > 0 ) {
					$cursor['unsure_bits'][ $table ] = (int) ( $cursor['unsure_bits'][ $table ] ?? 0 ) + $unsure;
				}
			}
			$distinct = $this->database->distinct_rows( $definition, $rows );
			$guard    = $this->guard;
			try {
				$merged = $this->database->insert_batches(
					$shadow,
					$distinct,
					self::INSERT_ROWS,
					(int) $cursor['loaded'],
					static function () use ( $guard ): void {
						$guard->check();
					},
					$definition['kinds']
				);
			} catch ( DatabaseFailure $failure ) {
				// Name the real table beside its working copy for administrators.
				throw $failure->with_detail( str_replace( 'Table ' . $shadow . ' ', 'Table ' . $table . ' (shadow ' . $shadow . ') ', $failure->detail() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical detail, cleaned of values and escaped by its consumer.
			}
			$resolved = count( $rows ) - count( $distinct ) + $merged;
			if ( $resolved > 0 ) {
				$cursor['duplicates']           = (array) ( $cursor['duplicates'] ?? array() );
				$cursor['duplicates'][ $table ] = (int) ( $cursor['duplicates'][ $table ] ?? 0 ) + $resolved;
			}
			// Rows the working table really holds: the resume check compares it with the table's count.
			$cursor['loaded'] += count( $distinct ) - $merged;
			++$cursor['database_chunk'];
			if ( $large > 0 ) {
				$cursor['large_value'] = array(
					'entry' => $entry,
					'index' => 0,
					'state' => array(),
					'carry' => '',
				);
			}
		}
		return $cursor;
	}

	/**
	 * Whether a restore point was made by a StageBridge older than the capture fix.
	 *
	 * The manifest records the plugin list with versions, and from this version a stagebridge entry.
	 * A point that names no StageBridge version counts as old.
	 *
	 * @param array<string,mixed> $manifest Restore point root.
	 */
	public static function made_before_fix( array $manifest ): bool {
		$versions = (array) ( $manifest['versions'] ?? array() );
		$version  = (string) ( $versions['stagebridge'] ?? '' );
		if ( '' === $version ) {
			foreach ( (array) ( $versions['plugins'] ?? array() ) as $file => $number ) {
				if ( 'stagebridge.php' === basename( (string) $file ) ) {
					$version = (string) $number;
				}
			}
		}
		return '' === $version || version_compare( $version, self::FIXED_IN, '<' );
	}

	/**
	 * The value references of a chunk, in row and column order, with each row's key.
	 *
	 * @param array<string,mixed> $data Authenticated chunk.
	 * @return list<array{row:array<string,mixed>,column:string,ref:array<string,mixed>}>
	 * @throws CorruptRecoveryCopy When a reference is malformed.
	 */
	private static function references( array $data ): array {
		$out = array();
		foreach ( $data['rows'] as $row ) {
			foreach ( Packed\Chunk::references( (array) $row ) as $column => $ref ) {
				$valid = is_string( $ref['pack'] ?? null ) && is_string( $ref['id'] ?? null ) && is_string( $ref['sha256'] ?? null ) && is_int( $ref['size'] ?? null ) && $ref['size'] > 0 && is_string( $ref['md5'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $ref['md5'] );
				if ( ! $valid ) {
					throw new CorruptRecoveryCopy( 'A database value reference is malformed.' );
				}
				$out[] = array(
					'row'    => (array) $row,
					'column' => $column,
					'ref'    => $ref,
				);
			}
		}
		return $out;
	}

	/**
	 * Check the big values of a chunk before anything changes: each entry exists and the server can hold it.
	 *
	 * Like a kept file, a value's bytes are verified while they are restored,
	 * before the tables are swapped.
	 *
	 * @param array<string,mixed> $entry Catalogue chunk.
	 * @param array<string,mixed> $data  Authenticated chunk.
	 * @throws CorruptRecoveryCopy When a value is missing or its reference is malformed. A value the server cannot hold (max_allowed_packet) is refused with a DatabaseFailure.
	 */
	private function verify_large( array $entry, array $data ): int {
		$bytes = 0;
		$refs  = self::references( $data );
		if ( count( $refs ) !== (int) ( $entry['large'] ?? 0 ) ) {
			throw new CorruptRecoveryCopy( 'A database chunk does not hold the value references its catalogue entry counts.' );
		}
		foreach ( $refs as $found ) {
			$this->refuse_over_packet( $entry['table'], $found['ref']['size'] );
			$this->points->packed()->resolve( $found['ref'], 1 );
			$bytes += $found['ref']['size'];
		}
		return $bytes;
	}

	/**
	 * Refuse a value the server cannot build: CONCAT results are limited by max_allowed_packet.
	 *
	 * @param string $table Table.
	 * @param int    $size  Value length.
	 * @throws DatabaseFailure When the value is larger than the server accepts.
	 */
	private function refuse_over_packet( string $table, int $size ): void {
		$packet = $this->database->packet();
		if ( $size > $packet ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report, escaped by its consumer.
			throw new DatabaseFailure(
				sprintf(
					/* translators: 1: table name, 2: size such as "5 MB", 3: size such as "4 MB". */
					__( 'A row of the table %1$s holds a value of %2$s, but the database server accepts at most %3$s in one value (max_allowed_packet). Ask your host to raise max_allowed_packet, then restore again.', 'stagebridge' ),
					$table,
					size_format( $size ),
					size_format( $packet )
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Append one block or more of the current big value to its row in the working table.
	 *
	 * The row was inserted with the value empty. Each verified block of the
	 * value's entry is appended in statements of at most append_bytes(), sized
	 * from max_allowed_packet, cut only between characters, and the few bytes
	 * of a character split by a block boundary are carried to the next block.
	 * The value's stored length, read once per request, says how much is
	 * already there: a request that died after appending one block or several
	 * before its cursor was saved resumes by skipping what is stored, without
	 * repeating or losing a byte. Once the entry's digest verified, the stored
	 * length and MD5 must match the reference, before the tables are ever
	 * swapped.
	 *
	 * @param array<string,mixed> $cursor Cursor.
	 * @param string              $prefix Source prefix of the point.
	 * @return array<string,mixed>
	 * @throws DatabaseFailure When the value cannot be written or does not read back. A damaged entry stops it with a CorruptRecoveryCopy.
	 */
	private function large_unit( array $cursor, string $prefix ): array {
		$large          = $cursor['large_value'];
		$entry          = $large['entry'];
		list( $shadow ) = $this->database->working_names( $entry['table'] );
		$definition     = $this->database->definition( $shadow );
		// The rows the chunk really inserted: an earlier copy of a repeated key was dropped with its references.
		$data         = $this->points->database_chunk( $entry, $prefix );
		$data['rows'] = $this->database->distinct_rows( $definition, $data['rows'] );
		$refs         = self::references( $data );
		if ( $large['index'] >= count( $refs ) ) {
			unset( $cursor['large_value'] );
			return $cursor;
		}
		$found  = $refs[ $large['index'] ];
		$ref    = $found['ref'];
		$key    = LocalDatabase::row_key( $definition, $found['row'] );
		$column = $found['column'];
		$cut    = $this->database->cut( $entry['table'], $definition, $column );
		$this->refuse_over_packet( $entry['table'], $ref['size'] );
		$resolved = $this->points->packed()->resolve( $ref, 1 );
		$state    = $large['state'];
		$offset   = (int) ( $state['hash']['offset'] ?? 0 );
		$carry    = (string) hex2bin( $large['carry'] );
		$size     = $ref['size'];
		$step     = $this->database->append_bytes();
		// One length read per request. The cursor is saved only when this unit returns, so blocks a
		// dead request already appended are found here and skipped, never appended twice.
		$stored = $this->database->value_length( $shadow, $definition, $key, $column );
		if ( null === $stored || $stored < $offset - strlen( $carry ) ) {
			throw new DatabaseFailure( __( 'A large value in a working table does not match the restore progress, so the restore stopped before the tables were swapped.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report, escaped by its consumer.
		}
		$done                           = $this->points->packed()->consume(
			$resolved,
			$state,
			$this->budget,
			function ( string $bytes ) use ( $shadow, $definition, $key, $column, $cut, $size, $step, &$offset, &$carry, &$stored ): void {
				$data   = $carry . $bytes;
				$start  = $offset - strlen( $carry );
				$final  = $offset + strlen( $bytes ) === $size;
				$limit  = $final ? strlen( $data ) : self::complete( $data, $cut );
				$at     = max( 0, $stored - $start );
				$carry  = substr( $data, $limit );
				$offset = $offset + strlen( $bytes );
				// Already stored up to or past this block's end: append nothing. The entry's digest
				// and the final length and MD5 still prove the whole value.
				while ( $at < $limit ) {
					$end = self::boundary( $data, min( $limit, $at + $step ), $cut );
					\StageBridge\Storage\Packs\Format::check( $end > $at );
					$this->guard->check();
					$this->database->append_value( $shadow, $definition, $key, $column, substr( $data, $at, $end - $at ) );
					$at     = $end;
					$stored = $start + $at;
				}
			}
		);
		$cursor['large_value']['state'] = $state;
		$cursor['large_value']['carry'] = bin2hex( $carry );
		if ( ! $done ) {
			return $cursor;
		}
		$now = $this->database->value_state( $shadow, $definition, $key, $column );
		if ( '' !== $carry || null === $now || $now['length'] !== $size || $now['md5'] !== $ref['md5'] ) {
			throw new DatabaseFailure( __( 'A restored large value does not match its saved copy, so the restore stopped before the tables were swapped.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report, escaped by its consumer.
		}
		$cursor['large_value'] = array(
			'entry' => $entry,
			'index' => $large['index'] + 1,
			'state' => array(),
			'carry' => '',
		);
		return $cursor;
	}

	/**
	 * Length of the bytes without a last character the next block completes.
	 *
	 * @param string $bytes Bytes of a block, with the carry before it.
	 * @param string $cut   "bytes" or "utf8" (see LocalDatabase::cut()).
	 */
	private static function complete( string $bytes, string $cut ): int {
		$length = strlen( $bytes );
		if ( 'utf8' !== $cut || 0 === $length ) {
			return $length;
		}
		$start = $length - 1;
		while ( $start > 0 && $length - $start < 4 && 0x80 === ( ord( $bytes[ $start ] ) & 0xC0 ) ) {
			--$start;
		}
		$lead  = ord( $bytes[ $start ] );
		$width = $lead >= 0xF0 ? 4 : ( $lead >= 0xE0 ? 3 : ( $lead >= 0xC0 ? 2 : 1 ) );
		return $start + $width <= $length ? $length : $start;
	}

	/**
	 * The last position at or before a limit where the bytes may be cut.
	 *
	 * @param string $bytes Bytes.
	 * @param int    $limit Highest position.
	 * @param string $cut   "bytes" or "utf8" (see LocalDatabase::cut()).
	 */
	private static function boundary( string $bytes, int $limit, string $cut ): int {
		if ( 'utf8' !== $cut ) {
			return $limit;
		}
		$at     = $limit;
		$length = strlen( $bytes );
		// Never before a UTF-8 continuation byte; a character is at most four bytes.
		while ( $at > 0 && $at < $length && $limit - $at < 4 && 0x80 === ( ord( $bytes[ $at ] ) & 0xC0 ) ) {
			--$at;
		}
		return $at;
	}

	/**
	 * Keep the rows that must never go back in time, then swap every table at once.
	 *
	 * Before anything is renamed, a table outside the restore that points
	 * at a restored table stops it (see refuse_outside_references()).
	 *
	 * @param int                  $id     Restore point.
	 * @param array<string, mixed> $cursor Cursor.
	 * @param int                  $user   User who started the restore, or 0.
	 * @return array{user_id: int, status: string}|null What happened to that user's account, when it was kept.
	 */
	private function swap( int $id, array $cursor, int $user ): ?array {
		$tables  = $this->table_names();
		$db      = $this->database;
		$prefix  = $db->prefix();
		$renames = array();
		$pending = false;
		$kept    = null;
		$probe   = '';
		foreach ( $tables as $table ) {
			$shadow = $db->working_names( $table )[0];
			if ( $db->exists( $shadow ) ) {
				$pending = true;
				$probe   = $shadow;
			}
		}

		if ( $pending && empty( $cursor['swapped'] ) ) {
			// A plugin may have added such a table while the database was rebuilt.
			$this->guard->check();
			$db->drop_leftover_copies( $tables );
			$this->refuse_outside_references( $tables );
			$this->guard->check();
			$this->points->triggers( $db )->note( $tables, $probe );
			if ( in_array( $prefix . 'options', $tables, true ) && $db->exists( $prefix . 'options' ) ) {
				list( $shadow ) = $db->working_names( $prefix . 'options' );
				$this->guard->check();
				// Keys of plugins by name: the site keeps its own, and a key only the backup holds does not come back.
				$keys = array_merge( $db->key_options( $prefix . 'options' ), $db->key_options( $shadow ) );
				$db->keep_rows( $prefix . 'options', $shadow, 'option_name', self::kept_options( $this->points->manifest( $id ), $keys ), 'stagebridge_', array( 'option_name', 'option_value', 'autoload' ) );
			}
			if ( in_array( $prefix . 'usermeta', $tables, true ) && $db->exists( $prefix . 'usermeta' ) ) {
				list( $shadow ) = $db->working_names( $prefix . 'usermeta' );
				$this->guard->check();
				$db->keep_rows( $prefix . 'usermeta', $shadow, 'meta_key', array( 'session_tokens' ), '', array( 'user_id', 'meta_key', 'meta_value' ) );
			}
			$kept = $this->keep_user( $tables, $user );

			foreach ( $tables as $table ) {
				list( $shadow, $old ) = $db->working_names( $table );
				if ( $db->exists( $table ) ) {
					if ( $db->exists( $old ) && $db->exists( $shadow ) ) {
						// Left by a restore that stopped after its swap, and in the way of this one. Its triggers are in the note.
						$this->guard->check();
						$db->drop_working( $old );
					}
					$renames[ $table ] = $old;
				}
				$renames[ $shadow ] = $table;
			}
			$this->guard->check();
			$db->rename( $renames );
		}
		// What WordPress remembers is from the replaced tables. A lasting object cache would serve it, and a plugin would
		// write it back, until the restore has finished, or for good when it stops before that. Also when an earlier
		// request died right after the swap.
		wp_cache_flush();

		// The retired tables still carry the site's triggers, and dropping them removes those.
		$this->points->triggers( $db )->put_back( array( $this->guard, 'check' ) );
		return $kept;
	}

	/**
	 * Drop the tables the swap moved aside, and their backup when it holds nothing the safety backup lacks.
	 *
	 * @param array<string, mixed> $changes What was found.
	 * @throws \StageBridge\Storage\Packs\RowChanged When another writer changed the job; the request ends busy.
	 * @throws \StageBridge\Storage\Packs\WriterBusy When another writer keeps the storage; the request ends busy.
	 */
	private function drop_replaced( array $changes ): void {
		if ( ! empty( $changes['point'] ) && empty( $changes['failed'] ) && empty( $changes['tables'] ) ) {
			try {
				$this->points->delete_unless_held( (int) $changes['point'] );
			} catch ( \StageBridge\Storage\Packs\RowChanged | \StageBridge\Storage\Packs\WriterBusy $e ) {
				throw $e;
			} catch ( \RuntimeException $e ) {
				// One full backup too many is no reason to stop a restore that is done. The limit of full backups removes it.
				unset( $e );
			}
		}
		foreach ( $this->table_names() as $table ) {
			$this->guard->check();
			$this->database->drop_working( $this->database->working_names( $table )[1] );
		}
	}

	/**
	 * Compare the replaced tables with the safety backup as they are, before a backup of them is made.
	 *
	 * Nearly always nothing was saved meanwhile, and then no backup is needed. Only a look that read every table to
	 * its end and found nothing says so. Anything else, a read without an answer too, leads to the backup.
	 *
	 * @param Job                  $job    Full restore job.
	 * @param array<string, mixed> $state  State of this step.
	 * @param int                  $safety Job of the safety backup.
	 * @param LocalDatabase        $view   The replaced tables.
	 * @return array<string, mixed> The state, with looked once it is through, and done when nothing was saved.
	 * @throws \StageBridge\Storage\Packs\RowChanged When another writer changed the job; the request ends busy.
	 * @throws \StageBridge\Storage\Packs\WriterBusy When another writer keeps the storage; the request ends busy.
	 * @throws \StageBridge\Kernel\IncompleteWork When the request has no time left.
	 */
	private function look( Job $job, array $state, int $safety, LocalDatabase $view ): array {
		try {
			$before = $this->points->for_job( $safety );
			if ( null === $before ) {
				return array( 'looked' => true );
			}
			$changes = new RestoreChanges( $this->points, $this->database->prefix(), (int) ( $job->scope['user'] ?? 0 ) );
			$look    = $changes->compare( (int) $before['id'], (array) ( $state['look'] ?? array() ), $this->budget, $view, \StageBridge\Deploy\RequestBudget::kernel()->memory_bytes() );
		} catch ( \StageBridge\Storage\Packs\RowChanged | \StageBridge\Storage\Packs\WriterBusy | \StageBridge\Kernel\IncompleteWork $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			// Not sure is not the same: the backup is made.
			return array( 'looked' => true );
		}
		if ( empty( $look['done'] ) ) {
			return array( 'look' => $look );
		}
		return array( 'looked' => true ) + ( array() === $look['tables'] ? array( 'done' => true ) : array() );
	}

	/**
	 * Note that a request begins to look, before it does.
	 *
	 * A host that ends a request in the middle of a step leaves no word of it. Without this note the same step would
	 * be begun for ever. A look that got further is saved without the note, so only one place is counted.
	 *
	 * @param array<string, mixed> $cursor Cursor.
	 * @param array<string, mixed> $state  State of this step.
	 * @return bool Whether to look. False once CHANGES_ATTEMPTS requests began at this place and none got further.
	 */
	private function begin_look( array $cursor, array &$state ): bool {
		$begun = (int) ( $state['begun'] ?? 0 );
		if ( $begun >= self::CHANGES_ATTEMPTS ) {
			return false;
		}
		$state['begun']    = $begun + 1;
		$cursor['changes'] = $state;
		$this->save_cursor( $cursor );
		return true;
	}

	/**
	 * Look whether the site saved something after its safety backup had read it, before its tables were replaced.
	 *
	 * The replaced tables are the site at the moment of the exchange, and nothing writes to them any more. When they
	 * are not surely the same as the safety backup (look()), they are read into a full backup of their own, which
	 * stores nothing twice, and that is compared with the safety backup. It stays when it holds something the safety
	 * backup lacks, and goes when it does not.
	 *
	 * The site is restored already, so a problem here never stops the restore: the result says it was not checked.
	 *
	 * @param Job                  $job    Full restore job.
	 * @param array<string, mixed> $cursor Cursor.
	 * @return array<string, mixed> Cursor, with changes.done once there is nothing more to do.
	 * @throws \StageBridge\Storage\Packs\RowChanged When another writer changed the job; the request ends busy.
	 * @throws \StageBridge\Storage\Packs\WriterBusy When another writer keeps the storage; the request ends busy.
	 * @throws \StageBridge\Kernel\IncompleteWork When the request has no time left.
	 * @throws CorruptRecoveryCopy Never: caught here, so that the result says it.
	 */
	private function changes_unit( Job $job, array $cursor ): array {
		$state  = (array) ( $cursor['changes'] ?? array() );
		$safety = (int) ( $cursor['safety_job'] ?? 0 );
		if ( null === $this->replaced || $safety < 1 || array() === $this->table_names() ) {
			$cursor['changes'] = array( 'done' => true ) + $state;
			return $cursor;
		}
		try {
			if ( ! isset( $state['point'] ) ) {
				$first = null === $this->view;
				if ( $first ) {
					// Asked once a request: nobody else renames or drops these tables.
					$this->view = $this->database->replaced( $this->table_names() );
				}
				$view = $this->view;
				if ( array() === $view->tables() ) {
					$state['done'] = true;
				} elseif ( empty( $state['looked'] ) && $first && ! $this->begin_look( $cursor, $state ) ) {
					$state = array( 'looked' => true );
				} elseif ( empty( $state['looked'] ) ) {
					$state                     = $this->look( $job, $state, $safety, $view );
					$at                        = array_search( $state['look']['b']['table'] ?? '', $view->tables(), true );
					$cursor['changes_percent'] = max( (int) ( $cursor['changes_percent'] ?? 0 ), intdiv( 50 * (int) $at, count( $view->tables() ) ) );
				} else {
					$point = ( $this->replaced )( $job, $view );
					// Its own progress moves this step along, as the safety backup's does. The look before it was the first half.
					$cursor['changes_percent'] = 50 + intdiv( (int) ( $job->cursor['changes_percent'] ?? 0 ), 2 );
					if ( $point > 0 ) {
						$state['point'] = $point;
					}
				}
			} else {
				$before  = $this->points->for_job( $safety );
				$changes = new RestoreChanges( $this->points, $this->database->prefix(), (int) ( $job->scope['user'] ?? 0 ) );
				if ( null === $before ) {
					throw new CorruptRecoveryCopy( 'The backup made just before the restore is gone.' );
				}
				$state = $changes->compare( (int) $before['id'], $state, $this->budget );
			}
			unset( $state['attempts'] );
		} catch ( \StageBridge\Storage\Packs\RowChanged | \StageBridge\Storage\Packs\WriterBusy | \StageBridge\Kernel\IncompleteWork $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			$state['attempts'] = (int) ( $state['attempts'] ?? 0 ) + 1;
			$state['detail']   = FailureDetails::clean( $e->getMessage() . ( $e instanceof DatabaseFailure && '' !== $e->detail() ? ' ' . $e->detail() : '' ) );
			if ( $state['attempts'] >= self::CHANGES_ATTEMPTS ) {
				$state['failed'] = true;
				$state['done']   = true;
			} else {
				// The next request tries again.
				$cursor['changes'] = $state;
				$this->save_cursor( $cursor );
				throw new \StageBridge\Kernel\IncompleteWork( 'changes' );
			}
		} finally {
			$this->points->packed()->bind_point( (int) ( $job->scope['restore_point'] ?? 0 ) );
		}
		$cursor['changes'] = $state;
		return $cursor;
	}

	/**
	 * Give the restored tables back the foreign key names of the restore
	 * point, which the retired tables held until they were dropped.
	 *
	 * The data is in place by now, so a rename that fails, for example on a
	 * lock, is tried again in later requests (RecoveryService ends the
	 * request after a failed try and waits KEY_RETRY_SECONDS). After
	 * KEY_ATTEMPTS tries the restore finishes with a warning.
	 *
	 * @param int                  $id        Restore point.
	 * @param array<string, mixed> $cursor    Cursor.
	 * @param string               $operation Operation ID of the restore.
	 * @return array<string, mixed>
	 */
	private function constraints_unit( int $id, array $cursor, string $operation ): array {
		$db = $this->database;
		try {
			$this->points->manifest( $id );
			$definitions = $this->work->batch( 'table', $cursor['constraint_after'] ?? 0, 1 );
			if ( array() === $definitions ) {
				$cursor['keys_done'] = true;
				return $cursor; }
			foreach ( $definitions as $definition ) {
				$table  = $definition['data']['table'];
				$create = $definition['data']['create'];
				if ( ( false !== strpos( $create, ' FOREIGN KEY ' ) || array() !== CheckRules::of( $create ) ) && $db->exists( $table ) ) {
					$this->guard->check();
					$db->restore_constraints( $create, $table, $operation );
				}
			}
		} catch ( \RuntimeException $e ) {
			$cursor['key_attempts'] = (int) ( $cursor['key_attempts'] ?? 0 ) + 1;
			$cursor['key_failed']   = true;
			$cursor['key_detail']   = FailureDetails::clean( $e->getMessage() . ( $e instanceof DatabaseFailure && '' !== $e->detail() ? ' ' . $e->detail() : '' ) );
			if ( $cursor['key_attempts'] >= self::KEY_ATTEMPTS ) {
				// The restored data is in place and the keys work under their working names: finish, with a warning.
				$cursor['keys_done']    = true;
				$cursor['keys_warning'] = true;
			}
			return $cursor;
		}
		$cursor['constraint_after'] = $definition['id'];
		unset( $cursor['key_attempts'] );
		return $cursor;
	}

	/**
	 * Stop before the swap when a table the restore does not replace points
	 * at one it does: the server would move that key to the retired table,
	 * which is then dropped, so every new row of that table would fail.
	 *
	 * @param string[] $tables Tables the restore replaces.
	 * @throws DatabaseFailure When the bounded operation cannot continue safely.
	 */
	private function refuse_outside_references( array $tables ): void {
		$outside = $this->database->outside_references( $tables );
		if ( array() !== $outside ) {
			/* translators: %s: comma separated table names. */
			throw new DatabaseFailure( sprintf( __( 'The database was not restored because these tables point at tables the restore would replace: %s. A plugin installed after this full backup probably added them. Remove that plugin and its tables, or use a newer full backup.', 'stagebridge' ), implode( ', ', $outside ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Keep the account of the person running the restore exactly as it is
	 * live: their users row and every one of their usermeta rows, so they
	 * come out of the restore still logged in with the same password, role
	 * and capabilities. The live row wins even when the same ID belongs to
	 * someone else in the restore point. That is reported.
	 *
	 * @param string[] $tables Tables being restored.
	 * @param int      $user   User ID, or 0 for none.
	 * @return array{user_id: int, status: string}|null
	 * @throws \RuntimeException When the rows cannot be kept.
	 */
	private function keep_user( array $tables, int $user ): ?array {
		$db     = $this->database;
		$prefix = $db->prefix();
		$users  = $prefix . 'users';
		$meta   = $prefix . 'usermeta';
		if ( $user <= 0 ) {
			return null;
		}
		$restore_users = in_array( $users, $tables, true ) && $db->exists( $users );
		$restore_meta  = in_array( $meta, $tables, true ) && $db->exists( $meta );
		if ( ! $restore_users && ! $restore_meta ) {
			return null;
		}

		$status = 'same';
		if ( $restore_users ) {
			list( $shadow ) = $db->working_names( $users );
			$live_login     = $db->cell( $users, 'user_login', 'ID', (string) $user );
			$point_login    = $db->cell( $shadow, 'user_login', 'ID', (string) $user );
			if ( null === $point_login ) {
				$status = 'not_in_restore_point';
			} elseif ( $point_login !== $live_login ) {
				$status = 'different_person';
			}
			$columns = array_values( array_intersect( $db->columns( $users ), $db->columns( $shadow ) ) );
			$this->guard->check();
			$db->keep_rows( $users, $shadow, 'ID', array( (string) $user ), '', $columns );
		}
		if ( $restore_meta ) {
			list( $shadow ) = $db->working_names( $meta );
			$this->guard->check();
			$db->keep_rows( $meta, $shadow, 'user_id', array( (string) $user ), '', array( 'user_id', 'meta_key', 'meta_value' ) );
		}
		return array(
			'user_id' => $user,
			'status'  => $status,
		);
	}
}
