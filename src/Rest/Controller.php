<?php
/**
 * Versioned REST routes of the job runner.
 *
 * @package StageBridge
 */

namespace StageBridge\Rest;

use StageBridge\Admin\Access;
use StageBridge\Admin\Admin;
use StageBridge\Admin\ColorScheme;
use StageBridge\Deploy\BackgroundCheck;
use StageBridge\Deploy\BackgroundJobs;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Deploy\IgnoredSelfChanges;
use StageBridge\Deploy\JobStepper;
use StageBridge\Deploy\Refusal;
use StageBridge\Deploy\SyncScope;
use StageBridge\Kernel\Jobs\FailureDetails;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Kernel\SystemClock;
use StageBridge\Kernel\Uuid;
use StageBridge\Recovery\RecoveryService;
use StageBridge\Recovery\RestorePoints;
use StageBridge\Staging\Configure\CacheTesting;
use StageBridge\Staging\Pair;
use StageBridge\Staging\Reconnect\Reconnect;
use StageBridge\Staging\ScheduledTasks;
use StageBridge\Staging\StagingFailure;
use StageBridge\Staging\StagingLogin;
use StageBridge\Staging\Remover;
use StageBridge\Staging\StagingProgress;
use StageBridge\Staging\StagingRequest;
use StageBridge\Staging\StagingService;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The stagebridge/v1 routes the browser coordinator calls.
 *
 * Every route uses Access::rest() as its permission callback: both
 * capabilities and a valid nonce on every request, checked before any
 * argument is read or any service is built. Work happens one request at a
 * time through the step route, which claims the job lease, works within a
 * fresh budget, stores the cursor and returns progress. Nothing runs
 * between requests, so closing the browser pauses a job and calling step
 * again resumes it, unless the person allowed it to run in the background
 * (Pro, Contracts\BackgroundJobs). Then the open tab still drives first: each
 * step holds the advisory lease driver:job:{id} under the tab's token, and
 * the handover route frees it when the tab closes.
 *
 * After a person approved a job, approved an Undo, or started a full backup
 * or a full restore, stagebridge_job_approved fires with the job ID and type,
 * before the answer is built.
 */
final class Controller {

	public const NAMESPACE = 'stagebridge/v1';

	/**
	 * A folder directly in uploads, by any name but "." and "..". Never used as a path: it is only compared with the
	 * folders of the check (DeploymentService::defer_folder()).
	 */
	private const UPLOADS_FOLDER = '^uploads/(?!\.{1,2}\z)[^/\\\\\x00-\x1F\x7F]+\z';

	/**
	 * Builds the staging service.
	 *
	 * @var callable(): StagingService
	 */
	private $staging;

	/**
	 * Builds the deployment service.
	 *
	 * @var callable(): DeploymentService
	 */
	private $deployments;

	/**
	 * Builds the recovery service.
	 *
	 * @var callable(): RecoveryService
	 */
	private $recovery;

	/**
	 * Steps one job by one request, the same for every caller. Built on first use (stepper()).
	 *
	 * @var JobStepper|null
	 */
	private $stepper = null;

	/**
	 * Builds Community's background jobs, or null where there are none.
	 *
	 * @var (callable(): (BackgroundJobs|null))|null
	 */
	private $background;

	/**
	 * Constructor. Services are built on first use, so refused requests build nothing.
	 *
	 * @param callable(): StagingService               $staging     Builds the staging service.
	 * @param callable(): DeploymentService            $deployments Builds the deployment service.
	 * @param (callable(): RecoveryService)|null       $recovery    Builds the recovery service, from the deployment service when null.
	 * @param (callable(): (BackgroundJobs|null))|null $background  Builds the background jobs, or null for none.
	 */
	public function __construct( callable $staging, callable $deployments, ?callable $recovery = null, ?callable $background = null ) {
		$this->staging     = $staging;
		$this->deployments = $deployments;
		$this->recovery    = $recovery ?? function (): RecoveryService {
			return RecoveryService::for_current_site( $this->deployments() );
		};
		$this->background  = $background;
	}

	/**
	 * Register every route.
	 *
	 * @param bool $override Replace routes registered before, for tests.
	 */
	public function register_routes( bool $override = false ): void {
		$id   = array(
			'type'     => 'integer',
			'minimum'  => 1,
			'required' => true,
		);
		$uuid = array(
			'type'     => 'string',
			'pattern'  => '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$',
			'required' => true,
		);
		// A plugin or theme key, never a path: plugins/ or themes/ and one safe folder or file name.
		$package = array(
			'type'              => 'string',
			'required'          => true,
			'maxLength'         => 200,
			'validate_callback' => static function ( $value ): bool {
				// This callback replaces schema validation, so the length is checked here.
				return is_string( $value ) && strlen( $value ) <= 200 && IgnoredSelfChanges::valid_key( $value );
			},
		);
		$request = $this->staging_args();
		// The selection version a review page shows: what it saw last, see DeploymentService::change_selection().
		$version = array(
			'type'     => 'integer',
			'minimum'  => 0,
			'required' => true,
		);
		$parts   = array(
			'type'     => 'array',
			'items'    => array(
				'type' => 'string',
				'enum' => RestorePoints::PARTS,
			),
			'minItems' => 1,
			'required' => true,
		);
		// One page of a long list: where it starts (the "next" of the page before) and how many rows it holds.
		$page = array(
			'after'    => array(
				'type'    => 'string',
				'pattern' => '^([0-9]{1,10}\\.[0-9]{1,19})?$',
				'default' => '',
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 500,
				'default' => RecoveryService::CHECKPOINT_PAGE,
			),
		);

		$routes = array(
			'/staging'                                     => array(
				array( WP_REST_Server::READABLE, 'list_staging', array() ),
				array( WP_REST_Server::CREATABLE, 'create_staging', $request + array( 'operation_id' => $uuid ) ),
			),
			'/staging/preflight'                           => array(
				array( WP_REST_Server::CREATABLE, 'preflight', $request ),
			),
			'/staging/(?P<pair_id>\d+)/remove'             => array(
				array(
					WP_REST_Server::CREATABLE,
					'remove_staging',
					array(
						'pair_id'      => $id,
						'operation_id' => $uuid,
					),
				),
			),
			'/staging/(?P<pair_id>\d+)/own'                => array(
				array( WP_REST_Server::CREATABLE, 'claim_staging', array( 'pair_id' => $id ) ),
			),
			'/staging/(?P<pair_id>\d+)/forget'             => array(
				array( WP_REST_Server::CREATABLE, 'forget_staging', array( 'pair_id' => $id ) ),
			),
			'/staging/jobs/(?P<job_id>\d+)/forget'         => array(
				array( WP_REST_Server::CREATABLE, 'forget_staging_job', array( 'job_id' => $id ) ),
			),
			'/staging/(?P<pair_id>\d+)/reconnect/check'    => array(
				array( WP_REST_Server::CREATABLE, 'reconnect_check', array( 'pair_id' => $id ) + $this->reconnect_args() ),
			),
			'/staging/(?P<pair_id>\d+)/reconnect'          => array(
				array( WP_REST_Server::CREATABLE, 'reconnect_save', array( 'pair_id' => $id ) + $this->reconnect_args() ),
			),
			'/staging/(?P<pair_id>\d+)/open'               => array(
				array( WP_REST_Server::CREATABLE, 'open_staging', array( 'pair_id' => $id ) ),
			),
			'/staging/(?P<pair_id>\d+)/cache-testing'      => array(
				array(
					WP_REST_Server::CREATABLE,
					'set_cache_testing',
					array(
						'pair_id' => $id,
						'enabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			),
			// On a staging site: run what its plugins planned with WP-Cron, once.
			'/scheduled-tasks/run'                         => array(
				array( WP_REST_Server::CREATABLE, 'run_scheduled_tasks', array() ),
			),
			'/staging/(?P<pair_id>\d+)/ignored-self-changes' => array(
				array(
					WP_REST_Server::CREATABLE,
					'ignore_self_changes',
					array(
						'pair_id'  => $id,
						'job_id'   => $id,
						'expected' => $version,
						'package'  => $package,
					),
				),
			),
			'/staging/(?P<pair_id>\d+)/ignored-self-changes/remove' => array(
				array(
					WP_REST_Server::CREATABLE,
					'stop_ignoring_self_changes',
					array(
						'pair_id'   => $id,
						'package'   => $package,
						'direction' => array(
							'type'     => 'string',
							'enum'     => array( 'pull', 'push' ),
							'required' => true,
						),
					),
				),
			),
			'/staging/(?P<pair_id>\d+)/changes'            => array(
				array( WP_REST_Server::READABLE, 'staging_changes', array( 'pair_id' => $id ) ),
			),
			'/staging/(?P<pair_id>\d+)/check-now'          => array(
				array(
					WP_REST_Server::CREATABLE,
					'check_now',
					array(
						'pair_id'        => $id,
						'refresh_review' => array( 'type' => 'boolean' ),
						'job_id'         => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					),
				),
			),
			'/staging/jobs/(?P<job_id>\d+)/clean-up'       => array(
				array(
					WP_REST_Server::CREATABLE,
					'clean_up_staging',
					array(
						'job_id'       => $id,
						'operation_id' => $uuid,
					),
				),
			),
			'/staging/jobs/(?P<job_id>\d+)/delete-files'   => array(
				array(
					WP_REST_Server::CREATABLE,
					'delete_staging_files',
					array(
						'job_id'       => $id,
						'operation_id' => $uuid,
					),
				),
			),
			'/jobs/(?P<job_id>\d+)'                        => array(
				array( WP_REST_Server::READABLE, 'job_status', array( 'job_id' => $id ) ),
			),
			'/jobs/(?P<job_id>\d+)/step'                   => array(
				array(
					WP_REST_Server::CREATABLE,
					'step',
					array(
						'job_id'        => $id,
						'owner'         => $uuid,
						// The background loop of Home: step the job only while it is still planning.
						'planning_only' => array( 'type' => 'boolean' ),
					),
				),
			),
			'/deployments/open/(?P<pair_id>\d+)'           => array(
				array( WP_REST_Server::READABLE, 'open_check', array( 'pair_id' => $id ) ),
			),
			'/deployments'                                 => array(
				array( WP_REST_Server::READABLE, 'list_deployments', array() ),
				array(
					WP_REST_Server::CREATABLE,
					'start_deployment',
					array(
						'pair_id'      => $id,
						'direction'    => array(
							'type'     => 'string',
							'enum'     => array( 'push', 'pull' ),
							'required' => true,
						),
						'scope'        => array(
							'type'     => 'array',
							'items'    => array(
								'type' => 'string',
								'enum' => array_keys( DeploymentService::scopes() ),
							),
							'minItems' => 1,
							'required' => true,
						),
						'operation_id' => $uuid,
						'replaces'     => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
			),
			'/deployments/(?P<job_id>\d+)/review'          => array(
				array( WP_REST_Server::READABLE, 'review', array( 'job_id' => $id ) ),
			),
			'/deployments/(?P<job_id>\d+)/conflicts/(?P<uuid>[0-9a-f-]{36})' => array(
				array(
					WP_REST_Server::READABLE,
					'conflict',
					array(
						'job_id' => $id,
						'uuid'   => $uuid,
					),
				),
			),
			'/deployments/(?P<job_id>\d+)/resolve'         => array(
				array(
					WP_REST_Server::CREATABLE,
					'resolve',
					array(
						'job_id'      => $id,
						'uuid'        => $uuid,
						'expected'    => $version,
						'resolution'  => array(
							'type'     => 'string',
							'enum'     => DeploymentService::RESOLUTIONS,
							'required' => true,
						),
						'whole_group' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'restored'    => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			),
			'/deployments/(?P<job_id>\d+)/defer'           => array(
				array(
					WP_REST_Server::CREATABLE,
					'defer_change',
					array(
						'job_id'   => $id,
						'expected' => $version,
						'uuid'     => array( 'required' => false ) + $uuid,
						'package'  => array(
							'type'    => 'string',
							'pattern' => '^(mu-plugins|(plugins|themes)/[A-Za-z0-9._-]+)$',
						),
						'folder'   => array(
							'type'    => 'string',
							'pattern' => self::UPLOADS_FOLDER,
						),
						'part'     => array(
							'type' => 'string',
							'enum' => array( 'files', 'main', 'activation' ),
						),
						'fields'   => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'string' ),
							'maxItems' => 32,
						),
						'defer'    => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			),
			// Ticks made quickly after one another, saved together (DeploymentService::change_ticks()).
			'/deployments/(?P<job_id>\d+)/ticks'           => array(
				array(
					WP_REST_Server::CREATABLE,
					'change_ticks',
					array(
						'job_id'   => $id,
						'expected' => $version,
						'ticks'    => array(
							'type'     => 'array',
							'required' => true,
							'minItems' => 1,
							'maxItems' => DeploymentService::TICKS_AT_ONCE,
							'items'    => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'properties'           => array(
									'uuid'    => array( 'required' => false ) + $uuid,
									'package' => array(
										'type'    => 'string',
										'pattern' => '^(mu-plugins|(plugins|themes)/[A-Za-z0-9._-]+)$',
									),
									'folder'  => array(
										'type'    => 'string',
										'pattern' => self::UPLOADS_FOLDER,
									),
									'part'    => array(
										'type' => 'string',
										'enum' => array( 'files', 'main', 'activation' ),
									),
									'defer'   => array(
										'type'     => 'boolean',
										'required' => true,
									),
								),
							),
						),
					),
				),
			),
			'/deployments/(?P<job_id>\d+)/approve'         => array(
				array(
					WP_REST_Server::CREATABLE,
					'approve',
					array(
						'job_id'    => $id,
						// What the review showed: the selection version its last saved choice returned.
						'selection' => $version,
					),
				),
			),
			'/deployments/(?P<job_id>\d+)/cancel'          => array(
				array( WP_REST_Server::CREATABLE, 'cancel', array( 'job_id' => $id ) ),
			),
			'/recovery'                                    => array(
				array( WP_REST_Server::READABLE, 'recovery', array() ),
			),
			'/recovery/checkpoints/(?P<job_id>\d+)'        => array(
				array(
					WP_REST_Server::READABLE,
					'checkpoint',
					array(
						'job_id' => $id,
						'rows'   => array(
							'type'    => 'boolean',
							'default' => false,
						),
					) + $page,
				),
			),
			'/recovery/rollbacks'                          => array(
				array(
					WP_REST_Server::CREATABLE,
					'start_rollback',
					array(
						'deployment_id' => $id,
						'uuids'         => array(
							'type'     => 'array',
							'items'    => $uuid,
							'minItems' => 1,
							'required' => true,
						),
						'operation_id'  => $uuid,
					),
				),
			),
			'/recovery/rollbacks/(?P<job_id>\d+)'          => array(
				array( WP_REST_Server::READABLE, 'rollback', array( 'job_id' => $id ) + $page ),
			),
			'/recovery/rollbacks/(?P<job_id>\d+)/resolve'  => array(
				array(
					WP_REST_Server::CREATABLE,
					'resolve_rollback',
					array(
						'job_id'     => $id,
						'uuid'       => $uuid,
						'resolution' => array(
							'type'     => 'string',
							'enum'     => array_merge( Rollback::RESOLUTIONS, array( Rollback::PUBLISH, Rollback::KEEP_PRIVATE ) ),
							'required' => true,
						),
					),
				),
			),
			'/recovery/rollbacks/(?P<job_id>\d+)/approve'  => array(
				array( WP_REST_Server::CREATABLE, 'approve_rollback', array( 'job_id' => $id ) ),
			),
			'/recovery/rollbacks/(?P<job_id>\d+)/cancel'   => array(
				array( WP_REST_Server::CREATABLE, 'cancel_rollback', array( 'job_id' => $id ) ),
			),
			'/recovery/restore-points'                     => array(
				array(
					WP_REST_Server::CREATABLE,
					'start_restore_point',
					array(
						'parts'        => $parts,
						'label'        => array(
							'type'              => 'string',
							'default'           => '',
							'maxLength'         => 190,
							// A custom sanitize callback skips the schema check, so it is asked for explicitly.
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'operation_id' => $uuid,
					),
				),
			),
			'/recovery/restore-points/(?P<id>\d+)/restore' => array(
				array(
					WP_REST_Server::CREATABLE,
					'start_full_restore',
					array(
						'id'                  => $id,
						'parts'               => $parts,
						'operation_id'        => $uuid,
						// Set only by the answer to the question a restore asks when the backup may lack rows.
						'accept_missing_rows' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			),
			'/recovery/restore-point-jobs/(?P<job_id>\d+)/cancel' => array(
				array( WP_REST_Server::CREATABLE, 'cancel_restore_point', array( 'job_id' => $id ) ),
			),
			'/recovery/restore-points/(?P<id>\d+)/delete'  => array(
				array( WP_REST_Server::CREATABLE, 'delete_restore_point', array( 'id' => $id ) ),
			),
			'/recovery/settings'                           => array(
				array(
					WP_REST_Server::CREATABLE,
					'save_recovery_settings',
					array(
						'checkpoint_days'    => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'maximum'  => 365,
							'required' => true,
						),
						'restore_points'     => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'maximum'  => 50,
							'required' => true,
						),
						'restore_point_days' => array(
							'type'     => 'integer',
							'minimum'  => 0,
							'maximum'  => 3650,
							'required' => true,
						),
						'quota_mb'           => array(
							'type'     => 'integer',
							'minimum'  => 0,
							'maximum'  => 1048576,
							'required' => true,
						),
					),
				),
			),
			'/recovery/restore-reset/retry'                => array(
				array( WP_REST_Server::CREATABLE, 'retry_restore_reset', array() ),
			),
			'/recovery/restore-reset/repaired'             => array(
				array( WP_REST_Server::CREATABLE, 'acknowledge_reset_repair', array( 'job_id' => $id ) ),
			),
			'/recovery/clean-up'                           => array(
				array( WP_REST_Server::CREATABLE, 'clean_up_recovery', array() ),
			),
			'/recovery/checkpoint-reset/retry'             => array(
				array( WP_REST_Server::CREATABLE, 'retry_checkpoint_reset', array() ),
			),
			'/recovery/checkpoint-reset/dismiss'           => array(
				array(
					WP_REST_Server::CREATABLE,
					'dismiss_checkpoint_reset',
					array(
						'job_id' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
						'hash'   => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 64,
						),
					),
				),
			),
			'/settings'                                    => array(
				array( WP_REST_Server::READABLE, 'settings', array() ),
				array(
					WP_REST_Server::CREATABLE,
					'save_settings',
					array(
						'color_scheme'     => array(
							'type' => 'string',
							'enum' => array( 'system', 'light', 'dark' ),
						),
						'scope'            => array(
							'type'     => 'array',
							'items'    => array(
								'type' => 'string',
								'enum' => array_keys( DeploymentService::scopes() ),
							),
							'minItems' => 1,
							'maxItems' => count( DeploymentService::scopes() ),
							'required' => false,
						),
						'background_check' => array(
							'type'     => 'boolean',
							'required' => false,
						),
					),
				),
			),
		);

		foreach ( $routes as $route => $endpoints ) {
			$args = array();
			foreach ( $endpoints as list( $methods, $callback, $endpoint_args ) ) {
				$args[] = array(
					'methods'             => $methods,
					'callback'            => array( $this, $callback ),
					'permission_callback' => array( Access::class, 'rest' ),
					'args'                => $endpoint_args,
				);
			}
			register_rest_route( self::NAMESPACE, $route, $args, $override );
		}

		// A closing tab hands its job to the background with navigator.sendBeacon, which sends the nonce in the body.
		register_rest_route(
			self::NAMESPACE,
			'/jobs/(?P<job_id>\d+)/handover',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'handover' ),
					'permission_callback' => array( Access::class, 'rest_form' ),
					'args'                => array(
						'job_id' => $id,
						'owner'  => $uuid,
					),
				),
			),
			$override
		);

		// Downloads are a form POST, so the browser saves the stream. Never a GET, never a public URL.
		register_rest_route(
			self::NAMESPACE,
			'/recovery/restore-points/(?P<id>\d+)/download',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'download_restore_point' ),
					'permission_callback' => array( Access::class, 'rest_form' ),
					'args'                => array( 'id' => $id ),
				),
			),
			$override
		);
	}

	/**
	 * Pairs and staging jobs.
	 */
	public function list_staging(): WP_REST_Response {
		$staging = $this->staging();
		$pairs   = array();
		foreach ( $staging->pairs() as $pair ) {
			if ( Pair::ROLE_LIVE === $pair->role && $pair->same_host ) {
				$pairs[] = self::pair( $pair );
			}
		}

		$jobs = array();
		foreach ( $staging->jobs() as $job ) {
			$jobs[] = $this->progress( $job, 0, false );
		}

		return new WP_REST_Response(
			array(
				'pairs' => $pairs,
				'jobs'  => $jobs,
			)
		);
	}

	/**
	 * Run the preflight checks without starting anything.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function preflight( WP_REST_Request $request ) {
		$staging_request = self::staging_request( $request );
		if ( $staging_request instanceof \WP_Error ) {
			return $staging_request;
		}
		return $this->guard(
			function () use ( $staging_request ) {
				return $this->staging()->preflight( $staging_request )->to_array();
			}
		);
	}

	/**
	 * Start provisioning a staging site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function create_staging( WP_REST_Request $request ) {
		$staging_request = self::staging_request( $request );
		if ( $staging_request instanceof \WP_Error ) {
			return $staging_request;
		}
		return $this->guard(
			function () use ( $staging_request, $request ) {
				return $this->progress( $this->staging()->start( $staging_request, (string) $request['operation_id'] ), 0, false );
			}
		);
	}

	/**
	 * Start removing a staging site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function remove_staging( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return $this->progress( $this->staging()->remove( (int) $request['pair_id'], (string) $request['operation_id'] ), 0, false );
			}
		);
	}

	/**
	 * A person says that this live site made a staging site and moved since, so it goes on with it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function claim_staging( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$this->staging()->claim_pair( (int) $request['pair_id'] );
				return array( 'own' => true );
			}
		);
	}

	/**
	 * Let go of a staging site that another live site made. Only this site's own records are deleted.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function forget_staging( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$this->staging()->forget_pair( (int) $request['pair_id'] );
				return array( 'forgotten' => true );
			}
		);
	}

	/**
	 * Let go of an unfinished staging site that another live site began.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function forget_staging_job( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$this->staging()->forget_job( (int) $request['job_id'] );
				return array( 'forgotten' => true );
			}
		);
	}

	/**
	 * Reconnect staging, step one: find the staging site again, read its settings and prove it is this pair's. Saves nothing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function reconnect_check( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return ( new Reconnect( $this->staging(), $this->deployments() ) )->inspect( (int) $request['pair_id'], self::reconnect_input( $request ) );
			}
		);
	}

	/**
	 * Reconnect staging, step two: prove it again, then save the new details on the pair.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function reconnect_save( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return ( new Reconnect( $this->staging(), $this->deployments() ) )->save( (int) $request['pair_id'], self::reconnect_input( $request ) );
			}
		);
	}

	/**
	 * The values a person entered for Reconnect, as they were sent. Passwords are never changed or shown.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, string|bool>
	 */
	private static function reconnect_input( WP_REST_Request $request ): array {
		$input = array();
		foreach ( array( 'path', 'db_host', 'db_name', 'db_user', 'db_password', 'table_prefix' ) as $key ) {
			if ( is_string( $request[ $key ] ) ) {
				$input[ $key ] = $request[ $key ];
			}
		}
		$input['same_site'] = true === $request['same_site'];
		return $input;
	}

	/**
	 * Arguments of the Reconnect routes: the staging folder and the values wp-config.php did not give as plain text.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function reconnect_args(): array {
		$args = array();
		foreach ( array(
			'path'         => 4096,
			'db_host'      => 255,
			'db_name'      => 255,
			'db_user'      => 255,
			'db_password'  => 1024,
			'table_prefix' => 64,
		) as $name => $max ) {
			$args[ $name ] = array(
				'type'      => 'string',
				'maxLength' => $max,
				'required'  => false,
			);
		}
		// The person answered that this is the site that made the staging site, and it moved.
		$args['same_site'] = array( 'type' => 'boolean' );
		return $args;
	}

	/**
	 * Make a one time sign in for staging. The browser posts the token to staging.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function open_staging( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return ( new StagingLogin( $this->staging(), new SystemClock() ) )->issue( (int) $request['pair_id'], wp_get_current_user() );
			}
		);
	}

	/**
	 * Let a person test page caching on a staging site, or stop it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function set_cache_testing( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$pair = $this->live_pair( (int) $request['pair_id'] );
				try {
					( new CacheTesting( $this->staging() ) )->set( $pair, (bool) $request['enabled'] );
				} catch ( StagingFailure $e ) {
					throw new Refusal( $e->getMessage(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				return array( 'enabled' => CacheTesting::is_on( $pair ) );
			}
		);
	}

	/**
	 * Run the due scheduled tasks of this staging site once. Refused anywhere else: live runs its own.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public function run_scheduled_tasks() {
		return $this->guard(
			static function () {
				if ( ! Admin::on_staging() ) {
					throw new Refusal( __( 'Scheduled tasks can be run by hand on a staging site only.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				return ScheduledTasks::run( time() );
			}
		);
	}

	/**
	 * Ignore the changes a plugin or theme made by itself, at the versions of the check shown.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function ignore_self_changes( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$this->live_pair( (int) $request['pair_id'] );
				// A selection change like a tick: the version moves, and a page that is out of date is refused.
				$changed = $this->deployments()->change_selection(
					(int) $request['job_id'],
					(int) $request['expected'],
					function () use ( $request ): array {
						return $this->deployments()->ignore_self_changes( (int) $request['job_id'], (int) $request['pair_id'], (string) $request['package'] );
					}
				);
				return array( 'selection' => $changed['selection'] ) + (array) $changed['result'];
			}
		);
	}

	/**
	 * Stop ignoring a plugin or theme's own changes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function stop_ignoring_self_changes( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$this->live_pair( (int) $request['pair_id'] );
				if ( ! IgnoredSelfChanges::stop( (int) $request['pair_id'], (string) $request['direction'], (string) $request['package'] ) ) {
					throw new Refusal( __( 'This plugin or theme is not ignored.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				return array( 'package' => (string) $request['package'] );
			}
		);
	}

	/**
	 * A live pair, or a refusal.
	 *
	 * @param int $pair_id Pair ID.
	 * @throws Refusal When there is no such pair.
	 */
	private function live_pair( int $pair_id ): Pair {
		$pair = $this->staging()->pair( $pair_id );
		if ( null === $pair || Pair::ROLE_LIVE !== $pair->role ) {
			throw new Refusal( __( 'This staging site does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $pair;
	}

	/**
	 * When something a pull copies last changed on a staging site. Live Home asks while it is on screen.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function staging_changes( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return array( 'changed' => $this->deployments()->staging_changed( (int) $request['pair_id'] ) );
			}
		);
	}

	/**
	 * Ask the background check to run now. Only a single cron event is scheduled: nothing is planned in this request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function check_now( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$state  = BackgroundCheck::for_current_site( $this->deployments() )->request_now( (int) $request['pair_id'], ! empty( $request['refresh_review'] ) ? (int) $request['job_id'] : 0 );
				$answer = array( 'state' => $state );
				if ( 'cooling' === $state ) {
					// Seconds until a replacement may be asked for again, so the page can ask once more by itself.
					$answer['retry'] = BackgroundCheck::cooling_left( (int) $request['pair_id'] );
				}
				return $answer;
			}
		);
	}

	/**
	 * Start removing what an unfinished provision left.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function clean_up_staging( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return $this->progress( $this->staging()->clean_up( (int) $request['job_id'], (string) $request['operation_id'] ), 0, false );
			}
		);
	}

	/**
	 * Delete the files of a staging site whose database is gone, and end it here.
	 *
	 * Never under a name with forget: that request, also from a page of an earlier version, deletes nothing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function delete_staging_files( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return $this->progress( $this->staging()->delete_files( (int) $request['job_id'], (string) $request['operation_id'] ), 0, false );
			}
		);
	}

	/**
	 * Status of any StageBridge job.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function job_status( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$job      = $this->any_job( (int) $request['job_id'] );
				$progress = $this->progress( $job, 0, false );
				if ( in_array( $job->job_type, DeploymentService::JOB_TYPES, true ) || Rollback::JOB_TYPE === $job->job_type ) {
					// For testers without SQL: the items by kind, with counts. Only this route reads it, never a step.
					$progress['items_summary'] = $this->deployments()->items_summary( $job->id );
					// What post discovery ran with when the check started (cron, REST, Polylang, post types), noted once per job.
					$progress['discovery_context'] = $job->metrics['discovery_context'] ?? null;
					// Each planning request that loaded a type's discovery keys: its request kind and the keys per site (capped).
					$progress['discovery_steps'] = array(
						'noted'   => (int) ( $job->metrics['discovery_steps']['noted'] ?? 0 ),
						'entries' => array_values( (array) ( $job->metrics['discovery_steps']['entries'] ?? array() ) ),
					);
				}
				return $progress;
			}
		);
	}

	/**
	 * One request of work on a staging, sync or recovery job, with a fresh budget, through Deploy\JobStepper.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function step( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$job_id = (int) $request['job_id'];
				// The browser's coordinator token is validated but never used as the lease owner. Each
				// request holds the job's leases under its own token, so a retry sent while the first
				// request still works (a proxy timed out, PHP did not) waits until that request releases
				// the lease or the lease expires, instead of renewing it and running the job beside it.
				$owner = Uuid::v4();
				$job   = $this->any_job( $job_id );
				if ( $request['planning_only'] && in_array( $job->job_type, DeploymentService::JOB_TYPES, true ) && JobStatus::PLANNING !== $job->status ) {
					// Approved, running, in review or over: this request only says where the job is.
					return $this->progress( $job, 0, false );
				}

				// While the job may run in the background, this open tab drives it first.
				$background = $this->background();
				$driving    = null !== $background && $background->drive( $job_id, (string) $request['owner'] );

				// A package switch ends the request at its first rename, so the answer is built just before it, with all its queries.
				$prepared = null;
				$step     = $this->stepper()->step_job(
					$job,
					$owner,
					function () use ( $job_id, &$prepared ): void {
						$prepared = $this->progress( $this->any_job( $job_id ), 0, false );
					}
				);
				$progress = $this->progress( $step['job'], $step['processed'], $step['busy'] );
				if ( $driving && ! $step['busy'] && ! $step['switched'] && ! $step['job']->is_finished() ) {
					// The tab may have closed while this step held the job: the background takes over now.
					$background->stepped( $job_id, (string) $request['owner'] );
				}
				if ( null !== $step['retry_after'] ) {
					// Never taken over: the browser asks again when the holder's lease runs out.
					$progress['retry_after'] = $step['retry_after'];
				}
				return $prepared ?? $progress;
			}
		);
	}

	/**
	 * The open tab with this coordinator token is closing: the background may take the job over at once.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function handover( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$background = $this->background();
				if ( null === $background ) {
					throw new Refusal( __( 'This job is not running in the background.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				return $background->handover( (int) $request['job_id'], (string) $request['owner'] );
			}
		);
	}

	/**
	 * Deployable pairs, scope choices, open jobs to resume and recent jobs.
	 */
	public function list_deployments(): WP_REST_Response {
		$deployments = $this->deployments();
		$open        = array();
		foreach ( $deployments->open_jobs() as $job ) {
			$open[] = $this->progress( $job, 0, false );
		}
		$recent = array();
		foreach ( $deployments->recent_jobs() as $job ) {
			$recent[] = $this->progress( $job, 0, false );
		}

		return new WP_REST_Response(
			array(
				'pairs'  => array_map( array( self::class, 'pair' ), $deployments->pairs() ),
				'scopes' => DeploymentService::scopes(),
				'open'   => $open,
				'recent' => $recent,
			)
		);
	}

	/**
	 * The open check of one pair, for the poll Home keeps while the background check runs.
	 *
	 * Read only and cheap: one query, and only the job's ID, status and direction. It never cancels anything
	 * (GET /deployments does, through open_jobs()) and builds no progress.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function open_check( WP_REST_Request $request ): WP_REST_Response {
		$job = $this->deployments()->open_check( (int) $request['pair_id'] );
		return new WP_REST_Response(
			array(
				'open' => null === $job ? null : array(
					'id'        => $job->id,
					'status'    => $job->status,
					'direction' => $job->direction,
				),
			)
		);
	}

	/**
	 * Start a push or pull.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function start_deployment( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$job = $this->deployments()->start(
					(int) $request['pair_id'],
					(string) $request['direction'],
					array_map( 'strval', (array) $request['scope'] ),
					(string) $request['operation_id'],
					(int) $request['replaces']
				);
				return $this->progress( $job, 0, false );
			}
		);
	}

	/**
	 * Review of a planned job.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function review( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$deployments = $this->deployments();
				$job_id      = (int) $request['job_id'];
				$job         = $deployments->job( $job_id );
				if ( null === $job ) {
					throw new Refusal( __( 'This push or pull does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				return array(
					'job'       => $this->progress( $job, 0, false ),
					'selection' => DeploymentService::selection( $job ),
				) + $deployments->review( $job_id );
			}
		);
	}

	/**
	 * Baseline, source and destination of one conflict.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function conflict( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return $this->deployments()->conflict( (int) $request['job_id'], (string) $request['uuid'] );
			}
		);
	}

	/**
	 * Resolve a conflict.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function resolve( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$deployments = $this->deployments();
				$changed     = $deployments->change_selection(
					(int) $request['job_id'],
					(int) $request['expected'],
					static function () use ( $deployments, $request ) {
						return $deployments->resolve(
							(int) $request['job_id'],
							(string) $request['uuid'],
							(string) $request['resolution'],
							(bool) $request['whole_group'],
							(bool) $request['restored']
						);
					}
				);
				return array(
					'resolved'  => $changed['result'],
					'selection' => $changed['selection'],
					'counts'    => $changed['counts'],
					'rows'      => $changed['rows'],
					'waiting'   => $changed['waiting'],
				);
			}
		);
	}

	/**
	 * Approve a reviewed job.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function approve( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$job = $this->deployments()->approve( (int) $request['job_id'], (int) $request['selection'] );
				$this->deployments()->note_use( $job );
				$this->approved( $job );
				return $this->progress( $job, 0, false );
			}
		);
	}

	/**
	 * Cancel a job before approval.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function cancel( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				// A person discards the check: one still planning goes even while a failing step holds it.
				return $this->progress( $this->deployments()->cancel( (int) $request['job_id'], true ), 0, false );
			}
		);
	}

	/**
	 * Checkpoints, deleted items, restore points, retention settings and open recovery jobs.
	 */
	public function recovery(): WP_REST_Response {
		$overview = $this->recovery_service()->overview();
		$open     = array();
		foreach ( (array) $overview['open'] as $job ) {
			$open[] = $this->progress( $job, 0, false );
		}
		$overview['open']  = $open;
		$overview['parts'] = RecoveryService::parts();
		return new WP_REST_Response( $overview );
	}

	/**
	 * One checkpoint and the state of its resources, a page at a time: `next` says where the next page starts.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function checkpoint( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				// One page at a time: listing every entry of a large pull at once compared thousands of resources in one request.
				$page = $this->recovery_service()->checkpoint( (int) $request['job_id'], (string) $request['after'], (int) $request['per_page'] );
				if ( ! empty( $request['rows'] ) ) {
					// The Undo panel adds the next pages as rows of its form, rendered and filtered as it renders its first page.
					$job          = $this->deployments()->job( (int) $request['job_id'] );
					$page['rows'] = wp_kses( \StageBridge\Admin\HistoryScreen::rows( $page['entries'], $job, null !== $job && \StageBridge\Deploy\DeploymentService::STAGING_UPDATE === $job->job_type ? $job : null ), \StageBridge\Admin\Markup::allowed() );
				}
				return $page;
			}
		);
	}

	/**
	 * Plan a rollback of chosen resources.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function start_rollback( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$job = $this->recovery_service()->start_rollback(
					(int) $request['deployment_id'],
					array_map( 'strval', (array) $request['uuids'] ),
					(string) $request['operation_id']
				);
				// The server, not the browser, decides whether a confirmed undo may skip its review page.
				return $this->progress( $job, 0, false ) + array( 'auto_runnable' => $this->recovery_service()->auto_runnable( $job ) );
			}
		);
	}

	/**
	 * A rollback and a page of its items: `next` says where the next page starts.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function rollback( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$recovery = $this->recovery_service();
				$page     = $recovery->rollback_page( (int) $request['job_id'], (string) $request['after'], (int) $request['per_page'] );
				return array(
					'job'   => $this->progress( $this->any_job( (int) $request['job_id'] ), 0, false ),
					'items' => $page['items'],
					'next'  => $page['next'],
				);
			}
		);
	}

	/**
	 * Resolve a rollback conflict.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function resolve_rollback( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return array( 'resolved' => $this->recovery_service()->resolve_rollback( (int) $request['job_id'], (string) $request['uuid'], (string) $request['resolution'] ) );
			}
		);
	}

	/**
	 * Approve a reviewed rollback.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function approve_rollback( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$job = $this->recovery_service()->approve_rollback( (int) $request['job_id'] );
				$this->approved( $job );
				return $this->progress( $job, 0, false );
			}
		);
	}

	/**
	 * Cancel a rollback before approval.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function cancel_rollback( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return $this->progress( $this->recovery_service()->cancel_rollback( (int) $request['job_id'], '', false ), 0, false );
			}
		);
	}

	/**
	 * Cancel a backup that is being made. Its partial files are removed by the steps that follow.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function cancel_restore_point( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return $this->progress( $this->recovery_service()->cancel_restore_point( (int) $request['job_id'] ), 0, false );
			}
		);
	}

	/**
	 * Start a restore point.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function start_restore_point( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$job = $this->recovery_service()->start_restore_point( array_map( 'strval', (array) $request['parts'] ), (string) $request['label'], (string) $request['operation_id'] );
				$this->approved( $job );
				return $this->progress( $job, 0, false );
			}
		);
	}

	/**
	 * Start restoring a restore point.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function start_full_restore( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$job = $this->recovery_service()->start_full_restore( (int) $request['id'], array_map( 'strval', (array) $request['parts'] ), (string) $request['operation_id'], (bool) $request['accept_missing_rows'] );
				$this->approved( $job );
				return $this->progress( $job, 0, false );
			}
		);
	}

	/**
	 * Delete a restore point.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function delete_restore_point( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$this->recovery_service()->delete_restore_point( (int) $request['id'] );
				return array( 'deleted' => true );
			}
		);
	}

	/**
	 * Stream a restore point as a tar archive.
	 *
	 * The response carries only headers. The archive is written by the
	 * rest_pre_serve_request filter, part by part, so nothing is built on
	 * disk and no URL to the file ever exists.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function download_restore_point( WP_REST_Request $request ) {
		try {
			$package = $this->recovery_service()->package( (int) $request['id'] );
		} catch ( Refusal $e ) {
			return new \WP_Error( 'stagebridge_refused', $e->getMessage(), array( 'status' => $e->status() ) );
		}

		$token    = Uuid::v4();
		$response = new WP_REST_Response( null, 200 );
		$response->set_headers(
			array(
				'Content-Type'           => 'application/x-tar',
				'Content-Disposition'    => 'attachment; filename="' . $package->file_name() . '"',
				'Cache-Control'          => 'no-store',
				'X-Accel-Buffering'      => 'no',
				'X-Content-Type-Options' => 'nosniff',
				'X-StageBridge-Package'  => $token,
			)
		);

		add_filter(
			'rest_pre_serve_request',
			static function ( $served, $result ) use ( $package, $token ) {
				if ( $served || ! $result instanceof \WP_HTTP_Response || ( $result->get_headers()['X-StageBridge-Package'] ?? '' ) !== $token ) {
					return $served;
				}
				while ( ob_get_level() > 0 ) {
					if ( ! ob_end_clean() ) {
						break;
					}
				}
				flush();
				try {
					$package->send(
						static function ( string $bytes ): void {
							echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary archive data sent as application/x-tar.
							flush();
						}
					);
				} catch ( \Throwable $e ) {
					\StageBridge\DebugLog::write( 'StageBridge restore point download failed; archive incomplete (' . get_class( $e ) . ').' );
					exit;
				}
				return true;
			},
			10,
			2
		);
		return $response;
	}

	/**
	 * Save the retention settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function save_recovery_settings( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$before   = \StageBridge\Recovery\RecoverySettings::load()->restore_points();
				$settings = $this->recovery_service()->save_settings(
					array(
						'checkpoint_days'    => (int) $request['checkpoint_days'],
						'restore_points'     => (int) $request['restore_points'],
						'restore_point_days' => (int) $request['restore_point_days'],
						'quota_mb'           => (int) $request['quota_mb'],
					)
				);
				return array(
					'settings' => $settings->to_array(),
					// Full backups the new limit no longer keeps, removed by the next clean-up.
					'excess'   => $settings->restore_points() < $before ? $this->recovery_service()->expired_point_count() : 0,
				);
			}
		);
	}

	/**
	 * Leave a change out of a pull or push in review, or put it back.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function defer_change( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$changed = $this->deployments()->change_selection(
					(int) $request['job_id'],
					(int) $request['expected'],
					function () use ( $request ): array {
						return $this->defer_now( $request );
					}
				);
				return array(
					'selection' => $changed['selection'],
					'counts'    => $changed['counts'],
					'rows'      => $changed['rows'],
					'waiting'   => $changed['waiting'],
				) + (array) $changed['result'];
			}
		);
	}

	/**
	 * Leave out or include several changes, in the order they were ticked.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function change_ticks( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return $this->deployments()->change_ticks( (int) $request['job_id'], (int) $request['expected'], array_values( (array) $request['ticks'] ) );
			}
		);
	}

	/**
	 * Leave out or include what a defer request names, under change_selection().
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 * @throws Refusal When no change is named.
	 */
	private function defer_now( WP_REST_Request $request ): array {
		$deployments = $this->deployments();
		$job_id      = (int) $request['job_id'];
		if ( null === $request['folder'] && null === $request['package'] && null !== $request['uuid'] && null !== $request['fields'] ) {
			return $deployments->select_fields( $job_id, (string) $request['uuid'], array_values( array_map( 'strval', (array) $request['fields'] ) ) );
		}
		return $deployments->defer_tick(
			$job_id,
			array(
				'folder'  => $request['folder'],
				'package' => $request['package'],
				'part'    => $request['part'],
				'uuid'    => $request['uuid'],
				'defer'   => $request['defer'],
			)
		);
	}

	/**
	 * The parts of the site every pull and push copies.
	 */
	public function settings(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'scope'            => SyncScope::get(),
				'color_scheme'     => ColorScheme::get(),
				'background_check' => BackgroundCheck::enabled(),
			)
		);
	}

	/**
	 * Save the parts of the site every pull and push copies.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function save_settings( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				if ( $request->has_param( 'background_check' ) ) {
					BackgroundCheck::set_enabled( (bool) $request['background_check'], array() !== $this->deployments()->pairs() );
				}
				$scope = $request->has_param( 'scope' ) ? SyncScope::save( array_map( 'strval', (array) $request['scope'] ) ) : SyncScope::get();
				if ( $request->has_param( 'color_scheme' ) ) {
					update_user_meta( get_current_user_id(), ColorScheme::META, ColorScheme::sanitize( $request['color_scheme'] ) );
				}
				return array(
					'scope'            => $scope,
					'color_scheme'     => ColorScheme::get(),
					'background_check' => BackgroundCheck::enabled(),
				);
			}
		);
	}

	/**
	 * Start the next attempt of a stopped restore point storage reset.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public function retry_restore_reset() {
		return $this->guard(
			function () {
				return array( 'job_id' => $this->recovery_service()->retry_restore_reset() );
			}
		);
	}

	/**
	 * Record an administrator's repair acknowledgement for a full restore the storage reset stopped.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function acknowledge_reset_repair( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				$this->recovery_service()->acknowledge_reset_repair( (int) $request['job_id'] );
				return array( 'acknowledged' => true );
			}
		);
	}

	/**
	 * Start a stopped checkpoint storage reset again.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public function retry_checkpoint_reset() {
		return $this->guard(
			function () {
				return $this->recovery_service()->retry_checkpoint_reset();
			}
		);
	}

	/**
	 * Hide the finished checkpoint storage reset report that was shown.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function dismiss_checkpoint_reset( WP_REST_Request $request ) {
		return $this->guard(
			function () use ( $request ) {
				return $this->recovery_service()->dismiss_checkpoint_reset( (int) $request['job_id'], (string) $request['hash'] );
			}
		);
	}

	/**
	 * Remove what retention no longer keeps, and the items of old checks.
	 *
	 * While database.more is true the browser asks again: each request removes a part, and the last one gives the space back.
	 */
	public function clean_up_recovery(): WP_REST_Response {
		$space = \StageBridge\Database\TableSpace::for_current_site();
		$done  = $space->prune( 10.0 );
		if ( $done['more'] ) {
			return new WP_REST_Response( array( 'database' => $done ) );
		}
		$result             = $this->recovery_service()->collect_garbage();
		$result['database'] = $done + $space->rebuild( true ) + array( 'used' => (string) size_format( $space->usage()['used'], 1 ) );
		return new WP_REST_Response( $result );
	}

	/**
	 * Progress of a job as the coordinator reads it.
	 *
	 * @param Job  $job       Job.
	 * @param int  $processed Work done by this request.
	 * @param bool $busy      Whether another request holds the job.
	 * @return array<string, mixed>
	 */
	public function progress( Job $job, int $processed, bool $busy ): array {
		$sync     = in_array( $job->job_type, DeploymentService::JOB_TYPES, true );
		$rollback = Rollback::JOB_TYPE === $job->job_type;
		$staging  = in_array( $job->job_type, array( StagingService::JOB_PROVISION, StagingService::JOB_REMOVE ), true );
		$pair_id  = $job->pair_id;
		if ( StagingService::JOB_PROVISION === $job->job_type ) {
			$pair_id = (int) ( $job->metrics['pair_id'] ?? 0 );
		}

		$metrics = $job->metrics;
		if ( $sync ) {
			$metrics = array_intersect_key( $metrics, array_flip( array( 'planning', 'planned', 'estimate', 'items', 'elementor_css_note', 'warnings' ) ) );
		} else {
			// Progress exposes only known public metrics, never administrator diagnostics (including older keys).
			$metrics = array_intersect_key( $metrics, array_flip( array( 'planning', 'planned', 'estimate', 'items', 'elementor_css_note', 'warnings', 'preflight', 'measured', 'copied', 'tables', 'skipped_rows', 'seeded', 'pair_id', 'report', 'waiting', 'restore_point', 'missing_rows', 'size', 'files', 'files_hashed', 'files_reused', 'chunks_reused', 'previous_page_reads', 'build_ms', 'build_units' ) ) );
		}

		// Item counts by resource type and status: one grouped read, also what the progress rows are built from.
		$by_type = $sync || $rollback ? $this->deployments()->counts_by_type( $job->id ) : array();

		$scope = array();
		if ( $sync ) {
			$scope = $job->scope;
		} elseif ( $rollback ) {
			// An undo names its push or pull. The resources it chose, and the planning pass of each, stay on the job:
			// a large undo chose thousands, and no step answer needs them.
			$scope = array_diff_key(
				$job->scope,
				array(
					'uuids'  => true,
					'passes' => true,
					'kept'   => true,
				)
			);
		}

		$progress = array(
			'id'                 => $job->id,
			'kind'               => $job->job_type,
			'direction'          => $job->direction,
			'pair_id'            => $pair_id,
			'status'             => $job->status,
			'phase'              => $job->phase,
			'scope'              => $scope,
			'processed'          => $processed,
			'busy'               => $busy,
			// A finished pull or Undo into live is done once the cached copies of its pages are cleared too.
			'done'               => in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::PARTIAL, JobStatus::FAILED, JobStatus::CANCELLED ), true ) && ! \StageBridge\Deploy\LiveCache::pending( $job ),
			'failed'             => JobStatus::FAILED === $job->status,
			'waiting_for_person' => JobStatus::REVIEW === $job->status,
			'error'              => FailureDetails::error_for_person( $job ),
			'error_detail'       => FailureDetails::for_person( $job ),
			'error_technical'    => FailureDetails::technical( $job ),
			'counts'             => $sync || $rollback ? $this->deployments()->counts( $job->id ) : array(),
			'counts_by_type'     => $by_type,
			'metrics'            => $metrics,
			'percent'            => $staging ? StagingProgress::percent( $job ) : null,
			'items'              => $staging ? StagingProgress::items( $job ) : null,
			'progress'           => JobProgress::of( $job, $by_type ),
			'created_at'         => $job->created_at,
			'finished_at'        => $job->finished_at,
		);
		if ( ! empty( $job->metrics[ Remover::UNREACHABLE ] ) && JobStatus::FAILED === $job->status ) {
			// Its database is gone: the page offers to delete the files of the staging site.
			$progress['can_delete_files'] = $this->staging()->can_delete_files( $job );
		}
		$background = $this->background();
		if ( null !== $background && true === (bool) apply_filters( 'stagebridge_background_runner', false ) ) {
			// Only while a runner exists: the tab then says it may close while the job runs in the background.
			$progress['background'] = $background->brief( $job );
		}
		return $progress;
	}

	/**
	 * Arguments of a staging request. Secrets are never echoed back.
	 *
	 * The database is chosen automatically unless "database" says otherwise.
	 * A separate database can use the live password without the browser
	 * sending it: "db_use_live_password" makes the server fill it in.
	 *
	 * Every field has a length limit, checked before anything runs. WordPress
	 * skips the schema check of an argument with its own sanitize callback,
	 * so those name rest_validate_request_arg as their validate callback.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function staging_args(): array {
		$text   = static function ( int $max ): array {
			return array(
				'type'              => 'string',
				'default'           => '',
				'maxLength'         => $max,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_text_field',
			);
		};
		$secret = array(
			'type'      => 'string',
			'default'   => '',
			'maxLength' => 1024,
		);
		return array(
			'topology'             => array(
				'type'     => 'string',
				'enum'     => array( StagingRequest::SUBFOLDER, StagingRequest::SUBDOMAIN ),
				'required' => true,
			),
			'slug'                 => array(
				'type'              => 'string',
				'default'           => '',
				'maxLength'         => 40,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_key',
			),
			'url'                  => array(
				'type'              => 'string',
				'default'           => '',
				'maxLength'         => 2048,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'esc_url_raw',
			),
			'path'                 => $text( 4096 ),
			'database'             => array(
				'type'    => 'string',
				'enum'    => array( StagingRequest::DATABASE_AUTO, 'separate', 'prefix' ),
				'default' => StagingRequest::DATABASE_AUTO,
			),
			'db_host'              => $text( 255 ),
			'db_name'              => $text( 64 ),
			'db_user'              => $text( 255 ),
			'db_use_live_password' => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'db_password'          => $secret,
			'prefix'               => array(
				'type'              => 'string',
				'default'           => '',
				'maxLength'         => 32,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_key',
			),
			'label'                => $text( 190 ),
			'email'                => array(
				'type'    => 'string',
				'enum'    => array( StagingRequest::EMAIL_SUPPRESS, StagingRequest::EMAIL_REDIRECT ),
				'default' => StagingRequest::EMAIL_SUPPRESS,
			),
			'email_redirect'       => array(
				'type'              => 'string',
				'default'           => '',
				'maxLength'         => 254,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_email',
			),
			'http_auth_user'       => $text( 64 ),
			'http_auth_password'   => $secret,
		);
	}

	/**
	 * Build a validated staging request from the REST arguments.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return StagingRequest|\WP_Error
	 */
	private static function staging_request( WP_REST_Request $request ) {
		$values = array();
		foreach ( array( 'topology', 'slug', 'url', 'path', 'database', 'db_host', 'db_name', 'db_user', 'prefix', 'label', 'email', 'email_redirect', 'http_auth_user' ) as $key ) {
			$values[ $key ] = (string) $request[ $key ];
		}
		$values['db_live_password'] = true === $request['db_use_live_password'] ? '1' : '';
		try {
			return StagingRequest::from_array(
				$values,
				array(
					'db_password'        => (string) $request['db_password'],
					'http_auth_password' => (string) $request['http_auth_password'],
				)
			);
		} catch ( \InvalidArgumentException $e ) {
			return new \WP_Error(
				'stagebridge_invalid_request',
				__( 'Some staging settings are not valid. Check the folder or address, the database settings and the email address.', 'stagebridge' ),
				array(
					'status' => 400,
				)
			);
		}
	}

	/**
	 * Run a callback and turn exceptions into REST errors.
	 *
	 * Refusals carry a translated message. The staging service throws
	 * developer messages in English, so those are replaced by a translated
	 * message. Developer details stay off the response.
	 *
	 * @param callable $callback Returns the response data.
	 * @phpstan-param callable(): array<string, mixed> $callback
	 * @return WP_REST_Response|\WP_Error
	 */
	private function guard( callable $callback ) {
		try {
			return new WP_REST_Response( $callback() );
		} catch ( Refusal $e ) {
			$data = array( 'status' => $e->status() );
			if ( null !== $e->selection() ) {
				// A review choice: the version the page shows now, and whether the refusal changed nothing.
				$data['selection'] = $e->selection();
				$data['unchanged'] = $e->unchanged();
			}
			if ( $e->check_again() ) {
				// The review is out of date: the page shows its Check again button.
				$data['check_again'] = true;
			}
			return new \WP_Error( 'stagebridge_refused', $e->getMessage(), $data );
		} catch ( \InvalidArgumentException $e ) {
			return new \WP_Error(
				'stagebridge_invalid',
				__( 'StageBridge cannot do this with the values sent. Reload the page and try again.', 'stagebridge' ),
				array(
					'status' => 400,
				)
			);
		} catch ( \LogicException $e ) {
			return new \WP_Error(
				'stagebridge_conflict',
				__( 'StageBridge cannot do this right now, for example because another request is still working on the job. Try again in a minute.', 'stagebridge' ),
				array(
					'status' => 409,
				)
			);
		} catch ( \Exception $e ) {
			return new \WP_Error( 'stagebridge_failed', FailureDetails::message( $e, __( 'StageBridge could not complete this request. Please try again.', 'stagebridge' ) ), array( 'status' => 500 ) );
		}
	}

	/**
	 * The job stepper, built by the first route that needs it: building it loads the sync and deployment
	 * classes, which registering the routes does not need.
	 */
	private function stepper(): JobStepper {
		if ( null === $this->stepper ) {
			$this->stepper = new JobStepper( $this->staging, $this->deployments, $this->recovery );
		}
		return $this->stepper;
	}

	/**
	 * A staging or sync job.
	 *
	 * @param int $job_id Job ID.
	 * @throws Refusal When it does not exist.
	 */
	private function any_job( int $job_id ): Job {
		return $this->stepper()->job( $job_id );
	}

	/**
	 * What the screens show about a pair. Credentials never leave the server.
	 *
	 * @param Pair $pair Pair.
	 * @return array<string, mixed>
	 */
	private static function pair( Pair $pair ): array {
		return array(
			'id'        => $pair->id,
			'label'     => $pair->label,
			'url'       => $pair->peer_url,
			'topology'  => $pair->topology,
			'status'    => $pair->status,
			'baseline'  => $pair->baseline_at,
			'same_host' => $pair->same_host,
		);
	}

	/**
	 * Tell listeners, such as Pro's runner, that a person approved this job or started it. Fired only after the
	 * service accepted it, never on a refusal. The job is approved whatever a listener does, so a listener that
	 * throws never turns the answer into an error.
	 *
	 * @param Job $job The job as approved or started.
	 */
	private function approved( Job $job ): void {
		try {
			do_action( 'stagebridge_job_approved', $job->id, $job->job_type );
		} catch ( \Throwable $e ) {
			// The approval stands: the job runs while its page is open.
			return;
		}
	}

	/**
	 * Background jobs, or null where there are none.
	 */
	private function background(): ?BackgroundJobs {
		return null === $this->background ? null : ( $this->background )();
	}

	/**
	 * Staging service.
	 */
	private function staging(): StagingService {
		return ( $this->staging )();
	}

	/**
	 * Deployment service.
	 */
	private function deployments(): DeploymentService {
		return ( $this->deployments )();
	}

	/**
	 * Recovery service.
	 */
	private function recovery_service(): RecoveryService {
		return ( $this->recovery )();
	}
}
