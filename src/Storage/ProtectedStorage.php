<?php
/**
 * Protected storage.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage;

use StageBridge\Files\Filesystem;
use StageBridge\Files\UnsafePath;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Recovery\RecoverySettings;

defined( 'ABSPATH' ) || exit;

/**
 * StageBridge's private files in wp-content/uploads/stagebridge-private
 * (section 24): manifests, recovery copies and temporary transfer state.
 *
 * - No executable PHP: only .json, .bin and .part names can be created.
 * - Randomized names: names are HMACs of their purpose with a per site
 *   secret, stable for retries but unguessable from outside.
 * - Path containment: every path is checked to stay in its area, and the
 *   storage folder and its areas must be real folders, never symlinks.
 * - Access protection: .htaccess and web.config deny web access, and empty
 *   index.html files stop directory listings on other servers.
 * - Expiry metadata, quotas and safe garbage collection.
 *
 * Storage is excluded from file sync on both sites.
 */
final class ProtectedStorage {

	public const AREA_MANIFESTS = 'manifests';
	public const AREA_JOBS      = 'jobs';
	public const AREA_CAPSULES  = 'capsules';
	public const AREA_UNDO      = 'undo';
	public const AREA_DELETED   = 'deleted-resources';
	public const AREA_SNAPSHOTS = 'snapshots';
	public const AREA_TEMPORARY = 'temporary';
	public const AREA_INCOMING  = 'incoming';

	public const AREAS = array(
		self::AREA_MANIFESTS,
		self::AREA_JOBS,
		self::AREA_CAPSULES,
		self::AREA_UNDO,
		self::AREA_DELETED,
		self::AREA_SNAPSHOTS,
		self::AREA_TEMPORARY,
		self::AREA_INCOMING,
	);

	/**
	 * Option holding the naming secret. Not autoloaded, removed on uninstall.
	 */
	public const SECRET_OPTION = 'stagebridge_storage_secret';

	/**
	 * Name of the storage folder in uploads.
	 */
	public const FOLDER = 'stagebridge-private';

	/**
	 * Free disk space always left untouched.
	 */
	public const DISK_MARGIN = 8388608;

	/**
	 * Extensions that can be created.
	 */
	private const EXTENSIONS = array( 'json', 'bin', 'part' );

	/**
	 * Suffix of expiry metadata files.
	 */
	private const META_SUFFIX = '.meta.json';

	/**
	 * Base directory.
	 *
	 * @var string
	 */
	private $base;

	/**
	 * Naming secret.
	 *
	 * @var string
	 */
	private $secret;

	/**
	 * Filesystem.
	 *
	 * @var Filesystem
	 */
	private $fs;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Most bytes all areas may hold, 0 for no quota.
	 *
	 * @var int
	 */
	private $quota = 0;

	/**
	 * Whether ensure() already ran in this request.
	 *
	 * @var bool
	 */
	private $ensured = false;

	/**
	 * Undo a reservation for bytes not written or removed by pack truncation.
	 *
	 * @param int $bytes Confirmed physical reduction or unused reserved bytes.
	 */
	public function release_reservation( int $bytes ): void {
		if ( null !== $this->used ) {
			$this->used = max( 0, $this->used - max( 0, $bytes ) );
		}
	}

	/**
	 * Bytes held in all areas, counted once per request and kept up to date by reserve().
	 *
	 * @var int|null
	 */
	private $used = null;

	/**
	 * Last usage synchronized with the shared pack counter.
	 *
	 * @var int
	 */
	private $shared_used = 0;

	/**
	 * Folders already checked to be real folders in this request, keyed by path.
	 *
	 * @var array<string, true>
	 */
	private $real_dirs = array();

	/**
	 * Constructor.
	 *
	 * @param string     $base   Base directory.
	 * @param string     $secret Naming secret.
	 * @param Filesystem $fs     Filesystem.
	 * @param Clock      $clock  Clock.
	 */
	public function __construct( string $base, string $secret, Filesystem $fs, Clock $clock ) {
		$this->base   = rtrim( $base, '/' );
		$this->secret = $secret;
		$this->fs     = $fs;
		$this->clock  = $clock;
	}

	/**
	 * Storage of the WordPress site that is loaded.
	 *
	 * @param Filesystem $fs    Filesystem.
	 * @param Clock      $clock Clock.
	 */
	public static function for_current_site( Filesystem $fs, Clock $clock ): self {
		$secret = get_option( self::SECRET_OPTION );
		if ( ! is_string( $secret ) || strlen( $secret ) < 32 ) {
			$secret = bin2hex( random_bytes( 32 ) );
			update_option( self::SECRET_OPTION, $secret, false );
		}

		return new self( wp_get_upload_dir()['basedir'] . '/' . self::FOLDER, $secret, $fs, $clock );
	}

	/**
	 * Base directory.
	 */
	public function base(): string {
		return $this->base;
	}

	/**
	 * Limit the bytes all areas may hold.
	 *
	 * @param int $bytes Quota, 0 for none.
	 */
	public function set_quota( int $bytes ): void {
		$this->quota = max( 0, $bytes );
	}

	/**
	 * Quota in bytes, 0 for none.
	 */
	public function quota(): int {
		return $this->quota;
	}

	/**
	 * Apache and LiteSpeed rules that deny every web request to a folder.
	 */
	public const DENY_HTACCESS = "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";

	/**
	 * IIS rules that deny every web request to a folder.
	 *
	 * Both rules sit under system.webServer/security, the valid IIS 7+ place (the earlier
	 * system.webServer/authorization is ASP.NET system.web syntax and made IIS answer 500.19).
	 * URL Authorization is the form IIS administrators and security plugins use to deny all users:
	 * remove inherited rules, then one Deny for every user. Request Filtering is built into IIS,
	 * so with an empty extension list and unlisted extensions refused it still denies requests
	 * where the optional URL Authorization module is not installed. If a host rejects either
	 * element, IIS answers an error instead of serving the folder, so the folder stays closed.
	 * applyToWebDAV is left at its default (true), so the filter covers WebDAV requests too.
	 */
	public const DENY_WEB_CONFIG = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<authorization>\n\t\t\t\t<remove users=\"*\" roles=\"\" verbs=\"\" />\n\t\t\t\t<add accessType=\"Deny\" users=\"*\" />\n\t\t\t</authorization>\n\t\t\t<requestFiltering>\n\t\t\t\t<fileExtensions allowUnlisted=\"false\">\n\t\t\t\t\t<clear />\n\t\t\t\t</fileExtensions>\n\t\t\t</requestFiltering>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n";

	/**
	 * Create the directories and protection files when missing.
	 */
	public function ensure(): void {
		if ( $this->ensured ) {
			return;
		}

		$this->fs->mkdir_p( $this->base );
		$this->protect( '.htaccess', "# StageBridge protected storage.\n" . self::DENY_HTACCESS );
		$this->protect( 'web.config', self::DENY_WEB_CONFIG );
		$this->protect( 'index.html', '' );
		foreach ( self::AREAS as $area ) {
			$this->fs->mkdir_p( $this->base . '/' . $area );
			$this->protect( $area . '/index.html', '' );
		}

		$this->ensured = true;
	}

	/**
	 * Stable, unguessable file name for a purpose.
	 *
	 * @param string $area      Area.
	 * @param string $purpose   What the file is for, for example "bucket:uploads/2026/08".
	 * @param string $extension One of json, bin or part.
	 * @throws UnsafePath When the area or extension is not allowed.
	 */
	public function name( string $area, string $purpose, string $extension ): string {
		self::area( $area );
		if ( ! in_array( $extension, self::EXTENSIONS, true ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'Protected storage only holds json, bin and part files.', 'stagebridge' ) : 'Protected storage only holds json, bin and part files.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return substr( hash_hmac( 'sha256', $area . "\n" . $purpose, $this->secret ), 0, 32 ) . '.' . $extension;
	}

	/**
	 * Absolute path of a file name in an area.
	 *
	 * @param string $area Area.
	 * @param string $name File name.
	 * @throws UnsafePath When the area or name is not allowed.
	 */
	public function path( string $area, string $name ): string {
		self::area( $area );
		if ( 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/', $name ) || false !== strpos( $name, '..' ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'Invalid protected storage name.', 'stagebridge' ) : 'Invalid protected storage name.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return $this->base . '/' . $area . '/' . $name;
	}

	/**
	 * Revalidate a native pack operation without cached directory checks.
	 *
	 * @param string $file Contained path from path().
	 * @throws UnsafePath If any existing component is a link or nonregular entry.
	 */
	public function assert_safe_path( string $file ): void {
		$this->contained( $file );
		$dir = dirname( $file );
		// The registered root may have symlinked ancestors (for example uploads).
		// Recheck the root itself and every component beneath it, never its parents.
		while ( $dir === $this->base || 0 === strpos( $dir, $this->base . '/' ) ) {
			$stat = $this->fs->stat( $dir );
			if ( null !== $stat && ! $stat->is_dir() ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'Protected storage requires real directories.', 'stagebridge' ) : 'Protected storage requires real directories.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped by the caller.
			}
			$dir = dirname( $dir );
		}
		$stat = $this->fs->stat( $file );
		if ( null !== $stat && ! $stat->is_file() ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'Protected storage requires regular files.', 'stagebridge' ) : 'Protected storage requires regular files.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped by the caller.
		}
	}

	/**
	 * Read a JSON file, or null when it is missing or unreadable.
	 *
	 * @param string $file Absolute path from path().
	 * @return array<mixed>|null
	 */
	public function read_json( string $file ): ?array {
		$this->contained( $file );
		$stat = $this->fs->stat( $file );
		if ( null === $stat || ! $stat->is_file() ) {
			return null;
		}
		try {
			$data = json_decode( $this->fs->read( $file, 0, $stat->size() ), true );
		} catch ( \RuntimeException $e ) {
			return null;
		}
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Write a JSON file atomically.
	 *
	 * @param string       $file Absolute path from path().
	 * @param array<mixed> $data Data.
	 * @throws \RuntimeException When it cannot be written.
	 */
	public function write_json( string $file, array $data ): void {
		$this->contained( $file );
		$this->ensure();

		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Storage must work for the kernel without WordPress loaded.
		if ( false === $json ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot encode protected storage data.', 'stagebridge' ) : 'Cannot encode protected storage data.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		$temporary = dirname( $file ) . '/' . bin2hex( random_bytes( 8 ) ) . '.part';
		try {
			$this->fs->write_at( $temporary, 0, $json );
			$stream = fopen( $temporary, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Sync the contained temporary journal before its atomic rename.
			if ( false === $stream ) {
				throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot flush protected storage data.', 'stagebridge' ) : 'Cannot flush protected storage data.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			try {
				if ( ! fflush( $stream ) || ( function_exists( 'fsync' ) && ! fsync( $stream ) ) ) {
					throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot sync protected storage data.', 'stagebridge' ) : 'Cannot sync protected storage data.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
				}
			} finally {
				fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the durability descriptor.
			}
			$this->fs->replace( $temporary, $file );
		} catch ( \RuntimeException $e ) {
			$this->fs->delete( $temporary );
			throw $e;
		}
	}

	/**
	 * Read a whole file as bytes, or null when it is missing.
	 *
	 * @param string $file Absolute path from path().
	 */
	public function read_file( string $file ): ?string {
		$this->contained( $file );
		$stat = $this->fs->stat( $file );
		if ( null === $stat || ! $stat->is_file() ) {
			return null;
		}
		try {
			return $this->fs->read( $file, 0, $stat->size() );
		} catch ( \RuntimeException $e ) {
			return null;
		}
	}

	/**
	 * Read part of a file.
	 *
	 * @param string $file   Absolute path from path().
	 * @param int    $offset Offset.
	 * @param int    $length Bytes.
	 * @throws \RuntimeException When it cannot be read.
	 */
	public function read_range( string $file, int $offset, int $length ): string {
		$this->contained( $file );
		return $this->fs->read( $file, $offset, $length );
	}

	/**
	 * Write bytes to a file atomically, within the quota.
	 *
	 * @param string $file  Absolute path from path().
	 * @param string $bytes Bytes.
	 * @throws \RuntimeException When there is no room or it cannot be written.
	 */
	public function write_file( string $file, string $bytes ): void {
		$this->contained( $file );
		$this->ensure();
		$this->reserve( (string) basename( dirname( $file ) ), strlen( $bytes ) );

		$temporary = dirname( $file ) . '/' . bin2hex( random_bytes( 8 ) ) . '.part';
		try {
			$this->fs->write_at( $temporary, 0, $bytes );
			$this->fs->replace( $temporary, $file );
		} catch ( \RuntimeException $e ) {
			$this->fs->delete( $temporary );
			throw $e;
		}
	}

	/**
	 * Write bytes at an offset of a file, within the quota. Not atomic: for
	 * files that are only appended to and checked by their owner.
	 *
	 * @param string $file   Absolute path from path().
	 * @param int    $offset Offset.
	 * @param string $bytes  Bytes.
	 * @throws \RuntimeException When there is no room or it cannot be written.
	 */
	public function write_range( string $file, int $offset, string $bytes ): void {
		$this->contained( $file );
		$this->ensure();
		$this->reserve( (string) basename( dirname( $file ) ), strlen( $bytes ) );
		$this->fs->write_at( $file, $offset, $bytes );
	}

	/**
	 * Size of a file, or null when it is missing.
	 *
	 * @param string $file Absolute path from path().
	 */
	public function size( string $file ): ?int {
		$this->contained( $file );
		$stat = $this->fs->stat( $file );
		return null !== $stat && $stat->is_file() ? $stat->size() : null;
	}

	/**
	 * Refresh the sweep grace for a reused contained part.
	 *
	 * @param string $file Absolute path from path().
	 * @throws \RuntimeException When the timestamp cannot be refreshed.
	 */
	public function touch( string $file ): void {
		$this->contained( $file );
		$stat = $this->fs->stat( $file );
		if ( null === $stat || ! $stat->is_file() ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The restore point part is missing or is not a regular file.', 'stagebridge' ) : 'The restore point part is missing or is not a regular file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		if ( ! touch( $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Native timestamp update after containment validation.
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The restore point part cannot be refreshed.', 'stagebridge' ) : 'The restore point part cannot be refreshed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		clearstatcache( true, $file );
	}

	/**
	 * Modification time of a contained regular file, or null when unavailable.
	 *
	 * @param string $file Absolute path from path().
	 */
	public function modified_at( string $file ): ?int {
		$this->contained( $file );
		$stat = $this->fs->stat( $file );
		return null !== $stat && $stat->is_file() ? $stat->modified_at() : null;
	}

	/**
	 * Expiry metadata of a file, or null when it has none.
	 *
	 * @param string $file Absolute path from path().
	 * @return array<mixed>|null
	 */
	public function meta( string $file ): ?array {
		return $this->read_json( $file . self::META_SUFFIX );
	}

	/**
	 * Names of the data files of an area, without metadata files.
	 *
	 * @param string $area Area.
	 * @return list<string>
	 */
	public function files( string $area ): array {
		self::area( $area );
		$this->real_folders( $area );
		$dir = $this->base . '/' . $area;
		if ( null === $this->fs->stat( $dir ) ) {
			return array();
		}
		$names = array();
		foreach ( $this->fs->list_dir( $dir ) as $name ) {
			$extension = (string) pathinfo( $name, PATHINFO_EXTENSION );
			if ( substr( $name, -strlen( self::META_SUFFIX ) ) === self::META_SUFFIX || ! in_array( $extension, self::EXTENSIONS, true ) || 'index.html' === $name ) {
				continue;
			}
			$names[] = $name;
		}
		return $names;
	}

	/**
	 * Delete a file and its expiry metadata.
	 *
	 * @param string $file Absolute path from path().
	 */
	public function delete( string $file ): void {
		$this->contained( $file );
		if ( null !== $this->used ) {
			$this->used = max( 0, $this->used - (int) $this->size( $file ) );
		}
		$this->fs->delete( $file );
		$this->fs->delete( $file . self::META_SUFFIX );
	}

	/**
	 * Record when a file may be removed by garbage collection.
	 *
	 * @param string               $file       Absolute path from path().
	 * @param int                  $expires_at Unix time.
	 * @param array<string, mixed> $info       Other metadata to keep with it.
	 */
	public function expire_at( string $file, int $expires_at, array $info = array() ): void {
		$this->write_json(
			$file . self::META_SUFFIX,
			array( 'expires_at' => $expires_at ) + $info
		);
	}

	/**
	 * Record that a file may be removed by garbage collection after some time.
	 *
	 * @param string               $file    Absolute path from path().
	 * @param int                  $seconds Seconds from now.
	 * @param array<string, mixed> $info    Other metadata to keep with it.
	 */
	public function expire_after( string $file, int $seconds, array $info = array() ): void {
		$this->expire_at( $file, (int) $this->clock->now() + $seconds, $info );
	}

	/**
	 * Remove expired files of an area.
	 *
	 * Only files with expiry metadata are ever removed, so files written by a
	 * newer version or by hand are left alone. Checkpoint packs have no such
	 * metadata: their owner checkpoint decides when they go, never this sweep.
	 * A file whose metadata lists "companions" (names in the same area) takes
	 * them with it, so one sidecar can cover many blobs.
	 *
	 * @param string $area Area.
	 * @return int Number of files removed.
	 */
	public function collect_garbage( string $area ): int {
		self::area( $area );
		$this->real_folders( $area );
		$dir = $this->base . '/' . $area;
		if ( null === $this->fs->stat( $dir ) ) {
			return 0;
		}

		$now     = (int) $this->clock->now();
		$removed = 0;
		foreach ( $this->fs->list_dir( $dir ) as $name ) {
			if ( substr( $name, -strlen( self::META_SUFFIX ) ) !== self::META_SUFFIX ) {
				continue;
			}
			$meta    = $this->read_json( $dir . '/' . $name );
			$expires = is_array( $meta ) && isset( $meta['expires_at'] ) ? (int) $meta['expires_at'] : 0;
			if ( $expires > 0 && $expires <= $now ) {
				foreach ( isset( $meta['companions'] ) && is_array( $meta['companions'] ) ? $meta['companions'] : array() as $companion ) {
					if ( ! is_string( $companion ) || substr( $companion, -strlen( self::META_SUFFIX ) ) === self::META_SUFFIX ) {
						continue;
					}
					try {
						$this->delete( $this->path( $area, $companion ) );
					} catch ( UnsafePath $e ) {
						continue;
					}
				}
				$this->delete( $dir . '/' . substr( $name, 0, -strlen( self::META_SUFFIX ) ) );
				++$removed;
			}
		}
		return $removed;
	}

	/**
	 * Check there is room for more bytes, on disk and within the quota.
	 *
	 * @param string $area  Area that will grow.
	 * @param int    $bytes Bytes about to be written.
	 * @throws StorageFull When there is not enough room.
	 */
	public function reserve( string $area, int $bytes ): void {
		self::area( $area );

		$free = $this->fs->free_space( $this->base );
		if ( null !== $free && $free < $bytes + self::DISK_MARGIN ) {
			throw new StorageFull( function_exists( '__' ) ? __( 'Not enough free disk space for protected storage.', 'stagebridge' ) : 'Not enough free disk space for protected storage.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		if ( $this->quota > 0 ) {
			if ( $this->used() + $bytes > $this->quota ) {
				throw new StorageFull( function_exists( '__' ) ? __( 'The protected storage quota is full.', 'stagebridge' ) : 'The protected storage quota is full.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		}
		if ( null !== $this->used ) {
			$this->used += $bytes;
		}
	}

	/**
	 * Bytes held in all areas, counted on first use in this request.
	 */
	public function used(): int {
		if ( null !== $this->used ) {
			return $this->used;
		}
		$used = 0;
		foreach ( self::AREAS as $area ) {
			$dir = $this->base . '/' . $area;
			if ( null === $this->fs->stat( $dir ) ) {
				continue;
			}
			foreach ( $this->fs->list_dir( $dir ) as $name ) {
				$stat = $this->fs->stat( $dir . '/' . $name );
				if ( null !== $stat && $stat->is_file() ) {
					$used += $stat->size();
				}
			}
		}
		$this->used = $used;
		return $used;
	}

	/**
	 * Synchronize request usage with shared pack accounting under its allocation lease.
	 *
	 * @param int|null $bytes Shared count, or null to recount physical files after interruption.
	 */
	public function synchronize_usage( ?int $bytes = null ): int {
		$this->used        = $bytes;
		$this->shared_used = $this->used();
		return $this->shared_used;
	}

	/**
	 * Additional request reservations not yet included in the shared counter.
	 */
	public function unsynchronized_usage(): int {
		return max( 0, $this->used() - $this->shared_used );
	}

	/**
	 * Write a protection file when it is missing.
	 *
	 * @param string $relative Path below the base.
	 * @param string $contents Contents.
	 */
	private function protect( string $relative, string $contents ): void {
		$file = $this->base . '/' . $relative;
		if ( null === $this->fs->stat( $file ) ) {
			$this->fs->write_at( $file, 0, $contents );
		}
	}

	/**
	 * Refuse paths outside the storage areas.
	 *
	 * @param string $file Absolute path.
	 * @throws UnsafePath When it is outside.
	 */
	private function contained( string $file ): void {
		$relative = 0 === strpos( $file, $this->base . '/' ) ? substr( $file, strlen( $this->base ) + 1 ) : '';
		$parts    = explode( '/', $relative );
		if ( 2 !== count( $parts ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'Outside protected storage.', 'stagebridge' ) : 'Outside protected storage.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$this->path( $parts[0], $parts[1] );
		$this->real_folders( $parts[0] );
	}

	/**
	 * Refuse the storage folder or an area that exists as anything but a real folder.
	 *
	 * A folder that does not exist yet passes, since nothing can be read
	 * through it and ensure() creates it as a real folder.
	 *
	 * @param string $area Area.
	 * @throws UnsafePath When either is a symlink or a file.
	 */
	private function real_folders( string $area ): void {
		foreach ( array( $this->base, $this->base . '/' . $area ) as $dir ) {
			if ( isset( $this->real_dirs[ $dir ] ) ) {
				continue;
			}
			$stat = $this->fs->stat( $dir );
			if ( null === $stat ) {
				return;
			}
			if ( ! $stat->is_dir() ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'Protected storage is never reached through a symlink or a file.', 'stagebridge' ) : 'Protected storage is never reached through a symlink or a file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			$this->real_dirs[ $dir ] = true;
		}
	}

	/**
	 * Remove the whole storage folder, for uninstall.
	 *
	 * Only a real folder named stagebridge-private is removed. Nothing is
	 * followed: symlinks inside are removed as links and their targets are
	 * left alone, and a storage folder that is itself a symlink is refused.
	 *
	 * @param string     $base Storage folder.
	 * @param Filesystem $fs   Filesystem.
	 * @return bool False when the folder was refused or could not be removed completely.
	 */
	public static function destroy( string $base, Filesystem $fs ): bool {
		$base = rtrim( $base, '/' );
		if ( self::FOLDER !== basename( $base ) ) {
			return false;
		}
		$stat = $fs->stat( $base );
		if ( null === $stat ) {
			return true;
		}
		if ( ! $stat->is_dir() ) {
			return false;
		}
		return self::remove_tree( $base, $fs );
	}

	/**
	 * Remove a real folder and everything in it without following links.
	 *
	 * @param string     $dir Folder.
	 * @param Filesystem $fs  Filesystem.
	 */
	private static function remove_tree( string $dir, Filesystem $fs ): bool {
		$complete = true;
		try {
			$names = $fs->list_dir( $dir );
		} catch ( \RuntimeException $e ) {
			return false;
		}
		foreach ( $names as $name ) {
			$path = $dir . '/' . $name;
			$stat = $fs->stat( $path );
			if ( null === $stat ) {
				continue;
			}
			if ( $stat->is_dir() ) {
				$complete = self::remove_tree( $path, $fs ) && $complete;
				continue;
			}
			try {
				$fs->delete( $path );
			} catch ( \RuntimeException $e ) {
				$complete = false;
			}
		}
		return $fs->remove_empty_dir( $dir ) && $complete;
	}

	/**
	 * Refuse unknown areas.
	 *
	 * @param string $area Area.
	 * @throws UnsafePath When it is unknown.
	 */
	private static function area( string $area ): void {
		if ( ! in_array( $area, self::AREAS, true ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'Unknown protected storage area.', 'stagebridge' ) : 'Unknown protected storage area.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}
}
