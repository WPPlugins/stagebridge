<?php
/**
 * Per-person admin appearance.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

defined( 'ABSPATH' ) || exit;

/** Normalizes preferences before storing or rendering them. */
final class ColorScheme {

	/**
	 * User meta key of the preference.
	 */
	public const META = 'stagebridge_color_scheme';

	/**
	 * Allowlisted preference; damaged values follow the system.
	 *
	 * @param mixed $value Requested or stored preference.
	 */
	public static function sanitize( $value ): string {
		return in_array( $value, array( 'system', 'light', 'dark' ), true ) ? $value : 'system';
	}

	/**
	 * Wrapper class, without requiring WordPress in callers testing the policy.
	 *
	 * @param mixed $value Stored preference.
	 */
	public static function wrapper_class( $value ): string {
		return 'sb-scheme-' . self::sanitize( $value );
	}

	/** Current person's preference, never another user's. */
	public static function get(): string {
		return self::sanitize( get_user_meta( get_current_user_id(), self::META, true ) );
	}
}
