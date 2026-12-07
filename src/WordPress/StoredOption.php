<?php
/**
 * Options as stored, without the filters that change how they read.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes an option as the database holds it.
 *
 * Plugins filter how some options read: Polylang shows the current language's
 * translation of page_on_front, page_for_posts and default_category, and
 * WordPress itself works gmt_offset out from timezone_string. A filtered view
 * depends on the request (WP-Cron, a REST request from Home, an admin screen
 * with a language chosen) and on what a plugin keeps in memory, so inside the
 * staging scope it may even show live's values. StageBridge compares and
 * copies the stored value instead, the same in every request.
 *
 * WordPress's own option functions still do the work (cache, autoload,
 * serialization), and every update action still fires, so plugins that
 * follow changes to an option keep working. Only the filters that change the
 * value read are set aside for the length of one call: pre_option_{name},
 * default_option_{name} and option_{name}, and for a read also the pre_option
 * filter every option passes through. A write keeps pre_option in place, so
 * what the update actions read (Polylang flushes rewrite rules after
 * page_on_front changes) reads as usual. A filter a callback adds to one of
 * them during that call is kept.
 */
final class StoredOption {

	/**
	 * Stored value, or $missing when the option does not exist.
	 *
	 * @param string $name    Option name.
	 * @param mixed  $missing Value returned for a missing option.
	 * @return mixed
	 */
	public static function get( string $name, $missing = false ) {
		return self::unfiltered(
			$name,
			static function () use ( $name, $missing ) {
				return get_option( $name, $missing );
			},
			true
		);
	}

	/**
	 * Whether the option exists.
	 *
	 * @param string $name Option name.
	 */
	public static function exists( string $name ): bool {
		$missing = new \stdClass();
		return self::get( $name, $missing ) !== $missing;
	}

	/**
	 * Store a value, creating the option when missing. WordPress compares with the stored value, not a filtered one.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 */
	public static function update( string $name, $value ): bool {
		return self::unfiltered(
			$name,
			static function () use ( $name, $value ): bool {
				return update_option( $name, $value );
			}
		);
	}

	/**
	 * Add a missing option, autoloaded as WordPress does by default.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 */
	public static function add( string $name, $value ): bool {
		return self::unfiltered(
			$name,
			static function () use ( $name, $value ): bool {
				return add_option( $name, $value );
			}
		);
	}

	/**
	 * Run a callback with the read filters of one option set aside.
	 *
	 * @template T
	 * @param string        $name     Option name.
	 * @param callable(): T $callback Callback.
	 * @param bool          $read     Whether the call only reads: then the pre_option filter of every option is set aside too.
	 * @return T
	 */
	private static function unfiltered( string $name, callable $callback, bool $read = false ) {
		global $wp_filter;
		$saved = array();
		$hooks = array( 'pre_option_' . $name, 'default_option_' . $name, 'option_' . $name );
		if ( $read ) {
			$hooks[] = 'pre_option';
		}
		foreach ( $hooks as $hook ) {
			if ( isset( $wp_filter[ $hook ] ) && $wp_filter[ $hook ] instanceof \WP_Hook ) {
				$saved[ $hook ] = $wp_filter[ $hook ];
				unset( $wp_filter[ $hook ] );
			}
		}
		try {
			return $callback();
		} finally {
			foreach ( $saved as $hook => $filters ) {
				$added = $wp_filter[ $hook ] ?? null;
				if ( $added instanceof \WP_Hook ) {
					foreach ( $added->callbacks as $priority => $callbacks ) {
						foreach ( $callbacks as $added_callback ) {
							$filters->add_filter( $hook, $added_callback['function'], (int) $priority, (int) $added_callback['accepted_args'] );
						}
					}
				}
				$wp_filter[ $hook ] = $filters; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts back the filters set aside above.
			}
		}
	}
}
