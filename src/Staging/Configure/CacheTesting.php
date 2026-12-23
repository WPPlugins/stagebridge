<?php
/**
 * Lets a person test page caching on a staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Configure;

use StageBridge\Files\FilesystemUnavailable;
use StageBridge\Files\UnsafePath;
use StageBridge\Files\WpFilesystem;
use StageBridge\Kernel\Uuid;
use StageBridge\Staging\Pair;
use StageBridge\Staging\StagingFailure;
use StageBridge\Staging\StagingFolder;
use StageBridge\Staging\StagingService;
use StageBridge\Staging\StagingTarget;

defined( 'ABSPATH' ) || exit;

/**
 * Staging normally sets WP_CACHE to false, keeps WP-Cron off and tells every
 * page cache to store nothing. This lifts all three for one staging site
 * (Daniel, 2026-12-21), and puts them back. Emails stay held, payment and
 * webhook calls stay blocked, and pages stay hidden from search engines.
 *
 * It changes two lines of staging's own wp-config.php, StageBridge's block of
 * its .htaccess and one entry of its safety profile. Live is never changed
 * apart from the note on the pair that says the switch is on.
 */
final class CacheTesting {

	/**
	 * Entry of the pair's metadata on live and of the safety profile on staging.
	 */
	public const FLAG = 'cache_testing';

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
	 * Whether caching may be tested on this staging site now.
	 *
	 * @param Pair $pair Live pair.
	 */
	public static function is_on( Pair $pair ): bool {
		return ! empty( $pair->security_meta[ self::FLAG ] );
	}

	/**
	 * Whether this staging site asks visitors for a password. A page cache answers before the password is asked for.
	 *
	 * @param Pair $pair Live pair.
	 */
	public static function has_password( Pair $pair ): bool {
		return '' !== (string) ( $pair->security_meta['target']['http_auth_user'] ?? '' );
	}

	/**
	 * Switch cache testing on or off.
	 *
	 * @param Pair $pair Live pair.
	 * @param bool $on   Whether caching may be tested.
	 * @throws StagingFailure When staging cannot be changed. When switching on fails, everything is put back.
	 */
	public function set( Pair $pair, bool $on ): void {
		if ( Pair::ROLE_LIVE !== $pair->role || Pair::STATUS_ACTIVE !== $pair->status || ! $pair->same_host || $this->service->removal_blocks( $pair->id ) ) {
			throw new StagingFailure( __( 'This staging site is not ready, so StageBridge left it alone.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}
		if ( $on && self::has_password( $pair ) ) {
			throw new StagingFailure( __( 'This staging site has a password. A cached page would be shown without asking for it, so caching cannot be tested here.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}
		// A job someone approved is cancelled when it meets the lease below, so it goes first.
		$this->require_idle();

		// The pair is saved whole, so nothing else may rewrite it meanwhile, and the row is read again inside the lease.
		$owner = Uuid::v4();
		if ( ! $this->service->hold_reconnect( $pair, $owner ) ) {
			throw new StagingFailure( __( 'This staging site is busy. Try again in a minute.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}
		try {
			// Something may have been approved just before the lease was taken.
			$this->require_idle();
			$this->switch_to( $this->service->pair( $pair->id ) ?? $pair, $on );
			$fresh = $this->service->pair( $pair->id );
			if ( null === $fresh ) {
				throw new StagingFailure( __( 'This staging site is not ready, so StageBridge left it alone.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			}
			$fresh->security_meta[ self::FLAG ] = $on;
			$this->service->save_pair( $fresh );
			$pair->security_meta = $fresh->security_meta;
		} finally {
			$this->service->release_reconnect( $pair, $owner );
		}
	}

	/**
	 * Refuse while a job is approved or running.
	 *
	 * @throws StagingFailure When one is.
	 */
	private function require_idle(): void {
		if ( $this->service->job_under_way() ) {
			throw new StagingFailure( __( 'StageBridge is still working on a pull, push, undo, backup or staging site. Wait until it has finished, then try again.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}
	}

	/**
	 * Change staging, and put it back when switching on fails.
	 *
	 * @param Pair $pair Live pair, as stored now.
	 * @param bool $on   Whether caching may be tested.
	 * @throws StagingFailure When staging cannot be changed.
	 * @throws \Throwable When switching on fails, after everything is put back.
	 */
	private function switch_to( Pair $pair, bool $on ): void {
		if ( $on ) {
			// An older safety plugin on staging does not know the switch.
			$fresh = ( new SafetyRefresher( $this->service ) )->refresh( $pair );
			if ( SafetyRefresher::FAILED === $fresh['status'] ) {
				throw new StagingFailure( $fresh['error'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			}
		}
		try {
			$this->apply( $pair, $on );
		} catch ( \Throwable $e ) {
			if ( $on ) {
				try {
					$this->apply( $pair, false );
				} catch ( \Throwable $ignored ) {
					// What failed first is what the person reads.
					unset( $ignored );
				}
			}
			throw self::failure( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}
	}

	/**
	 * Write the three places.
	 *
	 * @param Pair $pair Live pair.
	 * @param bool $on   Whether caching may be tested.
	 * @throws StagingFailure When the folder is not this pair's, or its wp-config.php is not as StageBridge wrote it.
	 */
	private function apply( Pair $pair, bool $on ): void {
		$target = $this->service->target_of( $pair );
		$root   = $target->root();
		$fs     = new WpFilesystem( array( $root ) );
		$marker = ( new StagingFolder( $root, $this->service->live_environment(), $fs ) )->marker();
		if ( null === $marker || ! hash_equals( $pair->pair_uuid, $marker['pair_uuid'] ) ) {
			throw new StagingFailure( __( 'The staging folder does not carry this staging site\'s marker, so StageBridge left it alone.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}
		$writer  = new StagingWriter( $root, $fs );
		$config  = $root . '/wp-config.php';
		$current = (string) $writer->read( $config );
		$wanted  = WpConfig::with_cache_testing( $current, $on );
		if ( null === $wanted ) {
			throw new StagingFailure( __( 'The staging wp-config.php sets WP_CACHE or DISABLE_WP_CRON in a way StageBridge cannot change, so StageBridge left it alone.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		// On: wp-config.php goes last, so no cache starts before the rest agrees. Off: it goes first, so caching stops at once.
		$steps = array(
			function () use ( $target, $on ): void {
				$this->flag( $target, $on );
			},
			static function () use ( $writer, $root, $on ): void {
				$file = $root . '/.htaccess';
				$old  = (string) $writer->read( $file );
				$new  = StagingConfigurator::with_block( $old, $on );
				if ( $new !== $old ) {
					$writer->write( $file, $new );
				}
			},
			static function () use ( $writer, $config, $current, $wanted ): void {
				if ( $wanted !== $current ) {
					// It holds the database password: rights someone tightened stay tight.
					$mode = fileperms( $config );
					$writer->write( $config, $wanted, false === $mode ? null : $mode & 0777 );
				}
			},
		);
		foreach ( $on ? $steps : array_reverse( $steps ) as $step ) {
			$step();
		}
	}

	/**
	 * Tell staging's safety plugin.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param bool          $on     Whether caching may be tested.
	 */
	private function flag( StagingTarget $target, bool $on ): void {
		( new StagingCompanions( $this->service->live_environment() ) )->set_profile_flag( $target, self::FLAG, $on );
	}

	/**
	 * Any failure as one a person can read.
	 *
	 * @param \Throwable $e Failure.
	 */
	private static function failure( \Throwable $e ): StagingFailure {
		if ( $e instanceof StagingFailure ) {
			return $e;
		}
		if ( $e instanceof UnsafePath ) {
			return new StagingFailure( __( 'A StageBridge file on staging is a symlink or sits outside the staging folder, so StageBridge left it alone.', 'stagebridge' ) );
		}
		if ( $e instanceof FilesystemUnavailable ) {
			return new StagingFailure( __( 'WordPress needs FTP or SSH credentials to write the staging files.', 'stagebridge' ) );
		}
		return new StagingFailure( __( 'StageBridge could not change the staging site.', 'stagebridge' ) );
	}
}
