<?php
/**
 * The local staging removal job.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Schema;
use StageBridge\Files\UnsafePath;
use StageBridge\Staging\Database\DbError;
use StageBridge\Staging\Database\SchemaGuard;
use StageBridge\Files\WpFilesystem;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes a staging site: its folder, its tables, then the pair.
 *
 * The folder is only emptied when its marker names this pair, symlinks are
 * unlinked and never followed, and a folder that existed before
 * provisioning is kept. Only tables carrying the staging prefix are dropped,
 * never one that could be live's; the database itself is never dropped. The
 * pair goes last, so a removal that stops keeps the pair for a person to
 * look at. Every phase can run again.
 */
final class Remover {

	/**
	 * Phases in order.
	 */
	public const PHASES = array( 'files', 'database', 'pair' );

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
	 * Constructor.
	 *
	 * @param LiveEnvironment $live   Live site.
	 * @param \wpdb           $wpdb   Live database.
	 * @param Schema          $schema Live schema.
	 * @param Clock           $clock  Clock.
	 * @param SecretBox       $box    Credential box.
	 * @param PairStore       $pairs  Live pairs.
	 */
	public function __construct( LiveEnvironment $live, \wpdb $wpdb, Schema $schema, Clock $clock, SecretBox $box, PairStore $pairs ) {
		$this->live   = $live;
		$this->wpdb   = $wpdb;
		$this->schema = $schema;
		$this->clock  = $clock;
		$this->box    = $box;
		$this->pairs  = $pairs;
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
				// Where staging was is kept, so Create staging opens with it filled in.
				StagingLocation::remember( $target );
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
	 * Delete the staging folder's contents, and the folder when StageBridge created it.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 * @throws StagingFailure When the folder does not belong to this pair, or staging may be the live database.
	 */
	private function files( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		if ( empty( $job->scope['skip_database'] ) ) {
			// Refuse before deleting anything when the stored database settings now lead to live.
			$db = $target->connect();
			try {
				SchemaGuard::check_connection( $target, $db, $this->wpdb );
			} finally {
				$db->close();
			}
		}

		try {
			$folder = new StagingFolder( $target->root(), $this->live, new WpFilesystem( array( $target->root() ) ) );
			$done   = $folder->remove( $target->pair_uuid(), $budget );
		} catch ( UnsafePath $e ) {
			throw new StagingFailure( __( 'The staging folder does not carry this staging site\'s marker, so StageBridge left it alone.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		if ( $done ) {
			$budget->done();
		}
		return $done;
	}

	/**
	 * Drop every table with the staging prefix in the staging database.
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

		$db = $target->connect();
		// Staging tables can point at each other through foreign keys, and
		// SHOW TABLES lists a referenced table before the tables pointing at
		// it. Checks are switched off on this staging connection only, so
		// every staging table drops in any order, then switched back. Known
		// limit: a table outside the staging prefix that points at a staging
		// table (nothing StageBridge makes does) keeps a key to a dropped table.
		$checks = (string) $db->get_var( 'SELECT @@SESSION.foreign_key_checks' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging session setting.
		try {
			$db->query( 'SET SESSION foreign_key_checks = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging session setting, put back below.
			$tables = $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $target->prefix() ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
			foreach ( $tables as $table ) {
				if ( ! $target->owns_table( (string) $table, $this->live->table_prefix() ) ) {
					continue;
				}
				SchemaGuard::check( $target, $db, $this->wpdb, $this->live->table_prefix(), (string) $table );
				if ( false === $db->query( $db->prepare( 'DROP TABLE IF EXISTS %i', $table ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops a staging table, checked above.
					$error  = DbError::of( $db );
					$detail = (string) $table;
					if ( '' !== $error ) {
						/* translators: 1: table name, 2: database error such as "MySQL 1153: Got a packet bigger than 'max_allowed_packet' bytes". */
						$detail = sprintf( __( 'Table %1$s: %2$s', 'stagebridge' ), $detail, $error );
					}
					throw new StagingFailure( __( 'A staging table could not be deleted.', 'stagebridge' ), $detail ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
				}
				$budget->done();
				if ( $budget->exhausted() ) {
					return false;
				}
			}
		} finally {
			if ( '0' !== $checks ) {
				$db->query( 'SET SESSION foreign_key_checks = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Puts the staging session setting back.
			}
			$db->close();
		}
		$budget->done();
		return true;
	}

	/**
	 * Forget the pair: its identities, baseline and row.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 */
	private function pair( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		$pair = $this->pairs->find_by_uuid( $target->pair_uuid() );
		if ( null !== $pair ) {
			$wpdb = $this->wpdb;
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE pair_id = %d', $this->schema->table( 'resources' ), $pair->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- StageBridge table.
			$this->pairs->delete( $pair->id );
			\StageBridge\Deploy\IgnoredSelfChanges::forget_pair( $pair->id );
		}
		$job->metrics['removed_pair'] = null === $pair ? 0 : $pair->id;
		$budget->done();
		return true;
	}
}
