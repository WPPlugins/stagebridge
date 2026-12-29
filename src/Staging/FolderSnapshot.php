<?php
/**
 * A fast snapshot of one plugin or theme folder on staging, and the Undo that puts the whole folder back.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Files\FileRights;
use StageBridge\Files\FileSite;
use StageBridge\Files\Location;
use StageBridge\Files\Packages;
use StageBridge\Files\PortableName;
use StageBridge\Files\UnsafePath;
use StageBridge\Files\WorkBudget;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Before staging's own updater replaces a plugin or theme, live keeps the old folder as one uncompressed zip in
 * staging's protected storage (Daniel, 2026-11-21). A zip keeps PHP files from being executable there, and storing
 * without compression keeps it fast on shared hosting. Undo extracts the zip in bounded batches into WordPress's own
 * upgrade folder, then swaps the whole folder in one step.
 *
 * Every path is built from the staging site's own roots and checked for containment. Nothing here touches live.
 */
final class FolderSnapshot {

	/**
	 * Most entries one request extracts, unless the request runs out of time or memory first.
	 */
	public const BATCH = 1000;

	/**
	 * Folder of staging's wp-content that WordPress uses for its own work.
	 */
	private const UPGRADE = 'upgrade';

	/**
	 * Prefix of the work folder of one Undo.
	 */
	private const WORK = 'stagebridge-undo-';

	/**
	 * Comment of a zip whose names are written ones (see PortableName).
	 */
	private const NAMES = 'stagebridge-names-1';

	/**
	 * Staging's files.
	 *
	 * @var FileSite
	 */
	private $site;

	/**
	 * Constructor.
	 *
	 * @param FileSite $site Staging's files.
	 */
	public function __construct( FileSite $site ) {
		$this->site = $site;
	}

	/**
	 * Whether this server can make and read the zip.
	 */
	public static function supported(): bool {
		return class_exists( '\ZipArchive' );
	}

	/**
	 * Keep staging's whole folder as a zip: every file, hidden ones, logs and empty folders included.
	 *
	 * The zip stays in staging's protected storage on this server and is never synced, so nothing is left out. A
	 * symlink, an unreadable file or folder, or a name that would not extract again stops it, so the update is not
	 * started on a partial copy. Verified after it is closed: the zip is reopened and its entry count and size must
	 * match what was walked. A folder larger than the limits throws an OverflowException before anything is written.
	 *
	 * @param string $package   Portable folder, such as plugins/woocommerce.
	 * @param string $purpose   What the zip is for, so a retry writes the same file.
	 * @param int    $retention Seconds the zip is kept.
	 * @param int    $max_files Most files.
	 * @param int    $max_bytes Most bytes.
	 * @return array{name: string, files: int, dirs: int, bytes: int, newest: int, signature: string}
	 * @throws \UnexpectedValueException When a file changed while the zip was made.
	 * @throws \RuntimeException When the zip cannot be written.
	 */
	public function create( string $package, string $purpose, int $retention, int $max_files, int $max_bytes ): array {
		if ( ! self::supported() ) {
			throw new \RuntimeException( 'The zip extension is missing.' );
		}
		$found = $this->collect( $package, $max_files, $max_bytes );

		$storage = $this->site->storage();
		$storage->ensure();
		$this->sweep_orphans();
		$name = $storage->name( ProtectedStorage::AREA_JOBS, 'staging-update:' . $purpose, 'bin' );
		$path = $storage->path( ProtectedStorage::AREA_JOBS, $name );
		$storage->assert_safe_path( $path );
		if ( null !== $storage->size( $path ) ) {
			$storage->delete( $path );
		}
		$storage->reserve( ProtectedStorage::AREA_JOBS, $found['bytes'] + 1024 + 256 * ( count( $found['files'] ) + count( $found['dirs'] ) ) );

		// Marked to expire before the first byte is written, so a request that dies leaves nothing to keep for ever.
		$storage->expire_after( $path, max( 60, $retention ), array( 'purpose' => 'staging_update' ) );
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			throw new \RuntimeException( 'The zip cannot be opened.' );
		}
		// Says that the names inside are written ones. A copy without it was made before and holds them as they are.
		$zip->setArchiveComment( self::NAMES );
		foreach ( $found['files'] as $relative => $file ) {
			// A zip name that is not UTF-8 would be read back as other letters.
			$inside = PortableName::encode( (string) $relative );
			if ( ! $zip->addFile( $file[0], $inside ) ) {
				$zip->close();
				$storage->delete( $path );
				throw new \RuntimeException( 'A file cannot be added.' );
			}
			$zip->setCompressionName( $inside, \ZipArchive::CM_STORE );
			$rights = FileRights::record( $file[0], 1 + substr_count( (string) $relative, '/' ) ); // Up to the plugin's or theme's own folder.
			if ( '' !== $rights ) {
				$zip->setCommentName( $inside, $rights );
			}
		}
		foreach ( $found['dirs'] as $relative ) {
			$zip->addEmptyDir( PortableName::encode( $relative ) );
		}
		if ( ! $zip->close() ) {
			$storage->delete( $path );
			throw new \RuntimeException( 'The zip cannot be written.' );
		}
		$storage->seal( $path );

		$entries = 0;
		$stored  = 0;
		$check   = new \ZipArchive();
		if ( true === $check->open( $path, \ZipArchive::RDONLY ) ) {
			$entries = $check->count();
			for ( $i = 0; $i < $entries; $i++ ) {
				$stat    = $check->statIndex( $i );
				$stored += is_array( $stat ) ? (int) $stat['size'] : 0;
			}
			$check->close();
		}
		if ( count( $found['files'] ) + count( $found['dirs'] ) !== $entries || $found['bytes'] !== $stored ) {
			$storage->delete( $path );
			throw new \UnexpectedValueException( 'The folder changed while it was kept.' );
		}
		return array(
			'name'      => $name,
			'files'     => count( $found['files'] ),
			'dirs'      => count( $found['dirs'] ),
			'bytes'     => $stored,
			'newest'    => $found['newest'],
			'signature' => $found['signature'],
		);
	}

	/**
	 * How many zip entries a snapshot holds: its files and its empty folders.
	 *
	 * @param array<mixed> $snapshot Record from create().
	 */
	public static function entries( array $snapshot ): int {
		return (int) ( $snapshot['files'] ?? 0 ) + (int) ( $snapshot['dirs'] ?? 0 );
	}

	/**
	 * Whether the zip of a snapshot is still kept and has not expired.
	 *
	 * @param array<mixed> $snapshot Record from create().
	 */
	public function available( array $snapshot ): bool {
		try {
			$path = $this->path( $snapshot );
			$meta = $this->site->storage()->meta( $path );
			return null !== $this->site->storage()->size( $path ) && null !== $meta && (int) ( $meta['expires_at'] ?? 0 ) > (int) $this->site->fs_clock()->now();
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * When the zip is removed, or 0 when it is not kept.
	 *
	 * @param array<mixed> $snapshot Record from create().
	 */
	public function expires_at( array $snapshot ): int {
		try {
			$meta = $this->site->storage()->meta( $this->path( $snapshot ) );
			return null === $meta ? 0 : (int) ( $meta['expires_at'] ?? 0 );
		} catch ( \Exception $e ) {
			return 0;
		}
	}

	/**
	 * Remove a zip and its expiry record.
	 *
	 * @param array<mixed> $snapshot Record from create().
	 */
	public function delete( array $snapshot ): void {
		try {
			$this->site->storage()->delete( $this->path( $snapshot ) );
		} catch ( \Exception $e ) {
			unset( $e ); // Already gone, or never a valid name.
		}
	}

	/**
	 * Whether the folder differs from the snapshot.
	 *
	 * Compares a signature of every path, size and modified time, plus the content of the files whose time equals the
	 * newest one kept. A file rewritten later always gets a later time, so only a rewrite in the very same second as
	 * the newest file could hide behind an equal time and size, and those files are compared by content.
	 *
	 * @param string       $package  Portable folder.
	 * @param array<mixed> $snapshot Record from create().
	 */
	public function differs( string $package, array $snapshot ): bool {
		try {
			$found = $this->collect( $package, PHP_INT_MAX, PHP_INT_MAX, (int) ( $snapshot['newest'] ?? 0 ) );
		} catch ( \Exception $e ) {
			return true;
		}
		return ! hash_equals( (string) ( $snapshot['signature'] ?? '' ), $found['signature'] );
	}

	/**
	 * Extract the next entries of the zip into the Undo's work folder. The only step that creates folders.
	 *
	 * Idempotent: a file is written whole, so a retry from an earlier cursor writes the same files again.
	 *
	 * @param array<mixed> $snapshot Record from create().
	 * @param string       $package  Portable folder.
	 * @param int          $job_id   Undo job.
	 * @param int          $cursor   Index of the next entry.
	 * @param WorkBudget   $budget   This request's budget.
	 * @param int          $cap      Most entries in this request.
	 * @return int Index of the next entry. The count of entries when all are extracted.
	 * @throws \RuntimeException When the zip cannot be read or does not match its record.
	 */
	public function extract_batch( array $snapshot, string $package, int $job_id, int $cursor, WorkBudget $budget, int $cap ): int {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $this->path( $snapshot ), \ZipArchive::RDONLY ) ) {
			throw new \RuntimeException( 'The backup cannot be opened.' );
		}
		try {
			$base     = $this->prepare( $package, $job_id, self::folder_rights( $zip ) );
			$total    = $zip->count();
			$recorded = self::entries( $snapshot );
			if ( $total !== $recorded ) {
				throw new \RuntimeException( 'The backup does not match its record.' );
			}
			$written = self::NAMES === $zip->getArchiveComment();
			$done    = 0;
			$next    = max( 0, $cursor );
			while ( $next < $total && $done < max( 1, $cap ) && ( 0 === $done || ! $budget->exhausted() ) ) {
				$name = $zip->getNameIndex( $next );
				$stat = $zip->statIndex( $next );
				if ( false === $name || false === $stat ) {
					throw new \RuntimeException( 'An entry cannot be read.' );
				}
				$size = $this->extract_entry( $zip, $name, $written, (int) $stat['mtime'], $base, FileRights::recorded( $zip->getCommentIndex( $next ) ) );
				$budget->charge( $size );
				++$next;
				++$done;
			}
		} finally {
			$zip->close();
		}
		return $next;
	}

	/**
	 * Check the extracted copy holds exactly what the snapshot recorded. Reads only, creates nothing.
	 *
	 * @param array<mixed> $snapshot Record from create().
	 * @param string       $package  Portable folder.
	 * @param int          $job_id   Undo job.
	 * @throws \RuntimeException When the copy is missing, or its count or size differs.
	 */
	public function verify_extracted( array $snapshot, string $package, int $job_id ): void {
		$paths = $this->paths( $package, $job_id );
		if ( ! is_dir( $paths['base'] ) ) {
			throw new \RuntimeException( 'The extracted copy is missing.' );
		}
		$tally          = $this->tally( $paths['base'] );
		$recorded_files = (int) ( $snapshot['files'] ?? -1 );
		$recorded_dirs  = (int) ( $snapshot['dirs'] ?? 0 );
		$recorded_bytes = (int) ( $snapshot['bytes'] ?? -1 );
		if ( $tally['files'] !== $recorded_files || $tally['dirs'] !== $recorded_dirs || $tally['bytes'] !== $recorded_bytes ) {
			throw new \RuntimeException( 'The extracted copy is not whole.' );
		}
	}

	/**
	 * Whether an earlier request already swapped the folder in and only the clean up is left.
	 *
	 * True when the set aside folder exists, the extracted folder is gone, and the folder in place declares the old
	 * version. Reads only.
	 *
	 * @param string $package Portable folder.
	 * @param int    $job_id  Undo job.
	 * @param string $kind    plugin or theme.
	 * @param string $old     Version that must be back, or empty when it is not known.
	 */
	public function swapped( string $package, int $job_id, string $kind, string $old ): bool {
		$paths = $this->paths( $package, $job_id );
		if ( ! is_dir( $paths['replaced'] ) || is_dir( $paths['base'] ) || ! is_dir( $paths['current'] ) ) {
			return false;
		}
		return '' === $old || self::holds_version( $paths['current'], $kind, $old );
	}

	/**
	 * Put the extracted folder in place of the current one.
	 *
	 * The current folder is renamed into the work folder first, so a failure puts it back. Safe to call again after a
	 * stop, because each step is read from what is on disk.
	 *
	 * @param string $package Portable folder.
	 * @param int    $job_id  Undo job.
	 * @param string $kind    plugin or theme.
	 * @param string $old     Version that must be back, or empty when it is not known.
	 * @throws \RuntimeException When the swap failed. Staging then holds the folder it had, or the work folder keeps both copies.
	 */
	public function swap( string $package, int $job_id, string $kind, string $old ): void {
		$paths = $this->paths( $package, $job_id );
		if ( ! is_dir( $paths['base'] ) ) {
			throw new \RuntimeException( 'The extracted copy is missing.' );
		}
		if ( is_dir( $paths['current'] ) && ! is_dir( $paths['replaced'] ) ) {
			$this->move( $paths['current'], $paths['replaced'] );
		}
		if ( is_dir( $paths['current'] ) ) {
			throw new \RuntimeException( 'The folder cannot be replaced.' );
		}
		try {
			$this->move( $paths['base'], $paths['current'] );
		} catch ( \RuntimeException $e ) {
			$this->put_back( $paths['replaced'], $paths['current'] );
			throw $e;
		}
		/**
		 * Fires after the old folder is in place and before its version is checked and the work folder is removed.
		 *
		 * @param int $job_id Undo job.
		 */
		do_action( 'stagebridge_folder_undo_placed', $job_id );
		if ( '' !== $old && ! self::holds_version( $paths['current'], $kind, $old ) ) {
			$this->move( $paths['current'], $paths['work'] . '/undone' );
			$this->put_back( $paths['replaced'], $paths['current'] );
			throw new \RuntimeException( 'The old version did not come back.' );
		}
	}

	/**
	 * Remove an Undo's work folder, but only when the plugin or theme folder is in place.
	 *
	 * The work folder can hold the only copy of the old or the new folder, so it is never removed while the folder
	 * in place is missing, or when a path leads through a link.
	 *
	 * @param string $package Portable folder.
	 * @param int    $job_id  Undo job.
	 * @return bool False when it was kept because a copy in it may be the only one.
	 */
	public function clean( string $package, int $job_id ): bool {
		try {
			$paths = $this->paths( $package, $job_id );
		} catch ( UnsafePath $e ) {
			return false;
		}
		if ( ! file_exists( $paths['work'] ) && ! is_link( $paths['work'] ) ) {
			return true;
		}
		if ( ! is_dir( $paths['current'] ) ) {
			return false;
		}
		$this->remove_tree( $paths['work'] );
		return true;
	}

	/**
	 * Whether a plugin or theme folder declares a version, read the way WordPress reads it.
	 *
	 * A folder can hold more than one plugin, each with its own version, so any of them counts.
	 *
	 * @param string $dir     Folder.
	 * @param string $kind    plugin or theme.
	 * @param string $version Version to look for.
	 */
	private static function holds_version( string $dir, string $kind, string $version ): bool {
		// The reader takes portable paths. It gets one file at a time, so any name does.
		$package = 'theme' === $kind ? Location::THEMES . '/folder' : Location::PLUGINS . '/folder';
		$path    = $package . ( 'theme' === $kind ? '/style.css' : '/main.php' );
		$files   = 'theme' === $kind ? array( $dir . '/style.css' ) : (array) glob( $dir . '/*.php' );
		foreach ( $files as $file ) {
			if ( ! is_file( $file ) ) {
				continue;
			}
			$headers = Packages::headers(
				$package,
				array( $path => '' ),
				static function () use ( $file ): string {
					return (string) file_get_contents( $file, false, null, 0, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file read, as WordPress reads plugin headers.
				}
			);
			if ( '' !== $headers['name'] && trim( $version ) === $headers['version'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Absolute path of a portable folder on staging.
	 *
	 * @param string $package Portable folder, such as plugins/woocommerce.
	 * @throws UnsafePath When it is unsafe.
	 */
	private function folder( string $package ): string {
		return $this->site->locations()->absolute( $package, $this->site->fs() );
	}

	/**
	 * Absolute path of a zip in protected storage.
	 *
	 * @param array<mixed> $snapshot Record from create().
	 * @throws UnsafePath When the name is not valid.
	 */
	private function path( array $snapshot ): string {
		return $this->site->storage()->path( ProtectedStorage::AREA_JOBS, (string) ( $snapshot['name'] ?? '' ) );
	}

	/**
	 * Staging's content folder, which holds the plugins folder.
	 *
	 * @throws UnsafePath When staging has no plugins location.
	 */
	private function content_dir(): string {
		$plugins = $this->site->locations()->get( Location::PLUGINS );
		if ( null === $plugins ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'The staging plugins folder is not known.', 'stagebridge' ) : 'The staging plugins folder is not known.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return dirname( $plugins->root() );
	}

	/**
	 * The paths of an Undo, built without creating anything.
	 *
	 * @param string $package Portable folder.
	 * @param int    $job_id  Undo job.
	 * @return array{current: string, work: string, base: string, replaced: string}
	 * @throws UnsafePath When the name is not valid or an existing part of a path is a link or not a folder.
	 */
	private function paths( string $package, int $job_id ): array {
		$slug = basename( $package );
		if ( 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $slug ) || false !== strpos( $slug, '..' ) || $job_id < 1 ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'The folder name is not valid.', 'stagebridge' ) : 'The folder name is not valid.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$current = $this->folder( $package );
		$path    = $this->content_dir();
		foreach ( array( self::UPGRADE, self::WORK . $job_id, $slug ) as $segment ) {
			$path .= '/' . $segment;
			if ( is_link( $path ) || ( file_exists( $path ) && ! is_dir( $path ) ) ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'Symlinks are never followed.', 'stagebridge' ) : 'Symlinks are never followed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		}
		$work = $this->content_dir() . '/' . self::UPGRADE . '/' . self::WORK . $job_id;
		return array(
			'current'  => $current,
			'work'     => $work,
			'base'     => $work . '/' . $slug,
			'replaced' => $work . '/replaced',
		);
	}

	/**
	 * Create the Undo's work folder and the folder the files are extracted into, and return the latter.
	 *
	 * @param string $package Portable folder.
	 * @param int    $job_id  Undo job.
	 * @param array  $rights  Rights and group the folder had when it was kept, or null when the backup does not say.
	 * @phpstan-param array{int, int}|null $rights
	 * @throws \RuntimeException When a folder cannot be made.
	 */
	private function prepare( string $package, int $job_id, ?array $rights ): string {
		$paths = $this->paths( $package, $job_id );
		// The folder that takes the plugin's place is made no more open than it: a change of rights later can lose the mark that hands its group on.
		$folder = is_link( $paths['current'] ) ? null : FileRights::with_group( $paths['current'] );
		if ( null !== $folder && null !== $rights ) {
			// The group belongs to the one that is not open to everybody: rights only a group has are for that group.
			$mode   = $folder[0] & $rights[0];
			$group  = 0 !== ( ( $mode >> 3 ) & ~$rights[0] & 0007 ) ? $rights[1] : $folder[1];
			$folder = array( $mode, $group );
		} elseif ( null !== $rights ) {
			$folder = $rights;
		}
		foreach ( array( dirname( $paths['work'] ), $paths['work'], $paths['base'] ) as $dir ) {
			$mode = $dir === $paths['base'] && null !== $folder ? ( 0755 & $folder[0] ) | 0700 : 0755;
			if ( ! is_dir( $dir ) && ! mkdir( $dir, $mode ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- WordPress's own upgrade folder on staging.
				throw new \RuntimeException( 'The work folder cannot be made.' );
			}
		}
		// Set here alone, on every request: the last one can hold nothing but empty folders.
		FileRights::settle_folders( $paths['base'], 1, null === $folder ? array() : array( $folder ) );
		return $paths['base'];
	}

	/**
	 * Rights and group the plugin's or theme's own folder had when it was kept.
	 *
	 * @param \ZipArchive $zip Open zip. Its first entry is a file, and names every folder above it.
	 * @return array{int, int}|null Null when the backup does not say, as one of an older version.
	 */
	private static function folder_rights( \ZipArchive $zip ): ?array {
		$folders = FileRights::recorded( $zip->getCommentIndex( 0 ) )['folders'];
		return $folders[ substr_count( (string) $zip->getNameIndex( 0 ), '/' ) ] ?? null;
	}

	/**
	 * Write one zip entry below the base folder: a file, or an empty folder when the name ends with a slash.
	 *
	 * @param \ZipArchive $zip     Open zip.
	 * @param string      $name    Entry name.
	 * @param bool        $written Whether the name is a written one (see PortableName).
	 * @param int         $mtime   Modified time.
	 * @param string      $base    Folder the entries go into.
	 * @param array       $rights  Rights the file and the folders it is in had. An older zip has none.
	 * @phpstan-param array{file: array{int, int}|null, folders: list<array{int, int}>} $rights
	 * @return int Bytes written.
	 * @throws UnsafePath When the name leaves the folder or a path is a link.
	 * @throws \RuntimeException When the file cannot be written.
	 */
	private function extract_entry( \ZipArchive $zip, string $name, bool $written, int $mtime, string $base, array $rights ): int {
		$is_dir = '/' === substr( $name, -1 );
		$clean  = $is_dir ? substr( $name, 0, -1 ) : $name;
		$clean  = $written ? PortableName::decode( $clean ) : $clean;
		if ( ! self::safe_entry( $clean ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'The backup holds a path that is not safe.', 'stagebridge' ) : 'The backup holds a path that is not safe.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$target = $base . '/' . $clean;
		$parent = $is_dir ? $target : dirname( $target );
		$walk   = $base;
		$level  = $is_dir ? 0 : substr_count( $clean, '/' );
		foreach ( explode( '/', substr( $parent, strlen( $base ) + 1 ) ) as $segment ) {
			if ( '' === $segment ) {
				continue;
			}
			$walk .= '/' . $segment;
			if ( is_link( $walk ) || ( file_exists( $walk ) && ! is_dir( $walk ) ) ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'Symlinks are never followed.', 'stagebridge' ) : 'Symlinks are never followed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			if ( ! is_dir( $walk ) && ! mkdir( $walk, FileRights::for_folder( $rights['folders'][ $level - 1 ] ?? null ) ) && ! is_dir( $walk ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Inside the work folder.
				throw new \RuntimeException( 'A folder cannot be made.' );
			}
			--$level;
		}
		if ( $is_dir ) {
			return 0;
		}
		if ( is_link( $target ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'Symlinks are never followed.', 'stagebridge' ) : 'Symlinks are never followed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		// The work folder is the Undo's own, so every folder in it is one it made. prepare() sees to the first.
		FileRights::settle_folders( $parent, substr_count( $clean, '/' ), $rights['folders'] );
		$in  = $zip->getStream( $name );
		$out = false === $in ? false : fopen( $target, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Inside the work folder.
		if ( false === $in || false === $out ) {
			if ( is_resource( $in ) ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream of the zip.
			}
			throw new \RuntimeException( 'A file cannot be written.' );
		}
		if ( null !== $rights['file'] ) {
			FileRights::give( $target, 0600 );
		}
		$written = stream_copy_to_stream( $in, $out );
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream of the zip.
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Inside the work folder.
		if ( false === $written ) {
			throw new \RuntimeException( 'A file cannot be written.' );
		}
		if ( null !== $rights['file'] ) {
			FileRights::place( $target, $name, FileRights::for_copy( $rights['file'][0] ), $rights['file'][1] );
		}
		if ( $mtime > 0 ) {
			touch( $target, $mtime ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Keeps the old modified time.
		}
		return (int) $written;
	}

	/**
	 * Whether a path inside the folder is a plain relative path that extracts back inside it.
	 *
	 * @param string $name Path, without a trailing slash.
	 */
	private static function safe_entry( string $name ): bool {
		if ( '' === $name || strlen( $name ) > 1000 || false !== strpos( $name, "\0" ) || false !== strpos( $name, '\\' ) || '/' === $name[0] || 1 === preg_match( '/^[A-Za-z]:/', $name ) ) {
			return false;
		}
		foreach ( explode( '/', $name ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Walk the whole folder: every file and every empty folder, nothing left out.
	 *
	 * @param string $package   Portable folder.
	 * @param int    $max_files Most files.
	 * @param int    $max_bytes Most bytes.
	 * @param int    $newest    Modified time whose files are compared by content in the signature, or 0 to find it.
	 * @return array{files: array<string, array{0: string, 1: int, 2: int}>, dirs: list<string>, bytes: int, newest: int, signature: string}
	 * @throws \OverflowException When the folder is larger than the limits.
	 * @throws UnsafePath When a symlink is inside the folder.
	 * @throws SnapshotUnreadable When something cannot be read or would not extract.
	 */
	private function collect( string $package, int $max_files, int $max_bytes, int $newest = 0 ): array {
		$files  = array();
		$dirs   = array();
		$bytes  = 0;
		$latest = 0;
		$this->walk_dir(
			$this->folder( $package ),
			'',
			static function ( string $absolute, string $relative, int $size, int $time ) use ( &$files, &$bytes, &$latest, $max_files, $max_bytes ): void {
				$files[ $relative ] = array( $absolute, $size, $time );
				$bytes             += $size;
				$latest             = max( $latest, $time );
				if ( count( $files ) > $max_files || $bytes > $max_bytes ) {
					throw new \OverflowException( 'The folder is too large.' );
				}
			},
			static function ( string $relative ) use ( &$dirs ): void {
				$dirs[] = $relative . '/';
			}
		);
		ksort( $files );
		sort( $dirs );
		$mark  = 0 < $newest ? $newest : $latest;
		$lines = array();
		foreach ( $files as $relative => $file ) {
			$lines[] = $relative . '|' . $file[1] . '|' . $file[2] . ( $file[2] >= $mark ? '|' . (string) md5_file( $file[0] ) : '' );
		}
		foreach ( $dirs as $relative ) {
			$lines[] = $relative;
		}
		return array(
			'files'     => $files,
			'dirs'      => $dirs,
			'bytes'     => $bytes,
			'newest'    => $latest,
			'signature' => hash( 'sha256', implode( "\n", $lines ) ),
		);
	}

	/**
	 * Visit one folder and below it.
	 *
	 * @param string   $dir      Absolute folder.
	 * @param string   $relative Path of the folder inside the package, empty for its root.
	 * @param callable $file     Called with the absolute path, the path inside the folder, the size and the modified time.
	 * @param callable $on_empty    Called with the path of a folder that holds nothing.
	 * @return int Entries found in the folder.
	 * @throws UnsafePath When a symlink is inside the folder.
	 * @throws SnapshotUnreadable When something cannot be read or would not extract.
	 */
	private function walk_dir( string $dir, string $relative, callable $file, callable $on_empty ): int {
		try {
			$iterator = new \DirectoryIterator( $dir );
		} catch ( \UnexpectedValueException $e ) {
			throw new SnapshotUnreadable( function_exists( '__' ) ? __( 'A folder of this plugin or theme cannot be read.', 'stagebridge' ) : 'A folder cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$found = 0;
		foreach ( $iterator as $entry ) {
			if ( $entry->isDot() ) {
				continue;
			}
			++$found;
			$inside = '' === $relative ? $entry->getFilename() : $relative . '/' . $entry->getFilename();
			if ( $entry->isLink() ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'Symlinks are never followed.', 'stagebridge' ) : 'Symlinks are never followed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			if ( ! self::safe_entry( $inside ) ) {
				throw new SnapshotUnreadable( function_exists( '__' ) ? __( 'A file or folder of this plugin or theme has a name that cannot be kept.', 'stagebridge' ) : 'A name cannot be kept.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			if ( $entry->isDir() ) {
				if ( ! self::can_read( $entry->getPathname(), $entry->isReadable() ) ) {
					throw new SnapshotUnreadable( function_exists( '__' ) ? __( 'A folder of this plugin or theme cannot be read.', 'stagebridge' ) : 'A folder cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
				}
				if ( 0 === $this->walk_dir( $entry->getPathname(), $inside, $file, $on_empty ) ) {
					$on_empty( $inside );
				}
			} elseif ( $entry->isFile() && self::can_read( $entry->getPathname(), $entry->isReadable() ) ) {
				$file( $entry->getPathname(), $inside, (int) $entry->getSize(), (int) $entry->getMTime() );
			} else {
				throw new SnapshotUnreadable( function_exists( '__' ) ? __( 'A file of this plugin or theme cannot be read.', 'stagebridge' ) : 'A file cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		}
		return $found;
	}

	/**
	 * Whether one file or folder can be read.
	 *
	 * The filter can only say no. It exists so a test can make one path unreadable, because tests run as
	 * root and every path is readable to root.
	 *
	 * @param string $path     Absolute path.
	 * @param bool   $readable What the file system says.
	 */
	private static function can_read( string $path, bool $readable ): bool {
		if ( ! $readable ) {
			return false;
		}
		return ! function_exists( 'apply_filters' ) || (bool) apply_filters( 'stagebridge_folder_snapshot_readable', true, $path );
	}

	/**
	 * Count the files, empty folders and bytes below a folder, links not followed.
	 *
	 * @param string $dir Absolute folder.
	 * @return array{files: int, dirs: int, bytes: int}
	 */
	private function tally( string $dir ): array {
		$tally = array(
			'files' => 0,
			'dirs'  => 0,
			'bytes' => 0,
		);
		try {
			$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
		} catch ( \UnexpectedValueException $e ) {
			return $tally;
		}
		foreach ( $items as $item ) {
			if ( ! $item instanceof \SplFileInfo || $item->isLink() ) {
				continue;
			}
			if ( $item->isFile() ) {
				++$tally['files'];
				$tally['bytes'] += (int) $item->getSize();
			} elseif ( $item->isDir() && ! ( new \FilesystemIterator( $item->getPathname() ) )->valid() ) {
				++$tally['dirs'];
			}
		}
		return $tally;
	}

	/**
	 * Remove temporary files a request that died left beside the zips: libzip names them after the zip.
	 */
	private function sweep_orphans(): void {
		$dir = $this->site->storage()->base() . '/' . ProtectedStorage::AREA_JOBS;
		foreach ( $this->site->fs()->list_dir( $dir ) as $name ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9]+\.bin\.[A-Za-z0-9]+$/D', $name ) ) {
				continue;
			}
			$stat = $this->site->fs()->stat( $dir . '/' . $name );
			if ( null !== $stat && $stat->is_file() && $stat->modified_at() < time() - 300 ) {
				$this->site->fs()->delete( $dir . '/' . $name );
			}
		}
	}

	/**
	 * Rename a folder. When the rename fails, as across devices, copy it and remove the original.
	 *
	 * @param string $from Folder.
	 * @param string $to   New path, which must not exist.
	 * @throws \RuntimeException When it cannot be moved.
	 */
	private function move( string $from, string $to ): void {
		if ( file_exists( $to ) ) {
			throw new \RuntimeException( 'The target exists.' );
		}
		if ( @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Falls back to a contained copy.
			return;
		}
		try {
			$this->copy_tree( $from, $to );
		} catch ( \RuntimeException $e ) {
			$this->remove_tree( $to );
			throw $e;
		}
		$this->remove_tree( $from );
	}

	/**
	 * Put a folder back where it was, when the place is free.
	 *
	 * @param string $from The folder that was set aside.
	 * @param string $to   Where it belongs.
	 */
	private function put_back( string $from, string $to ): void {
		if ( is_dir( $from ) && ! file_exists( $to ) ) {
			$this->move( $from, $to );
		}
	}

	/**
	 * Copy a folder, skipping links.
	 *
	 * @param string $from Folder.
	 * @param string $to   New folder.
	 * @throws \RuntimeException When a file cannot be copied.
	 */
	private function copy_tree( string $from, string $to ): void {
		if ( ! mkdir( $to, 0755 ) && ! is_dir( $to ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Inside the work folder or the plugins folder.
			throw new \RuntimeException( 'A folder cannot be made.' );
		}
		foreach ( new \DirectoryIterator( $from ) as $entry ) {
			if ( $entry->isDot() || $entry->isLink() ) {
				continue;
			}
			$target = $to . '/' . $entry->getFilename();
			if ( $entry->isDir() ) {
				$this->copy_tree( $entry->getPathname(), $target );
			} elseif ( $entry->isFile() ) {
				if ( ! copy( $entry->getPathname(), $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Contained copy when rename is not possible.
					throw new \RuntimeException( 'A file cannot be copied.' );
				}
				touch( $target, (int) $entry->getMTime() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Keeps the modified time.
			}
		}
	}

	/**
	 * Remove a folder below staging's content folder, links removed without being followed.
	 *
	 * @param string $path Folder.
	 */
	private function remove_tree( string $path ): void {
		$content = $this->content_dir();
		if ( 0 !== strpos( $path, $content . '/' ) || false !== strpos( $path, '..' ) ) {
			return;
		}
		if ( is_link( $path ) ) {
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the link only.
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			if ( ! $item instanceof \SplFileInfo ) {
				continue;
			}
			if ( $item->isDir() && ! $item->isLink() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Inside the folder being removed.
			} else {
				unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Inside the folder being removed.
			}
		}
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- The folder being removed.
	}
}
