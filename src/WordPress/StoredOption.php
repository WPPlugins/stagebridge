<?php
/**
 * Options as stored, without the filters that change how they read.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\Answered;
use StageBridge\Database\SureOption;
use StageBridge\Kernel\AlreadyThere;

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
	 * Drop what WordPress remembers of an option when the database holds something else: a person may have saved it in
	 * another request since this one began, and a lasting object cache can keep an older value, or "no such option".
	 *
	 * @param string $name Option name.
	 * @return string|null The stored text, or null when the database answered that there is none.
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function read_again( string $name ): ?string {
		global $wpdb;
		$stored = SureOption::read( $wpdb, $wpdb->options, $name );
		$none   = wp_cache_get( 'notoptions', 'options' );
		// Some versions of WordPress ask this list first, whatever else they remember of the option.
		$wrong  = null !== $stored && is_array( $none ) && isset( $none[ $name ] );
		$all    = wp_cache_get( 'alloptions', 'options' );
		$loaded = is_array( $all ) && isset( $all[ $name ] );
		$kept   = $loaded ? $all[ $name ] : wp_cache_get( $name, 'options' );
		if ( false !== $kept && ( ! is_scalar( $kept ) || (string) $kept !== $stored ) ) {
			$wrong = true;
			if ( $loaded ) {
				wp_cache_delete( 'alloptions', 'options' );
			}
		}
		if ( $wrong ) {
			SureOption::forget( $name );
		}
		return $stored;
	}

	/**
	 * Whether the option exists.
	 *
	 * @param string $name Option name.
	 */
	public static function exists( string $name ): bool {
		return self::answered(
			$name,
			static function () use ( $name ): bool {
				$missing = new \stdClass();
				return self::get( $name, $missing ) !== $missing;
			}
		);
	}

	/**
	 * Whether an option exists, never "no" because the database did not answer. WordPress keeps that "no", with a
	 * lasting object cache for later requests too, so it is dropped here.
	 *
	 * @param string           $name   Option name.
	 * @param callable(): bool $exists Asks WordPress.
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function answered( string $name, callable $exists ): bool {
		try {
			return Answered::by( $exists );
		} catch ( \RuntimeException $e ) {
			SureOption::forget( $name );
			throw $e;
		}
	}

	/**
	 * Stop before an option is added that is there after all: WordPress would write over it. Its cache says "no" when
	 * a read before was not answered, also one of another plugin.
	 *
	 * @param string $name Option name.
	 * @throws AlreadyThere When the option is there.
	 */
	public static function sure_missing( string $name ): void {
		global $wpdb;
		if ( null !== SureOption::read( $wpdb, $wpdb->options, $name ) ) {
			SureOption::forget( $name );
			throw new AlreadyThere( 'WordPress said a setting is not there, and the database has it.' );
		}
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
		if ( $read ) {
			// Not a plugin's filter: live builds no object out of what staging stored.
			StagingValues::guard_options();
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
