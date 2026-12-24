<?php
/**
 * Which live site made something.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Staging\Database\DatabaseHost;

defined( 'ABSPATH' ) || exit;

/**
 * Three hashes of the live site that made a staging site: its database, its address and its folder.
 *
 * A copy of a live site brings every row and file of StageBridge along, so nothing stored can tell the
 * two apart by itself. Where the running site is does. The values are kept as hashes, because a tool that
 * copies a site replaces the address and the folder path in everything it copies, and cannot replace them
 * in a hash.
 *
 * Two of the three must fit. A site that gets a new address, folder or database is still the same site. A
 * copy fits none of them: it has another address and another folder, and another database or table prefix.
 */
final class OwnerMark {

	/**
	 * Names of the hashes.
	 */
	private const PARTS = array( 'database', 'address', 'folder' );

	/**
	 * Mark of a live site.
	 *
	 * @param LiveEnvironment $live Live site.
	 * @param string          $salt Salt, the same for everything that belongs to one site.
	 * @return array<string, string>
	 */
	public static function of( LiveEnvironment $live, string $salt ): array {
		$values = array(
			'database' => DatabaseHost::name( $live->db_host() ) . "\n" . strtolower( $live->db_name() ) . "\n" . $live->table_prefix(),
			'address'  => self::address( $live->home() ),
			'folder'   => $live->root(),
		);
		$mark   = array( 'salt' => $salt );
		foreach ( self::PARTS as $part ) {
			$mark[ $part ] = hash( 'sha256', $salt . "\n" . $part . "\n" . $values[ $part ] );
		}
		return $mark;
	}

	/**
	 * Whether a stored value is a whole mark.
	 *
	 * @param mixed $mark Stored value.
	 * @phpstan-assert-if-true array{salt: string, database: string, address: string, folder: string} $mark
	 */
	public static function is_mark( $mark ): bool {
		if ( ! is_array( $mark ) || ! isset( $mark['salt'] ) || ! is_string( $mark['salt'] ) ) {
			return false;
		}
		foreach ( self::PARTS as $part ) {
			if ( ! isset( $mark[ $part ] ) || ! is_string( $mark[ $part ] ) || 64 !== strlen( $mark[ $part ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the live site that is running made what carries this mark.
	 *
	 * @param mixed           $mark    Stored mark.
	 * @param LiveEnvironment $live    Live site.
	 * @param string          $db_host Database server of the staging site, empty when that says nothing.
	 */
	public static function fits( $mark, LiveEnvironment $live, string $db_host = '' ): bool {
		if ( ! self::is_mark( $mark ) ) {
			return false;
		}
		$now = self::of( $live, $mark['salt'] );
		$fit = array();
		foreach ( self::PARTS as $part ) {
			$fit[ $part ] = hash_equals( $mark[ $part ], $now[ $part ] );
		}
		if ( ! $fit['address'] && '' !== $db_host && ! DatabaseHost::same( $db_host, $live->db_host() ) ) {
			// A copy on another server can have the same folder and the same names in a database of its own. It
			// reaches the first site's staging only through a database that both servers use.
			return false;
		}
		return count( array_filter( $fit ) ) >= 2;
	}

	/**
	 * Whether two marks were made by one site at the same place.
	 *
	 * @param mixed $one   Stored mark.
	 * @param mixed $other Stored mark.
	 */
	public static function same( $one, $other ): bool {
		return self::is_mark( $one ) && self::is_mark( $other ) && $one === $other;
	}

	/**
	 * An address without what changes when a site gets HTTPS or drops www.
	 *
	 * @param string $url Address.
	 */
	public static function address( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return strtolower( rtrim( $url, '/' ) );
		}
		$host = (string) preg_replace( '/^www\./', '', strtolower( $parts['host'] ) );
		$port = isset( $parts['port'] ) && ! in_array( $parts['port'], array( 80, 443 ), true ) ? ':' . $parts['port'] : '';
		return $host . $port . rtrim( $parts['path'] ?? '', '/' );
	}
}
