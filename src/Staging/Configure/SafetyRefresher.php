<?php
/**
 * Brings the safety code and StageBridge itself on existing staging sites up to date.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Configure;

use StageBridge\Database\Answer;
use StageBridge\Deploy\Refusal;
use StageBridge\Files\FileRights;
use StageBridge\Files\Filesystem;
use StageBridge\Files\FilesystemUnavailable;
use StageBridge\Files\UnsafePath;
use StageBridge\Files\WpFilesystem;
use StageBridge\Recovery\DatabaseFailure;
use StageBridge\Staging\Pair;
use StageBridge\Staging\StagingFailure;
use StageBridge\Staging\StagingFolder;
use StageBridge\Staging\StagingService;
use StageBridge\Staging\StagingTarget;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites the safety plugin, the StageBridge block of .htaccess and the
 * StageBridge plugin folder on every same host staging site StageBridge
 * owns, when they differ from what this version would write.
 *
 * Runs once after StageBridge is updated on live and before every push or
 * pull, including the pull check Home prepares when it opens. Rendering a
 * screen never reads or writes staging files. Only folders whose marker
 * names the pair are touched, only those StageBridge files are written,
 * and in .htaccess only the lines between the StageBridge BEGIN and END
 * markers change. Writes refuse symlinks and paths outside the staging
 * folder and replace each file in one step. Staging content, other
 * plugins, wp-config.php and the database are never touched.
 */
final class SafetyRefresher {

	public const CURRENT = 'current';
	public const UPDATED = 'updated';
	public const FAILED  = 'failed';
	public const SKIPPED = 'skipped';

	/**
	 * Option holding the StageBridge build the last refresh after an update ran for.
	 */
	public const BUILD_OPTION = 'stagebridge_safety_build';

	/**
	 * Option holding what refreshes did since the Staging screen last said so.
	 */
	public const OPTION = 'stagebridge_safety_refresh';

	/**
	 * Option holding, per pair ID, the StageBridge build last copied to that staging site.
	 */
	public const PLUGIN_OPTION = 'stagebridge_staging_plugin';

	/**
	 * Folder of StageBridge in the plugins folder, on live and on staging.
	 */
	public const PLUGIN_FOLDER = 'stagebridge';

	/**
	 * Staging service.
	 *
	 * @var StagingService
	 */
	private $service;

	/**
	 * Constructor.
	 *
	 * @param StagingService $service Staging service.
	 */
	public function __construct( StagingService $service ) {
		$this->service = $service;
	}

	/**
	 * Key of the StageBridge build running now, cheap enough to compare on every request.
	 */
	public static function running_build(): string {
		$template = SafetyProfile::template();
		$pro      = StagingCompanions::live_key( WP_PLUGIN_DIR );
		return ( defined( 'STAGEBRIDGE_VERSION' ) ? (string) STAGEBRIDGE_VERSION : '' ) . '|' . (string) @filemtime( $template ) . '|' . (string) @filesize( $template ) . ( '' === $pro ? '' : '|pro:' . $pro ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing template only changes the key.
	}

	/**
	 * Whether this is root on the site of another account, such as "sudo wp plugin list", which WP-CLI runs as an admin
	 * page. A private file that root writes is closed to the site itself, so a refresh waits for the site's own account.
	 * Where the web server's own PHP is root, root is the site and reads its files.
	 */
	public function is_root_for_another_account(): bool {
		if ( 'cli' !== PHP_SAPI || ! function_exists( 'posix_geteuid' ) || 0 !== posix_geteuid() ) {
			return false;
		}
		$folders = array( (string) wp_get_upload_dir()['basedir'] );
		foreach ( $this->service->pairs() as $pair ) {
			$folders[] = (string) ( $pair->security_meta['target']['root'] ?? '' );
		}
		foreach ( $folders as $folder ) {
			if ( '' !== $folder && is_dir( $folder ) && FileRights::root_in_other_hands( $folder ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Refresh every staging site once for a new StageBridge build.
	 *
	 * @param string $build Key of the running build.
	 * @return bool Whether a refresh ran.
	 */
	public function after_update( string $build ): bool {
		if ( get_option( self::BUILD_OPTION ) === $build ) {
			return false;
		}
		$this->service->pairs();
		if ( Answer::missing( $this->service->live_db() ) ) {
			// Nobody can say which staging sites there are: the next admin request tries again.
			return false;
		}
		// Record first, so concurrent requests do not all refresh.
		$previous = get_option( self::BUILD_OPTION );
		update_option( self::BUILD_OPTION, $build, true );
		$failed = false;
		foreach ( $this->refresh_all() as $result ) {
			$failed = $failed || self::FAILED === $result['status'];
		}
		if ( $failed ) {
			// A staging site still has old safety code: the next admin request tries again.
			if ( false === $previous ) {
				delete_option( self::BUILD_OPTION );
			} else {
				update_option( self::BUILD_OPTION, $previous, true );
			}
		}
		return true;
	}

	/**
	 * Refresh every same host staging site stored on live.
	 *
	 * @return array<int, array{status: string, error: string, warning: string}> Result per pair ID.
	 */
	public function refresh_all(): array {
		$results = array();
		foreach ( $this->service->pairs() as $pair ) {
			if ( self::eligible( $pair ) ) {
				$results[ $pair->id ] = $this->refresh( $pair );
			}
		}
		return $results;
	}

	/**
	 * Refresh one staging site.
	 *
	 * @param Pair $pair Live pair.
	 * @return array{status: string, error: string, warning: string}
	 */
	public function refresh( Pair $pair ): array {
		if ( ! self::eligible( $pair ) ) {
			return array(
				'status'  => self::SKIPPED,
				'error'   => '',
				'warning' => '',
			);
		}

		$warning = '';
		$brought = false;
		try {
			$status = $this->write( $pair, $warning, $brought );
			$error  = '';
		} catch ( Refusal $e ) {
			// Another live site made it, as far as can be told. Home says so, with what to do about it.
			return array(
				'status'  => self::SKIPPED,
				'error'   => '',
				'warning' => '',
			);
		} catch ( StagingFailure $e ) {
			$status = self::FAILED;
			$error  = $e->getMessage();
		} catch ( DatabaseFailure $e ) {
			$status = self::FAILED;
			$error  = __( 'The database did not answer for a moment, so StageBridge stopped. Try again in a minute.', 'stagebridge' );
		} catch ( UnsafePath $e ) {
			$status = self::FAILED;
			$error  = __( 'A StageBridge file on staging is a symlink or sits outside the staging folder, so StageBridge left it alone.', 'stagebridge' );
		} catch ( FilesystemUnavailable $e ) {
			$status = self::FAILED;
			$error  = __( 'WordPress needs FTP or SSH credentials to write the staging files.', 'stagebridge' );
		}

		$this->record( $pair, $status, $error, $warning, $brought );
		return array(
			'status'  => $status,
			'error'   => $error,
			'warning' => $warning,
		);
	}

	/**
	 * What refreshes did since the Staging screen last showed it, then forget it.
	 *
	 * @return array{type: string, message: string}|null
	 */
	public function take_notice(): ?array {
		$state = get_option( self::OPTION );
		if ( ! is_array( $state ) ) {
			return null;
		}
		delete_option( self::OPTION );

		$failed  = array_values( array_filter( array_map( 'strval', (array) ( $state['failed'] ?? array() ) ) ) );
		$updated = count( (array) ( $state['updated'] ?? array() ) );
		if ( array() !== $failed ) {
			return array(
				'type'    => 'error',
				/* translators: %s: why the staging site could not be updated. */
				'message' => sprintf( __( 'StageBridge could not bring a staging site up to this version: %s', 'stagebridge' ), implode( ' ', array_unique( $failed ) ) ),
			);
		}
		$warned = array_values( array_filter( array_map( 'strval', (array) ( $state['warned'] ?? array() ) ) ) );
		if ( array() !== $warned ) {
			return array(
				'type'    => 'warning',
				/* translators: %s: what StageBridge could not do on a staging site. */
				'message' => sprintf( __( 'StageBridge left a staging site as it is: %s', 'stagebridge' ), implode( ' ', array_unique( $warned ) ) ),
			);
		}
		if ( $updated > 0 ) {
			return array(
				'type'    => 'success',
				/* translators: %d: number of staging sites. */
				'message' => sprintf( _n( 'Brought %d staging site up to this StageBridge version.', 'Brought %d staging sites up to this StageBridge version.', $updated, 'stagebridge' ), $updated ),
			);
		}
		return null;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- The last ones come from StagingService, StagingWriter and WpFilesystem.
	/**
	 * Write what differs.
	 *
	 * @param Pair   $pair    Live pair.
	 * @param string $warning Set to what needs saying without being a failure.
	 * @param bool   $brought Set to whether this version of StageBridge changed something on staging: its safety code, its folder or a companion. A plugin's connection disconnected again does not count.
	 * @return string CURRENT or UPDATED.
	 * @throws StagingFailure When the stored passwords cannot be read or the folder does not carry this pair's marker.
	 * @throws Refusal When another live site made it, as far as can be told.
	 * @throws UnsafePath When a file is a symlink or outside the staging folder.
	 * @throws FilesystemUnavailable When WordPress would ask for FTP or SSH credentials.
	 * @throws DatabaseFailure When the database did not answer.
	 */
	private function write( Pair $pair, string &$warning, bool &$brought ): string {
		try {
			$target = $this->service->target_of( $pair );
		} catch ( Refusal | StagingFailure $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			// Never an error page: this runs in the first admin request after an update.
			throw new StagingFailure( __( 'The saved staging passwords cannot be read, because the site keys in wp-config.php changed.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}
		$root   = $target->root();
		$fs     = new WpFilesystem( array( $root ) );
		$marker = ( new StagingFolder( $root, $this->service->live_environment(), $fs ) )->marker();
		if ( null === $marker || ! hash_equals( $pair->pair_uuid, $marker['pair_uuid'] ) || $this->service->folder_lost( $pair ) ) {
			throw new StagingFailure( __( 'The staging folder does not carry this staging site\'s marker, so StageBridge left it alone.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		$writer  = new StagingWriter( $root, $fs );
		$changed = false;
		ProtectedStorage::folder_in( $root . '/wp-content/uploads' )->close();
		$closed = StagingConfigurator::tighten_config( $this->service->live_environment(), $root );

		$plugin = $root . '/wp-content/mu-plugins/' . SafetyProfile::FILE;
		$wanted = SafetyProfile::contents();
		if ( '' === $wanted ) {
			throw new StagingFailure( __( 'The staging safety plugin is missing from StageBridge.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}
		if ( $writer->read( $plugin ) !== $wanted ) {
			$writer->write( $plugin, $wanted );
			$changed = true;
		}

		$htaccess = $root . '/.htaccess';
		$current  = (string) $writer->read( $htaccess );
		$updated  = StagingConfigurator::with_block( $current, CacheTesting::is_on( $pair ) );
		if ( $updated !== $current ) {
			$writer->write( $htaccess, $updated );
			$changed = true;
		}

		if ( $this->write_plugin( $pair, $root . '/wp-content/plugins/' . self::PLUGIN_FOLDER, $writer, $fs ) ) {
			$changed = true;
		}

		$this->service->ensure_pair_link( $pair );

		if ( $this->pro_companion()->sync( $pair, $target, $writer, $fs ) ) {
			$changed = true;
		}
		$brought = $changed;

		if ( $this->disconnect( $target, $warning ) ) {
			$changed = true;
		}
		if ( ! $closed && '' === $warning ) {
			$warning = StagingConfigurator::open_config_warning();
		}

		return $changed ? self::UPDATED : self::CURRENT;
	}

	/**
	 * Disconnect the plugins that hold a connection to an outside service on staging, as at creation.
	 *
	 * Only the exact options and user meta of the registry are removed from the staging database.
	 * Nothing is switched off and live is never touched.
	 *
	 * @param StagingTarget $target  Staging site.
	 * @param string        $warning Set to why a refusal or an unsaved record needs saying.
	 * @return bool Whether anything changed.
	 * @throws StagingFailure When a read or a delete failed.
	 */
	private function disconnect( StagingTarget $target, string &$warning ): bool {
		$db = $target->connect();
		try {
			$disconnector = new StagingDisconnector( $target, $db, $this->service->live_db(), $this->service->live_environment()->table_prefix() );
			$changed      = $disconnector->run();
			$warning      = $disconnector->warning();
			return $changed;
		} finally {
			$db->close();
		}
	}

	/**
	 * Copies and switches on the companion plugins an extension lists, such as Pro, on staging while they are active on live.
	 */
	private function pro_companion(): StagingCompanions {
		return new StagingCompanions( $this->service->live_environment() );
	}

	/**
	 * Make StageBridge on staging the same build as on live.
	 *
	 * StageBridge leaves its own folder out of every push and pull, so
	 * without this a staging site keeps the StageBridge it was made with,
	 * with screens and routes that no longer match live. Both sites are on
	 * this server, so this is same host plugin sync. Files that differ are
	 * replaced one at a time in one step each, files the live build no
	 * longer has are removed, and nothing is switched on or off. Each build
	 * is copied once per staging site, so a later screen load only reads
	 * one option.
	 *
	 * @param Pair          $pair   Live pair.
	 * @param string        $target StageBridge folder on staging.
	 * @param StagingWriter $writer Contained writer for the staging folder.
	 * @param Filesystem    $fs     Filesystem for the staging folder.
	 * @return bool Whether a file changed.
	 * @throws UnsafePath When the folder on staging, or a file in it, is a symlink.
	 * @throws DatabaseFailure When the database did not answer.
	 */
	private function write_plugin( Pair $pair, string $target, StagingWriter $writer, Filesystem $fs ): bool {
		$build  = self::running_build();
		$copied = Answer::option( self::PLUGIN_OPTION );
		$copied = is_array( $copied ) ? $copied : array();
		if ( ( $copied[ $pair->id ] ?? '' ) === $build ) {
			return false;
		}

		$source  = $this->service->live_environment()->plugins_dir() . '/' . self::PLUGIN_FOLDER;
		$changed = PluginFolderCopy::mirror( $source, $target, $writer, $fs );

		$copied[ $pair->id ] = $build;
		update_option( self::PLUGIN_OPTION, $copied, false );
		return $changed;
	}

	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Keep a result for the Staging screen notice.
	 *
	 * @param Pair   $pair    Pair.
	 * @param string $status  Status.
	 * @param string $error   Why it failed.
	 * @param string $warning What needs saying without being a failure.
	 * @param bool   $brought Whether this StageBridge version changed something on staging. Only that is announced as bringing it up to date.
	 */
	private function record( Pair $pair, string $status, string $error, string $warning, bool $brought ): void {
		$recordable = ( self::UPDATED === $status && $brought ) || self::FAILED === $status;
		if ( ! $recordable && '' === $warning ) {
			return;
		}
		$state = get_option( self::OPTION );
		$state = is_array( $state ) ? $state : array();
		if ( $recordable ) {
			$key   = self::UPDATED === $status ? 'updated' : 'failed';
			$other = self::UPDATED === $status ? 'failed' : 'updated';

			$state[ $key ]              = (array) ( $state[ $key ] ?? array() );
			$state[ $key ][ $pair->id ] = self::UPDATED === $status ? true : $error;
			unset( $state[ $other ][ $pair->id ] );
		}
		if ( '' !== $warning ) {
			$state['warned']              = (array) ( $state['warned'] ?? array() );
			$state['warned'][ $pair->id ] = $warning;
		}
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Whether StageBridge owns the staging site of a pair here.
	 *
	 * @param Pair $pair Pair.
	 */
	private static function eligible( Pair $pair ): bool {
		return $pair->same_host && Pair::ROLE_LIVE === $pair->role && Pair::STATUS_ACTIVE === $pair->status && isset( $pair->security_meta['target'] );
	}
}
