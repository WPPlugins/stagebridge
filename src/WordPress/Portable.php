<?php
/**
 * Portable value check.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Whether stored WordPress data can travel in a payload.
 */
final class Portable {

	/**
	 * Scalars, null and arrays of those, with valid UTF-8 strings.
	 *
	 * Objects in serialized meta or options cannot be fingerprinted the same
	 * way on two sites, so values holding them are left untouched.
	 *
	 * @param mixed $value Value.
	 */
	public static function is_portable( $value ): bool {
		if ( is_string( $value ) ) {
			return '' === $value || false !== preg_match( '//u', $value );
		}
		if ( null === $value || is_scalar( $value ) ) {
			return true;
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $key => $item ) {
			if ( ! self::is_portable( $key ) || ! self::is_portable( $item ) ) {
				return false;
			}
		}
		return true;
	}
}
