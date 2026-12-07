<?php
/**
 * Read only file adapter over an incoming package.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Kernel\Contracts\BucketedAdapter;
use StageBridge\Kernel\Contracts\GroupedAdapter;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\Resources\DiscoveredResource;

defined( 'ABSPATH' ) || exit;

/**
 * The source side of a package install. It answers what the planner asks of a file adapter
 * (buckets, fingerprints, payloads) from the package's files, with the same payloads and
 * content hashes the destination's own file adapter makes, so equal files compare equal.
 *
 * The package holds one bucket, its folder. A file of one chunk gets its content hash from the
 * sha256 of the sealed manifest, without a read. Only a file of several chunks is read to be
 * hashed, once per request. Writing or removing is refused.
 */
final class IncomingFileAdapter implements BucketedAdapter, GroupedAdapter, ReadsPackages {

	/**
	 * Package.
	 *
	 * @var IncomingSite
	 */
	private $site;

	/**
	 * Chunk size of the content hash.
	 *
	 * @var int
	 */
	private $chunk_bytes;

	/**
	 * Work budget.
	 *
	 * @var WorkBudget
	 */
	private $budget;

	/**
	 * Destination exclusions.
	 *
	 * @var Exclusions
	 */
	private $exclusions;

	/**
	 * Size and hash by portable path, once hashed.
	 *
	 * @var array<string, array{size: int, hash: string}>|null
	 */
	private $entries = null;

	/**
	 * Portable path by local key.
	 *
	 * @var array<string, string>
	 */
	private $paths = array();

	/**
	 * Excluded paths by reason.
	 *
	 * @var array<string, list<string>>
	 */
	private $excluded = array();

	/**
	 * Constructor.
	 *
	 * @param IncomingSite   $site       Package.
	 * @param TransferPolicy $policy     Transfer policy.
	 * @param WorkBudget     $budget     Work budget.
	 * @param Exclusions     $exclusions Paths the destination never takes.
	 */
	public function __construct( IncomingSite $site, TransferPolicy $policy, WorkBudget $budget, Exclusions $exclusions ) {
		$this->site        = $site;
		$this->chunk_bytes = $policy->chunk_bytes();
		$this->budget      = $budget;
		$this->exclusions  = $exclusions;
	}

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return FileAdapter::TYPE;
	}

	/**
	 * Files are compared whole.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_WHOLE;
	}

	/**
	 * Every file of the package.
	 *
	 * @return \Generator<int, DiscoveredResource>
	 */
	public function discover(): iterable {
		yield from $this->discover_bucket( $this->site->package() );
	}

	/**
	 * The package folder is the only bucket.
	 *
	 * @return array<string, string>
	 */
	public function buckets(): array {
		$entries = $this->entries();
		if ( array() === $entries ) {
			return array();
		}
		$summary = array();
		foreach ( $entries as $path => $file ) {
			$summary[] = array( $path, $file['size'], $file['hash'] );
		}
		return array( $this->site->package() => Fingerprint::value( $summary ) );
	}

	/**
	 * Files of the package folder.
	 *
	 * @param string $bucket Bucket.
	 * @return \Generator<int, DiscoveredResource>
	 */
	public function discover_bucket( string $bucket ): iterable {
		if ( $bucket !== $this->site->package() ) {
			return;
		}
		foreach ( $this->entries() as $path => $file ) {
			yield new DiscoveredResource( FileAdapter::key_for( $path ), Fingerprint::of( self::payload( $path, $file['size'], $file['hash'] ) ) );
		}
	}

	/**
	 * UUIDs of the files of the bucket.
	 *
	 * @param string $bucket Bucket.
	 * @return list<string>
	 */
	public function bucket_identities( string $bucket ): array {
		$uuids = array();
		foreach ( $this->discover_bucket( $bucket ) as $resource ) {
			$uuids[] = $this->identity( $resource->local_key() );
		}
		return $uuids;
	}

	/**
	 * UUID of a local key, the same as the destination's.
	 *
	 * @param string $local_key Local key.
	 */
	public function identity( string $local_key ): string {
		return FileAdapter::uuid_of( $local_key );
	}

	/**
	 * Package that owns a file.
	 *
	 * @param string $local_key Local key.
	 */
	public function group_of( string $local_key ): string {
		$path = $this->path_of( $local_key );
		return null === $path ? '' : Packages::of( $path );
	}

	/**
	 * Portable path of a local key, or null when the package has no such file.
	 *
	 * @param string $local_key Local key.
	 */
	public function path_of( string $local_key ): ?string {
		$this->entries();
		return $this->paths[ $local_key ] ?? null;
	}

	/**
	 * Fingerprint of a file of the package.
	 *
	 * @param string $local_key Local key.
	 */
	public function fingerprint( string $local_key ): ?string {
		$path = $this->path_of( $local_key );
		$file = null === $path ? null : $this->entries()[ $path ] ?? null;
		return null === $path || null === $file ? null : Fingerprint::of( self::payload( $path, $file['size'], $file['hash'] ) );
	}

	/**
	 * Fingerprints of the payload fields.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, string>
	 */
	public function field_fingerprints( string $local_key ): array {
		return Fingerprint::fields( $this->export( $local_key ) );
	}

	/**
	 * Payload describing a file.
	 *
	 * @param string $local_key Local key.
	 * @return array{path: string, size: int, hash: string, package: string}
	 * @throws \RuntimeException When the file is not in the package.
	 */
	public function export( string $local_key ): array {
		$path = $this->path_of( $local_key );
		$file = null === $path ? null : $this->entries()[ $path ] ?? null;
		if ( null === $path || null === $file ) {
			throw new \RuntimeException( 'The file is not in the package.' );
		}
		return self::payload( $path, $file['size'], $file['hash'] );
	}

	/**
	 * Never written.
	 *
	 * @param string               $uuid         UUID.
	 * @param string|null          $local_key    Key.
	 * @param array<string, mixed> $payload      Payload.
	 * @param string               $operation_id Operation ID.
	 * @throws \LogicException Always.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		unset( $uuid, $local_key, $payload, $operation_id );
		throw new \LogicException( 'An incoming package is read only.' );
	}

	/**
	 * Never removed.
	 *
	 * @param string $local_key    Key.
	 * @param string $operation_id Operation ID.
	 * @throws \LogicException Always.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		unset( $local_key, $operation_id );
		throw new \LogicException( 'An incoming package is read only.' );
	}

	/**
	 * Ownership manifest of the package.
	 *
	 * @param string $package Package.
	 * @return array{package: string, kind: string, name: string, version: string, files: array<string, string>}
	 */
	public function package_manifest( string $package ): array {
		$files = array();
		if ( $package === $this->site->package() ) {
			foreach ( $this->entries() as $path => $file ) {
				$files[ $path ] = $file['hash'];
			}
		}
		$header = $this->package_header( $package );
		return array(
			'package' => $package,
			'kind'    => Packages::kind( $package ),
			'name'    => $header['name'],
			'version' => $header['version'],
			'files'   => $files,
		);
	}

	/**
	 * Name and version from the package's header files.
	 *
	 * @param string $package Package.
	 * @return array{name: string, version: string}
	 */
	public function package_header( string $package ): array {
		$none = array(
			'name'    => '',
			'version' => '',
		);
		if ( $package !== $this->site->package() ) {
			return $none;
		}
		$kind  = Packages::kind( $package );
		$files = array();
		foreach ( array_keys( $this->site->files() ) as $path ) {
			$inside = substr( $path, strlen( $package ) + 1 );
			if ( Packages::THEME === $kind ? 'style.css' === $inside : ( false === strpos( $inside, '/' ) && 1 === preg_match( '/\.php$/i', $inside ) ) ) {
				$files[ $path ] = '';
			}
		}
		$site = $this->site;
		return Packages::headers(
			$package,
			$files,
			static function ( string $path ) use ( $site ): string {
				return $site->read( $path, 0, 8192 );
			}
		);
	}

	/**
	 * Whether the package is this one.
	 *
	 * @param string $package Package.
	 */
	public function has_package( string $package ): bool {
		return $package === $this->site->package();
	}

	/**
	 * Package files the destination would never take.
	 *
	 * @return array<string, list<string>>
	 */
	public function excluded(): array {
		$this->entries();
		return $this->excluded;
	}

	/**
	 * Size and content hash of every file the destination takes, hashed once.
	 *
	 * @return array<string, array{size: int, hash: string}>
	 */
	private function entries(): array {
		if ( null !== $this->entries ) {
			return $this->entries;
		}
		$entries = array();
		foreach ( $this->site->files() as $path => $size ) {
			$reason = $this->exclusions->reason( $path, false );
			if ( null !== $reason ) {
				$this->excluded[ $reason ][] = $path;
				continue;
			}
			$hash = $this->site->sha256( $path );
			if ( $size <= $this->chunk_bytes && 1 === preg_match( '/^[0-9a-f]{64}$/', $hash ) ) {
				// One chunk: its hash follows from the sha256 the sealed manifest holds, with no read.
				$hash = ContentHash::of_chunks( array( $hash ) );
			} else {
				$hash = $this->hash_by_reading( $path, $size );
			}
			$this->paths[ FileAdapter::key_for( $path ) ] = $path;
			$entries[ $path ]                             = array(
				'size' => $size,
				'hash' => $hash,
			);
		}
		$this->entries = $entries;
		return $entries;
	}

	/**
	 * Content hash of a file of more than one chunk, which only reading it can give.
	 *
	 * @param string $path Portable path.
	 * @param int    $size Size.
	 */
	private function hash_by_reading( string $path, int $size ): string {
		$chunks = array();
		$count  = ContentHash::chunk_count( $size, $this->chunk_bytes );
		for ( $i = 0; $i < $count; $i++ ) {
			$offset   = $i * $this->chunk_bytes;
			$bytes    = $size > 0 ? $this->site->read( $path, $offset, min( $this->chunk_bytes, $size - $offset ) ) : '';
			$chunks[] = ContentHash::chunk( $bytes );
			$this->budget->charge( strlen( $bytes ) );
		}
		return ContentHash::of_chunks( $chunks );
	}

	/**
	 * Payload of a file, as the file adapter makes it.
	 *
	 * @param string $path Portable path.
	 * @param int    $size Size.
	 * @param string $hash Content hash.
	 * @return array{path: string, size: int, hash: string, package: string}
	 */
	private static function payload( string $path, int $size, string $hash ): array {
		return array(
			'path'    => $path,
			'size'    => $size,
			'hash'    => $hash,
			'package' => Packages::of( $path ),
		);
	}
}
