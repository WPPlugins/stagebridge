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
		$file = $real . '/' . self::FILE;
		if ( file_exists( $file ) || is_link( $file ) ) {
			$mark = is_file( $file ) && ! is_link( $file ) ? json_decode( (string) @file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- StageBridge's own small file; one that cannot be read is no answer.
			if ( ! OwnerMark::is_mark( $mark ) ) {
				return self::UNKNOWN;
			}
			return OwnerMark::fits( $mark, $live ) ? self::OWN : self::OTHER;
		}
		if ( '' !== $site || null === $may_mark || ! $may_mark() || ! self::only_here( $wpdb ) ) {
			return self::UNKNOWN;
		}
		$json = wp_json_encode( OwnerMark::of( $live, bin2hex( random_bytes( 16 ) ) ) );
		// Made only when it is not there yet: of two sites that come at once, the second reads the first one's mark.
		$handle = @fopen( $file, 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Creates it only when missing.
		if ( false === $handle ) {
			return self::UNKNOWN;
		}
		fwrite( $handle, (string) $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Hashes only.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close it.
		ProtectedStorage::folder_in( dirname( $base ) )->seal( $base . '/' . self::FILE );
		return self::OWN;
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
