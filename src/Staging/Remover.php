<?php
/**
 * The local staging removal job.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Answer;
use StageBridge\Database\Schema;
use StageBridge\Database\SureOption;
use StageBridge\Files\UnsafePath;
use StageBridge\Staging\Database\DatabaseDetector;
use StageBridge\Staging\Database\DbError;
use StageBridge\Staging\Database\MadeTables;
use StageBridge\Staging\Database\SchemaGuard;
use StageBridge\Staging\Database\StagingDb;
use StageBridge\Files\WpFilesystem;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Recovery\DatabaseFailure;
use StageBridge\WordPress\AdapterRuntimeClient;
use StageBridge\WordPress\AdapterRuntimeController;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes a staging site: its folder, its tables, then the pair.
 *
 * First, once and best effort, staging hears that it is about to be removed: the adapter runtime
 * fires stagebridge_staging_before_removal there, so a plugin can let go of what it holds outside
 * staging, such as a site on a licence. That call never blocks or fails the removal. Then live's
 * stagebridge_staging_removal_notes filter may add a sentence for the finish message, from
 * staging's options, which are read before they are dropped.
 *
 * The folder is only emptied when its marker names this pair, symlinks are
 * unlinked and never followed, and a folder that existed before
 * provisioning is kept. The clean up of an unfinished creation leaves a folder
 * that is another site's now, and goes on. Only tables carrying the staging prefix are dropped,
 * never one that could be live's, another staging site's or another
 * install's under a longer prefix; the database itself is never dropped. The
 * pair goes last, so a removal that stops keeps the pair for a person to
 * look at. Every phase can run again.
 *
 * A removal the person started with "Delete the files of this staging site" (scope FORGET)
 * goes without the database, because a normal one stopped as it cannot be reached. It first tries the
 * database once more and stops before anything is deleted when it is back. After that it never opens
 * it, and the finish message names the tables that may still be there. The folder checks are the same.
 */
final class Remover {

	/**
	 * Phases in order.
	 */
	public const PHASES = array( 'prepare', 'files', 'database', 'pair' );

	/**
	 * Job metric holding how the before_removal call to staging went: done, failed, timed_out,
	 * no_pair (no ready staging pair to ask), unreachable (staging's database cannot be reached),
	 * unsafe (the stored database settings may lead to live, so nothing was asked) or skipped (the
	 * removal never reaches a staging database). The files phase then refuses an unreachable or
	 * unsafe database, as before.
	 */
	public const BEFORE_REMOVAL = 'before_removal';

	/**
	 * Job metric: whether this removal found a separate staging database it cannot reach. Only then may a
	 * person choose to go on without it (StagingService::forget()).
	 */
	public const UNREACHABLE = 'database_unreachable';

	/**
	 * Job scope: go on without the staging database.
	 */
	public const FORGET = 'forget_database';

	/**
	 * Job metric: the clean up left the folder alone, because what is there is not the unfinished staging site's.
	 */
	public const LEFT_FOLDER = 'left_folder';

	/**
	 * Most sentences live may add to the finish message, and the longest one.
	 */
	private const MAX_NOTES       = 5;
	private const MAX_NOTE_LENGTH = 300;

	/**
	 * Most kept tables the finish message names.
	 */
	private const MAX_KEPT_NAMED = 10;

	/**
	 * Live site.
	 *
	 * @var LiveEnvironment
	 */
	private $live;

	/**
	 * Live database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Live schema.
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
	 * Credential box.
	 *
	 * @var SecretBox
	 */
	private $box;

	/**
	 * Live pairs.
	 *
	 * @var PairStore
	 */
	private $pairs;

	/**
	 * Folders and table keys of staging sites and unfinished staging jobs.
	 *
	 * @var callable(): list<string>
	 */
	private $busy;

	/**
	 * What a stopped provision can have made in the database: the first and last second it worked, on this
	 * server's clock, and the tables it made and when, null for a job that failed under 2.3.0 or earlier
	 * and did not record them. Null when nothing is known, or its table names went to a later staging site.
	 *
	 * @var callable(int): (array{from: int, until: int, tables: array<string, int>|null}|null)
	 */
	private $record;

	/**
	 * Staging's table that cannot be read though the database answers, or empty.
	 *
	 * @var string
	 */
	private $damaged = '';

	/**
	 * Constructor.
	 *
	 * @param LiveEnvironment $live   Live site.
	 * @param \wpdb           $wpdb   Live database.
	 * @param Schema          $schema Live schema.
	 * @param Clock           $clock  Clock.
	 * @param SecretBox       $box    Credential box.
	 * @param PairStore       $pairs  Live pairs.
	 * @param callable        $busy   Returns the folders and table keys of staging sites and unfinished staging jobs, read when the tables are dropped.
	 * @param callable        $record Returns what a provision job can have made in the database, or null when no table can be told to be its own.
	 * @phpstan-param callable(): list<string> $busy
	 * @phpstan-param callable(int): (array{from: int, until: int, tables: array<string, int>|null}|null) $record
	 */
	public function __construct( LiveEnvironment $live, \wpdb $wpdb, Schema $schema, Clock $clock, SecretBox $box, PairStore $pairs, callable $busy, callable $record ) {
		$this->live   = $live;
		$this->wpdb   = $wpdb;
		$this->schema = $schema;
		$this->clock  = $clock;
		$this->box    = $box;
		$this->pairs  = $pairs;
		$this->busy   = $busy;
		$this->record = $record;
	}

	/**
	 * Work on a running removal until the budget is spent, it fails or it completes.
	 *
	 * @param Job        $job    Job, changed in place.
	 * @param StepBudget $budget Budget of this request.
	 * @throws StagingFailure When the staging site cannot be removed safely.
	 */
	public function run( Job $job, StepBudget $budget ): void {
		$target = StagingTarget::from_array( (array) ( $job->scope['target'] ?? array() ), $this->box );

		while ( ! $budget->exhausted() ) {
			switch ( $job->phase ) {
				case 'prepare':
					$done = $this->prepare( $job, $target, $budget );
					break;
				case 'files':
					$done = $this->files( $job, $target, $budget );
					break;
				case 'database':
					$done = $this->database( $job, $target, $budget );
					break;
				case 'pair':
					$done = $this->pair( $job, $target, $budget );
					break;
				default:
					throw new StagingFailure( __( 'The removal job is in an unknown state.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
			if ( ! $done ) {
				continue;
			}

			$next = array_search( $job->phase, self::PHASES, true );
			if ( false === $next || ! isset( self::PHASES[ $next + 1 ] ) ) {
				if ( empty( $job->metrics[ self::LEFT_FOLDER ] ) ) {
					// Where staging was is kept, so Create staging opens with it filled in.
					StagingLocation::remember( $target );
				}
				$job->status      = JobStatus::COMPLETED;
				$job->phase       = 'done';
				$job->finished_at = (int) $this->clock->now();
				return;
			}
			$job->phase  = self::PHASES[ $next + 1 ];
			$job->cursor = array();
		}
	}

	/**
	 * Tell staging it is about to be removed, once, then let live add notes for the finish message.
	 *
	 * Best effort: whatever happens here, the removal goes on with the files.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 */
	private function prepare( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		$budget->done();
		if ( ! empty( $job->scope['skip_database'] ) ) {
			$job->metrics[ self::BEFORE_REMOVAL ] = 'skipped';
			return true;
		}
		if ( ! empty( $job->scope[ self::FORGET ] ) ) {
			$this->require_unreachable( $job, $target );
			return true;
		}

		$notes = array();
		try {
			$db = self::reach( $job, $target );
		} catch ( \Exception $e ) {
			// The files phase says what is wrong with the database.
			$job->metrics[ self::BEFORE_REMOVAL ] = 'unreachable';
			return true;
		}
		try {
			try {
				SchemaGuard::check_connection( $target, $db, $this->wpdb );
			} catch ( \Exception $e ) {
				// Never write a ticket where live's tables may be. The files phase refuses the removal.
				$job->metrics[ self::BEFORE_REMOVAL ] = 'unsafe';
				return true;
			}
			$this->require_staging_site( $job, $target, $db );
			try {
				// Never write a ticket into a database that no longer holds this staging site.
				$outcome = $this->holds_this_staging( $job, $target, $db ) ? $this->ask_staging( $target, $db ) : 'no_pair';
			} catch ( \Throwable $e ) {
				$outcome = 'failed';
			}
			$job->metrics[ self::BEFORE_REMOVAL ] = $outcome;
			try {
				$notes = $this->notes( $target, $db, $outcome );
			} catch ( \Throwable $e ) {
				// An extension failed: the removal goes on without its note.
				$notes = array();
			}
		} finally {
			$db->close();
		}
		if ( array() !== $notes ) {
			$job->metrics['warnings'] = $notes;
		}
		return true;
	}

	/**
	 * Open the staging database, and note on the job whether it can be reached.
	 *
	 * A shared database is live's own, which is there: only its stored details are wrong, so that is
	 * never a database that is gone.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @throws StagingFailure When the database cannot be reached.
	 */
	private static function reach( Job $job, StagingTarget $target ): StagingDb {
		$job->metrics[ self::UNREACHABLE ] = ! $target->shares_live_database();

		$db = $target->connect();

		$job->metrics[ self::UNREACHABLE ] = false;
		return $db;
	}

	/**
	 * Before a removal goes on without the database: stop when the database is back after all.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @throws StagingFailure When the database can be reached, or is live's own.
	 */
	private function require_unreachable( Job $job, StagingTarget $target ): void {
		$job->metrics[ self::BEFORE_REMOVAL ] = 'unreachable';
		try {
			self::reach( $job, $target )->close();
		} catch ( StagingFailure $e ) {
			if ( empty( $job->metrics[ self::UNREACHABLE ] ) ) {
				throw $e;
			}
			return;
		}
		$job->metrics[ self::BEFORE_REMOVAL ] = 'skipped';
		throw new StagingFailure( __( 'The staging database can be reached again, so nothing was deleted. Remove staging in the normal way, which deletes its tables too.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
	}

	/**
	 * Call before_removal on staging's adapter runtime, as the administrator removing it.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 * @return string done, failed, timed_out or no_pair.
	 */
	private function ask_staging( StagingTarget $target, \wpdb $db ): string {
		$pair            = $this->live_pair( $target );
		$staging_pair_id = null === $pair ? 0 : (int) ( $pair->security_meta['staging_pair_id'] ?? 0 );
		if ( $staging_pair_id < 1 ) {
			return 'no_pair';
		}
		$client = new AdapterRuntimeClient(
			$db,
			$target,
			$staging_pair_id,
			AdapterRuntimeController::STAGING,
			array(
				'home'    => (string) get_option( 'home' ),
				'siteurl' => (string) get_option( 'siteurl' ),
			)
		);
		try {
			$client->call( AdapterRuntimeController::BEFORE_REMOVAL );
		} catch ( \Exception $e ) {
			return $client->last_timed_out() ? 'timed_out' : 'failed';
		}
		return 'done';
	}

	/**
	 * Plain sentences live's extensions add to the removal's finish message.
	 *
	 * @param StagingTarget $target  Staging site.
	 * @param \wpdb         $db      Staging database.
	 * @param string        $outcome How the before_removal call went.
	 * @return list<string>
	 */
	private function notes( StagingTarget $target, \wpdb $db, string $outcome ): array {
		$table = $target->prefix() . 'options';
		$read  = static function ( string $name ) use ( $db, $table ) {
			$raw = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One staging option, read before staging's tables are dropped.
			if ( ! is_string( $raw ) ) {
				return null;
			}
			if ( ! is_serialized( $raw ) ) {
				return $raw;
			}
			// Staging's data never builds an object on live.
			$value = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- No objects are allowed.
			return is_object( $value ) ? null : $value;
		};

		/**
		 * Filters the sentences the finish message of a staging removal adds, for what the removal leaves
		 * for the person to do elsewhere. Runs on live once, after staging was asked to prepare
		 * (stagebridge_staging_before_removal) and before anything of staging is deleted.
		 *
		 * @param string[] $notes   Plain translated sentences, no markup.
		 * @param callable $read    Reads one option of the staging site by name: its value, or null when missing. Objects are never built.
		 * @param string   $outcome How the call to staging went: done, failed, timed_out or no_pair.
		 */
		return self::plain( apply_filters( 'stagebridge_staging_removal_notes', array(), $read, $outcome ) );
	}

	/**
	 * The plain, short, distinct sentences of what a filter returned, at most MAX_NOTES.
	 *
	 * @param mixed $notes What the filter returned.
	 * @return list<string>
	 */
	private static function plain( $notes ): array {
		$clean = array();
		foreach ( is_array( $notes ) ? $notes : array() as $note ) {
			$note = is_string( $note ) ? trim( wp_strip_all_tags( $note ) ) : '';
			if ( '' !== $note && strlen( $note ) <= self::MAX_NOTE_LENGTH && ! in_array( $note, $clean, true ) ) {
				$clean[] = $note;
			}
		}
		return array_slice( $clean, 0, self::MAX_NOTES );
	}

	/**
	 * Delete the staging folder's contents, and the folder when StageBridge created it.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 * @throws StagingFailure When the folder does not belong to this pair, or staging may be the live database.
	 */
	private function files( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		if ( empty( $job->scope['skip_database'] ) && empty( $job->scope[ self::FORGET ] ) ) {
			// Refuse before deleting anything when the stored database settings now lead to live.
			$db = self::reach( $job, $target );
			try {
				SchemaGuard::check_connection( $target, $db, $this->wpdb );
				$this->require_staging_site( $job, $target, $db );
			} finally {
				$db->close();
			}
		} else {
			$this->require_staging_site( $job, $target, null );
		}

		if ( $this->left_folder( $job, $target ) ) {
			$budget->done();
			return true;
		}

		// Another staging site, or one still being made, inside this folder: refuse before anything is
		// deleted. StagingFolder also keeps a folder with an inner marker that nobody recorded.
		foreach ( ( $this->busy )() as $other ) {
			if ( StagingFolder::strictly_inside( $other, $target->root() ) ) {
				throw new StagingFailure( StagingFolder::nested_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
		}

		try {
			$folder = new StagingFolder( $target->root(), $this->live, new HeldFilesystem( new WpFilesystem( array( $target->root() ) ), $budget ) );
			$done   = $folder->remove( $target->pair_uuid(), $budget );
		} catch ( UnsafePath $e ) {
			if ( is_link( $target->root() ) ) {
				/* translators: 1: folder, 2: table prefix such as "stg_". */
				throw new StagingFailure( sprintf( __( 'The staging folder %1$s is a link to another folder, so StageBridge deleted nothing. Removing staging again deletes its database tables, whose names start with %2$s. If you use this staging site as a real site, do not do that and leave everything as it is. If the tables may go, put the real folder back in its place, or delete the link, then try again. If you delete the link, the folder it leads to is kept.', 'stagebridge' ), $target->root(), $target->prefix() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
			/* translators: 1: folder, 2: table prefix such as "stg_". */
			throw new StagingFailure( sprintf( __( 'StageBridge could not read this staging site\'s hidden file .stagebridge-staging.json in the folder %1$s. Another site may be in that folder, so StageBridge left it alone. Removing staging again deletes its database tables, whose names start with %2$s. If you use this staging site as a real site, do not do that and leave everything as it is. If the tables may go, rename the folder and remove staging again. StageBridge keeps the renamed folder. Give it its old name back if another site is in it, or delete it by hand if it was your staging site.', 'stagebridge' ), $target->root(), $target->prefix() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		if ( $done ) {
			$budget->done();
		}
		return $done;
	}

	/**
	 * Stop before anything is deleted when the site in the folder may not be the staging site any more.
	 *
	 * The hidden mark stays in the folder when another site is copied over staging, or when staging is made a real
	 * site by hand. So the site's own wp-config.php has to name staging's database and table prefix, and the site has
	 * to be at staging's address. Without that file there is no site: a creation that stopped early, a removal
	 * that began (StagingGuard), or a person who deleted it to say that the rest may go.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb|null    $db     Staging database, null when it is not opened.
	 * @throws StagingFailure When it may be another site, with what the person can do.
	 */
	private function require_staging_site( Job $job, StagingTarget $target, ?\wpdb $db ): void {
		$root   = $target->root();
		$config = new StagingConfigFile( $root );
		$begun  = (int) ( $job->scope['provision_job_id'] ?? 0 ) > 0;
		if ( ! $config->exists() ) {
			if ( ! file_exists( $root ) && $this->tables_in_use( $target, $db, $begun ) ) {
				/* translators: 1: folder, 2: address of staging. */
				throw new StagingFailure( sprintf( __( 'The folder %1$s is gone, and the site in the staging database no longer has the staging address %2$s, so it may be a real site in another folder by now. StageBridge deleted nothing. If you use that site, do not remove staging here. If nobody uses it and its database tables may go, make an empty folder %1$s and try again.', 'stagebridge' ), $root, StagingLocation::without_userinfo( $target->url() ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
			return;
		}
		$against = $config->against( $target->db_name(), $target->prefix() );
		if ( $begun && ( null !== $against || null === $db ) && null !== $this->others_folder( $target ) && ! $this->tables_in_use( $target, $db, $begun ) ) {
			// The clean up leaves the folder and goes on (left_folder()). Not when a site uses staging's own tables,
			// which go next: then its address decides below.
			return;
		}
		if ( StagingConfigFile::OTHER === $against ) {
			/* translators: 1: folder, 2: table prefix such as "stg_". */
			throw new StagingFailure( sprintf( __( 'The wp-config.php in the folder %1$s names another database or table prefix than this staging site, so another site may be in that folder. StageBridge deleted nothing. Removing staging again deletes its database tables, whose names start with %2$s. If you use this staging site as a real site, do not do that and leave everything as it is. If the tables may go, rename the folder and remove staging again. StageBridge keeps the renamed folder. Give it its old name back if another site is in it, or delete it by hand if it was your staging site.', 'stagebridge' ), $root, $target->prefix() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$home = $config->home();
		if ( StagingConfigFile::UNSURE === $against || ( null === $home && null === $db ) ) {
			// Without the database nobody can say which address a site has whose file names none.
			/* translators: %s: folder. */
			throw new StagingFailure( sprintf( __( 'StageBridge could not tell from the wp-config.php in the folder %s whether the site there is still the staging site, so it deleted nothing. If you use that site, leave it as it is. If it is the staging site and everything in the folder and its database tables may go, delete that wp-config.php and try again.', 'stagebridge' ), $root ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$home = $home ?? $this->stored_home( $target, $db );
		if ( null === $home || $this->is_staging_address( $target, $home ) ) {
			return;
		}
		/* translators: 1: folder, 2: address of staging. */
		throw new StagingFailure( sprintf( __( 'The site in the folder %1$s no longer has the staging address %2$s, so it may be a real site by now. StageBridge deleted nothing, neither its files nor its database. If you use that site, do not remove staging here. If it is the staging site and everything may go, delete the wp-config.php in that folder and try again.', 'stagebridge' ), $root, StagingLocation::without_userinfo( $target->url() ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
	}

	/**
	 * The home address the settings table in staging's database holds, null when there is none to read.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 */
	private function stored_home( StagingTarget $target, \wpdb $db ): ?string {
		$table = $target->prefix() . 'options';
		return $this->ask(
			$db,
			$table,
			static function () use ( $db, $table ): ?string {
				$value = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, 'home' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the staging site's own address.
				return is_string( $value ) ? $value : null;
			}
		);
	}

	/**
	 * Whether staging's tables hold a site with another address, so somebody may use them as a real site by now.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb|null    $db     Staging database, null when it is not opened.
	 * @param bool          $begun  Whether the creation did not finish: its tables can still hold live's address then.
	 */
	private function tables_in_use( StagingTarget $target, ?\wpdb $db, bool $begun ): bool {
		$home = null === $db ? null : $this->stored_home( $target, $db );
		if ( null === $home || $this->is_staging_address( $target, $home ) ) {
			return false;
		}
		return ! $begun || ! in_array( self::plain_address( $home ), array( self::plain_address( $this->live->home() ), self::plain_address( $this->live->stored_home() ) ), true );
	}

	/**
	 * Whose the folder of a staging site is when it is not its own any more, null when it is.
	 *
	 * @param StagingTarget $target Staging site.
	 */
	private function others_folder( StagingTarget $target ): ?string {
		try {
			$whose = ( new StagingFolder( $target->root(), $this->live, new WpFilesystem( array( $target->root() ) ) ) )->not_of( $target->pair_uuid() );
		} catch ( UnsafePath $e ) {
			return null; // The removal says what is wrong.
		}
		if ( null === $whose && StagingConfigFile::OTHER === ( new StagingConfigFile( $target->root() ) )->against( $target->db_name(), $target->prefix() ) ) {
			return StagingFolder::NOBODY;
		}
		return $whose;
	}

	/**
	 * Whether an address is staging's: the stored one, or the same folder under live's address when live got another one.
	 *
	 * @param StagingTarget $target  Staging site.
	 * @param string        $address Address the site has now.
	 */
	private function is_staging_address( StagingTarget $target, string $address ): bool {
		$now = self::plain_address( $address );
		if ( '' === $now ) {
			return false;
		}
		return self::plain_address( $target->url() ) === $now || ( Topology::SUBFOLDER === $target->topology() && self::plain_address( rtrim( $this->live->home(), '/' ) . '/' . basename( $target->root() ) ) === $now );
	}

	/**
	 * An address without what makes no other site of it: http or https, www, capital letters and a slash at the end.
	 *
	 * @param string $url Address.
	 */
	private static function plain_address( string $url ): string {
		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
		return '' === $host ? '' : (string) preg_replace( '/^www\./', '', $host ) . ':' . (string) ( $parts['port'] ?? '' ) . rtrim( (string) ( $parts['path'] ?? '' ), '/' );
	}

	/**
	 * Whether the clean up of an unfinished creation goes on without the folder, because what is there is not its own.
	 *
	 * Two people can make staging in one folder at the same moment, or the folder can go to a later site. A creation
	 * marks its folder before it writes anything else there, so without its marker nothing there is known to be its
	 * own. The folder is left as it is and the finish message names it. A finished staging site is never given up
	 * like this: its removal stops, so that a person can look.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 */
	private function left_folder( Job $job, StagingTarget $target ): bool {
		if ( (int) ( $job->scope['provision_job_id'] ?? 0 ) < 1 ) {
			return false;
		}
		$whose = $this->others_folder( $target );
		if ( null === $whose ) {
			return false;
		}
		$warnings   = array_values( array_map( 'strval', (array) ( $job->metrics['warnings'] ?? array() ) ) );
		$warnings[] = sprintf(
			StagingFolder::OTHER === $whose
				/* translators: %s: folder. */
				? __( 'The folder %s belongs to another staging site now, so StageBridge left it as it is.', 'stagebridge' )
				/* translators: %s: folder. */
				: __( 'StageBridge could not tell whose the files in the folder %s are, so it kept them. If no site uses that folder, you can delete it by hand.', 'stagebridge' ),
			$target->root()
		);
		$job->metrics['warnings']          = $warnings;
		$job->metrics[ self::LEFT_FOLDER ] = true;
		return true;
	}

	/**
	 * Drop the tables and views of this staging site in the staging database.
	 *
	 * These are the tables with the staging prefix, except those under a longer prefix that belongs
	 * to someone else: another staging site or unfinished staging job in the same database whose
	 * prefix starts with the staging prefix, or another install whose options and posts tables are
	 * both there (the staging prefix plus more letters plus "options" and "posts"). The list, and the
	 * proof that the database still holds this staging site, are read again on every run.
	 *
	 * The clean up of an unfinished creation drops only the tables that creation made: all of them
	 * when staging's own pairs table names this pair, else each table it recorded and made at that time.
	 * Its table prefix may have gone to another site since. What it cannot tell is kept and named.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 * @throws StagingFailure When staging may be the live database.
	 */
	private function database( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		if ( ! empty( $job->scope['skip_database'] ) ) {
			$budget->done();
			return true;
		}
		if ( ! empty( $job->scope[ self::FORGET ] ) ) {
			// Not opened again: nobody can say whose tables are there when it comes back.
			$warnings   = array_values( array_map( 'strval', (array) ( $job->metrics['warnings'] ?? array() ) ) );
			$warnings[] = sprintf(
				/* translators: 1: database name, 2: table prefix such as "stg_". */
				__( 'The database %1$s could not be reached, so StageBridge deleted no tables there. If it comes back, its tables whose names start with %2$s are still there. Delete them by hand.', 'stagebridge' ),
				$target->db_name(),
				$target->prefix()
			);
			$job->metrics['warnings'] = $warnings;
			$budget->done();
			return true;
		}

		$db = self::reach( $job, $target );
		if ( ! $this->drop_set_aside( $target, $db, $budget ) ) {
			$db->close();
			return false;
		}
		// Proven again on every run: a removal that stopped can go on much later, and another site may have been
		// made under the prefix since. What proves it goes last, so a run that stopped half way still finds it.
		$provision = (int) ( $job->scope['provision_job_id'] ?? 0 );
		$by_pairs  = $this->has_pairs_table( $target, $db );
		$whole     = $this->holds_this_staging( $job, $target, $db );
		// A pairs table nobody can read proves nothing: the address did.
		$by_pairs = $by_pairs && '' === $this->damaged;
		if ( $whole && ! $by_pairs && 'pairs' === ( $job->cursor['proven'] ?? null ) ) {
			// Staging's own pairs table proved it before and is gone: that went last, so these tables came later.
			$whole = false;
		}
		$made = $whole || 0 === $provision ? null : $this->made_by( $provision, $target, $db );
		if ( ! $whole && null === $made ) {
			// Someone else's tables may carry the staging prefix now: none is dropped.
			$left   = $this->tables( $target, $db );
			$unsure = ! $by_pairs && $this->at_staging_address( $target, $db );
			$this->drop_named( $db, self::claim( $target ), self::claim( $target ) );
			if ( array() === $left ) {
				$this->note_broken_views( $job, $target, $db );
			}
			$db->close();
			if ( array() === $left ) {
				// Nothing with the prefix is left, for example after a request that dropped the last table died.
				$budget->done();
				return true;
			}
			$warnings   = array_values( array_map( 'strval', (array) ( $job->metrics['warnings'] ?? array() ) ) );
			$warnings[] = '' !== $this->damaged ? sprintf(
				/* translators: 1: table name, 2: database name, 3: table prefix such as "stg_". */
				__( 'The table %1$s in the database %2$s is damaged and cannot be read, so StageBridge could not tell whether the tables there still belong to this staging site. It kept the tables whose names start with %3$s. If they are from this staging site, delete them in the database tool of your host, for example phpMyAdmin.', 'stagebridge' ),
				$this->damaged,
				$target->db_name(),
				$target->prefix()
			) : sprintf(
				$unsure
					/* translators: 1: database name, 2: table prefix such as "stg_". */
					? __( 'StageBridge could not tell whether the tables in the database %1$s still belong to this staging site, so it deleted no tables there now. Tables whose names start with %2$s were kept.', 'stagebridge' )
					/* translators: 1: database name, 2: table prefix such as "stg_". */
					: __( 'The database %1$s no longer holds this staging site, so StageBridge deleted no tables there. Tables whose names start with %2$s were kept.', 'stagebridge' ),
				$target->db_name(),
				$target->prefix()
			);
			$job->metrics['warnings'] = $warnings;
			$budget->done();
			return true;
		}
		$job->cursor['proven'] = $whole ? ( $by_pairs ? 'pairs' : 'address' ) : false;
		$kept                  = array();
		// Staging tables can point at each other through foreign keys, and
		// SHOW TABLES lists a referenced table before the tables pointing at
		// it. Checks are switched off on this staging connection only, so
		// every staging table drops in any order, then switched back. Known
		// limit: a table outside the staging prefix that points at a staging
		// table (nothing StageBridge makes does) keeps a key to a dropped table.
		$checks = (string) $db->get_var( 'SELECT @@SESSION.foreign_key_checks' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging session setting.
		try {
			$db->query( 'SET SESSION foreign_key_checks = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging session setting, put back below.
			$claimed = $this->make_claim( $target, $db );
			foreach ( $this->tables( $target, $db ) as $table => $kind ) {
				$table = (string) $table;
				if ( null !== $made && ! isset( $made[ strtolower( $table ) ] ) ) {
					$kept[] = $table;
					continue;
				}
				if ( ! $this->drop( $target, $db, $budget, $table, 'VIEW' === $kind, $claimed ) ) {
					return false;
				}
				$budget->done();
				if ( $budget->exhausted() ) {
					return false;
				}
			}
			$this->drop_named( $db, self::claim( $target ), self::claim( $target ) );
			$this->note_broken_views( $job, $target, $db );
		} finally {
			if ( '0' !== $checks ) {
				$db->query( 'SET SESSION foreign_key_checks = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Puts the staging session setting back.
			}
			$db->close();
		}
		if ( array() !== $kept ) {
			sort( $kept );
			$warnings   = array_values( array_map( 'strval', (array) ( $job->metrics['warnings'] ?? array() ) ) );
			$warnings[] = sprintf(
				/* translators: 1: database name, 2: table names separated by commas. */
				__( 'StageBridge could not tell whether these tables in the database %1$s belong to the unfinished staging site, so it kept them: %2$s.', 'stagebridge' ),
				$target->db_name(),
				implode( ', ', array_slice( $kept, 0, self::MAX_KEPT_NAMED ) ) . ( count( $kept ) > self::MAX_KEPT_NAMED ? ', …' : '' )
			);
			$job->metrics['warnings'] = $warnings;
		}
		$budget->done();
		return true;
	}

	/**
	 * Name the views that read a table under the staging prefix which is not there any more. They have other
	 * names, so nothing tells whose they are, and a backup of the whole database stops at them.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 */
	private function note_broken_views( Job $job, StagingTarget $target, \wpdb $db ): void {
		$start = '`.`' . $target->prefix();
		$views = (array) $db->get_results( $db->prepare( 'SELECT TABLE_NAME AS name, VIEW_DEFINITION AS reads_from FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND VIEW_DEFINITION LIKE %s', '%' . $db->esc_like( $start ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
		if ( array() === $views ) {
			return;
		}
		$there = array_map( 'strtolower', array_map( 'strval', (array) $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $target->prefix() ) . '%' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
		if ( Answer::missing( $db ) ) {
			return; // Every view would be called broken.
		}
		$broken = array();
		foreach ( $views as $view ) {
			preg_match_all( '/`' . preg_quote( $target->db_name(), '/' ) . '`\.`(' . preg_quote( $target->prefix(), '/' ) . '[^`]*)`/i', (string) $view['reads_from'], $found );
			if ( array() !== array_diff( array_map( 'strtolower', $found[1] ), $there ) ) {
				$broken[] = (string) $view['name'];
			}
		}
		if ( array() === $broken ) {
			return;
		}
		sort( $broken );
		$warnings   = array_values( array_map( 'strval', (array) ( $job->metrics['warnings'] ?? array() ) ) );
		$warnings[] = sprintf(
			/* translators: 1: database name, 2: view names separated by commas. */
			__( 'These views in the database %1$s read tables of the removed staging site and no longer work: %2$s. StageBridge could not tell whose they are, so it kept them. A backup of the whole database may stop at them until someone deletes them.', 'stagebridge' ),
			$target->db_name(),
			implode( ', ', array_slice( $broken, 0, self::MAX_KEPT_NAMED ) ) . ( count( $broken ) > self::MAX_KEPT_NAMED ? ', …' : '' )
		);
		$job->metrics['warnings'] = $warnings;
	}

	/**
	 * Drop one table or view, unless another request went on with the job.
	 *
	 * The table is set aside first, under a name that holds this pair, and dropped under that name. A request
	 * can hang between its last look at the job and the server's answer. By then another request may have
	 * ended the removal and a new site may have a table with the same name. So the server moves the table only
	 * together with this pair's claim table, in one statement, and the claim goes when the removal ends.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 * @param StepBudget    $budget Budget, which knows whether this request still holds the job.
	 * @param string        $table  Table.
	 * @param bool          $view    Whether it is a view.
	 * @param bool          $claimed Whether the claim table could be made.
	 * @return bool False when this request must stop.
	 * @throws StagingFailure When the table cannot be dropped, or may be live's.
	 */
	private function drop( StagingTarget $target, \wpdb $db, StepBudget $budget, string $table, bool $view, bool $claimed ): bool {
		SchemaGuard::check( $target, $db, $this->wpdb, $this->live->table_prefix(), $table );
		$name  = $table;
		$claim = self::claim( $target );
		if ( $claimed ) {
			$moved = self::set_aside( $target ) . substr( md5( $table ), 0, 12 );
			if ( false !== $db->query( $db->prepare( 'RENAME TABLE %i TO %i, %i TO %i, %i TO %i', $claim, $claim . '2', $claim . '2', $claim, $table, $moved ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Sets a staging table aside, checked above.
				$name = $moved;
			} elseif ( null === $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $claim ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
				// The claim is gone, so are the tables this request listed. The next request looks again.
				$budget->stop();
				return false;
			}
			// Otherwise the user may not rename, or the server cannot: the table is dropped under its own name.
		}
		if ( ! $budget->held() ) {
			if ( $name !== $table ) {
				$budget->undo(
					static function () use ( $db, $name, $table ): void {
						$db->query( $db->prepare( 'RENAME TABLE %i TO %i', $name, $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Puts back a table that may not be this job's.
					}
				);
			}
			return false;
		}
		$this->drop_named( $db, $name, $table, $view );
		return true;
	}

	/**
	 * Make this pair's claim table, which every table that is set aside moves together with.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 * @return bool Whether it is there.
	 * @throws StagingFailure When staging may be the live database.
	 */
	private function make_claim( StagingTarget $target, \wpdb $db ): bool {
		SchemaGuard::check( $target, $db, $this->wpdb, $this->live->table_prefix(), self::claim( $target ) );
		return false !== $db->query( $db->prepare( 'CREATE TABLE IF NOT EXISTS %i (id TINYINT NOT NULL PRIMARY KEY)', self::claim( $target ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Checked above, dropped when the removal ends.
	}

	/**
	 * Name of this pair's claim table.
	 *
	 * @param StagingTarget $target Staging site.
	 */
	private static function claim( StagingTarget $target ): string {
		return self::set_aside( $target ) . 'claim';
	}

	/**
	 * Drop the tables a request set aside before it died. They moved together with this pair's claim, so they are its own.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 * @param StepBudget    $budget Budget.
	 * @return bool False when the request must stop.
	 * @throws StagingFailure When a table cannot be dropped, or may be live's.
	 */
	private function drop_set_aside( StagingTarget $target, \wpdb $db, StepBudget $budget ): bool {
		$tables = (array) $db->get_results( $db->prepare( 'SHOW FULL TABLES LIKE %s', $db->esc_like( self::set_aside( $target ) ) . '%' ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
		Answer::sure( $db );
		foreach ( $tables as $row ) {
			$table = (string) $row[0];
			if ( 0 === strcasecmp( $table, self::claim( $target ) ) ) {
				continue;
			}
			SchemaGuard::check( $target, $db, $this->wpdb, $this->live->table_prefix(), $table );
			$this->drop_named( $db, $table, $table, 'VIEW' === $row[1] );
			$budget->done();
			if ( $budget->exhausted() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Drop a table by name.
	 *
	 * @param \wpdb  $db    Staging database.
	 * @param string $name  Name it has now, checked by the caller.
	 * @param string $table Name it had, for the message.
	 * @param bool   $view  Whether it is a view. DROP TABLE leaves a view where it is, and says nothing.
	 * @throws StagingFailure When it cannot be dropped.
	 */
	private function drop_named( \wpdb $db, string $name, string $table, bool $view = false ): void {
		$drop = $view ? $db->prepare( 'DROP VIEW IF EXISTS %i', $name ) : $db->prepare( 'DROP TABLE IF EXISTS %i', $name );
		// MariaDB can report an error for a damaged table whose files it did remove. The second try takes the rest.
		$done = false;
		for ( $try = 0; $try < 2 && false === $done; ++$try ) {
			$done = $db->query( $drop ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared -- Drops a staging table or view, prepared above and checked by the caller.
		}
		if ( false === $done ) {
			$error  = DbError::of( $db );
			$detail = $table;
			if ( '' !== $error ) {
				/* translators: 1: table name, 2: database error such as "MySQL 1153: Got a packet bigger than 'max_allowed_packet' bytes". */
				$detail = sprintf( __( 'Table %1$s: %2$s', 'stagebridge' ), $detail, $error );
			}
			/* translators: %s: table name. */
			throw new StagingFailure( sprintf( __( 'The staging table %s could not be deleted. Try again in a minute. If it stays, the table may be damaged: delete it in the database tool of your host, for example phpMyAdmin, and then remove staging again.', 'stagebridge' ), $name ), $detail ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * Start of the names of this pair's tables that are about to be dropped.
	 *
	 * @param StagingTarget $target Staging site.
	 */
	private static function set_aside( StagingTarget $target ): string {
		return $target->prefix() . 'sbdrop_' . substr( md5( $target->pair_uuid() ), 0, 12 ) . '_';
	}

	/**
	 * The tables and views under the staging prefix that are not live's and not under someone else's longer prefix.
	 *
	 * What proves that the database holds this staging site goes last: its options table, which holds the
	 * address, and after that its own pairs table. A pairs table that cannot be read is no proof and goes before them.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 * @return array<array-key, string> Name to kind, VIEW or BASE TABLE.
	 */
	private function tables( StagingTarget $target, \wpdb $db ): array {
		$kinds = array();
		$rows  = (array) $db->get_results( $db->prepare( 'SHOW FULL TABLES LIKE %s', $db->esc_like( $target->prefix() ) . '%' ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
		// An empty list means every table is gone, which ends this step. No answer must never look like that.
		Answer::sure( $db );
		foreach ( $rows as $row ) {
			$kinds[ (string) $row[0] ] = (string) $row[1];
		}
		$tables = array_map( 'strval', array_keys( $kinds ) );
		$others = $this->others( $target, $tables );
		$last   = array( strtolower( $target->prefix() . 'options' ), strtolower( ( new Schema( $target->prefix(), '' ) )->table( 'pairs' ) ) );
		$first  = array();
		$proof  = array();
		foreach ( $tables as $table ) {
			if ( ! $target->owns_table( $table, $this->live->table_prefix() ) || self::under( $table, $others ) || 0 === stripos( $table, self::set_aside( $target ) ) ) {
				continue;
			}
			$rank = 0 === strcasecmp( $table, $this->damaged ) ? false : array_search( strtolower( $table ), $last, true );
			if ( false === $rank ) {
				$first[ $table ] = $kinds[ $table ];
			} else {
				$proof[ $rank ] = $table;
			}
		}
		ksort( $proof );
		foreach ( $proof as $table ) {
			$first[ $table ] = $kinds[ $table ];
		}
		return $first;
	}

	/**
	 * Whether staging's own StageBridge pairs table is there.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 */
	private function has_pairs_table( StagingTarget $target, \wpdb $db ): bool {
		$table = ( new Schema( $target->prefix(), '' ) )->table( 'pairs' );
		$found = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks for staging's own pairs table.
		Answer::sure( $db );
		return null !== $found;
	}

	/**
	 * The tables under the staging prefix that a stopped provision made.
	 *
	 * Each must be one the provision recorded, made at the time it recorded (MadeTables): the person may
	 * have dropped the provision's tables and installed another site under the prefix since. A job that
	 * failed under 2.3.0 or earlier recorded none, but its preflight found no table with the prefix, so
	 * what was made while it ran is its own. A table whose time the server does not tell is not listed.
	 *
	 * @param int           $provision Provision job.
	 * @param StagingTarget $target    Staging site.
	 * @param \wpdb         $db        Staging database.
	 * @return array<string, true>|null Table names in lower case, or null when the tables may all be someone else's.
	 */
	private function made_by( int $provision, StagingTarget $target, \wpdb $db ): ?array {
		// Staging's own pairs table names another staging site: all of the tables are that site's.
		$schema = new Schema( $target->prefix(), '' );
		if ( $this->has_pairs_table( $target, $db ) ) {
			$store   = new PairStore( $db, $schema, $this->clock );
			$mirrors = $this->ask(
				$db,
				$schema->table( 'pairs' ),
				static function () use ( $store ): array {
					return $store->all();
				}
			);
			if ( null === $mirrors ) {
				// Nobody can tell whose tables they are.
				return null;
			}
			foreach ( $mirrors as $mirror ) {
				if ( $mirror->pair_uuid !== $target->pair_uuid() ) {
					return null;
				}
			}
		}
		$record = ( $this->record )( $provision );
		if ( null === $record ) {
			return null;
		}
		return array_filter( MadeTables::check( $db, $target->prefix(), $record['tables'], $record['from'], $record['until'] ) );
	}

	/**
	 * Read one of staging's own tables, and tell a damaged table from a database that gives no answer.
	 *
	 * A read that failed is asked once more. When the table still cannot be read while the database answers, waiting
	 * does not help: the table is noted as damaged, and a removal must not wait for it for ever.
	 *
	 * @phpstan-impure
	 * @template T
	 * @param \wpdb    $db    Staging database.
	 * @param string   $table Table.
	 * @param callable $read  Reads it.
	 * @phpstan-param callable(): T $read
	 * @return mixed What it read, or null when the table is damaged.
	 * @phpstan-return T|null
	 * @throws DatabaseFailure When the database did not answer.
	 */
	private function ask( \wpdb $db, string $table, callable $read ) {
		foreach ( array( 1, 2 ) as $try ) {
			$value = $read();
			if ( ! Answer::missing( $db ) || DbError::NO_COLUMN === DbError::code( $db ) ) {
				// A column that is not there is an answer too: this is not the table it is named after.
				return $value;
			}
		}
		$failure = SureOption::failure( $db );
		if ( DbError::passes( DbError::code( $db ) ) ) {
			throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$db->get_var( 'SELECT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether the database answers at all.
		if ( Answer::missing( $db ) ) {
			throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$this->damaged = $table;
		return null;
	}

	/**
	 * Whether the staging database still holds this pair's staging site.
	 *
	 * Staging's own StageBridge pairs table names this pair as staging, with live as its peer
	 * when live still has the pair, as Reconnect proves it. Without that table (StageBridge was
	 * deleted on staging), or when it is damaged, the site's home and siteurl must be the stored staging address, in an
	 * options table made before the removal was asked for. For the
	 * clean up of an unfinished creation only that row is proof: a site made later may be at the
	 * same address. Tables made before the row was written are told by made_by().
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 */
	private function holds_this_staging( Job $job, StagingTarget $target, \wpdb $db ): bool {
		$this->damaged = '';
		$schema        = new Schema( $target->prefix(), '' );
		$mirror        = null;
		$readable      = $this->has_pairs_table( $target, $db );
		if ( $readable ) {
			$store    = new PairStore( $db, $schema, $this->clock );
			$mirror   = $this->ask(
				$db,
				$schema->table( 'pairs' ),
				static function () use ( $store, $target ): ?Pair {
					return $store->find_by_uuid( $target->pair_uuid() );
				}
			);
			$readable = '' === $this->damaged;
		}
		if ( ! $readable ) {
			// StageBridge was deleted on staging, which drops its own tables, or its table is damaged: the site's address proves it instead.
			return (int) ( $job->scope['provision_job_id'] ?? 0 ) < 1 && $this->at_staging_address( $target, $db ) && self::there_before( $job, $target, $db );
		}
		if ( null === $mirror || Pair::ROLE_STAGING !== $mirror->role ) {
			return false;
		}
		$pair = $this->live_pair( $target );
		return null === $pair || ( $mirror->peer_site_uuid === $pair->local_site_uuid && $mirror->local_site_uuid === $pair->peer_site_uuid );
	}

	/**
	 * Whether the tables with the staging prefix are a WordPress site at the staging site's stored address.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 */
	private function at_staging_address( StagingTarget $target, \wpdb $db ): bool {
		$stored = wp_parse_url( $target->url() );
		if ( ! is_array( $stored ) || ! isset( $stored['host'] ) ) {
			return false;
		}
		$norm  = static function ( array $parts ): string {
			return strtolower( ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) ) . rtrim( $parts['path'] ?? '', '/' );
		};
		$table = $target->prefix() . 'options';
		$found = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks for staging's options table.
		Answer::sure( $db );
		if ( null === $found ) {
			return false;
		}
		foreach ( array( 'home', 'siteurl' ) as $option ) {
			$address = $this->ask(
				$db,
				$table,
				static function () use ( $db, $table, $option ): ?string {
					$value = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the staging site's own address.
					return is_string( $value ) ? $value : null;
				}
			);
			$parts   = is_string( $address ) ? wp_parse_url( $address ) : false;
			if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || $norm( $parts ) !== $norm( $stored ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether staging's options table was there when the removal was asked for.
	 *
	 * The address alone cannot tell this staging site from another site put at the same address, under the same
	 * prefix, while the removal waited. Not proven when the server does not tell when the table was made, or
	 * when it was rebuilt or brought back from a backup since.
	 *
	 * @param Job           $job    Removal job.
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 */
	private static function there_before( Job $job, StagingTarget $target, \wpdb $db ): bool {
		$table = $target->prefix() . 'options';
		$found = MadeTables::check( $db, $table, null, 0, $job->created_at );
		return true === ( $found[ strtolower( $table ) ] ?? null );
	}

	/**
	 * Longer prefixes under the staging prefix whose tables belong to someone else.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param string[]      $tables Tables with the staging prefix.
	 * @return list<string>
	 */
	private function others( StagingTarget $target, array $tables ): array {
		$prefix = $target->prefix();
		$others = array();
		foreach ( DatabaseDetector::overlapping_prefixes( ( $this->busy )(), '', $target->db_name(), $prefix ) as $other ) {
			if ( strlen( $other ) > strlen( $prefix ) ) {
				$others[] = $other;
			}
		}
		$names = array_fill_keys( array_map( 'strtolower', $tables ), true );
		foreach ( $tables as $table ) {
			// Another install: the staging prefix, at least one more letter, then both "options" and
			// "posts". A plugin table that only ends in "options" is staging's own.
			if ( strlen( $table ) > strlen( $prefix . 'options' ) && 0 === stripos( $table, $prefix ) && 'options' === strtolower( substr( $table, -7 ) ) ) {
				$install = substr( $table, 0, -7 );
				if ( isset( $names[ strtolower( $install . 'posts' ) ] ) ) {
					$others[] = $install;
				}
			}
		}
		return $others;
	}

	/**
	 * Whether a table name starts with one of some prefixes, without regard to case.
	 *
	 * @param string   $table    Table name.
	 * @param string[] $prefixes Prefixes.
	 */
	private static function under( string $table, array $prefixes ): bool {
		foreach ( $prefixes as $prefix ) {
			if ( 0 === stripos( $table, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Live's pair of the staging site, or null when the database answered that there is none.
	 *
	 * @param StagingTarget $target Staging site.
	 * @throws \StageBridge\Recovery\DatabaseFailure When the database did not answer.
	 */
	private function live_pair( StagingTarget $target ): ?Pair {
		$pair = $this->pairs->find_by_uuid( $target->pair_uuid() );
		Answer::sure( $this->wpdb );
		return $pair;
	}

	/**
	 * Forget the pair: its identities, baseline and row.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 */
	private function pair( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		$pair = $this->live_pair( $target );
		if ( null !== $pair ) {
			$wpdb = $this->wpdb;
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE pair_id = %d', $this->schema->table( 'resources' ), $pair->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- StageBridge table.
			// Before the pair goes: when this stops, trying again still finds the pair.
			\StageBridge\Deploy\IgnoredSelfChanges::forget_pair( $pair->id );
			$this->pairs->delete( $pair->id );
		}
		$job->metrics['removed_pair'] = null === $pair ? 0 : $pair->id;
		$budget->done();
		return true;
	}
}
