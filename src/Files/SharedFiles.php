<?php
/**
 * Keeps a file two entries of the media library name when one of them is deleted.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress gives every upload a file name of its own, so it deletes the files of an entry without a look at the others.
 * A pull or push can bring a second entry for the same file: the picture was deleted on the other site and uploaded
 * again under the same name. The old entry is deleted later, by a person or by WordPress emptying its trash, and the new
 * one would lose its picture.
 *
 * It asks at the moment the files are deleted, so nothing has to be written down and a pair from long ago counts as well.
 * Only files deleted together with an entry are looked at. The last entry that names a file takes it along.
 */
final class SharedFiles {

	/**
	 * Entries being deleted: the files each one names, whether its row is gone, and what the library said about its files.
	 *
	 * @var array<int, array{files: list<string>, gone: bool, kept: array<string, bool>}>
	 */
	private static $entries = array();

	/**
	 * Hook in. In every request, WP-Cron included, because WordPress empties its trash there.
	 */
	public static function watch(): void {
		add_action( 'delete_attachment', array( self::class, 'begin' ), PHP_INT_MIN );
		add_action( 'deleted_post', array( self::class, 'gone' ), PHP_INT_MAX );
		add_action( 'clean_post_cache', array( self::class, 'over' ) );
		add_filter( 'wp_delete_file', array( self::class, 'keep' ), PHP_INT_MAX );
	}

	/**
	 * An entry is about to be deleted: note the files it names while its records are there.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function begin( $id ): void {
		$id = (int) $id;
		// The newest goes last: a plugin can delete another entry while this one is being deleted.
		unset( self::$entries[ $id ] );
		self::$entries[ $id ] = array(
			'files' => LibraryFiles::named_by( $id, (string) wp_get_upload_dir()['basedir'] ),
			'gone'  => false,
			'kept'  => array(),
		);
	}

	/**
	 * Its row is gone, WordPress deletes the files next. Last on this hook, and what was asked before is asked again:
	 * another plugin may have deleted the other entry by now.
	 *
	 * @param int $id Post ID.
	 */
	public static function gone( $id ): void {
		if ( isset( self::$entries[ (int) $id ] ) ) {
			self::$entries[ (int) $id ]['gone'] = true;
			self::$entries[ (int) $id ]['kept'] = array();
		}
	}

	/**
	 * WordPress clears the cache of the entry right after its files. Another plugin may do so before that, which counts
	 * for nothing.
	 *
	 * @param int $id Post ID.
	 */
	public static function over( $id ): void {
		if ( isset( self::$entries[ (int) $id ] ) && self::$entries[ (int) $id ]['gone'] ) {
			unset( self::$entries[ (int) $id ] );
		}
	}

	/**
	 * Leave a file alone that another entry of the media library names.
	 *
	 * @param mixed $file Path WordPress is about to delete.
	 * @return mixed The path, or an empty one to keep the file.
	 */
	public static function keep( $file ) {
		if ( array() === self::$entries || ! is_string( $file ) || '' === $file ) {
			return $file;
		}
		$base = (string) wp_get_upload_dir()['basedir'];
		$path = LibraryFiles::portable( $file, $base );
		$id   = '' === $path ? 0 : self::entry_of( $path );
		if ( 0 === $id ) {
			return $file;
		}
		if ( ! isset( self::$entries[ $id ]['kept'][ $path ] ) ) {
			self::ask( $id, $base );
		}
		return self::$entries[ $id ]['kept'][ $path ] ? '' : $file;
	}

	/**
	 * The entry being deleted that names a file, the newest one.
	 *
	 * @param string $path Portable path.
	 */
	private static function entry_of( string $path ): int {
		$found = 0;
		foreach ( self::$entries as $id => $entry ) {
			if ( in_array( $path, $entry['files'], true ) ) {
				$found = $id;
			}
		}
		return $found;
	}

	/**
	 * Ask the media library about all files of an entry at once. Without an answer they stay.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $base Uploads folder.
	 */
	private static function ask( int $id, string $base ): void {
		global $wpdb;
		$files = self::$entries[ $id ]['files'];
		try {
			$owners = LibraryFiles::owners( $wpdb, $files, $base, true, true, 0.0, true );
			foreach ( $files as $path ) {
				self::$entries[ $id ]['kept'][ $path ] = array() !== array_diff( $owners[ $path ] ?? array(), array( $id ) );
			}
		} catch ( \RuntimeException $e ) {
			self::$entries[ $id ]['kept'] = array_fill_keys( $files, true );
			\StageBridge\DebugLog::write( 'The files of a deleted media library entry stay, because it is not known whether another one uses them.' );
		}
	}
}
