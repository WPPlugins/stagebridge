<?php
/**
 * Writes that keep a value exactly as the other site stored it.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress and plugins change what is saved through filters: tags are balanced, entities replaced, a "yes"
 * becomes a 1. That is meant for what a person types. On a value copied from the other site it breaks
 * serialized settings and gives another value than the one reviewed.
 */
final class Unfiltered {

	/**
	 * Run work with every callback of some filters set aside.
	 *
	 * @template T
	 * @param string[]      $filters Filter names.
	 * @param callable(): T $work    Work.
	 * @return T
	 */
	public static function run( array $filters, callable $work ) {
		global $wp_filter;
		$aside = array();
		foreach ( $filters as $name ) {
			if ( isset( $wp_filter[ $name ] ) ) {
				$aside[ $name ] = $wp_filter[ $name ];
				unset( $wp_filter[ $name ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Put back below.
			}
		}
		try {
			return $work();
		} finally {
			foreach ( $aside as $name => $callbacks ) {
				$wp_filter[ $name ] = $callbacks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- As it was.
			}
		}
	}

	/**
	 * Run work with nothing changing the values of some post meta keys on their way to the database.
	 *
	 * @template T
	 * @param string[]      $keys      Meta keys.
	 * @param string        $post_type Post type.
	 * @param callable(): T $work      Work.
	 * @return T
	 */
	public static function post_meta( array $keys, string $post_type, callable $work ) {
		$filters = array();
		foreach ( $keys as $key ) {
			$filters[] = 'sanitize_post_meta_' . $key;
			$filters[] = 'sanitize_post_meta_' . $key . '_for_' . $post_type;
		}
		return self::run( $filters, $work );
	}
}
