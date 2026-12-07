<?php
/**
 * Where staging was, remembered for the next time it is created.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * After staging is removed, Create staging opens with the same topology, subdomain address and
 * folder, subfolder name and database choice, so nobody types the absolute server path again.
 *
 * Only location data is stored: never a database name, user or password, nor a login. The option is
 * not autoloaded and uninstall deletes it.
 */
final class StagingLocation {

	public const OPTION = 'stagebridge_staging_location';

	/**
	 * Remember a staging site's location.
	 *
	 * @param StagingTarget $target Staging site that was removed.
	 */
	public static function remember( StagingTarget $target ): void {
		$subfolder = StagingRequest::SUBFOLDER === $target->topology();
		$values    = array(
			'topology' => $target->topology(),
			'database' => $target->database(),
			'slug'     => $subfolder ? basename( $target->root() ) : '',
			'url'      => $subfolder ? '' : self::without_userinfo( $target->url() ),
			'path'     => $subfolder ? '' : $target->root(),
		);
		update_option( self::OPTION, $values, false );
	}

	/**
	 * An address without a user name or password in it.
	 *
	 * @param string $url Address.
	 */
	public static function without_userinfo( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return '';
		}
		return ( isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '//' ) . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '' );
	}

	/**
	 * The remembered location, empty strings for what is unknown.
	 *
	 * @return array{topology: string, database: string, slug: string, url: string, path: string}
	 */
	public static function recall(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$clean  = array();
		foreach ( array( 'topology', 'database', 'slug', 'url', 'path' ) as $key ) {
			$clean[ $key ] = isset( $stored[ $key ] ) && is_string( $stored[ $key ] ) ? $stored[ $key ] : '';
		}
		if ( ! in_array( $clean['topology'], array( StagingRequest::SUBFOLDER, StagingRequest::SUBDOMAIN ), true ) ) {
			$clean['topology'] = '';
		}
		if ( ! in_array( $clean['database'], array( 'separate', 'prefix' ), true ) ) {
			$clean['database'] = '';
		}
		return $clean;
	}
}
