<?php
/**
 * Incoming plugin and theme packages.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Contracts\IncomingPackages;
use StageBridge\Contracts\IncomingWriter;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps an incoming package in ProtectedStorage::AREA_INCOMING until staging installs it.
 *
 * Each file is one randomly named .bin blob. One JSON manifest per package
 * maps each portable path ("<slug>/inc/cart.php") to its blob, size and
 * sha256. The manifest's expiry sidecar lists every blob as a companion, so
 * collect_garbage removes the whole package after EXPIRY_SECONDS, even blobs
 * a crashed request created before the manifest was saved. No name with an
 * executable extension is ever created under uploads.
 *
 * Room for the package limits is checked at open() against the protected
 * storage quota and free disk space, and every chunk is counted again as it
 * is written, since a reservation cannot outlive the request.
 */
final class IncomingPackageStore implements IncomingPackages {

	/**
	 * Most bytes and files of one package, filterable through stagebridge_incoming_package_limits.
	 */
	public const DEFAULT_LIMITS = array(
		'bytes' => 67108864,
		'files' => 5000,
	);

	/**
	 * Seconds a package is kept after open().
	 */
	public const EXPIRY_SECONDS = 86400;

	/**
	 * Lease key prefix, followed by the handle.
	 */
	public const LEASE_PREFIX = 'stagebridge_incoming:';

	/**
	 * Seconds one request holds the lease.
	 */
	private const LEASE_SECONDS = 60;

	/**
	 * Manifest format.
	 */
	private const FORMAT = 1;

	/**
	 * Bytes hashed per read when a file completes.
	 */
	private const HASH_CHUNK = 1048576;

	/**
	 * Bytes read from a main file for its header, as WordPress reads them.
	 */
	private const HEADER_BYTES = 8192;

	/**
	 * Storage.
	 *
	 * @var ProtectedStorage
	 */
	private $storage;

	/**
	 * Leases.
	 *
	 * @var LeaseManager
	 */
	private $leases;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Staging's installed plugins and themes.
	 *
	 * @var InstalledPackages
	 */
	private $installed;

	/**
	 * Makes the work budget of one request.
	 *
	 * @var callable(): WorkBudget
	 */
	private $budget;

	/**
	 * Package limits.
	 *
	 * @var array{bytes: int, files: int}
	 */
	private $limits;

	/**
	 * Constructor.
	 *
	 * @param ProtectedStorage       $storage   Live's protected storage.
	 * @param LeaseManager           $leases    Leases.
	 * @param Clock                  $clock     Clock.
	 * @param InstalledPackages      $installed Staging's installed plugins and themes.
	 * @param callable(): WorkBudget $budget    Makes the work budget of one request.
	 * @param array<string, mixed>   $limits    bytes and files of one package.
	 */
	public function __construct( ProtectedStorage $storage, LeaseManager $leases, Clock $clock, InstalledPackages $installed, callable $budget, array $limits = self::DEFAULT_LIMITS ) {
		$this->storage   = $storage;
		$this->leases    = $leases;
		$this->clock     = $clock;
		$this->installed = $installed;
		$this->budget    = $budget;
		$this->limits    = array(
			'bytes' => max( 1, (int) ( $limits['bytes'] ?? self::DEFAULT_LIMITS['bytes'] ) ),
			'files' => max( 1, (int) ( $limits['files'] ?? self::DEFAULT_LIMITS['files'] ) ),
		);
	}

	/**
	 * Store of the live site that is loaded.
	 *
	 * @param InstalledPackages $installed Staging's installed plugins and themes.
	 * @param LeaseManager      $leases    Leases.
	 * @param Clock             $clock     Clock.
	 */
	public static function for_current_site( InstalledPackages $installed, LeaseManager $leases, Clock $clock ): self {
		$storage = ProtectedStorage::for_current_site( new NativeFilesystem(), $clock );
		$storage->set_quota( \StageBridge\Recovery\RecoverySettings::quota() );

		/**
		 * Filters the most bytes and files one incoming plugin or theme package may hold.
		 *
		 * @param array{bytes: int, files: int} $limits Limits.
		 */
		$limits = (array) apply_filters( 'stagebridge_incoming_package_limits', self::DEFAULT_LIMITS );

		return new self(
			$storage,
			$leases,
			$clock,
			$installed,
			static function () use ( $clock ): WorkBudget {
				return \StageBridge\Deploy\RequestBudget::files( $clock );
			},
			$limits
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int    $pair_id          Live pair ID of a same host staging site.
	 * @param string $kind             KIND_PLUGIN or KIND_THEME.
	 * @param string $slug             Folder name of the plugin or theme.
	 * @param string $expected_version Version the package must declare.
	 * @param string $origin           ORIGIN_UPDATE or ORIGIN_UPLOAD.
	 * @param string $operation_id     Immutable operation ID.
	 * @throws \InvalidArgumentException When an argument is malformed.
	 * @throws IncomingRefused When the package cannot be accepted.
	 */
	public function open( int $pair_id, string $kind, string $slug, string $expected_version, string $origin, string $operation_id ): string {
		if ( self::KIND_PLUGIN !== $kind && self::KIND_THEME !== $kind ) {
			throw new \InvalidArgumentException( 'Incoming packages are plugins or themes.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( self::ORIGIN_UPDATE !== $origin && self::ORIGIN_UPLOAD !== $origin ) {
			throw new \InvalidArgumentException( 'Incoming packages come from an update or an upload.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( ! self::valid_slug( $kind, $slug ) ) {
			throw new \InvalidArgumentException( 'The slug must be the folder name of a plugin or theme StageBridge may change.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( strlen( $expected_version ) > 64 || 1 === preg_match( '/[^\x21-\x7E]/', $expected_version ) ) {
			throw new \InvalidArgumentException( 'The expected version is malformed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( '' === $operation_id || strlen( $operation_id ) > 191 || 1 === preg_match( '/[^\x21-\x7E]/', $operation_id ) ) {
			throw new \InvalidArgumentException( 'The operation ID must be 1 to 191 printable characters.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( ! $this->installed->same_host( $pair_id ) ) {
			throw new IncomingRefused( IncomingRefused::NOT_SAME_HOST, ( function_exists( '__' ) ? __( 'Packages can only be installed into a staging site on this same server.', 'stagebridge' ) : 'Packages can only be installed into a staging site on this same server.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		$handle   = substr( hash( 'sha256', 'stagebridge-incoming:' . $operation_id ), 0, 32 );
		$existing = $this->load( $handle, false );
		if ( null !== $existing ) {
			if ( $existing['pair_id'] === $pair_id && $existing['kind'] === $kind && $existing['slug'] === $slug && $existing['expected_version'] === $expected_version && $existing['origin'] === $origin ) {
				return $handle;
			}
			throw new IncomingRefused( IncomingRefused::CONFLICT, ( function_exists( '__' ) ? __( 'This operation already started a different package.', 'stagebridge' ) : 'This operation already started a different package.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$this->discard_files( $handle );

		$this->check_installed( $pair_id, $kind, $slug, $expected_version );

		// Room for the whole package now, so a download never starts into a full disk or quota.
		$this->storage->reserve( ProtectedStorage::AREA_INCOMING, $this->limits['bytes'] );
		$this->storage->release_reservation( $this->limits['bytes'] );

		$now      = (int) $this->clock->now();
		$manifest = array(
			'format'           => self::FORMAT,
			'handle'           => $handle,
			'pair_id'          => $pair_id,
			'kind'             => $kind,
			'slug'             => $slug,
			'expected_version' => $expected_version,
			'origin'           => $origin,
			'operation_id'     => $operation_id,
			'created_at'       => $now,
			'expires_at'       => $now + self::EXPIRY_SECONDS,
			'limits'           => $this->limits,
			'sealed'           => false,
			'result'           => null,
			'files'            => array(),
		);
		$file     = $this->manifest_file( $handle );
		// The sidecar first, so a manifest never exists without its expiry.
		$this->storage->expire_at( $file, $manifest['expires_at'], array( 'companions' => array() ) );
		$this->storage->write_json( $file, $manifest );
		return $handle;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string                                     $handle Handle from open().
	 * @param string                                     $owner  Lease owner token of this request.
	 * @param callable(IncomingWriter, WorkBudget): void $writer Writes files.
	 * @return array{files: int, bytes: int}
	 * @throws \InvalidArgumentException When the owner is empty.
	 * @throws IncomingRefused When the handle is unknown, busy or sealed, or a put is refused.
	 */
	public function work( string $handle, string $owner, callable $writer ): array {
		if ( '' === $owner ) {
			throw new \InvalidArgumentException( 'A lease owner is required.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$this->claim( $handle, $owner );
		try {
			$manifest = $this->require_manifest( $handle );
			if ( true === $manifest['sealed'] ) {
				throw new IncomingRefused( IncomingRefused::SEALED, ( function_exists( '__' ) ? __( 'This package is complete and cannot change.', 'stagebridge' ) : 'This package is complete and cannot change.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			$budget  = ( $this->budget )();
			$changed = false;
			$put     = function ( string $relative, int $offset, string $bytes, bool $last ) use ( &$manifest, &$changed, $budget ): void {
				$this->put( $manifest, $relative, $offset, $bytes, $last, $changed );
				$budget->charge( strlen( $bytes ) );
			};
			try {
				$writer( new IncomingChunkWriter( $put ), $budget );
			} finally {
				// Every accepted chunk is kept, also when a later one was refused.
				if ( $changed ) {
					$this->storage->write_json( $this->manifest_file( $handle ), $manifest );
				}
			}
			return self::totals( $manifest );
		} finally {
			$this->leases->release( self::LEASE_PREFIX . $handle, $owner );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $handle Handle from open().
	 * @return array{files: int, bytes: int, header_version: string, main_file: string}
	 * @throws IncomingRefused When the package is incomplete or fails a check.
	 */
	public function seal( string $handle ): array {
		$owner = 'seal:' . bin2hex( random_bytes( 8 ) );
		$this->claim( $handle, $owner );
		try {
			$manifest = $this->require_manifest( $handle );
			if ( true === $manifest['sealed'] && is_array( $manifest['result'] ) ) {
				return $manifest['result'];
			}
			if ( array() === $manifest['files'] ) {
				throw new IncomingRefused( IncomingRefused::INCOMPLETE, ( function_exists( '__' ) ? __( 'The package has no files.', 'stagebridge' ) : 'The package has no files.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			foreach ( $manifest['files'] as $entry ) {
				if ( true !== $entry['complete'] ) {
					throw new IncomingRefused( IncomingRefused::INCOMPLETE, ( function_exists( '__' ) ? __( 'The package is not complete yet.', 'stagebridge' ) : 'The package is not complete yet.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
				}
				if ( $this->storage->size( $this->blob_file( $entry['blob'] ) ) !== $entry['size'] ) {
					throw new IncomingRefused( IncomingRefused::DAMAGED, ( function_exists( '__' ) ? __( 'A stored file of the package is damaged. Start again.', 'stagebridge' ) : 'A stored file of the package is damaged. Start again.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
				}
			}

			$installed = $this->check_installed( $manifest['pair_id'], $manifest['kind'], $manifest['slug'], $manifest['expected_version'] );
			$main      = $installed['main_file'];
			if ( ! isset( $manifest['files'][ $main ] ) ) {
				throw new IncomingRefused( IncomingRefused::NO_MAIN_FILE, self::kind_text( $manifest['kind'], ( function_exists( '__' ) ? __( 'The package has no main plugin file with the name staging uses.', 'stagebridge' ) : 'The package has no main plugin file with the name staging uses.' ), ( function_exists( '__' ) ? __( 'The package has no style.css.', 'stagebridge' ) : 'The package has no style.css.' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			$location = self::KIND_PLUGIN === $manifest['kind'] ? Location::PLUGINS : Location::THEMES;
			$entry    = $manifest['files'][ $main ];
			$start    = $entry['size'] > 0 ? $this->storage->read_range( $this->blob_file( $entry['blob'] ), 0, min( self::HEADER_BYTES, $entry['size'] ) ) : '';
			$headers  = Packages::headers(
				$location . '/' . $manifest['slug'],
				array( $location . '/' . $main => '' ),
				static function () use ( $start ): string {
					return $start;
				}
			);
			if ( '' === $headers['name'] ) {
				throw new IncomingRefused( IncomingRefused::NO_MAIN_FILE, self::kind_text( $manifest['kind'], ( function_exists( '__' ) ? __( 'The main plugin file has no Plugin Name header.', 'stagebridge' ) : 'The main plugin file has no Plugin Name header.' ), ( function_exists( '__' ) ? __( 'The style.css file has no Theme Name header.', 'stagebridge' ) : 'The style.css file has no Theme Name header.' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			if ( $headers['version'] !== $manifest['expected_version'] ) {
				throw new IncomingRefused( IncomingRefused::WRONG_VERSION, ( function_exists( '__' ) ? __( 'The package declares a different version than the update offered.', 'stagebridge' ) : 'The package declares a different version than the update offered.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}

			$totals                   = self::totals( $manifest );
			$result                   = array(
				'files'          => $totals['files'],
				'bytes'          => $totals['bytes'],
				'header_version' => $headers['version'],
				'main_file'      => $main,
			);
			$manifest['sealed']       = true;
			$manifest['result']       = $result;
			$manifest['package_name'] = $headers['name'];
			$this->storage->write_json( $this->manifest_file( $handle ), $manifest );
			return $result;
		} finally {
			$this->leases->release( self::LEASE_PREFIX . $handle, $owner );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $handle Handle from open().
	 * @throws IncomingRefused When a request is still writing the package.
	 */
	public function discard( string $handle ): void {
		if ( ! self::valid_handle( $handle ) ) {
			return;
		}
		$owner = 'discard:' . bin2hex( random_bytes( 8 ) );
		$this->claim( $handle, $owner );
		try {
			$this->discard_files( $handle );
		} finally {
			$this->leases->release( self::LEASE_PREFIX . $handle, $owner );
		}
	}

	/**
	 * Manifest of a package that has not expired.
	 *
	 * @param string $handle Handle.
	 * @return array{format: int, handle: string, pair_id: int, kind: string, slug: string, expected_version: string, origin: string, operation_id: string, created_at: int, expires_at: int, limits: array{bytes: int, files: int}, sealed: bool, result: array{files: int, bytes: int, header_version: string, main_file: string}|null, files: array<string, array{blob: string, size: int, sha256: string|null, complete: bool}>, package_name?: string}
	 * @throws IncomingRefused When it is unknown or expired.
	 */
	public function manifest( string $handle ): array {
		return $this->require_manifest( $handle );
	}

	/**
	 * Read part of a complete file of a package.
	 *
	 * @param string $handle   Handle.
	 * @param string $relative Path starting with "<slug>/".
	 * @param int    $offset   Offset.
	 * @param int    $length   Most bytes.
	 * @throws IncomingRefused When the package or file is unknown or incomplete.
	 */
	public function read( string $handle, string $relative, int $offset, int $length ): string {
		$manifest = $this->require_manifest( $handle );
		$entry    = $manifest['files'][ $relative ] ?? null;
		if ( null === $entry || true !== $entry['complete'] ) {
			throw new IncomingRefused( IncomingRefused::UNKNOWN, ( function_exists( '__' ) ? __( 'The package has no such complete file.', 'stagebridge' ) : 'The package has no such complete file.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$length = min( $length, $entry['size'] - $offset );
		if ( $offset < 0 || $length <= 0 ) {
			return '';
		}
		return $this->storage->read_range( $this->blob_file( $entry['blob'] ), $offset, $length );
	}

	/**
	 * Accept one chunk into the manifest.
	 *
	 * @param array<string, mixed> $manifest Manifest, updated.
	 * @param string               $relative Path.
	 * @param int                  $offset   Offset.
	 * @param string               $bytes    Chunk.
	 * @param bool                 $last     Whether it ends the file.
	 * @param bool                 $changed  Set when the manifest changed.
	 * @throws IncomingRefused When the chunk is refused. check_path() also throws UnsafePath.
	 */
	private function put( array &$manifest, string $relative, int $offset, string $bytes, bool $last, bool &$changed ): void {
		$path   = $this->check_path( $manifest, $relative );
		$length = strlen( $bytes );
		if ( $offset < 0 ) {
			throw new IncomingRefused( IncomingRefused::OUT_OF_ORDER, self::out_of_order_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		if ( isset( $manifest['files'][ $path ] ) ) {
			$entry  = $manifest['files'][ $path ];
			$blob   = $this->blob_file( $entry['blob'] );
			$actual = (int) $this->storage->size( $blob );
			if ( $offset < $actual || true === $entry['complete'] ) {
				// Only a retry of bytes already written is accepted.
				$end = $offset + $length;
				if ( $end > $actual || ( $last && $end !== $actual ) || ( $length > 0 && $this->storage->read_range( $blob, $offset, $length ) !== $bytes ) ) {
					throw new IncomingRefused( IncomingRefused::OUT_OF_ORDER, self::out_of_order_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
				}
				if ( $last && true !== $entry['complete'] ) {
					$this->complete( $manifest, $path, $actual );
					$changed = true;
				}
				return;
			}
			if ( $offset > $actual ) {
				throw new IncomingRefused( IncomingRefused::OUT_OF_ORDER, self::out_of_order_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		} else {
			foreach ( $manifest['files'] as $other ) {
				if ( true !== $other['complete'] ) {
					throw new IncomingRefused( IncomingRefused::OUT_OF_ORDER, ( function_exists( '__' ) ? __( 'Each file must be finished before the next one starts.', 'stagebridge' ) : 'Each file must be finished before the next one starts.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
				}
			}
			if ( 0 !== $offset ) {
				throw new IncomingRefused( IncomingRefused::OUT_OF_ORDER, self::out_of_order_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			if ( count( $manifest['files'] ) + 1 > $manifest['limits']['files'] ) {
				throw new IncomingRefused( IncomingRefused::TOO_MANY_FILES, ( function_exists( '__' ) ? __( 'The package has more files than StageBridge accepts.', 'stagebridge' ) : 'The package has more files than StageBridge accepts.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		}

		if ( self::totals( $manifest, true )['bytes'] + $length > $manifest['limits']['bytes'] ) {
			throw new IncomingRefused( IncomingRefused::TOO_LARGE, ( function_exists( '__' ) ? __( 'The package is larger than StageBridge accepts.', 'stagebridge' ) : 'The package is larger than StageBridge accepts.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		if ( ! isset( $manifest['files'][ $path ] ) ) {
			$name                       = bin2hex( random_bytes( 16 ) ) . '.bin';
			$manifest['files'][ $path ] = array(
				'blob'     => $name,
				'size'     => 0,
				'sha256'   => null,
				'complete' => false,
			);
			$changed                    = true;
			$companions                 = $this->companions( $manifest['handle'] );
			$companions[]               = $name;
			// The blob is listed before it exists, so expiry and discard always find it.
			$this->storage->expire_at( $this->manifest_file( $manifest['handle'] ), $manifest['expires_at'], array( 'companions' => $companions ) );
		}

		$blob = $this->blob_file( $manifest['files'][ $path ]['blob'] );
		if ( $length > 0 ) {
			$this->storage->write_range( $blob, $offset, $bytes );
		} elseif ( null === $this->storage->size( $blob ) ) {
			$this->storage->write_range( $blob, 0, '' );
		}
		$manifest['files'][ $path ]['size'] = $offset + $length;
		$changed                            = true;
		if ( $last ) {
			$this->complete( $manifest, $path, $offset + $length );
		}
	}

	/**
	 * Mark a file complete with its hash.
	 *
	 * @param array<string, mixed> $manifest Manifest, updated.
	 * @param string               $path     Path.
	 * @param int                  $size     Size.
	 */
	private function complete( array &$manifest, string $path, int $size ): void {
		$blob    = $this->blob_file( $manifest['files'][ $path ]['blob'] );
		$context = hash_init( 'sha256' );
		for ( $at = 0; $at < $size; $at += self::HASH_CHUNK ) {
			hash_update( $context, $this->storage->read_range( $blob, $at, min( self::HASH_CHUNK, $size - $at ) ) );
		}
		$manifest['files'][ $path ]['size']     = $size;
		$manifest['files'][ $path ]['sha256']   = hash_final( $context );
		$manifest['files'][ $path ]['complete'] = true;
	}

	/**
	 * Normalize a path and check it is a file inside the package folder.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @param string               $relative Path.
	 * @throws UnsafePath When the path is unsafe, hidden or excluded.
	 * @throws IncomingRefused When it is outside the package folder.
	 */
	private function check_path( array $manifest, string $relative ): string {
		$path     = PathGuard::normalize( $relative );
		$segments = explode( '/', $path );
		if ( count( $segments ) < 2 || $segments[0] !== $manifest['slug'] ) {
			throw new IncomingRefused( IncomingRefused::OUTSIDE, ( function_exists( '__' ) ? __( 'Every file of the package must be inside one folder named after the plugin or theme.', 'stagebridge' ) : 'Every file of the package must be inside one folder named after the plugin or theme.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		foreach ( $segments as $segment ) {
			if ( '.' === $segment[0] ) {
				throw new UnsafePath( ( function_exists( '__' ) ? __( 'Hidden files are not accepted in a package.', 'stagebridge' ) : 'Hidden files are not accepted in a package.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		}
		$location = self::KIND_PLUGIN === $manifest['kind'] ? Location::PLUGINS : Location::THEMES;
		if ( null !== Exclusions::defaults()->reason( $location . '/' . $path, false ) ) {
			throw new UnsafePath( ( function_exists( '__' ) ? __( 'The package contains a file StageBridge never copies.', 'stagebridge' ) : 'The package contains a file StageBridge never copies.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return $path;
	}

	/**
	 * Check staging has the plugin or theme as a folder, older than the expected version.
	 *
	 * @param int    $pair_id          Pair.
	 * @param string $kind             Kind.
	 * @param string $slug             Slug.
	 * @param string $expected_version Expected version.
	 * @return array{main_file: string, version: string}
	 * @throws IncomingRefused When it is not.
	 */
	private function check_installed( int $pair_id, string $kind, string $slug, string $expected_version ): array {
		$installed = $this->installed->installed( $pair_id, $kind, $slug );
		if ( null === $installed ) {
			throw new IncomingRefused( IncomingRefused::NOT_INSTALLED, self::kind_text( $kind, ( function_exists( '__' ) ? __( 'This plugin is not installed on staging. Only updates can be installed this way.', 'stagebridge' ) : 'This plugin is not installed on staging. Only updates can be installed this way.' ), ( function_exists( '__' ) ? __( 'This theme is not installed on staging. Only updates can be installed this way.', 'stagebridge' ) : 'This theme is not installed on staging. Only updates can be installed this way.' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$main  = $installed['main_file'];
		$parts = explode( '/', $main );
		$valid = self::KIND_THEME === $kind ? $slug . '/style.css' === $main : 2 === count( $parts ) && $parts[0] === $slug && 1 === preg_match( '/\.php$/i', $parts[1] );
		if ( ! $valid ) {
			throw new IncomingRefused( IncomingRefused::NOT_FOLDER, ( function_exists( '__' ) ? __( 'Only plugins and themes in their own folder can be updated this way.', 'stagebridge' ) : 'Only plugins and themes in their own folder can be updated this way.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		if ( '' === $expected_version || ! version_compare( $expected_version, $installed['version'], '>' ) ) {
			throw new IncomingRefused( IncomingRefused::NOT_NEWER, ( function_exists( '__' ) ? __( 'The package is not newer than the version on staging.', 'stagebridge' ) : 'The package is not newer than the version on staging.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return $installed;
	}

	/**
	 * Claim the lease of a handle.
	 *
	 * @param string $handle Handle.
	 * @param string $owner  Owner.
	 * @throws IncomingRefused When the handle is malformed or another request holds it.
	 */
	private function claim( string $handle, string $owner ): void {
		if ( ! self::valid_handle( $handle ) ) {
			throw new IncomingRefused( IncomingRefused::UNKNOWN, self::unknown_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		if ( ! $this->leases->acquire( self::LEASE_PREFIX . $handle, $owner, self::LEASE_SECONDS ) ) {
			throw new IncomingRefused( IncomingRefused::BUSY, ( function_exists( '__' ) ? __( 'Another request is working on this package. Try again in a minute.', 'stagebridge' ) : 'Another request is working on this package. Try again in a minute.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}

	/**
	 * Manifest of a package, refusing unknown and expired ones.
	 *
	 * @param string $handle Handle.
	 * @return array<string, mixed>
	 * @throws IncomingRefused When it is unknown or expired.
	 */
	private function require_manifest( string $handle ): array {
		$manifest = $this->load( $handle, true );
		if ( null === $manifest ) {
			throw new IncomingRefused( IncomingRefused::UNKNOWN, self::unknown_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return $manifest;
	}

	/**
	 * Manifest of a package, or null when it is missing, malformed or expired.
	 *
	 * @param string $handle   Handle.
	 * @param bool   $validate Whether to check the handle first.
	 * @return array<string, mixed>|null
	 */
	private function load( string $handle, bool $validate ): ?array {
		if ( $validate && ! self::valid_handle( $handle ) ) {
			return null;
		}
		$data = $this->storage->read_json( $this->manifest_file( $handle ) );
		if ( null === $data || self::FORMAT !== ( $data['format'] ?? null ) || ( $data['handle'] ?? null ) !== $handle || ! isset( $data['files'] ) || ! is_array( $data['files'] ) ) {
			return null;
		}
		if ( (int) ( $data['expires_at'] ?? 0 ) <= (int) $this->clock->now() ) {
			return null;
		}
		return $data;
	}

	/**
	 * Remove the manifest and every blob of a package.
	 *
	 * @param string $handle Handle.
	 */
	private function discard_files( string $handle ): void {
		$file  = $this->manifest_file( $handle );
		$data  = $this->storage->read_json( $file );
		$names = $this->companions( $handle );
		if ( null !== $data && isset( $data['files'] ) && is_array( $data['files'] ) ) {
			foreach ( $data['files'] as $entry ) {
				if ( is_array( $entry ) && isset( $entry['blob'] ) && is_string( $entry['blob'] ) ) {
					$names[] = $entry['blob'];
				}
			}
		}
		foreach ( array_unique( $names ) as $name ) {
			$this->storage->delete( $this->blob_file( $name ) );
		}
		$this->storage->delete( $file );
	}

	/**
	 * Blob names listed in the manifest's expiry sidecar.
	 *
	 * @param string $handle Handle.
	 * @return list<string>
	 */
	private function companions( string $handle ): array {
		$meta  = $this->storage->meta( $this->manifest_file( $handle ) );
		$names = array();
		foreach ( is_array( $meta ) && isset( $meta['companions'] ) && is_array( $meta['companions'] ) ? $meta['companions'] : array() as $name ) {
			if ( is_string( $name ) && 1 === preg_match( '/^[0-9a-f]{32}\.bin$/', $name ) ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * Files and bytes of a package.
	 *
	 * @param array<string, mixed> $manifest   Manifest.
	 * @param bool                 $unfinished Whether to count unfinished files too.
	 * @return array{files: int, bytes: int}
	 */
	private static function totals( array $manifest, bool $unfinished = false ): array {
		$files = 0;
		$bytes = 0;
		foreach ( $manifest['files'] as $entry ) {
			if ( $unfinished || true === $entry['complete'] ) {
				++$files;
				$bytes += (int) $entry['size'];
			}
		}
		return array(
			'files' => $files,
			'bytes' => $bytes,
		);
	}

	/**
	 * Absolute path of the manifest of a package.
	 *
	 * @param string $handle Handle.
	 */
	private function manifest_file( string $handle ): string {
		return $this->storage->path( ProtectedStorage::AREA_INCOMING, $this->storage->name( ProtectedStorage::AREA_INCOMING, 'incoming:' . $handle, 'json' ) );
	}

	/**
	 * Absolute path of a blob.
	 *
	 * @param string $name Blob name.
	 * @throws IncomingRefused When the name is not a blob name.
	 */
	private function blob_file( string $name ): string {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}\.bin$/', $name ) ) {
			throw new IncomingRefused( IncomingRefused::DAMAGED, ( function_exists( '__' ) ? __( 'A stored file of the package is damaged. Start again.', 'stagebridge' ) : 'A stored file of the package is damaged. Start again.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return $this->storage->path( ProtectedStorage::AREA_INCOMING, $name );
	}

	/**
	 * Whether a slug names a plugin or theme folder StageBridge may change.
	 *
	 * @param string $kind Kind.
	 * @param string $slug Slug.
	 */
	public static function valid_slug( string $kind, string $slug ): bool {
		if ( '' === $slug || strlen( $slug ) > PathGuard::MAX_NAME || false !== strpos( $slug, '/' ) || '.' === $slug[0] ) {
			return false;
		}
		try {
			PathGuard::normalize( $slug );
		} catch ( UnsafePath $e ) {
			return false;
		}
		$location = self::KIND_PLUGIN === $kind ? Location::PLUGINS : Location::THEMES;
		return null === Exclusions::defaults()->reason( $location . '/' . $slug, true );
	}

	/**
	 * Whether a handle has the shape open() gives.
	 *
	 * @param string $handle Handle.
	 */
	private static function valid_handle( string $handle ): bool {
		return 1 === preg_match( '/^[0-9a-f]{32}$/', $handle );
	}

	/**
	 * Message for an unknown package.
	 */
	private static function unknown_message(): string {
		return ( function_exists( '__' ) ? __( 'This package is unknown or expired. Start again.', 'stagebridge' ) : 'This package is unknown or expired. Start again.' );
	}

	/**
	 * Message for a chunk that is not the next one.
	 */
	private static function out_of_order_message(): string {
		return ( function_exists( '__' ) ? __( 'A part of a file arrived out of order. Start again.', 'stagebridge' ) : 'A part of a file arrived out of order. Start again.' );
	}

	/**
	 * Text for a plugin or a theme.
	 *
	 * @param string $kind   Kind.
	 * @param string $plugin Plugin text.
	 * @param string $theme  Theme text.
	 */
	private static function kind_text( string $kind, string $plugin, string $theme ): string {
		return self::KIND_THEME === $kind ? $theme : $plugin;
	}
}
