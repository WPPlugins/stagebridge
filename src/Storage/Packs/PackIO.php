<?php
/**
 * Bounded native operations routed through protected storage containment.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

use StageBridge\Storage\ProtectedStorage;
use StageBridge\Kernel\Uuid;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- WordPress filesystem APIs do not provide flock, fsync, exact ranges or checked truncation.

/** Narrow I/O seam for fault injection; no client paths are accepted. */
class PackIO {
	/**
	 * Storage.
	 *
	 * @var ProtectedStorage
	 */
	private $storage;
	/**
	 * Shared quota accounting.
	 *
	 * @var SharedUsage
	 */
	private $usage;
	/**
	 * Files under a name of another key whose header was read.
	 *
	 * @var array<string,true>
	 */
	private $proven = array();
	/**
	 * Construct for one registered site's protected root.
	 *
	 * @param ProtectedStorage $storage Registered storage.
	 */
	public function __construct( ProtectedStorage $storage ) {
		$this->storage = $storage;
		$this->usage   = new SharedUsage( $storage, $this );
	}

	/**
	 * Allocate identity only; persist before creating a file.
	 *
	 * @param int    $family Family.
	 * @param string $site Registered site identity.
	 * @param string $owner Owner UUID.
	 * @return array<string,mixed>
	 */
	public function descriptor( int $family, string $site, string $owner ): array {
		Format::check( in_array( $family, array( 1, 2 ), true ) && '' !== $site && Uuid::is_valid( $owner ) );
		$uuid = Uuid::v4();
		$area = self::area( $family );
		return array(
			'uuid'   => $uuid,
			'format' => Format::PACK_FORMAT_VERSION,
			'family' => $family,
			'site'   => $site,
			'owner'  => $owner,
			'name'   => $this->storage->name( $area, 'pack-v2:' . $uuid, 'bin' ),
		);
	}

	/**
	 * Resolve trusted identity, then revalidate every component. Everything written uses this name.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param bool                $sealed Final name.
	 */
	public function path( array $pack, bool $sealed ): string {
		Format::check( ! $this->renamed( $pack ) );
		return $this->resolve( $pack, $sealed );
	}

	/**
	 * Whether the pack has the name another key gave it. Up to 2.3.0 a key that could not be read once was replaced.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 */
	public function renamed( array $pack ): bool {
		Format::check( is_int( $pack['family'] ?? null ) && is_string( $pack['uuid'] ?? null ) && Uuid::is_valid( $pack['uuid'] ) && is_string( $pack['name'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{32}\.bin$/D', $pack['name'] ) );
		return ! hash_equals( $this->storage->name( self::area( $pack['family'] ), 'pack-v2:' . $pack['uuid'], 'bin' ), $pack['name'] );
	}

	/**
	 * The path of a file that is read or removed. Under a name of another key, a file that is there must begin with
	 * the header of this very pack, which holds its UUID and, for Undo, its owner.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param bool                $sealed Final name.
	 * @throws FilesUnavailable When the file is there and its header can't be read.
	 */
	private function kept_path( array $pack, bool $sealed ): string {
		$renamed = $this->renamed( $pack );
		$file    = $this->resolve( $pack, $sealed );
		$proof   = $file . "\n" . $pack['uuid'] . "\n" . ( $pack['owner'] ?? '' );
		if ( ! $renamed || isset( $this->proven[ $proof ] ) ) {
			return $file;
		}
		$size = $this->storage->size( $file );
		if ( null === $size ) {
			return $file;
		}
		Format::check( $size >= Format::HEADER_BYTES );
		try {
			$header = $this->storage->read_range( $file, 0, Format::HEADER_BYTES );
			// Cut off although the file is long enough: it can't be read right now, which says nothing about whose it is.
			Format::check( strlen( $header ) === Format::HEADER_BYTES );
		} catch ( \RuntimeException $error ) {
			throw new FilesUnavailable( 'The pack cannot be read.', 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception, not output.
		}
		Format::parse_header( $header, $pack['family'], $pack['uuid'], 2 === $pack['family'] ? (string) ( $pack['owner'] ?? '' ) : '' );
		$this->proven[ $proof ] = true;
		return $file;
	}

	/**
	 * A checked name in the pack's own folder.
	 *
	 * @param array<string,mixed> $pack Descriptor whose fields were checked.
	 * @param bool                $sealed Final name.
	 */
	private function resolve( array $pack, bool $sealed ): string {
		$file = $this->storage->path( self::area( $pack['family'] ), $sealed ? $pack['name'] : substr( $pack['name'], 0, -4 ) . '.part' );
		$this->storage->assert_safe_path( $file );
		return $file;
	}

	/**
	 * Stat one authenticated name.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param bool                $sealed Final name.
	 */
	public function size( array $pack, bool $sealed ): ?int {
		return $this->storage->size( $this->kept_path( $pack, $sealed ) );
	}

	/**
	 * Stat one sealed file, or null when it is really gone.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @throws FilesUnavailable When it can't be told whether the file is there.
	 */
	public function sealed_size( array $pack ): ?int {
		$size = $this->size( $pack, true );
		if ( null === $size && ! $this->gone( $pack ) ) {
			throw new FilesUnavailable( 'The folder of the pack cannot be read.' );
		}
		return $size;
	}

	/**
	 * Whether the folder of a sealed file can be read, holds other packs and does not hold this one. A folder that is
	 * empty or not there is no proof: its disk may be away.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 */
	private function gone( array $pack ): bool {
		try {
			$names = $this->storage->files( self::area( $pack['family'] ) );
		} catch ( \RuntimeException $error ) {
			return false;
		}
		$packs = array_filter(
			$names,
			static function ( string $name ): bool {
				return '.bin' === substr( $name, -4 );
			}
		);
		return array() !== $packs && ! in_array( $pack['name'], $packs, true );
	}

	/**
	 * Exact bounded range.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param bool                $sealed Final name.
	 * @param int                 $offset Absolute offset.
	 * @param int                 $length Bytes.
	 * @throws FilesUnavailable When a sealed file can't be read, though nothing says it is gone or too short.
	 * @throws \RuntimeException When the file is gone or too short.
	 */
	public function read( array $pack, bool $sealed, int $offset, int $length ): string {
		Format::check( $length >= 0 && $length <= Format::PACK_IO_BYTES );
		Format::add( $offset, $length );
		$file = $this->kept_path( $pack, $sealed );
		try {
			$bytes = $this->storage->read_range( $file, $offset, $length );
			Format::check( strlen( $bytes ) === $length );
			return $bytes;
		} catch ( \RuntimeException $error ) {
			$size = $sealed ? $this->sealed_size( $pack ) : null;
			if ( null !== $size && $size >= $offset + $length ) {
				throw new FilesUnavailable( 'The pack cannot be read.', 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception, not output.
			}
			throw $error;
		}
	}

	/**
	 * Write a bounded range, reserving actual growth only.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param int                 $offset Offset.
	 * @param string              $bytes Bytes.
	 * @param RequestGuard        $guard Request guard.
	 */
	public function write( array $pack, int $offset, string $bytes, RequestGuard $guard ): void {
		// Growth stays an unsaved tail until a conditional cursor save, so the query free fence suffices.
		$guard->hold();
		Format::check( strlen( $bytes ) <= Format::PACK_IO_BYTES );
		$end  = Format::add( $offset, strlen( $bytes ) );
		$file = $this->path( $pack, false );
		$this->storage->ensure();
		$this->allocate(
			$guard,
			function () use ( $pack, $offset, $bytes, $guard, $end, $file ): void {
				$size = $this->size( $pack, false ) ?? 0;
				Format::check( $offset <= $size );
				$growth = max( 0, $end - $size );
				if ( $growth > 0 ) {
					$this->storage->reserve( self::area( $pack['family'] ), $growth );
				}
				try {
					$guard->hold();
					$handle = $this->open( $file, 'c+b' );
					try {
						Format::check(
							0 === self::attempt(
								static function () use ( $handle, $offset ) {
									return fseek( $handle, $offset );
								}
							)
						);
						Format::check(
							strlen( $bytes ) === self::attempt(
								static function () use ( $handle, $bytes ) {
									return fwrite( $handle, $bytes );
								}
							) && self::attempt(
								static function () use ( $handle ) {
											return fflush( $handle );
								}
							)
						);
					} finally {
						fclose( $handle );
					}
				} catch ( \Throwable $error ) {
					$actual = max( 0, ( $this->size( $pack, false ) ?? 0 ) - $size );
					$this->storage->release_reservation( max( 0, $growth - $actual ) );
					throw $error;
				}
			}
		);
	}

	/**
	 * Flush and sync before saving a durable cursor.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param RequestGuard        $guard Request guard.
	 */
	public function flush( array $pack, RequestGuard $guard ): void {
		$guard->hold();
		$handle = $this->open( $this->path( $pack, false ), 'r+b' );
		try {
			Format::check(
				self::attempt(
					static function () use ( $handle ) {
						return fflush( $handle );
					}
				)
			);
			if ( function_exists( 'fsync' ) ) {
				Format::check(
					self::attempt(
						static function () use ( $handle ) {
							return fsync( $handle );
						}
					)
				);
			}
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Truncate only a caller authorized unsaved tail.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param int                 $size Durable size.
	 * @param RequestGuard        $guard Request guard.
	 */
	public function truncate( array $pack, int $size, RequestGuard $guard ): void {
		$this->allocate(
			$guard,
			function () use ( $pack, $size, $guard ): void {
				$guard->check();
				Format::check( $size >= 0 && null !== $this->size( $pack, false ) && $this->size( $pack, false ) >= $size );
				$before = $this->size( $pack, false );
				$handle = $this->open( $this->path( $pack, false ), 'r+b' );
				try {
					Format::check(
						self::attempt(
							static function () use ( $handle, $size ) {
								return ftruncate( $handle, $size ) && fflush( $handle );
							}
						)
					);
					$this->storage->release_reservation( $before - $size );
				} finally {
					fclose( $handle );
				}
			},
			true
		);
	}
	/**
	 * Never overwrite an existing final name.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param RequestGuard        $guard Request guard.
	 */
	public function rename( array $pack, RequestGuard $guard ): void {
		$guard->check();
		Format::check( null === $this->size( $pack, true ) && null !== $this->size( $pack, false ) );
		$from = $this->path( $pack, false );
		$to   = $this->path( $pack, true );
		$guard->check();
		Format::check(
			self::attempt(
				static function () use ( $from, $to ) {
					return rename( $from, $to );
				}
			)
		);
	}

	/**
	 * Remove an exact file after the owner policy durably authorizes deletion.
	 *
	 * @param array<string,mixed> $pack Authenticated descriptor.
	 * @param bool                $sealed Final or partial name.
	 * @param RequestGuard        $guard Current request exclusion.
	 */
	public function unlink( array $pack, bool $sealed, RequestGuard $guard ): void {
		$this->allocate(
			$guard,
			function () use ( $pack, $sealed, $guard ): void {
				$guard->check();
				$file = $this->kept_path( $pack, $sealed );
				$size = $this->size( $pack, $sealed );
				if ( null === $size ) {
					return;
				}
				Format::check(
					self::attempt(
						static function () use ( $file ) {
							return unlink( $file );
						}
					)
				);
				$this->storage->release_reservation( $size );
				Format::check( null === $this->size( $pack, $sealed ) );
			},
			true
		);
	}
	/**
	 * Remove a whole pack file whose deletion a durable deleting receipt authorizes.
	 *
	 * Only registered restore pack names resolve here. The removal only lowers
	 * usage, so it runs under the local shared usage lock without a writer guard.
	 *
	 * @param array<string,mixed> $pack Authenticated descriptor from its pack row.
	 * @param bool                $sealed Final or partial name.
	 */
	public function discard( array $pack, bool $sealed ): void {
		Format::check( 1 === ( $pack['family'] ?? null ) );
		$file = $this->kept_path( $pack, $sealed );
		$this->usage->run(
			function () use ( $pack, $sealed, $file ): void {
				$size = $this->size( $pack, $sealed );
				if ( null === $size ) {
					return;
				}
				Format::check(
					self::attempt(
						static function () use ( $file ) {
							return unlink( $file );
						}
					)
				);
				$this->storage->release_reservation( $size );
				Format::check( null === $this->size( $pack, $sealed ) );
			},
			true
		);
	}
	/**
	 * Keep the shared byte count and one bounded mutation under storage admission.
	 *
	 * @param RequestGuard    $guard    Current writer.
	 * @param callable():void $work     Physical mutation and request accounting.
	 * @param bool            $reducing Whether the mutation can only remove physical bytes.
	 */
	private function allocate( RequestGuard $guard, callable $work, bool $reducing = false ): void {
		$guard->allocate(
			hash( 'sha256', $this->storage->base() ),
			function () use ( $work, $reducing ): void {
				$this->usage->run( $work, $reducing );
			}
		);
	}

	/**
	 * Acquire a stable job guard and prove a second descriptor cannot also lock.
	 *
	 * @param string $operation Job operation UUID.
	 * @return resource
	 * @throws WriterBusy When another request holds the guard.
	 * @throws \RuntimeException When storage or ownership is unavailable.
	 */
	public function lock( string $operation ) {
		$file = $this->storage->path( ProtectedStorage::AREA_JOBS, $this->storage->name( ProtectedStorage::AREA_JOBS, 'pack-guard-v2:' . $operation, 'bin' ) );
		$this->storage->assert_safe_path( $file );
		$this->storage->ensure();
		$this->storage->assert_safe_path( $file );
		$handle = $this->open( $file, 'c+b' );
		if ( ! $this->exclusive( $handle ) ) {
			fclose( $handle );
			throw new WriterBusy( function_exists( '__' ) ? __( 'Pack writer busy.', 'stagebridge' ) : 'Pack writer busy.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped by the caller.
		}
		$probe      = $this->open( $file, 'c+b' );
		$unreliable = $this->exclusive( $probe );
		fclose( $probe );
		if ( $unreliable ) {
			fclose( $handle );
			throw new \RuntimeException( function_exists( '__' ) ? __( 'Reliable local flock is required for pack storage.', 'stagebridge' ) : 'Reliable local flock is required for pack storage.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped by the caller.
		}
		return $handle;
	}
	/**
	 * Nonblocking local exclusion, overridable for unavailable-flock tests.
	 *
	 * @param resource $handle Descriptor.
	 */
	protected function exclusive( $handle ): bool {
		return self::attempt(
			static function () use ( $handle ) {
				return flock( $handle, LOCK_EX | LOCK_NB );
			}
		);
	}

	/**
	 * Release a descriptor but keep its inode.
	 *
	 * @param resource $handle Locked descriptor.
	 */
	public function unlock( $handle ): void {
		flock( $handle, LOCK_UN );
		fclose( $handle );
	}
	/**
	 * Open after containment.
	 *
	 * @param string $file Contained file.
	 * @param string $mode Stream mode.
	 * @return resource
	 * @throws \RuntimeException When storage or ownership is unavailable.
	 */
	private function open( string $file, string $mode ) {
		$this->storage->assert_safe_path( $file );
		$new    = 'c+b' === $mode && ! file_exists( $file );
		$handle = self::attempt(
			static function () use ( $file, $mode ) {
				return fopen( $file, $mode );
			}
		);
		if ( false === $handle ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot open protected pack storage.', 'stagebridge' ) : 'Cannot open protected pack storage.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped by the caller.
		}
		if ( $new ) {
			$this->storage->seal( $file );
		}
		return $handle;
	}
	/**
	 * Family area.
	 *
	 * @param int $family Family.
	 */
	private static function area( int $family ): string {
		Format::check( in_array( $family, array( 1, 2 ), true ) );
		return 1 === $family ? ProtectedStorage::AREA_SNAPSHOTS : ProtectedStorage::AREA_UNDO;
	}
	/**
	 * Suppress native diagnostics; every caller checks the returned result.
	 *
	 * @param callable():mixed $operation One bounded native operation.
	 * @return mixed
	 */
	private static function attempt( callable $operation ) {
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Checked native filesystem operations, not debug output.
			static function (): bool {
				return true;
			}
		); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Check filesystem results without exposing paths in PHP warnings.
		try {
			return $operation();
		} finally {
			restore_error_handler();
		}
	}
}
