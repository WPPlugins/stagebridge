<?php
/**
 * File resources.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Kernel\Contracts\ConfirmsBuckets;
use StageBridge\Kernel\Contracts\ExcludesResources;
use StageBridge\Kernel\Contracts\GroupedAdapter;
use StageBridge\Kernel\Contracts\LeavesOutUnsettled;
use StageBridge\Kernel\Contracts\RestoresRecoveryMaterial;
use StageBridge\Kernel\Executor;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\IncompleteWork;
use StageBridge\Kernel\Recovery\CorruptRecoveryCopy;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\Kernel\Uuid;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Files in uploads, and in plugins and themes on same
 * host pairs, as kernel resources of type "file" (sections 7.4 and 16).
 *
 * The local key is the portable path, for example "uploads/2026/08/a.jpg",
 * or "#" and its SHA-256 when the path is longer than a local key may be.
 * The UUID is derived from the local key, so both sites agree on it without
 * a lookup. The payload describes the file (path, size, content hash and
 * owning package); the bytes move through a FileSource during apply.
 *
 * Writes go to a partial file next to the target, are verified chunk by
 * chunk and are moved over the target atomically. Files up to the whole
 * file limit are copied in one request; larger ones in resumable chunks.
 * Before a file is overwritten or deleted, a verified copy is kept in the
 * recovery vault, and rollback copies it back from there. WordPress core, wp-config.php, excluded paths, symlinks
 * and unknown executable uploads are never read, written or removed.
 */
final class FileAdapter implements ConfirmsBuckets, ExcludesResources, GroupedAdapter, LeavesOutUnsettled, RestoresRecoveryMaterial, ReadsPackages {

	public const TYPE = 'file';

	/**
	 * Namespace of file UUIDs.
	 */
	private const UUID_NAMESPACE = 'a8f4f0d2-3c1b-4e57-9b8e-5d2c7f6e1a90';

	/**
	 * Longest local key the resources table can hold.
	 */
	private const MAX_KEY = 191;

	/**
	 * Site configuration.
	 *
	 * @var FileSite
	 */
	private $site;

	/**
	 * The other site's files.
	 *
	 * @var FileSource
	 */
	private $peer;

	/**
	 * File index.
	 *
	 * @var SiteFiles
	 */
	private $files;

	/**
	 * Copier.
	 *
	 * @var ChunkCopier
	 */
	private $copier;

	/**
	 * Recovery vault.
	 *
	 * @var RecoveryVault
	 */
	private $vault;

	/**
	 * Work remaining in this request.
	 *
	 * @var WorkBudget
	 */
	private $budget;

	/**
	 * Transfer chunk policy.
	 *
	 * @var TransferPolicy
	 */
	private $policy;

	/**
	 * Buckets expanded since the last scan.
	 *
	 * @var list<string>
	 */
	private $expanded = array();

	/**
	 * Told what the verified copy is, right before it is moved into place (before_move()).
	 *
	 * @var (callable(array{inode: int, mtime: int, size: int}): void)|null
	 */
	private $before_move = null;

	/**
	 * Constructor.
	 *
	 * @param FileSite       $site   This site.
	 * @param FileSource     $peer   The other site's files.
	 * @param TransferPolicy $policy Transfer policy, the same on both sites.
	 * @param WorkBudget     $budget Work budget of the request.
	 */
	public function __construct( FileSite $site, FileSource $peer, TransferPolicy $policy, WorkBudget $budget ) {
		$site         = $site->for_file_sync();
		$this->budget = $budget;
		$this->policy = $policy;
		$this->site   = $site;
		$this->peer   = $peer;
		$this->files  = new SiteFiles( $site, $budget, $policy->chunk_bytes() );
		$this->copier = new ChunkCopier( $site->fs(), $site->storage(), $policy, $budget );
		$this->vault  = new RecoveryVault( $site );
	}

	/**
	 * Package transaction support, sharing this request's transfer budget.
	 */
	public function package_changes(): PackageChanges {
		return new PackageChanges( $this->site, $this, $this->copier, $this->budget, $this->policy );
	}

	/**
	 * Read planned bytes from the peer, or from a protected recovery copy.
	 *
	 * @param array<string,mixed> $payload File payload.
	 * @param int                 $offset Byte offset.
	 * @param int                 $length Byte count.
	 * @throws CorruptRecoveryCopy When recovery metadata is invalid.
	 */
	public function package_bytes( array $payload, int $offset, int $length ): string {
		list( $path, $size, $hash ) = self::described( $payload );
		if ( ! isset( $payload[ Executor::RECOVERY_MATERIAL ] ) ) {
			return $this->peer->read( $path, $offset, $length );
		}
		$material = $payload[ Executor::RECOVERY_MATERIAL ];
		if ( $this->vault->packed( $material ) ) {
			if ( ! is_array( $material ) || ( $material['path'] ?? null ) !== $path || ( $material['size'] ?? null ) !== $size || ( $material['hash'] ?? null ) !== $hash ) {
				throw new CorruptRecoveryCopy( 'Invalid package recovery material.' );
			}
			return $this->vault->read( $material, $offset, $length );
		}
		throw new CorruptRecoveryCopy( 'This package recovery file uses the older storage format and is unavailable.' );
	}

	/**
	 * Rights and group a planned file has on the other site.
	 *
	 * Rights a file has on this site, for a recovery copy. Null means WordPress's usual ones: for a recovery copy made
	 * before they were recorded, and for a file of the other site that every visitor of a page needs, so a picture or
	 * style sheet that is new here is never closed to the web server.
	 *
	 * @param array<string,mixed> $payload Planned payload.
	 * @return array{int, int|null}|null
	 */
	public function original_rights( array $payload ): ?array {
		$path = self::described( $payload )[0];
		if ( isset( $payload[ Executor::RECOVERY_MATERIAL ] ) ) {
			return self::kept_rights( $payload )['file'];
		}
		return FileRights::served( $path ) ? null : $this->peer->rights( $path );
	}

	/**
	 * Rights a file of a recovery copy and the folders it is in had on this site.
	 *
	 * @param array<string,mixed> $payload Payload.
	 * @return array{file: array{int, int}|null, folders: list<array{int, int}>}
	 */
	public static function kept_rights( array $payload ): array {
		$material = $payload[ Executor::RECOVERY_MATERIAL ] ?? null;
		return FileRights::recorded( is_array( $material ) ? ( $material['rights'] ?? null ) : null );
	}

	/**
	 * Adapters for both sites of a same host pair.
	 *
	 * @param FileSite       $first  One site.
	 * @param FileSite       $second The other site.
	 * @param TransferPolicy $policy Transfer policy.
	 * @param WorkBudget     $budget Work budget of the request.
	 * @return array{FileAdapter, FileAdapter}
	 * @throws UnsafePath When the sites are not set up as a same host pair or share a location.
	 */
	public static function for_same_host_pair( FileSite $first, FileSite $second, TransferPolicy $policy, WorkBudget $budget ): array {
		if ( ! $first->locations()->same_host() || ! $second->locations()->same_host() ) {
			throw new UnsafePath( 'Both sites must be set up for a same host pair.' );
		}
		if ( $first->overlaps( $second ) ) {
			throw new UnsafePath( 'The two sites must not share a file location.' );
		}
		return array(
			new self( $first, $second->source(), $policy, $budget ),
			new self( $second, $first->source(), $policy, $budget ),
		);
	}

	/**
	 * Local key of a portable path.
	 *
	 * @param string $path Portable path.
	 */
	public static function key_for( string $path ): string {
		return strlen( $path ) <= self::MAX_KEY ? $path : '#' . hash( 'sha256', $path );
	}

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * Files are compared whole.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_WHOLE;
	}

	/**
	 * Every file, bucket by bucket.
	 *
	 * @return \Generator<int, DiscoveredResource>
	 * @throws \RuntimeException When a file was left out because it kept changing. IncompleteWork when hashing needs another request.
	 */
	public function discover(): iterable {
		$buckets = $this->buckets();
		if ( array() !== $this->files->left_out() ) {
			// Only bucket planning leaves them out on both sites. Anyone else would read them as absent.
			throw new \RuntimeException( 'Some files kept changing and could not be read, so the files cannot be listed completely.' );
		}
		foreach ( array_keys( $buckets ) as $bucket ) {
			yield from $this->discover_bucket( (string) $bucket );
		}
	}

	/**
	 * Scan the site and return bucket summaries.
	 *
	 * @return array<string, string>
	 * @throws IncompleteWork When hashing needs another request.
	 */
	public function buckets(): array {
		$this->expanded = array();
		return $this->files->buckets();
	}

	/**
	 * Files the last scan could not hash because they kept changing, keyed by local key, valued by portable path.
	 *
	 * @return array<string, string>
	 */
	public function left_out(): array {
		$keys = array();
		foreach ( $this->files->left_out() as $path ) {
			$keys[ self::key_for( $path ) ] = $path;
		}
		return $keys;
	}

	/**
	 * Plugin and theme folders holding a file the last scan found restless, valued by that file.
	 *
	 * Such a folder is replaced as a whole when it changes, which would copy
	 * and replace the file that keeps changing. Other locations are not.
	 *
	 * @return array<string, string>
	 */
	public function held_groups(): array {
		$groups = array();
		foreach ( $this->files->unsettled() as $path ) {
			$package = Packages::of( $path );
			if ( '' !== $package && ! isset( $groups[ $package ] ) && in_array( Packages::kind( $package ), array( Packages::PLUGIN, Packages::THEME ), true ) ) {
				$groups[ $package ] = $path;
			}
		}
		return $groups;
	}

	/**
	 * Make sure the list of a bucket is the one its summary was made from, or scan it again.
	 *
	 * @param string $bucket  Bucket.
	 * @param string $summary Its summary from buckets().
	 * @return string|null The summary of the list as it is now, null when the bucket is empty.
	 * @throws IncompleteWork When hashing needs another request.
	 */
	public function confirm_bucket( string $bucket, string $summary ): ?string {
		return $this->files->confirm( $bucket, $summary );
	}

	/**
	 * Files of one bucket.
	 *
	 * @param string $bucket Bucket.
	 * @return \Generator<int, DiscoveredResource>
	 */
	public function discover_bucket( string $bucket ): iterable {
		$this->expanded[] = $bucket;
		foreach ( $this->files->entries( $bucket ) as $path => $file ) {
			yield new DiscoveredResource( self::key_for( $path ), Fingerprint::of( self::payload( $path, $file['size'], $file['hash'] ) ) );
		}
	}

	/**
	 * UUIDs of the files of one bucket.
	 *
	 * @param string $bucket Bucket.
	 * @return list<string>
	 */
	public function bucket_identities( string $bucket ): array {
		$uuids = array();
		foreach ( array_keys( $this->files->entries( $bucket ) ) as $path ) {
			$uuids[] = $this->identity( self::key_for( (string) $path ) );
		}
		return $uuids;
	}

	/**
	 * UUID of a local key, the same on every site.
	 *
	 * @param string $local_key Local key.
	 */
	public function identity( string $local_key ): string {
		return self::uuid_of( $local_key );
	}

	/**
	 * UUID of a local key, for adapters that read the same files from somewhere else.
	 *
	 * @param string $local_key Local key.
	 */
	public static function uuid_of( string $local_key ): string {
		return Uuid::derive( self::UUID_NAMESPACE, 'file:' . $local_key );
	}

	/**
	 * Look at one plugin or theme folder only: no other bucket is scanned or hashed.
	 *
	 * @param string $package Package, for example "plugins/akismet".
	 */
	public function limit_to_package( string $package ): void {
		$this->files->limit_to( $package );
	}

	/**
	 * Package that owns a file, so a plugin or theme is never left half updated.
	 *
	 * @param string $local_key Local key.
	 */
	public function group_of( string $local_key ): string {
		$path = $this->path_of( $local_key );
		return null === $path ? '' : Packages::of( $path );
	}

	/**
	 * Live fingerprint.
	 *
	 * @param string $local_key Local key.
	 * @throws IncompleteWork When hashing a large file needs another request.
	 */
	public function fingerprint( string $local_key ): ?string {
		$path = $this->path_of( $local_key );
		return null === $path ? null : $this->fingerprint_at( $path );
	}

	/**
	 * Live fingerprint of the file at a portable path, also when this site has no local key for it yet
	 * (a long path it never recorded). Null when nothing readable is there, or the path is not this site's.
	 *
	 * @param string $path Portable path.
	 * @throws IncompleteWork When hashing a large file needs another request.
	 */
	public function fingerprint_at( string $path ): ?string {
		$file = $this->files->current( $path );
		if ( null === $file ) {
			return null;
		}
		// Found here, so its local key (key_for()) names it on this site from now on, as a scan would.
		$this->files->remember( $path );
		return Fingerprint::of( self::payload( $path, $file['size'], $file['hash'] ) );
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
	 * Payload describing the file.
	 *
	 * @param string $local_key Local key.
	 * @return array{path: string, size: int, hash: string, package: string}
	 * @throws \RuntimeException When the file is absent.
	 */
	public function export( string $local_key ): array {
		$path = $this->path_of( $local_key );
		$file = null === $path ? null : $this->files->current( $path );
		if ( null === $path || null === $file ) {
			throw new \RuntimeException( 'The file does not exist.' );
		}
		return self::payload( $path, $file['size'], $file['hash'] );
	}

	/**
	 * Size of a file as it is now, or null when it is not there. Hashes nothing.
	 *
	 * @param string $local_key Local key.
	 */
	public function size_of( string $local_key ): ?int {
		$path = $this->path_of( $local_key );
		$stat = null === $path ? null : $this->files->stat( $path );
		return null === $stat ? null : $stat->signature()[0];
	}

	/**
	 * Copy the file from the other site and move it into place atomically.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Existing local key, or null to create.
	 * @param array<string, mixed> $payload      Payload from export() on the other site.
	 * @param string               $operation_id Operation ID.
	 * @throws UnsafePath When the path is not allowed here.
	 * @throws \RuntimeException When the copy fails or does not match the payload. IncompleteWork when a large file needs another request.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		list( $path, $size, $hash ) = self::described( $payload );

		$peer = $this->peer;
		return $this->transfer(
			$path,
			$size,
			$hash,
			$local_key,
			'transfer:' . $operation_id . "\n" . $path,
			static function ( int $offset, int $length ) use ( $peer, $path ): string {
				return $peer->read( $path, $offset, $length );
			},
			$this->original_rights( $payload )
		);
	}

	/**
	 * Copy a file back from this site's recovery vault and move it into place atomically.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Existing local key, or null to create.
	 * @param array<string, mixed> $payload      Recovered payload with its vault reference.
	 * @param string               $operation_id Operation ID.
	 * @throws CorruptRecoveryCopy When the vault copy is missing or does not match. Also UnsafePath when the path is not allowed here, and IncompleteWork when a large file needs another request.
	 */
	public function restore( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		list( $path, $size, $hash ) = self::described( $payload );

		$material = $payload[ Executor::RECOVERY_MATERIAL ] ?? null;
		if ( $this->vault->packed( $material ) && is_array( $material ) ) {
			if ( ( $material['path'] ?? null ) !== $path || ( $material['hash'] ?? null ) !== $hash || ( $material['size'] ?? null ) !== $size ) {
				throw new CorruptRecoveryCopy( 'The recovery copy does not describe its kept file.' );
			}
			$vault = $this->vault;
			try {
				// The transfer verifies the content hash of the restored file before it replaces anything.
				return $this->transfer(
					$path,
					$size,
					$hash,
					$local_key,
					'restore:' . $operation_id . "\n" . $path,
					static function ( int $offset, int $length ) use ( $vault, $material ): string {
						return $vault->read( $material, $offset, $length );
					},
					$this->original_rights( $payload ),
					self::kept_rights( $payload )['folders']
				);
			} catch ( SourceChanged $e ) {
				throw new CorruptRecoveryCopy( 'The kept file does not match its checksum.' );
			}
		}
		throw new CorruptRecoveryCopy( 'This kept file uses the older storage format and is unavailable.' );
	}

	/**
	 * Remove the file, then any directories the removal left empty.
	 *
	 * @param string $local_key    Local key.
	 * @param string $operation_id Operation ID.
	 * @throws UnsafePath When the path is not allowed here.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		$path = $this->path_of( $local_key );
		if ( null === $path ) {
			throw new UnsafePath( 'Unknown file key.' );
		}

		$target = $this->writable( $path );
		$fs     = $this->site->fs();
		$stat   = $fs->stat( $target );
		if ( null === $stat ) {
			return;
		}
		if ( ! $stat->is_file() ) {
			throw new UnsafePath( 'Only regular files are removed.' );
		}

		$fs->delete( $target );
		FileRights::forget_code( $target );
		$this->files->forget( $path );

		list( $location ) = $this->site->locations()->split( $path );
		$dir              = dirname( $target );
		while ( 0 === strpos( $dir, $location->root() . '/' ) && $fs->remove_empty_dir( $dir ) ) {
			$dir = dirname( $dir );
		}
	}

	/**
	 * Keep a verified copy of the file before it is overwritten or removed.
	 *
	 * @param string $local_key    Local key.
	 * @param string $operation_id Operation ID.
	 * @param bool   $bounded Always honor request budgets for package captures.
	 * @return array{vault: string, path: string, size: int, hash: string}
	 * @throws \RuntimeException When the file is absent or cannot be copied.
	 */
	public function preserve( string $local_key, string $operation_id, bool $bounded = false ): array {
		$path = $this->path_of( $local_key );
		$file = null === $path ? null : $this->files->current( $path );
		if ( null === $path || null === $file ) {
			throw new \RuntimeException( 'The file does not exist.' );
		}
		return $this->vault->preserve( $path, $file['size'], $file['hash'], $operation_id, $bounded, $this->policy->chunk_bytes() );
	}

	/**
	 * Bind the checkpoint of the job this request runs, or unbind it.
	 *
	 * @param VaultEntries|null $entries Owner bound vault entries.
	 */
	public function bind_vault( ?VaultEntries $entries ): void {
		$this->vault->bind( $entries );
	}

	/**
	 * Ownership manifest of a plugin, theme or the must use plugins: files, name and version.
	 *
	 * Built from the last scan.
	 *
	 * @param string $package Package, for example "plugins/akismet".
	 * @return array{package: string, kind: string, name: string, version: string, files: array<string, string>}
	 */
	public function package_manifest( string $package ): array {
		if ( ! $this->package_exists( $package ) ) {
			// Removed from this site: the last scan of its folder is stale, and nothing is left to read.
			return array(
				'package' => $package,
				'kind'    => Packages::kind( $package ),
				'name'    => '',
				'version' => '',
				'files'   => array(),
			);
		}
		// A plugin or theme folder is its own bucket. A single file plugin is in the bucket of its location.
		$entries = $this->files->finished_entries( $package );
		if ( array() === $entries && false !== strpos( $package, '/' ) ) {
			$entries = $this->files->entries( Buckets::of( $package ) );
		}

		$files = array();
		foreach ( $entries as $path => $file ) {
			if ( Packages::of( $path ) === $package ) {
				$files[ $path ] = $file['hash'];
			}
		}
		ksort( $files, SORT_STRING );

		$site    = $this->site;
		$headers = Packages::headers(
			$package,
			$files,
			static function ( string $path ) use ( $site ): string {
				return $site->fs()->read( $site->locations()->absolute( $path, $site->fs() ), 0, 8192 );
			}
		);

		return array(
			'package' => $package,
			'kind'    => Packages::kind( $package ),
			'name'    => $headers['name'],
			'version' => $headers['version'],
			'files'   => $files,
		);
	}

	/**
	 * Name and version of a plugin or theme, read from its header without listing its files.
	 *
	 * Reads only the files WordPress reads a header from: style.css of a
	 * theme, the PHP files directly in a plugin's folder, or a single file
	 * plugin. Empty when the package is not on this site.
	 *
	 * @param string $package Package, for example "plugins/akismet".
	 * @return array{name: string, version: string}
	 */
	public function package_header( string $package ): array {
		$files = $this->header_files( $package );
		if ( null === $files ) {
			return array(
				'name'    => '',
				'version' => '',
			);
		}
		return Packages::headers( $package, $files, $this->header_reader() );
	}

	/**
	 * Plugins or themes a package needs on this site, read from its header without listing its files.
	 *
	 * The parent theme a child theme names in Template, and the plugins a
	 * plugin names in Requires Plugins (Packages::requires()). Empty when the
	 * package is not on this site or needs nothing.
	 *
	 * @param string $package Package, for example "plugins/akismet".
	 * @return list<string>
	 */
	public function package_requires( string $package ): array {
		$files = $this->header_files( $package );
		return null === $files ? array() : Packages::requires( $package, $files, $this->header_reader() );
	}

	/**
	 * The files WordPress reads a plugin or theme header from: style.css of a
	 * theme, the PHP files directly in a plugin's folder, or a single file
	 * plugin. Null when the package is not on this site.
	 *
	 * @param string $package Package.
	 * @return array<string, string>|null Portable paths as keys.
	 */
	private function header_files( string $package ): ?array {
		$kind = Packages::kind( $package );
		if ( Packages::PLUGIN !== $kind && Packages::THEME !== $kind ) {
			return null;
		}
		$fs = $this->site->fs();
		try {
			$root = $this->site->locations()->absolute( $package, $fs );
			$stat = $fs->stat( $root );
			if ( null === $stat ) {
				return null;
			}
			$files = array();
			if ( $stat->is_file() ) {
				$files[ $package ] = '';
			} elseif ( Packages::THEME === $kind ) {
				$files[ $package . '/style.css' ] = '';
			} else {
				$names = $fs->list_dir( $root );
				sort( $names, SORT_STRING );
				foreach ( $names as $name ) {
					if ( 1 === preg_match( '/\.php$/i', $name ) ) {
						$files[ $package . '/' . PortableName::encode( $name ) ] = '';
					}
				}
			}
		} catch ( UnsafePath | \RuntimeException $e ) {
			return null;
		}
		return $files;
	}

	/**
	 * Reads the start of a file of this site by portable path, empty when it is not a file.
	 *
	 * @return callable(string): string
	 */
	private function header_reader(): callable {
		$site = $this->site;
		return static function ( string $path ) use ( $site ): string {
			try {
				$file = $site->locations()->absolute( $path, $site->fs() );
				$stat = $site->fs()->stat( $file );
				return null !== $stat && $stat->is_file() ? $site->fs()->read( $file, 0, 8192 ) : '';
			} catch ( UnsafePath | \RuntimeException $e ) {
				return '';
			}
		};
	}

	/**
	 * Whether a plugin, theme or the must use plugins are on this site. One stat, no file list.
	 *
	 * @param string $package Package.
	 */
	public function has_package( string $package ): bool {
		return $this->package_exists( $package );
	}

	/**
	 * Whether a package's folder or single file is on this site. One stat.
	 *
	 * @param string $package Package.
	 */
	private function package_exists( string $package ): bool {
		if ( false === strpos( $package, '/' ) ) {
			// A location wide package, such as the must use plugins: its location root.
			$location = $this->site->locations()->get( $package );
			return null !== $location && null !== $this->site->fs()->stat( $location->root() );
		}
		try {
			return null !== $this->site->fs()->stat( $this->site->locations()->absolute( $package, $this->site->fs() ) );
		} catch ( UnsafePath $e ) {
			return false;
		}
	}

	/**
	 * Excluded paths found by the last scan, keyed by reason.
	 *
	 * @return array<string, list<string>>
	 */
	public function excluded(): array {
		return $this->files->excluded();
	}

	/**
	 * Work done by the last scan, and buckets expanded since.
	 *
	 * @return array{hashed_files: int, hashed_bytes: int, expanded_buckets: list<string>}
	 */
	public function stats(): array {
		return $this->files->stats() + array( 'expanded_buckets' => $this->expanded );
	}

	/**
	 * Path, size and hash of a file payload, or throw.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @return array{string, int, string}
	 * @throws UnsafePath When it is not a valid file payload.
	 */
	private static function described( array $payload ): array {
		$path = $payload['path'] ?? null;
		$size = $payload['size'] ?? null;
		$hash = $payload['hash'] ?? null;
		if ( ! is_string( $path ) || ! is_int( $size ) || $size < 0 || ! is_string( $hash ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $hash ) ) {
			throw new UnsafePath( 'Invalid file payload.' );
		}
		return array( $path, $size, $hash );
	}

	/**
	 * Copy bytes into a partial file next to the target, verify them and move them into place.
	 *
	 * @param string      $path      Portable path.
	 * @param int         $size      Expected size.
	 * @param string      $hash      Expected content hash.
	 * @param string|null $local_key Existing local key, or null to create.
	 * @param string      $purpose   Stable purpose, so a retry resumes the same partial file.
	 * @param callable    $read      Reads (offset, length) of the source.
	 * @param array|null  $rights    Rights and group of the original, or null when unknown.
	 * @param array       $folders   Rights and group of its folders, from its own upwards, used for those that are gone.
	 * @phpstan-param callable(int, int): string $read
	 * @phpstan-param array{int, int|null}|null $rights
	 * @phpstan-param list<array{int, int}> $folders
	 * @throws UnsafePath When the path is not allowed here.
	 * @throws SourceChanged When the copied bytes do not match the hash.
	 * @throws \RuntimeException When the copy fails. IncompleteWork when a large file needs another request.
	 */
	private function transfer( string $path, int $size, string $hash, ?string $local_key, string $purpose, callable $read, ?array $rights = null, array $folders = array() ): string {
		$target = $this->writable( $path );
		$key    = self::key_for( $path );
		if ( null !== $local_key && $local_key !== $key ) {
			throw new UnsafePath( 'A file can only be applied at its own path.' );
		}

		// A retry after the file was moved into place but before the commit.
		$current = $this->files->current( $path );
		if ( null !== $current && $current['hash'] === $hash && $current['size'] === $size ) {
			return $key;
		}

		$fs  = $this->site->fs();
		$dir = dirname( $target );
		FileRights::make_folders( $fs, $dir, $folders );
		$free = $fs->free_space( $dir );
		if ( null !== $free && $free < $size + ProtectedStorage::DISK_MARGIN ) {
			throw new \RuntimeException( 'Not enough free disk space to copy the file.' );
		}

		$part   = self::part_of( $target, $purpose );
		$copied = $this->copier->copy( $read, $size, $part, $purpose );

		if ( $copied !== $hash ) {
			$this->copier->discard( $part, $purpose );
			throw new SourceChanged( 'The source file changed during the transfer.' );
		}

		FileRights::settle_copy( $part, $target, $rights );

		if ( null !== $this->before_move ) {
			// The copy is the file the move puts at the target, so a retry can tell it from one put there by someone else.
			$moving = $fs->stat( $part );
			if ( null === $moving || ! $moving->is_file() ) {
				throw new \RuntimeException( 'The copied file is missing before it is moved into place.' );
			}
			( $this->before_move )( self::mark_of( $moving ) );
		}

		$fs->replace( $part, $target );
		FileRights::forget_code( $target );

		$stat = $fs->stat( $target );
		if ( null === $stat || ! $stat->is_file() ) {
			throw new \RuntimeException( 'The file is missing after it was moved into place.' );
		}
		$this->files->record( $path, $stat, $hash );

		return $key;
	}

	/**
	 * Tell a callback what each verified copy is, right before it is moved into place, or stop with null.
	 *
	 * The move keeps the file itself, so the target then has the same inode, modification time and size. A caller
	 * that saves this mark before the move can tell after a lost request whether the file at the path is the one
	 * StageBridge moved there (moved_here()), or one someone else put there with the same content.
	 *
	 * @param (callable(array{inode: int, mtime: int, size: int}): void)|null $hook Callback, or null.
	 */
	public function before_move( ?callable $hook ): void {
		$this->before_move = $hook;
	}

	/**
	 * Whether the file at a portable path is still the copy before_move() described: the same inode, modification
	 * time and size. False when this platform reports no inode, so a file StageBridge cannot recognise is never
	 * taken as its own.
	 *
	 * @param string $path Portable path.
	 * @param mixed  $mark Mark given to the before_move() callback.
	 * @throws UnsafePath When the path is not allowed here.
	 */
	public function moved_here( string $path, $mark ): bool {
		if ( ! is_array( $mark ) || ! isset( $mark['inode'], $mark['mtime'], $mark['size'] ) || ! is_int( $mark['inode'] ) || $mark['inode'] <= 0 ) {
			return false;
		}
		$stat = $this->site->fs()->stat( $this->writable( $path ) );
		return null !== $stat && $stat->is_file() && self::mark_of( $stat ) === array(
			'inode' => $mark['inode'],
			'mtime' => $mark['mtime'],
			'size'  => $mark['size'],
		);
	}

	/**
	 * Remove what an unfinished copy of apply() left next to a path: its partial file and its saved progress.
	 *
	 * @param string $path         Portable path.
	 * @param string $operation_id Operation ID given to apply().
	 * @throws UnsafePath When the path is not allowed here.
	 * @throws \RuntimeException When the partial file cannot be removed.
	 */
	public function discard_transfer( string $path, string $operation_id ): void {
		$purpose = 'transfer:' . $operation_id . "\n" . $path;
		$this->copier->discard( self::part_of( $this->writable( $path ), $purpose ), $purpose );
	}

	/**
	 * Partial file of a copy, next to its target.
	 *
	 * @param string $target  Absolute target.
	 * @param string $purpose Stable purpose of the copy.
	 */
	private static function part_of( string $target, string $purpose ): string {
		return dirname( $target ) . '/.sb-' . substr( hash( 'sha256', $purpose ), 0, 16 ) . '.part';
	}

	/**
	 * What identifies a file across a move.
	 *
	 * @param FileStat $stat File metadata.
	 * @return array{inode: int, mtime: int, size: int}
	 */
	private static function mark_of( FileStat $stat ): array {
		list( $size, $mtime, , $inode ) = $stat->signature();
		return array(
			'inode' => $inode,
			'mtime' => $mtime,
			'size'  => $size,
		);
	}

	/**
	 * Absolute path of a file this site may write, or throw.
	 *
	 * @param string $path Portable path.
	 * @throws UnsafePath When it is outside the locations, reached through a symlink or excluded.
	 */
	private function writable( string $path ): string {
		$target = $this->site->locations()->absolute( $path, $this->site->fs() );
		$reason = $this->site->exclusions()->reason( $path, false );
		if ( null !== $reason ) {
			throw new UnsafePath( 'The path is excluded: ' . $reason ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never rendered as HTML.
		}
		return $target;
	}

	/**
	 * Whether a file is one the exclusions leave out, such as a log or a cache.
	 *
	 * @param string $local_key Local key.
	 */
	public function is_excluded( string $local_key ): bool {
		$path = $this->path_of( $local_key );
		return null !== $path && null !== $this->site->exclusions()->reason( $path, false );
	}

	/**
	 * Portable path of a local key, or null when it is unknown.
	 *
	 * @param string $local_key Local key.
	 */
	public function path_of( string $local_key ): ?string {
		if ( '' === $local_key ) {
			return null;
		}
		return '#' === $local_key[0] ? $this->files->long_path( substr( $local_key, 1 ) ) : $local_key;
	}

	/**
	 * Payload of a file.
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
