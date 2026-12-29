<?php
/**
 * Whether the protected storage folder is this site's.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage;

use StageBridge\Staging\Database\DbError;
use StageBridge\Staging\LiveEnvironment;
use StageBridge\Staging\OwnerMark;

defined( 'ABSPATH' ) || exit;

/**
 * Two sites can use one uploads folder, for example when a site was copied and the copy kept a full path in
 * its upload_path setting, or a link. stagebridge-private is in there, with the backups and Undo copies of
 * the first site, which the copy must never clean up or remove.
 *
 * A folder inside the site's own WordPress folder is its own. For one anywhere else the site that made it
 * leaves its mark there, owner.json. Whoever asks deletes nothing unless the answer is OWN.
 */
final class StorageOwner {

	public const OWN     = 'own';
	public const OTHER   = 'other';
	public const UNKNOWN = 'unknown';

	/**
	 * Name of the mark in the storage folder.
	 */
	public const FILE = 'owner.json';

	/**
	 * Begin of the name of a note that another site keeps files in the folder too.
	 */
	public const GUEST = 'guest-';

	/**
	 * Whose the folder is: OWN, OTHER, or UNKNOWN when nothing says so.
	 *
	 * A folder without a mark that nobody else can be seen to use gets this site's mark.
	 *
	 * @param string          $base     Storage folder.
	 * @param LiveEnvironment $live     Site that is running.
	 * @param \wpdb           $wpdb     Its database.
	 * @param callable|null   $may_mark Says whether this site may put the first mark into a folder that has none,
	 *                                 bool(). Null: never, as when StageBridge is being deleted.
	 */
	public static function state( string $base, LiveEnvironment $live, \wpdb $wpdb, ?callable $may_mark = null ): string {
		$real = realpath( $base );
		if ( false === $real || ! is_dir( $real ) ) {
			// Nothing there to lose. A folder behind a closed door reads the same, and cannot be changed either.
			return self::OWN;
		}
		$site = self::site_of( $real, $live );
		if ( $site === $live->root() ) {
			return self::OWN;
		}
		$mark = self::read( $real . '/' . self::FILE );
		if ( is_array( $mark ) ) {
			return OwnerMark::fits( $mark, $live ) ? self::OWN : self::OTHER;
		}
		$empty = false === $mark && self::left_empty( $real . '/' . self::FILE ) && ! self::has_guests( $real, $live );
		if ( ( false === $mark && ! $empty ) || '' !== $site || null === $may_mark || ! $may_mark() || ! self::only_here( $wpdb ) ) {
			return self::UNKNOWN;
		}
		return ( $empty ? self::fill_mark( $real, $live ) : self::put_mark( $base, self::FILE, $live ) ) ? self::OWN : self::UNKNOWN;
	}

	/**
	 * Leave a note in a folder that is another site's, so that deleting StageBridge there does not take the files this
	 * site keeps in it along.
	 *
	 * @param string          $base Storage folder.
	 * @param LiveEnvironment $live Site that is running.
	 */
	public static function sign_guest( string $base, LiveEnvironment $live ): void {
		$real = realpath( $base );
		if ( false === $real || ! is_dir( $real ) ) {
			return;
		}
		$site = self::site_of( $real, $live );
		if ( $site === $live->root() ) {
			return;
		}
		$owner = self::read( $real . '/' . self::FILE );
		if ( '' === $site && null === $owner ) {
			// Nobody owns it yet, and nobody deletes it.
			return;
		}
		if ( OwnerMark::fits( $owner, $live ) ) {
			return;
		}
		foreach ( self::guests( $real ) ?? array() as $file ) {
			if ( OwnerMark::fits( self::read( $file ), $live ) ) {
				return;
			}
		}
		self::put_mark( $base, self::GUEST . bin2hex( random_bytes( 16 ) ) . '.json', $live );
	}

	/**
	 * Whether another site left a note that it keeps files in the folder. A note that cannot be read counts,
	 * and so does a folder that cannot be listed.
	 *
	 * @param string          $base Storage folder.
	 * @param LiveEnvironment $live Site that is running.
	 */
	public static function has_guests( string $base, LiveEnvironment $live ): bool {
		$notes = self::guests( $base );
		if ( null === $notes ) {
			return true;
		}
		foreach ( $notes as $file ) {
			if ( ! OwnerMark::fits( self::read( $file ), $live ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Take this site's own notes away, when StageBridge is deleted on it. The files stay, the folder is another site's.
	 *
	 * @param string          $base Storage folder.
	 * @param LiveEnvironment $live Site that is running.
	 */
	public static function forget_guest( string $base, LiveEnvironment $live ): void {
		foreach ( self::guests( $base ) ?? array() as $file ) {
			if ( ! is_link( $file ) && OwnerMark::fits( self::read( $file ), $live ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Notes of other sites in the folder. Null when the folder cannot be listed.
	 *
	 * @param string $base Storage folder.
	 * @return string[]|null
	 */
	private static function guests( string $base ): ?array {
		// Not glob(): a folder name may hold its special characters.
		$names = is_dir( $base ) ? @scandir( $base ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A folder that cannot be read has no answer.
		if ( false === $names ) {
			return null;
		}
		$found = array();
		foreach ( $names as $name ) {
			if ( 0 === strpos( $name, self::GUEST ) ) {
				$found[] = $base . '/' . $name;
			}
		}
		return $found;
	}

	/**
	 * The mark in a file: null when there is no file, false when it is no mark.
	 *
	 * @param string $file File.
	 * @return array<string, string>|false|null
	 */
	private static function read( string $file ) {
		if ( ! file_exists( $file ) && ! is_link( $file ) ) {
			return null;
		}
		$mark = is_file( $file ) && ! is_link( $file ) ? json_decode( (string) @file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- StageBridge's own small file; one that cannot be read is no answer.
		return OwnerMark::is_mark( $mark ) ? $mark : false;
	}

	/**
	 * Write this site's mark to a new file.
	 *
	 * @param string          $base Storage folder.
	 * @param string          $name File name.
	 * @param LiveEnvironment $live Site that is running.
	 */
	private static function put_mark( string $base, string $name, LiveEnvironment $live ): bool {
		// Made only when it is not there yet: of two sites that come at once, the second reads the first one's mark.
		$handle = @fopen( $base . '/' . $name, 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Creates it only when missing.
		if ( false === $handle ) {
			return false;
		}
		$whole = self::write_whole( $handle, self::text( $live ) );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close it.
		if ( ! $whole || ! is_array( self::read( $base . '/' . $name ) ) ) {
			// The disk is full. Half a mark would say for good that the folder may be another site's.
			wp_delete_file( $base . '/' . $name );
			return false;
		}
		ProtectedStorage::folder_in( dirname( $base ) )->seal( $base . '/' . $name );
		return true;
	}

	/**
	 * Whether an owner's mark is a file a full disk left empty, as 2.3.1 did. It says as little as no mark. One that
	 * was made just now may be another site's that is writing it.
	 *
	 * @param string $file File.
	 */
	private static function left_empty( string $file ): bool {
		clearstatcache( true, $file );
		$stat = is_link( $file ) || ! is_file( $file ) ? false : @lstat( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A file that went away in between is no answer.
		return is_array( $stat ) && 0 === $stat['size'] && 1 === $stat['nlink'] && $stat['mtime'] < time() - HOUR_IN_SECONDS;
	}

	/**
	 * Write this site's mark into the empty file. Of two sites that come at once only one holds the file, and the
	 * second finds the first one's mark in it.
	 *
	 * @param string          $base Storage folder.
	 * @param LiveEnvironment $live Site that is running.
	 */
	private static function fill_mark( string $base, LiveEnvironment $live ): bool {
		$file   = $base . '/' . self::FILE;
		$handle = @fopen( $file, 'r+' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- StageBridge's own small file.
		if ( false === $handle ) {
			return false;
		}
		$whole = false;
		if ( flock( $handle, LOCK_EX | LOCK_NB ) ) {
			$stat = fstat( $handle );
			if ( is_array( $stat ) && 0 === $stat['size'] ) {
				$whole = self::write_whole( $handle, self::text( $live ) );
				if ( ! $whole ) {
					ftruncate( $handle, 0 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_ftruncate -- Empty again, as it was found.
				}
			}
			flock( $handle, LOCK_UN );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close it.
		if ( $whole ) {
			ProtectedStorage::folder_in( dirname( $base ) )->seal( $file );
		}
		return $whole && OwnerMark::fits( self::read( $file ), $live );
	}

	/**
	 * This site's mark as it is stored.
	 *
	 * @param LiveEnvironment $live Site that is running.
	 */
	private static function text( LiveEnvironment $live ): string {
		return (string) wp_json_encode( OwnerMark::of( $live, bin2hex( random_bytes( 16 ) ) ) );
	}

	/**
	 * Write a text and tell whether all of it was written, which a full disk does not do.
	 *
	 * @param resource $handle Open file.
	 * @param string   $text   Text.
	 */
	private static function write_whole( $handle, string $text ): bool {
		return strlen( $text ) === @fwrite( $handle, $text ) && fflush( $handle ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Hashes only. A full disk is an answer.
	}

	/**
	 * Whether something says that the folder is another site's: that site's mark, or its place in that site.
	 *
	 * For reading, which changes nothing. So a folder that says nothing is not another's: a site that moved must
	 * find its own files. Never searches the database server and never leaves a mark.
	 *
	 * @param string          $base Storage folder.
	 * @param LiveEnvironment $live Site that is running.
	 */
	public static function of_another( string $base, LiveEnvironment $live ): bool {
		$real = realpath( $base );
		if ( false === $real || ! is_dir( $real ) ) {
			return false;
		}
		$site = self::site_of( $real, $live );
		if ( $site === $live->root() ) {
			return false;
		}
		$file = $real . '/' . self::FILE;
		$mark = is_file( $file ) && ! is_link( $file ) ? json_decode( (string) @file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- StageBridge's own small file; one that cannot be read says nothing.
		return OwnerMark::is_mark( $mark ) ? ! OwnerMark::fits( $mark, $live ) : '' !== $site;
	}

	/**
	 * What a person reads when the folder is not known to be this site's.
	 *
	 * @param string $base Storage folder.
	 */
	public static function message( string $base ): string {
		/* translators: %s: folder. */
		return sprintf( __( 'StageBridge keeps its private files in %s. That folder is outside this site, and another site may use it too. So StageBridge does not clean up or remove anything there, also not when you delete the plugin.', 'stagebridge' ), $base );
	}

	/**
	 * Root of the WordPress site a folder belongs to by its place, or empty when no site is around it.
	 *
	 * The nearest WordPress folder above it counts, so a site inside another site's folder is told apart. Some
	 * sites keep WordPress in a folder of its own, beside the content folder: there the folder that holds both is
	 * the site's.
	 *
	 * @param string          $real Real path of the storage folder.
	 * @param LiveEnvironment $live Site that is running.
	 */
	private static function site_of( string $real, LiveEnvironment $live ): string {
		$root    = $live->root();
		$content = $live->content_dir();
		$beside  = 0 === strpos( $real, $content . '/' ) && 0 === strpos( $root, dirname( $content ) . '/' ) ? dirname( $content ) : '';
		$dir     = $real;
		while ( dirname( $dir ) !== $dir ) {
			$dir = dirname( $dir );
			if ( $dir === $root ) {
				return $root;
			}
			if ( @is_file( $dir . '/wp-load.php' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A folder outside open_basedir has nothing to say.
				return $dir;
			}
			if ( $dir === $beside ) {
				return $root;
			}
		}
		return '';
	}

	/**
	 * Whether no other site can be seen that has this site's storage secret, as a copy does.
	 *
	 * Looks in every database this site's account can read. Staging sites get a secret of their own.
	 *
	 * @param \wpdb $wpdb Database.
	 */
	private static function only_here( \wpdb $wpdb ): bool {
		$secret = get_option( ProtectedStorage::SECRET_OPTION );
		if ( ! is_string( $secret ) || '' === $secret ) {
			return false;
		}
		$suffix = 'stagebridge_pairs';
		$tables = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_SCHEMA AS s, TABLE_NAME AS t, DATABASE() AS d FROM information_schema.TABLES WHERE TABLE_NAME LIKE %s', '%' . $wpdb->esc_like( $suffix ) ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks for copies of this site.
		if ( ! is_array( $tables ) || '' !== DbError::of( $wpdb ) ) {
			return false;
		}
		foreach ( $tables as list( $database, $table, $here ) ) {
			$options = substr( (string) $table, 0, -strlen( $suffix ) ) . 'options';
			if ( $database === $here && strtolower( $options ) === strtolower( $wpdb->options ) ) {
				continue;
			}
			$hidden = $wpdb->suppress_errors( true );
			$found  = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i.%i WHERE option_name = %s', $database, $options, ProtectedStorage::SECRET_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Another site's own state.
			$failed = null === $found ? DbError::code( $wpdb ) : 0;
			$wpdb->suppress_errors( $hidden );
			// Tables of StageBridge alone, with no site around them any more (1146), are no copy.
			if ( 0 !== $failed && 1146 !== $failed ) {
				return false;
			}
			if ( is_string( $found ) && hash_equals( $secret, $found ) ) {
				return false;
			}
		}
		return true;
	}
}
