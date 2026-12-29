<?php
/**
 * The rights a written file gets, so nothing StageBridge writes is open to more people than before.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, compares and sets file rights. A server without rights reports the same ones for every file.
 */
final class FileRights {

	/**
	 * Files a web page is made of, which a visitor gets by asking for them.
	 */
	private const SERVED = '/\.(css|js|mjs|map|svg|png|jpe?g|gif|webp|avif|ico|bmp|woff2?|ttf|otf|eot|mp4|m4v|webm|ogv|mp3|m4a|ogg|wav)$/i';

	/** Most folders above a file whose rights are kept. */
	private const MAX_LEVELS = 64;

	/**
	 * The rights of a plain file or a folder, or null when there is none or they cannot be read. Never follows a link.
	 *
	 * @param string $path Absolute path.
	 */
	public static function of( string $path ): ?int {
		clearstatcache( true, $path );
		if ( is_link( $path ) || ! file_exists( $path ) ) {
			return null;
		}
		$mode = @fileperms( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fileperms -- A path that went away in between has no rights.
		return false === $mode ? null : $mode & 0777;
	}

	/**
	 * Whether file rights mean anything here. Windows only knows read only.
	 */
	public static function matter(): bool {
		return '\\' !== DIRECTORY_SEPARATOR;
	}

	/**
	 * Whether a file is part of what a web page shows, which the web server often reads under another account.
	 *
	 * @param string $name File name or path.
	 */
	public static function served( string $name ): bool {
		return 1 === preg_match( self::SERVED, $name );
	}

	/**
	 * Whether this request runs as root in a folder of another account, which can swap what is in it at any moment.
	 * Root then changes no rights of anything that was there before.
	 *
	 * @param string $dir Absolute folder.
	 */
	public static function root_in_other_hands( string $dir ): bool {
		return function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() && 0 !== @fileowner( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unreadable owner is not root.
	}

	/**
	 * Take rights away from a folder and keep the mark that hands its group on to new files.
	 *
	 * @param string $dir  Absolute folder.
	 * @param int    $mode Rights that stay.
	 */
	public static function close( string $dir, int $mode ): void {
		$now = @fileperms( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fileperms -- A folder that went away has nothing to close.
		if ( false !== $now ) {
			@chmod( $dir, ( $now & 07000 ) | $mode ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- The caller looks whether it worked.
			clearstatcache( true, $dir );
		}
	}

	/**
	 * The rights WordPress gives a file it writes, as WP_Filesystem() defines FS_CHMOD_FILE.
	 */
	public static function usual(): int {
		if ( defined( 'FS_CHMOD_FILE' ) ) {
			return (int) FS_CHMOD_FILE;
		}
		$index = defined( 'ABSPATH' ) ? self::of( ABSPATH . 'index.php' ) : null;
		return ( $index ?? 0 ) | 0644;
	}

	/**
	 * The rights WordPress gives a folder it makes, as WP_Filesystem() defines FS_CHMOD_DIR.
	 */
	public static function usual_folder(): int {
		if ( defined( 'FS_CHMOD_DIR' ) ) {
			return (int) FS_CHMOD_DIR;
		}
		$site = defined( 'ABSPATH' ) ? @fileperms( ABSPATH ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fileperms -- Without it the usual rights stay.
		return ( (int) $site & 0777 ) | 0755;
	}

	/**
	 * The rights of a new copy of a file: the usual ones, or the original's where those are tighter.
	 *
	 * @param int|null $original Rights of the original, or null when unknown.
	 */
	public static function for_copy( ?int $original ): int {
		return null === $original ? self::usual() : ( self::usual() & $original ) | 0600;
	}

	/**
	 * What two looks at the same file both allow, for a copy made between them: nobody knows which of the two its content had.
	 *
	 * @param array{int, int|null}|null $first  Rights and group before the copy, or null when unknown.
	 * @param array{int, int|null}|null $second Rights and group after it, or null when unknown.
	 * @return array{int, int|null}|null
	 */
	public static function closer( ?array $first, ?array $second ): ?array {
		if ( null === $first || null === $second ) {
			return $first ?? $second;
		}
		$mode = $first[0] & $second[0];
		if ( $first[1] !== $second[1] ) {
			// Each was for another group: a group gets no more than everybody else.
			$mode = ( $mode & 0707 ) | ( $mode & 0070 & ( ( $mode & 0007 ) << 3 ) );
		}
		return array( $mode, $second[1] );
	}

	/**
	 * The rights of a file only StageBridge reads. A group that may write it today is a second PHP account of the
	 * same site, so the group stays and only everybody else is shut out.
	 *
	 * @param int $now Rights it has now.
	 */
	public static function private_file( int $now ): int {
		return 0 !== ( $now & 0020 ) ? 0660 : 0600;
	}

	/**
	 * Set rights, and say whether the file is now open to nobody the rights leave out. Never through a link.
	 *
	 * @param string $path Absolute path of a file or folder StageBridge made. A folder keeps the mark that hands its group on.
	 * @param int    $mode Rights.
	 */
	public static function give( string $path, int $mode ): bool {
		$now = self::of( $path );
		if ( null === $now ) {
			return false;
		}
		if ( $now !== $mode && is_dir( $path ) && ! is_link( $path ) ) {
			self::close( $path, $mode );
		} elseif ( $now !== $mode ) {
			@chmod( $path, $mode ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Checked right after.
		}
		$now = self::of( $path );
		return null !== $now && 0 === ( $now & ~$mode );
	}

	/**
	 * Rights and group of a plain file or a folder, or null when there is none.
	 *
	 * @param string $path Absolute path.
	 * @return array{int, int|null}|null
	 */
	public static function with_group( string $path ): ?array {
		$mode = self::of( $path );
		return null === $mode ? null : array( $mode, self::group( $path ) );
	}

	/**
	 * What a place outside a site may give away, so that it is as private as inside the site.
	 *
	 * Many hosts shut the site's folder and leave the files in it readable for all. Then only the group of that
	 * folder gets at them, and a copy beside the folder must not be readable for more than that group.
	 *
	 * @param array{int, int|null} $rights Rights and group a file or folder has inside the site.
	 * @param string               $site   Absolute folder of the site.
	 * @param string               $other  Absolute folder outside it. Folders both are in shut out the same people.
	 * @return array{int, int|null}
	 */
	public static function outside( array $rights, string $site, string $other ): array {
		$above = $site;
		do {
			$dir   = $above;
			$above = dirname( $dir );
			if ( 0 === strpos( rtrim( $other, '/' ) . '/', $dir . '/' ) ) {
				break;
			}
			$folder = @is_dir( $dir ) ? self::with_group( $dir ) : null; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A folder above can be out of reach.
			if ( null === $folder || 0 !== ( $folder[0] & 0001 ) ) {
				continue;
			}
			$all   = ( $rights[0] & 0007 ) << 3;
			$group = $folder[1] === $rights[1] ? $all | ( $rights[0] & 0070 ) : $all;
			if ( 0 === ( $folder[0] & 0010 ) ) {
				$group = 0;
			}
			$rights = array( ( $rights[0] & 0700 ) | $group, $folder[1] );
		} while ( $above !== $dir );
		return $rights;
	}

	/**
	 * The rights of a file and of the folders it is in, as text to keep beside a copy of the file.
	 *
	 * The folders above the file's own are there too, because an Undo can make them on the way to this file, before
	 * or without a file that is directly in them.
	 *
	 * @param string $file   Absolute path.
	 * @param int    $levels How many folders, from the file's own upwards. At least one.
	 * @return string Such as "600:33 700:33 755:33", or empty when they mean nothing here or cannot be read.
	 */
	public static function record( string $file, int $levels = 1 ): string {
		$parts = array();
		$path  = $file;
		$most  = self::matter() ? min( self::MAX_LEVELS, max( 1, $levels ) ) : -1;
		for ( $level = 0; $level <= $most; ++$level ) {
			$rights = self::with_group( $path );
			if ( null === $rights || null === $rights[1] ) {
				break;
			}
			$parts[] = sprintf( '%03o:%d', $rights[0], $rights[1] );
			$path    = dirname( $path );
		}
		return count( $parts ) > 1 ? implode( ' ', $parts ) : '';
	}

	/**
	 * What record() wrote.
	 *
	 * @param mixed $record Text, or anything an older copy has instead.
	 * @return array{file: array{int, int}|null, folders: list<array{int, int}>} Folders from the file's own upwards.
	 */
	public static function recorded( $record ): array {
		$rights = array();
		if ( is_string( $record ) && 1 === preg_match( '/^[0-7]{3}:\d{1,10}(?: [0-7]{3}:\d{1,10}){1,' . self::MAX_LEVELS . '}$/D', $record ) ) {
			foreach ( explode( ' ', $record ) as $part ) {
				list( $mode, $group ) = explode( ':', $part );
				$rights[]             = array( (int) octdec( $mode ), (int) $group );
			}
		}
		return array(
			'file'    => array_shift( $rights ),
			'folders' => $rights,
		);
	}

	/**
	 * Rights and group of the folders a file is in, for a backup. Only when one of them is closed to somebody the
	 * usual rights let in: all others come back right by themselves.
	 *
	 * @param string $dir    Absolute folder of the file.
	 * @param int    $levels How many folders, from that one upwards.
	 * @return list<array{int, int}> From the file's own folder upwards, or empty.
	 */
	public static function closed_folders( string $dir, int $levels ): array {
		$folders = array();
		$closed  = false;
		for ( $level = self::matter() ? min( self::MAX_LEVELS, $levels ) : 0; $level > 0; --$level ) {
			$rights = self::with_group( $dir );
			if ( null === $rights || null === $rights[1] ) {
				break;
			}
			$folders[] = array( $rights[0], $rights[1] );
			$closed    = $closed || 0 !== ( 0755 & ~$rights[0] );
			$dir       = dirname( $dir );
		}
		return $closed ? $folders : array();
	}

	/**
	 * What closed_folders() found, as a backup holds it. Anything else, or an older backup, has none.
	 *
	 * @param mixed $folders Value from a backup.
	 * @return list<array{int, int}>
	 */
	public static function known_folders( $folders ): array {
		$known = array();
		foreach ( is_array( $folders ) ? array_slice( $folders, 0, self::MAX_LEVELS ) : array() as $folder ) {
			if ( ! is_array( $folder ) || ! is_int( $folder[0] ?? null ) || ! is_int( $folder[1] ?? null ) ) {
				return array();
			}
			$known[] = array( $folder[0] & 0777, $folder[1] );
		}
		return $known;
	}

	/**
	 * How many folders on the way to a file are not there yet, from its own upwards.
	 *
	 * @param Filesystem $fs   Filesystem.
	 * @param string     $dir  Absolute folder of the file.
	 * @param int        $most Most to look at.
	 */
	public static function missing_folders( Filesystem $fs, string $dir, int $most ): int {
		$missing = 0;
		while ( $missing < $most && null === $fs->stat( $dir ) ) {
			++$missing;
			$dir = dirname( $dir );
		}
		return $missing;
	}

	/**
	 * Make the folders on the way to a file that are not there. One whose rights are known never opens wider, not
	 * even for a moment, and keeps the mark its parent hands on (setgid): changing rights later can lose it.
	 *
	 * @param Filesystem            $fs      Filesystem.
	 * @param string                $dir     Absolute folder of the file.
	 * @param list<array{int, int}> $folders Rights and group each had, from its own upwards.
	 * @throws \RuntimeException When a folder cannot be made.
	 */
	public static function make_folders( Filesystem $fs, string $dir, array $folders ): void {
		$new  = self::missing_folders( $fs, $dir, count( $folders ) );
		$less = array();
		if ( $new > 0 ) {
			$fs->mkdir_p( dirname( $dir, $new ) );
		}
		for ( $level = $new; $level > 0; --$level ) {
			$path = $level > 1 ? dirname( $dir, $level - 1 ) : $dir;
			$mode = self::for_folder( $folders[ $level - 1 ] );
			$made = @mkdir( $path, $mode ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- mkdir_p() below says when one is missing.
			if ( $made && self::umask_took( $path, $mode ) ) {
				$less[ $path ] = array( $mode, $folders[ $level - 1 ][1] );
			}
		}
		$fs->mkdir_p( $dir );
		// After all are made: a change of rights can lose the mark, and the folders in it need it.
		foreach ( array_reverse( $less, true ) as $path => $rights ) {
			self::place( $path, '', $rights[0], $rights[1] );
		}
		self::settle_folders( $dir, $new, $folders );
	}

	/**
	 * Make one folder with its final rights at once, see make_folders(). Its parent is there, or gets the usual rights.
	 * One a stopped request left gets them now.
	 *
	 * @param Filesystem $fs     Filesystem.
	 * @param string     $dir    Absolute folder.
	 * @param int        $mode   Rights.
	 * @param int|null   $group  Group those rights are meant for, or null when unknown.
	 * @param bool       $marked Whether the folder it stands for hands its group on.
	 * @throws \RuntimeException When the folder cannot be made.
	 */
	public static function make_folder( Filesystem $fs, string $dir, int $mode, ?int $group, bool $marked = false ): void {
		$fs->mkdir_p( dirname( $dir ) );
		@mkdir( $dir, $mode ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- mkdir_p() below says when it is missing.
		$fs->mkdir_p( $dir );
		$now  = self::of( $dir ) ?? $mode;
		$want = self::umask_took( $dir, $mode ) ? $mode : $now & $mode;
		if ( $want !== $now || self::group( $dir ) !== $group ) {
			self::place( $dir, '', $want, $group );
		}
		if ( $marked && null !== $group && self::group( $dir ) === $group && ! self::hands_on( $dir ) && self::is_member( $group ) ) {
			@chmod( $dir, 02000 | ( self::of( $dir ) ?? $want ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Without it later files only get PHP's own group.
			clearstatcache( true, $dir );
		}
	}

	/**
	 * Make one folder with WordPress's usual rights. Its parent is there.
	 *
	 * @param string $dir Absolute folder.
	 */
	public static function make_usual_folder( string $dir ): void {
		$mode = self::usual_folder();
		if ( @mkdir( $dir, $mode ) && self::umask_took( $dir, $mode ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- The caller looks whether it is there.
			self::close( $dir, $mode );
		}
	}

	/**
	 * Whether a folder has the mark that hands its group on to everything made in it (setgid).
	 *
	 * @param string $dir Absolute folder.
	 */
	public static function hands_on( string $dir ): bool {
		clearstatcache( true, $dir );
		return 0 !== ( (int) @fileperms( $dir ) & 02000 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fileperms -- A folder that went away has no mark.
	}

	/**
	 * The rights a new folder in another one gets by itself: the usual ones, and the group its parent hands on.
	 *
	 * @param string $dir Absolute folder the new one goes into.
	 * @return array{int, int|null}|null Null when the parent hands no group on.
	 */
	public static function handed_on( string $dir ): ?array {
		return self::hands_on( $dir ) ? array( self::usual_folder(), self::group( $dir ) ) : null;
	}

	/**
	 * Whether the server's umask left a new folder with less than it was made with, and it should get that now.
	 *
	 * @param string $path Absolute new folder.
	 * @param int    $mode Rights it was made with.
	 */
	private static function umask_took( string $path, int $mode ): bool {
		$lost = $mode & ~( self::of( $path ) ?? $mode );
		if ( 0 !== ( $lost & 0755 ) ) {
			return true;
		}
		// Only the right to write is left. Where PHP is not in the group the mark would be lost with the change, and it matters more.
		return 0 !== $lost && ( ! self::hands_on( $path ) || self::is_member( self::group( $path ) ) );
	}

	/**
	 * Whether PHP is in a group, so that it can change rights without losing the mark. Unknown counts as no.
	 *
	 * @param int|null $group Group.
	 */
	private static function is_member( ?int $group ): bool {
		if ( null === $group || ! function_exists( 'posix_geteuid' ) || ! function_exists( 'posix_getegid' ) || ! function_exists( 'posix_getgroups' ) ) {
			return false;
		}
		return 0 === posix_geteuid() || posix_getegid() === $group || in_array( $group, (array) posix_getgroups(), true );
	}

	/**
	 * The rights to make a folder with, so that it is no more open than the one it stands for.
	 *
	 * @param array{int, int}|null $folder Rights and group of that folder, or null when unknown.
	 */
	public static function for_folder( ?array $folder ): int {
		return null === $folder ? 0755 : ( self::usual_folder() & $folder[0] ) | 0700;
	}

	/**
	 * Make new folders no more open than the ones they stand for, the outermost first. PHP can always work in them.
	 *
	 * @param string                $dir     Absolute folder of the file.
	 * @param int                   $made    How many StageBridge just made, from that one upwards.
	 * @param list<array{int, int}> $folders Rights and group each had, in the same order.
	 */
	public static function settle_folders( string $dir, int $made, array $folders ): void {
		for ( $level = min( $made, count( $folders ) ); $level > 0; --$level ) {
			$path   = $level > 1 ? dirname( $dir, $level - 1 ) : $dir;
			$folder = $folders[ $level - 1 ];
			$now    = self::of( $path );
			if ( null === $now ) {
				continue;
			}
			$mode = ( $now & $folder[0] ) | 0700;
			// Rights only the group has are for the group they were given to.
			if ( $mode !== $now || ( 0 !== ( ( $mode >> 3 ) & ~$mode & 0007 ) && self::group( $path ) !== $folder[1] ) ) {
				self::place( $path, '', $mode, $folder[1] );
			}
		}
	}

	/**
	 * Give a finished copy its rights before it takes its place.
	 *
	 * @param string                    $copy     Absolute finished copy.
	 * @param string                    $target   Absolute destination. A file there now keeps its rights.
	 * @param array{int, int|null}|null $original Rights and group of the original, used when nothing is at the destination.
	 * @throws \RuntimeException When the copy would be open to more people than the file it replaces.
	 */
	public static function settle_copy( string $copy, string $target, ?array $original ): void {
		$now = is_file( $target ) ? self::with_group( $target ) : null;
		if ( null === $now ) {
			if ( null === $original ) {
				self::give( $copy, self::usual() );
			} else {
				self::place( $copy, basename( $target ), self::for_copy( $original[0] ), $original[1] );
			}
			return;
		}
		// A new file can belong to another account than the one it replaces, and must stay readable for PHP itself.
		if ( ! self::place( $copy, basename( $target ), $now[0] | 0400, $now[1] ) ) {
			throw new \RuntimeException( 'The rights of a file could not be kept, so it was not replaced.' );
		}
	}

	/**
	 * Give a file or folder StageBridge made its rights and group.
	 *
	 * The web server often reads a site's files through their group. PHP can only give a file to a group it is in
	 * itself. Where it cannot, the file has PHP's own group, which all customers of a host may share, so that group
	 * gets no more than everybody else. Where nobody knows the group, as in a backup, the group keeps its rights. A
	 * kind of file every visitor gets anyway stays readable for the web server, and a folder can be passed through.
	 *
	 * @param string   $path  Absolute path StageBridge made.
	 * @param string   $name  File name it is for.
	 * @param int      $mode  Rights.
	 * @param int|null $group Group those rights were meant for, or null when unknown.
	 * @return bool Whether it is open to nobody the rights leave out.
	 */
	public static function place( string $path, string $name, int $mode, ?int $group ): bool {
		if ( 0 !== ( $mode & 0070 ) && ! self::give_group( $path, $group ) ) {
			if ( is_dir( $path ) ) {
				$mode |= ( $mode & 0010 ) >> 3;
			} elseif ( self::served( $name ) ) {
				$mode |= ( $mode & 0040 ) >> 3;
			}
			if ( null !== $group ) {
				$mode = ( $mode & 0707 ) | ( ( $mode & 0007 ) << 3 );
			}
		}
		return self::give( $path, $mode );
	}

	/**
	 * Keep the group of what a copy replaces.
	 *
	 * @param string   $path  Absolute path StageBridge made.
	 * @param int|null $group Group, or null when unknown.
	 * @return bool Whether it now has that group.
	 */
	private static function give_group( string $path, ?int $group ): bool {
		if ( null === $group ) {
			return false;
		}
		// Root never hands anything over: another account can swap a path under it.
		if ( self::group( $path ) !== $group && 0 !== @fileowner( $path ) && function_exists( 'lchgrp' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unknown owner is not root.
			@lchgrp( $path, $group ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Compared right after.
		}
		return self::group( $path ) === $group;
	}

	/**
	 * Group number of a path, or null when it cannot be read.
	 *
	 * @param string $path Absolute path.
	 */
	private static function group( string $path ): ?int {
		clearstatcache( true, $path );
		$group = @filegroup( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A path that went away has no group.
		return false === $group ? null : $group;
	}

	/**
	 * Drop a PHP file from the opcode cache, without touching its rights.
	 *
	 * @param string $file Absolute file, which may be gone.
	 */
	public static function forget_code( string $file ): void {
		if ( 1 !== preg_match( '/\.php$/i', $file ) ) {
			return;
		}
		if ( function_exists( 'wp_opcache_invalidate' ) ) {
			wp_opcache_invalidate( $file, true );
		} elseif ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $file, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A server that restricts the cache warns.
		}
	}
}
