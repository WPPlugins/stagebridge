<?php
/**
 * StageBridge UUIDs.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and validates the UUIDs that identify portable resources and operations.
 *
 * Numeric WordPress IDs are local to one site. A resource keeps the same UUID
 * on every site it is synchronized to.
 */
final class Uuid {

	private const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

	/**
	 * A random version 4 UUID.
	 */
	public static function v4(): string {
		return self::format( random_bytes( 16 ), 4 );
	}

	/**
	 * A name based version 5 UUID.
	 *
	 * Used for operation IDs that must be the same on every retry, for example
	 * the ID of one job item derived from its job's operation ID.
	 *
	 * @param string $namespace_uuid Parent UUID.
	 * @param string $name           Name within the parent.
	 * @throws \InvalidArgumentException When the namespace is not a UUID.
	 */
	public static function derive( string $namespace_uuid, string $name ): string {
		if ( ! self::is_valid( $namespace_uuid ) ) {
			throw new \InvalidArgumentException( 'The namespace must be a lowercase UUID.' );
		}

		$namespace_bytes = (string) hex2bin( str_replace( '-', '', $namespace_uuid ) );

		return self::format( substr( sha1( $namespace_bytes . $name, true ), 0, 16 ), 5 );
	}

	/**
	 * Whether a value is a lowercase, hyphenated UUID.
	 *
	 * @param string $value Value to check.
	 */
	public static function is_valid( string $value ): bool {
		return 1 === preg_match( self::PATTERN, $value );
	}

	/**
	 * Set the version and variant bits, then format as hex.
	 *
	 * @param string $bytes   Sixteen bytes.
	 * @param int    $version UUID version.
	 */
	private static function format( string $bytes, int $version ): string {
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | ( $version << 4 ) );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );

		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}
}
