<?php
/**
 * Plugin bootstrap.
 *
 * @package StageBridge
 */

namespace StageBridge;

use StageBridge\Admin\Admin;
use StageBridge\Admin\SitePreview;
use StageBridge\Database\Installer;
use StageBridge\Deploy\BackgroundCheck;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobEnds;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Storage\WpdbJobStore;
use StageBridge\Kernel\Storage\WpdbLeaseStore;
use StageBridge\Kernel\SystemClock;
use StageBridge\Modules\ModuleRegistry;
use StageBridge\Recovery\RecoveryService;
use StageBridge\Rest\Controller;
use StageBridge\Staging\ChangeSignal;
use StageBridge\Staging\Configure\SafetyRefresher;
use StageBridge\Staging\PluginLedger;
use StageBridge\WordPress\PersonChanges;
use StageBridge\Staging\StagingService;
use StageBridge\WordPress\ResourceAdapters;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the container, schema and module registry together.
 */
final class Plugin {

	/**
	 * Plugin version. Keep in sync with the stagebridge.php header.
	 */
	public const VERSION = '2.4.0';

	/**
	 * Daily recovery retention event.
	 */
	public const CLEANUP_HOOK = 'stagebridge_recovery_cleanup';

	/**
	 * Shared instance created by stagebridge.php.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Path to stagebridge.php.
	 *
	 * @var string
	 */
	private $file;

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Constructor.
	 *
	 * @param string $file Path to stagebridge.php.
	 */
	public function __construct( string $file ) {
		$this->file      = $file;
		$this->container = new Container();
		$this->register_core_services();
	}

	/**
	 * Create the shared instance and hook it into WordPress. Called once from stagebridge.php.
	 *
	 * @param string $file Path to stagebridge.php.
	 */
	public static function bootstrap( string $file ): self {
		if ( null === self::$instance ) {
			self::$instance = new self( $file );
			self::settle_background_on_job_end( self::$instance );
			// Grants are written only with direct SQL: never through the options API, wp-admin/options.php included.
			add_filter( 'pre_update_option', array( \StageBridge\Deploy\GrantGuard::class, 'keep' ), PHP_INT_MAX, 3 );

			register_activation_hook( $file, array( self::class, 'activate' ) );
			register_deactivation_hook( $file, array( self::class, 'deactivate' ) );
			add_action( 'plugins_loaded', array( \StageBridge\Files\SwitchRecovery::class, 'recover_safely' ), -PHP_INT_MAX );
			// A plugin or theme whose folder is away for a moment stays switched on.
			\StageBridge\Files\KeepsActive::register();
			add_action( 'admin_post_stagebridge_dismiss_package_retirement', array( \StageBridge\Files\SwitchRecovery::class, 'handle_dismiss_retirement' ) );
			add_action( 'admin_post_stagebridge_dismiss_package_orphans', array( \StageBridge\Files\SwitchRecovery::class, 'handle_dismiss_orphans' ) );
			add_action( 'admin_post_stagebridge_retry_package_switch', array( \StageBridge\Files\SwitchRecovery::class, 'retry' ) );
			add_action( 'admin_notices', array( \StageBridge\Files\SwitchRecovery::class, 'admin_notice' ) );
			add_action( 'init', array( \StageBridge\Elementor\AfterChanges::class, 'pending' ), 1 );
			// A change of a post's terms drops what PostRecords kept of them, in every request.
			\StageBridge\WordPress\PostCaches::watch();
			// Posts StageBridge trashed: kept through WordPress's daily clean up while Undo can bring them back.
			\StageBridge\WordPress\RemovedPosts::watch();
			// A file two pictures name stays while one of them is there.
			\StageBridge\Files\SharedFiles::watch();
			add_action( 'plugins_loaded', array( self::$instance, 'boot' ) );
		}

		return self::$instance;
	}

	/**
	 * Shared instance, or null before bootstrap.
	 */
	public static function instance(): ?self {
		return self::$instance;
	}

	/**
	 * Activation hook: install the schema, then stop every background grant again (stop_background_jobs()).
	 */
	public static function activate(): void {
		global $wpdb;

		$installer = Installer::for_wpdb( $wpdb );
		// Activating a newer copy over an older schema is an upgrade; a reactivation is not.
		$installer->install( $installer->upgrading() );
		self::stop_background_jobs();
		\StageBridge\WordPress\HeldTrash::give_back();
	}

	/**
	 * Deactivation hook: stop the daily clean up, the background check and every job running in the background.
	 * Tables, options and storage stay until uninstall. Pictures StageBridge trashed whose file another one uses stay
	 * out of WordPress's clean up while StageBridge is off.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		BackgroundCheck::unschedule();
		self::stop_background_jobs();
		// Last: it reads the media library when StageBridge trashed a picture, and may be cut off at any point.
		\StageBridge\WordPress\HeldTrash::hold();
	}

	/**
	 * Wherever a job ends (a step in a tab or in the background, a cancel or a failure), the job store's write
	 * tells BackgroundJobs, which settles the job's grant at once. A site with no grant allowed or paused pays
	 * one autoloaded option read per job end, and the service is built only when a grant may need it.
	 *
	 * @param Plugin $plugin Shared instance.
	 */
	private static function settle_background_on_job_end( Plugin $plugin ): void {
		JobEnds::listen(
			static function ( string $phase, Job $job ) use ( $plugin ): void {
				if ( ! \StageBridge\Deploy\BackgroundJobs::may_settle( $job ) || ! $plugin->container->has( 'background_jobs' ) ) {
					return;
				}
				try {
					$background = $plugin->container->get( 'background_jobs' );
					if ( ! $background instanceof \StageBridge\Deploy\BackgroundJobs ) {
						return;
					}
					if ( JobEnds::ENDING === $phase ) {
						$background->note_steps( $job );
					} else {
						$background->settle( $job );
					}
				} catch ( \Throwable $e ) {
					// The job's end is written anyway; continue_job() and stop_all() remove a grant left behind.
					\StageBridge\DebugLog::write( 'StageBridge could not settle the background permission of an ended job (' . get_class( $e ) . ').' );
				}
			}
		);
	}

	/**
	 * Stop every background grant that is allowed or paused, on deactivation and again on activation. The jobs
	 * stay part done and carry on the next time someone opens StageBridge, as without a grant.
	 *
	 * Deactivation stops them so that no job runs on in the background while StageBridge is off. A grant lives in
	 * its job's row in the jobs table, which wp-admin/options.php cannot reach, so nothing on that page lifts
	 * the stop while StageBridge is off. Activation stops every grant again all the same, before any later
	 * request runs: a defence for a grant a deactivation could not stop, or one written into the jobs table some
	 * other way. Only a person allows a job again.
	 *
	 * Pro's background setting is still an option: while Pro or Community is off, options.php can turn
	 * Background running back on. That only affects approvals made later, each by a person with both
	 * capabilities, which then allow their job by themselves. It never steps a job on its own.
	 */
	private static function stop_background_jobs(): void {
		$plugin = self::$instance;
		if ( null === $plugin || ! $plugin->container->has( 'background_jobs' ) ) {
			return;
		}
		try {
			$jobs = $plugin->container->get( 'background_jobs' );
			if ( $jobs instanceof \StageBridge\Contracts\BackgroundJobs ) {
				$jobs->stop_all( 'deactivated' );
			}
		} catch ( \Throwable $e ) {
			// Deactivation and activation never fail over this. Grants written before the failure stay stopped.
			\StageBridge\DebugLog::write( 'StageBridge could not stop every background job (' . get_class( $e ) . ').' );
		}
	}

	/**
	 * Upgrade the schema if needed, collect modules, then let modules register services.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$this->installer()->maybe_install();

		$modules = $this->modules();
		// Register the lightweight shell; activity is read from each site's options.
		$modules->register( new \StageBridge\WooCommerce\Module() );
		$modules->register( new \StageBridge\Astra\Module() );
		$modules->register( new \StageBridge\Yoast\Module() );
		$modules->register( new \StageBridge\ContactForm7\Module() );
		// WPForms forms, never their entries.
		$modules->register( new \StageBridge\WPForms\Module() );
		// Dates, venues and organizers of The Events Calendar's events.
		$modules->register( new \StageBridge\EventsCalendar\Module() );
		$modules->register( new \StageBridge\RankMath\Module() );
		// Declares what the Elementor adapters (built with the core adapters) carry, for the change signal.
		$modules->register( new \StageBridge\Elementor\Module() );
		// The mail counters WP Mail SMTP keeps on each site.
		$modules->register( new \StageBridge\WpMailSmtp\Module() );
		// WPCode snippets, whole, and never its cache of them.
		$modules->register( new \StageBridge\WPCode\Module() );
		// Content Control's rules on who sees what.
		$modules->register( new \StageBridge\ContentControl\Module() );
		// Languages and translation groups of posts and terms, where Polylang runs.
		$modules->register( new \StageBridge\Polylang\Module() );
		// ACF field groups, and the values people fill in on posts. Last, because a value can name a resource of any other module.
		$modules->register( new \StageBridge\Acf\Module() );

		/**
		 * Register StageBridge modules.
		 *
		 * Registration closes when this action finishes.
		 *
		 * @param ModuleRegistry $modules Module registry.
		 */
		do_action( 'stagebridge_register_modules', $modules );
		$modules->lock();
		add_action( 'stagebridge_register_resource_adapters', array( $modules, 'register_adapters' ), 10, 3 );
		add_filter( 'stagebridge_adapter_table_classifications', array( $modules, 'table_classifications' ) );
		\StageBridge\WordPress\ManagedPosts::watch();

		$this->report_rejected_modules( $modules );

		foreach ( $modules->all() as $module ) {
			$module->register( $this->container );
		}

		$this->register_runner();
		$this->refresh_staging_after_update();
		ChangeSignal::register( $modules );
		PluginLedger::register();
		PersonChanges::register();
		// Term counts a killed job step left owed are counted again on the next admin screen of a person who may run jobs (DeferredTermCounts).
		add_action( 'admin_init', array( \StageBridge\WordPress\DeferredTermCounts::class, 'repair_for_person' ) );
		// That repair and the package notices read options that usually do not exist: one query reads them all first.
		add_action( 'admin_init', array( self::class, 'prime_admin_options' ), 1 );

		/**
		 * Fires once StageBridge has booted and all modules are registered.
		 *
		 * @param Plugin $plugin StageBridge plugin.
		 */
		do_action( 'stagebridge_loaded', $this );
	}

	/**
	 * On an admin page of a person who may manage the site, read in one query the options that the term count
	 * repair (DeferredTermCounts) and the package notices (SwitchRecovery::admin_notice()) ask for, each with its
	 * own query otherwise. They usually do not exist, and WordPress then remembers that they do not.
	 *
	 * Not on admin-ajax and heartbeat requests, which show no notice, so priming would save nothing there.
	 */
	public static function prime_admin_options(): void {
		if ( ! function_exists( 'wp_prime_option_caches' ) || wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_prime_option_caches(
			array(
				\StageBridge\WordPress\DeferredTermCounts::OWED_OPTION,
				\StageBridge\Files\SwitchRecovery::RETIREMENT,
				\StageBridge\Files\SwitchRecovery::ORPHANS,
				\StageBridge\Files\SwitchRecovery::ATTENTION,
			)
		);
	}

	/**
	 * Once after StageBridge is updated on live, bring every staging site's safety code up to date.
	 *
	 * Compares one autoloaded option with the running build on each request
	 * and does nothing else unless they differ. Refreshes only in an authorized
	 * admin request, never on a staging site, AJAX, REST or cron.
	 */
	private function refresh_staging_after_update(): void {
		// The refresh runs only in an admin page request (refresh_staging_safety()), so no other request pays for the build key,
		// which reads two file stats and the companion plugin's key.
		if ( defined( 'STAGEBRIDGE_STAGING' ) || ! is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		$build = SafetyRefresher::running_build();
		if ( get_option( SafetyRefresher::BUILD_OPTION ) === $build ) {
			return;
		}
		add_action( 'admin_init', array( $this, 'refresh_staging_safety' ), 20 );
	}

	/**
	 * Refresh staging safety only during an authorized admin request.
	 */
	public function refresh_staging_safety(): void {
		if ( defined( 'STAGEBRIDGE_STAGING' ) || ! is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
			return;
		}
		if ( ( new SafetyRefresher( $this->staging() ) )->is_root_for_another_account() ) {
			return;
		}
		$build = SafetyRefresher::running_build();
		// Once per build: backups an older build left readable for other accounts of the server are shut in at once, and
		// a clean up soon closes the files themselves.
		$private = \StageBridge\Storage\ProtectedStorage::folder_in( (string) wp_get_upload_dir()['basedir'] );
		if ( file_exists( $private->base() ) ) {
			$private->close();
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CLEANUP_HOOK );
		}
		// Once per build: staging folders that older builds left unfinished get the guard they never had.
		$this->staging()->guard_unfinished_provisions( $build );
		if ( ( new SafetyRefresher( $this->staging() ) )->after_update( $build ) ) {
			// A check an older build planned is planned again: only one in planning or review, never an approved or running job.
			DeploymentService::for_current_site( $this->staging() )->drop_checks_of_older_build( $build );
		}
	}

	/**
	 * Whether boot() has run.
	 */
	public function is_booted(): bool {
		return $this->booted;
	}

	/**
	 * Service container.
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Module registry.
	 *
	 * @throws \LogicException When the service has the wrong type.
	 */
	public function modules(): ModuleRegistry {
		$modules = $this->container->get( 'modules' );
		if ( ! $modules instanceof ModuleRegistry ) {
			throw new \LogicException( 'The modules service must be a ModuleRegistry.' );
		}
		return $modules;
	}

	/**
	 * Path to stagebridge.php.
	 */
	public function file(): string {
		return $this->file;
	}

	/**
	 * Schema installer.
	 *
	 * @throws \LogicException When the service has the wrong type.
	 */
	private function installer(): Installer {
		$installer = $this->container->get( 'installer' );
		if ( ! $installer instanceof Installer ) {
			throw new \LogicException( 'The installer service must be an Installer.' );
		}
		return $installer;
	}

	/**
	 * Register the services Community owns.
	 */
	private function register_core_services(): void {
		$this->container->set(
			'modules',
			static function (): ModuleRegistry {
				return new ModuleRegistry();
			}
		);
		$this->container->set(
			'installer',
			static function (): Installer {
				global $wpdb;
				return Installer::for_wpdb( $wpdb );
			}
		);
		$this->container->set(
			'kernel.clock',
			static function (): Clock {
				return new SystemClock();
			}
		);
		$this->container->set(
			'kernel.job_store',
			function (): WpdbJobStore {
				global $wpdb;
				return WpdbJobStore::for_schema( $wpdb, $this->installer()->schema() );
			}
		);
		$this->container->set(
			'resource_adapters',
			static function (): ResourceAdapters {
				return new ResourceAdapters();
			}
		);
		$this->container->set(
			'staging',
			static function (): StagingService {
				return StagingService::for_current_site();
			}
		);
		// Contract 1.1: staging signs requests to live and live verifies them.
		$this->container->set(
			'pair_link',
			function (): \StageBridge\Contracts\PairLink {
				return $this->staging()->pair_link();
			}
		);
		$this->container->set(
			'deployments',
			function (): DeploymentService {
				return DeploymentService::for_current_site( $this->staging() );
			}
		);
		$this->container->set(
			'kernel.leases',
			function ( Container $container ): LeaseManager {
				global $wpdb;
				$clock = $container->get( 'kernel.clock' );
				if ( ! $clock instanceof Clock ) {
					throw new \LogicException( 'The kernel.clock service must be a Clock.' );
				}
				return new LeaseManager( WpdbLeaseStore::for_schema( $wpdb, $this->installer()->schema() ), $clock );
			}
		);
		// Contract 1.1: Pro hands over plugin and theme packages for same host staging here.
		$this->container->set(
			'incoming_packages',
			function ( Container $container ): \StageBridge\Contracts\IncomingPackages {
				$leases = $container->get( 'kernel.leases' );
				$clock  = $container->get( 'kernel.clock' );
				if ( ! $leases instanceof LeaseManager || ! $clock instanceof Clock ) {
					throw new \LogicException( 'The incoming_packages service needs kernel.leases and kernel.clock.' );
				}
				return \StageBridge\Files\IncomingPackageStore::for_current_site( new \StageBridge\Staging\StagingInstalledPackages( $this->staging() ), $leases, $clock );
			}
		);
		// Contract 1.6: the staging sites of this live site, for a screen that lists them.
		$this->container->set(
			'staging_sites',
			function ( Container $container ): \StageBridge\Contracts\StagingSites {
				$jobs = $container->get( 'kernel.job_store' );
				if ( ! $jobs instanceof WpdbJobStore ) {
					throw new \LogicException( 'The staging_sites service needs kernel.job_store.' );
				}
				return new \StageBridge\Staging\StagingSites(
					$this->staging(),
					$jobs,
					static function () use ( $container ): DeploymentService {
						$deployments = $container->get( 'deployments' );
						if ( ! $deployments instanceof DeploymentService ) {
							throw new \LogicException( 'The deployments service must be a DeploymentService.' );
						}
						return $deployments;
					}
				);
			}
		);
		// Contract 1.7: install one sealed package on staging and put it back, for a module that runs several.
		$this->container->set(
			'package_installs',
			static function ( Container $container ): \StageBridge\Contracts\PackageInstalls {
				$jobs = $container->get( 'kernel.job_store' );
				if ( ! $jobs instanceof WpdbJobStore ) {
					throw new \LogicException( 'The package_installs service needs kernel.job_store.' );
				}
				$deployments = static function () use ( $container ): DeploymentService {
					$deployments = $container->get( 'deployments' );
					if ( ! $deployments instanceof DeploymentService ) {
						throw new \LogicException( 'The deployments service must be a DeploymentService.' );
					}
					return $deployments;
				};
				return new \StageBridge\Deploy\PackageInstalls(
					$jobs,
					$deployments,
					static function () use ( $deployments ): RecoveryService {
						return RecoveryService::for_current_site( $deployments() );
					}
				);
			}
		);
		// Contract 1.5: a job a person approved may keep running with the tab closed.
		$this->container->set(
			'background_jobs',
			function ( Container $container ): \StageBridge\Contracts\BackgroundJobs {
				global $wpdb;
				$jobs   = $container->get( 'kernel.job_store' );
				$clock  = $container->get( 'kernel.clock' );
				$leases = $container->get( 'kernel.leases' );
				if ( ! $jobs instanceof WpdbJobStore || ! $clock instanceof Clock || ! $leases instanceof LeaseManager ) {
					throw new \LogicException( 'The background_jobs service needs kernel.job_store, kernel.clock and kernel.leases.' );
				}
				// The same services, built on first use, that step a job for the browser.
				$deployments = static function () use ( $container ): DeploymentService {
					$deployments = $container->get( 'deployments' );
					if ( ! $deployments instanceof DeploymentService ) {
						throw new \LogicException( 'The deployments service must be a DeploymentService.' );
					}
					return $deployments;
				};
				$stepper     = new \StageBridge\Deploy\JobStepper(
					function (): StagingService {
						return $this->staging();
					},
					$deployments,
					static function () use ( $deployments ): RecoveryService {
						return RecoveryService::for_current_site( $deployments() );
					},
					$jobs
				);
				return new \StageBridge\Deploy\BackgroundJobs( $wpdb, $jobs, $clock, $leases, $stepper );
			}
		);
	}

	/**
	 * Hook the REST job runner and the admin screens into WordPress.
	 */
	private function register_runner(): void {
		$staging     = function (): StagingService {
			return $this->staging();
		};
		$deployments = function (): DeploymentService {
			$deployments = $this->container->get( 'deployments' );
			if ( ! $deployments instanceof DeploymentService ) {
				throw new \LogicException( 'The deployments service must be a DeploymentService.' );
			}
			return $deployments;
		};

		$recovery = function () use ( $deployments ): RecoveryService {
			return RecoveryService::for_current_site( $deployments() );
		};

		$background = function (): ?\StageBridge\Deploy\BackgroundJobs {
			$jobs = $this->container->get( 'background_jobs' );
			return $jobs instanceof \StageBridge\Deploy\BackgroundJobs ? $jobs : null;
		};

		// The controller is built only when WordPress registers REST routes: a visitor or admin page never loads it.
		add_action(
			'rest_api_init',
			static function () use ( $staging, $deployments, $recovery, $background ): void {
				( new Controller( $staging, $deployments, $recovery, $background ) )->register_routes();
			}
		);
		// The shared destination runtime of adapter modules belongs to core, not to any module.
		add_action( 'rest_api_init', array( \StageBridge\WordPress\AdapterRuntimeController::class, 'register' ) );

		// Opening a page in staging's editor asks live whether it changed there (Daniel, 2026-12-22).
		$link = static function () use ( $staging ): \StageBridge\Contracts\PairLink {
			return $staging()->pair_link();
		};
		if ( defined( 'STAGEBRIDGE_STAGING' ) ) {
			( new \StageBridge\Admin\LiveVersionNotice(
				$link,
				static function () use ( $staging ): ?\StageBridge\Kernel\Contracts\IdentityMap {
					return $staging()->own_identities();
				}
			) )->register();
		} else {
			$route = new \StageBridge\Rest\LiveVersionRoute(
				$link,
				static function () use ( $staging ): \StageBridge\Staging\LiveVersion {
					return $staging()->live_version();
				},
				false
			);
			add_action( 'rest_api_init', array( $route, 'register' ) );
		}

		// Retention runs once a day as well as from the Recovery screen. It skips itself while a job is open.
		add_action(
			self::CLEANUP_HOOK,
			static function () use ( $recovery ): void {
				// Left by a switch off that was cut off, or when StageBridge came back without its activation.
				\StageBridge\WordPress\HeldTrash::give_back();
				$space = \StageBridge\Database\TableSpace::for_current_site();
				$more  = $space->prune()['more'];
				if ( $more ) {
					// A large backlog goes in several runs, not one a day. Planned first, in case the server cuts this one off.
					wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::CLEANUP_HOOK );
				}
				try {
					$recovery()->collect_garbage();
				} catch ( \StageBridge\Recovery\DatabaseFailure $e ) {
					// The database did not answer: nothing more is deleted now. The next run cleans up.
					return;
				}
				if ( ! $more ) {
					$space->rebuild();
				}
			}
		);
		if ( false === wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}

		// Live checks for staging changes by itself every five minutes: only if Home was opened lately and the
		// switch in Settings is on, and it only plans. The event is scheduled when a staging site is stored and
		// cleared on deactivation, on uninstall and when no staging site is left.
		add_action( 'stagebridge_pair_deleted', array( BackgroundCheck::class, 'forget_pair' ) );
		add_filter( 'cron_schedules', array( BackgroundCheck::class, 'add_interval' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- A fixed five minute interval for the background check.
		add_action(
			BackgroundCheck::HOOK,
			static function () use ( $deployments ): void {
				try {
					BackgroundCheck::event( $deployments(), false );
				} catch ( \StageBridge\Recovery\DatabaseFailure $e ) {
					// The database did not answer. The next run, in five minutes, checks.
					return;
				}
			}
		);
		add_action(
			BackgroundCheck::NOW_HOOK,
			static function ( $pair_id = 0 ) use ( $deployments ): void {
				// The staging site Home asked for. An event without one (an older one, or the next planning step) takes the next in turn.
				try {
					BackgroundCheck::event( $deployments(), true, is_numeric( $pair_id ) ? (int) $pair_id : 0 );
				} catch ( \StageBridge\Recovery\DatabaseFailure $e ) {
					return;
				}
			},
			10,
			1
		);
		add_action(
			'stagebridge_pair_stored',
			static function ( $pair ): void {
				if ( $pair instanceof \StageBridge\Staging\Pair && \StageBridge\Staging\Pair::ROLE_LIVE === $pair->role && $pair->same_host && \StageBridge\Staging\Pair::STATUS_ACTIVE === $pair->status ) {
					BackgroundCheck::maybe_schedule( true );
				}
			}
		);

		add_action(
			'stagebridge_pair_deleted',
			static function () use ( $deployments ): void {
				if ( array() === $deployments()->pairs() ) {
					BackgroundCheck::unschedule();
				}
			}
		);

		if ( is_admin() ) {
			( new Admin( $staging, $deployments, $recovery ) )->register();
		} else {
			SitePreview::register();
		}
	}

	/**
	 * Staging service.
	 *
	 * @throws \LogicException When the service has the wrong type.
	 */
	private function staging(): StagingService {
		$staging = $this->container->get( 'staging' );
		if ( ! $staging instanceof StagingService ) {
			throw new \LogicException( 'The staging service must be a StagingService.' );
		}
		return $staging;
	}

	/**
	 * Tell developers about modules the registry refused.
	 *
	 * @param ModuleRegistry $modules Module registry.
	 */
	private function report_rejected_modules( ModuleRegistry $modules ): void {
		foreach ( $modules->get_errors() as $error ) {
			_doing_it_wrong(
				esc_html( ModuleRegistry::class . '::register' ),
				esc_html(
					sprintf(
						/* translators: 1: module ID, 2: error code. */
						__( 'StageBridge module "%1$s" was not registered (%2$s).', 'stagebridge' ),
						$error['module_id'],
						$error['code']
					)
				),
				esc_html( self::VERSION )
			);
		}
	}
}
