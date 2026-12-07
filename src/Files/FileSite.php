<?php
/**
 * File engine configuration of one site.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\SystemClock;
use StageBridge\Recovery\RecoverySettings;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Where one site's files are, how to write them, its protected storage and
 * its exclusions.
 */
final class FileSite {

	/**
	 * Locations.
	 *
	 * @var Locations
	 */
	private $locations;

	/**
	 * Filesystem.
	 *
	 * @var Filesystem
	 */
	private $fs;

	/**
	 * Protected storage.
	 *
	 * @var ProtectedStorage
	 */
	private $storage;

	/**
	 * Clock file times are compared with.
	 *
	 * @var Clock
	 */
	private $fs_clock;

	/**
	 * Exclusions.
	 *
	 * @var Exclusions
	 */
	private $exclusions;

	/**
	 * Seconds recovery copies of files are kept.
	 *
	 * @var int
	 */
	private $retention = 2592000;

	/**
	 * Persists the pending journal on the destination site.
	 *
	 * @var (callable(array<string,mixed>):void)|null
	 */
	private $switch_notice = null;

	/**
	 * Final notice cleanup.
	 *
	 * @var (callable(string):void)|null
	 */
	private $switch_clear = null;

	/**
	 * Set the scoped destination notice cleanup callback.
	 *
	 * @param callable $clear Clears only a matching journal notice.
	 * @phpstan-param callable(string):void $clear
	 */
	public function set_switch_clear( callable $clear ): void {
		$this->switch_clear = $clear;
	}

	/**
	 * Retire final notices before expiry removes the journal they describe.
	 *
	 * @param string $file Final journal path.
	 */
	public function finish_switch( string $file ): void {
		if ( null !== $this->switch_clear ) {
			( $this->switch_clear )( basename( $file ) );
		}
		if ( function_exists( 'get_option' ) ) {
			global $wpdb;
			SwitchRecovery::clear_notice( $wpdb, $wpdb->options, basename( $file ) );
		}
	}

	/**
	 * Register the destination site's pending switch before renaming.
	 *
	 * @param callable $notice Persists a pending journal notice.
	 * @phpstan-param callable(array<string,mixed>):void $notice
	 */
	public function set_switch_notice( callable $notice ): void {
		$this->switch_notice = $notice;
	}

	/**
	 * Publish a journal to both the destination and coordinator request hooks.
	 *
	 * @param string $file Journal path in protected storage.
	 */
	public function announce_switch( string $file ): void {
		$roots = array();
		foreach ( $this->locations->all() as $location ) {
			$roots[ $location->key() ] = $location->root();
		}
		$notice = array(
			'roots'   => $roots,
			'storage' => $this->fs->real_path( $this->storage->base() ) ?? $this->storage->base(),
			'journal' => basename( $file ),
		);
		if ( null !== $this->switch_notice ) {
			( $this->switch_notice )( $notice );
		}
		if ( function_exists( 'update_option' ) ) {
			SwitchRecovery::announce( $notice );
		}
	}

	/**
	 * Constructor.
	 *
	 * @param Locations        $locations  Locations.
	 * @param Filesystem       $fs         Filesystem.
	 * @param ProtectedStorage $storage    Protected storage of this site.
	 * @param Clock            $fs_clock   Clock file times are compared with.
	 * @param Exclusions|null  $exclusions Exclusions, the defaults when null.
	 */
	public function __construct( Locations $locations, Filesystem $fs, ProtectedStorage $storage, Clock $fs_clock, ?Exclusions $exclusions = null ) {
		$this->locations  = $locations;
		$this->fs         = $fs;
		$this->storage    = $storage;
		$this->fs_clock   = $fs_clock;
		$this->exclusions = $exclusions ?? Exclusions::defaults();
	}

	/**
	 * The WordPress site that is loaded.
	 *
	 * @param bool $same_host Whether the pair shares a host.
	 */
	public static function for_current_site( bool $same_host ): self {
		$locations = Locations::for_current_site( $same_host );
		$fs        = new WpFilesystem( $locations->code_roots() );
		$clock     = new SystemClock();

		$storage = ProtectedStorage::for_current_site( $fs, $clock );
		$storage->set_quota( RecoverySettings::quota() );
		$site = new self( $locations, $fs, $storage, $clock, Exclusions::filtered() );
		$site->set_retention( RecoverySettings::retention() );
		return $site;
	}

	/**
	 * Sync excludes must use plugins; initial whole-site provisioning retains
	 * its own copy policy, just as it may copy core into a new staging site.
	 */
	public function for_file_sync(): self {
		$copy             = clone $this;
		$copy->exclusions = $this->exclusions->with( array( 'mu-plugins', 'mu-plugins/**' ) );
		return $copy;
	}
	/**
	 * The files a full backup holds and its restore writes: these exclusions plus StageBridge 1.x's own folder.
	 */
	public function for_backups(): self {
		$copy             = clone $this;
		$copy->exclusions = $this->exclusions->for_backups();
		return $copy;
	}

	/**
	 * Locations.
	 */
	public function locations(): Locations {
		return $this->locations;
	}

	/**
	 * Filesystem.
	 */
	public function fs(): Filesystem {
		return $this->fs;
	}

	/**
	 * Protected storage.
	 */
	public function storage(): ProtectedStorage {
		return $this->storage;
	}

	/**
	 * Clock file times are compared with.
	 */
	public function fs_clock(): Clock {
		return $this->fs_clock;
	}

	/**
	 * Exclusions.
	 */
	public function exclusions(): Exclusions {
		return $this->exclusions;
	}

	/**
	 * Seconds recovery copies of files are kept.
	 */
	public function retention(): int {
		return $this->retention;
	}

	/**
	 * Keep recovery copies of files for a number of seconds.
	 *
	 * @param int $seconds Seconds, at least one hour.
	 */
	public function set_retention( int $seconds ): void {
		$this->retention = max( 3600, $seconds );
	}

	/**
	 * A reader of this site's files for the other site of a same host pair.
	 */
	public function source(): FileSource {
		return new LocalFileSource( $this );
	}

	/**
	 * Whether any location of this site overlaps a location of another site.
	 *
	 * @param FileSite $other Other site.
	 */
	public function overlaps( FileSite $other ): bool {
		foreach ( $this->locations->all() as $mine ) {
			foreach ( $other->locations()->all() as $theirs ) {
				$a = $mine->root() . '/';
				$b = $theirs->root() . '/';
				if ( 0 === strpos( $a, $b ) || 0 === strpos( $b, $a ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
