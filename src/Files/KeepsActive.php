<?php
/**
 * Keeps a plugin or theme switched on while its folder is replaced.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a plugin or theme switched on while its folder is replaced.
 *
 * WordPress switches off each plugin whose file is missing when the Plugins screen is drawn, and changes to a default
 * theme when the theme's files are missing on the Themes screen or in the Customizer. A request that began right before
 * StageBridge moved a folder aside does not wait at SwitchRecovery's hook any more, so it would do that for a folder
 * that is back a moment later, for good and without a word.
 *
 * It holds only a missing plugin or theme that an open switch replaces and a plugin that is not missing any more, and only
 * against WordPress's own look for missing files. A person, an updater or a plugin that switches something off is obeyed as always.
 */
final class KeepsActive {

	/** Hook into WordPress. */
	public static function register(): void {
		add_filter( 'pre_update_option_active_plugins', array( self::class, 'plugins' ), PHP_INT_MAX, 2 );
		add_filter( 'validate_current_theme', array( self::class, 'theme' ), PHP_INT_MAX );
		add_action( 'load-plugins.php', array( self::class, 'settle' ), -PHP_INT_MAX );
	}

	/**
	 * Leave a plugin on that WordPress takes off the list because its folder was away for a moment.
	 *
	 * @param mixed $new_list Plugins that stay on.
	 * @param mixed $old_list Plugins that are on.
	 * @return mixed
	 */
	public static function plugins( $new_list, $old_list ) {
		if ( ! is_array( $new_list ) || ! is_array( $old_list ) ) {
			return $new_list;
		}
		$off = array_diff( $old_list, $new_list );
		if ( array() === $off || ! self::is_the_look_for_missing_files() ) {
			return $new_list;
		}
		self::settle();
		$open = SwitchRecovery::being_replaced();
		// One that is there with its header is not missing: WordPress looked, or listed the plugins, in the moment before.
		// The switch may be over by now, so this does not ask for one.
		// WordPress itself is asked again, so what it does not take for a plugin, such as a hidden file, goes off as always.
		wp_cache_delete( 'plugins', 'plugins' );
		$stay = array_filter(
			$off,
			static function ( $plugin ) use ( $open ): bool {
				return is_string( $plugin ) && 0 === validate_file( $plugin ) && ( in_array( 'plugins/' . explode( '/', $plugin )[0], $open, true ) || 0 === validate_plugin( $plugin ) );
			}
		);
		if ( array() === $stay ) {
			return $new_list;
		}
		$gone = array_diff( $off, $stay );
		if ( array() === $gone ) {
			return $old_list; // WordPress writes nothing then.
		}
		// Not the list this request remembers: a person or the job may have changed it during the wait.
		$now = maybe_unserialize( (string) self::option( 'active_plugins' ) );
		return array_values( array_diff( is_array( $now ) ? $now : $old_list, $gone ) );
	}

	/**
	 * Leave the theme on when its folder is only away for a moment.
	 *
	 * @param mixed $validate Whether WordPress looks for the theme's files itself.
	 * @return mixed False when an open switch replaces the theme, and it is back or still being replaced.
	 */
	public static function theme( $validate ) {
		$folders = array( 'themes/' . get_option( 'template' ), 'themes/' . get_option( 'stylesheet' ) );
		if ( ! $validate || array() === array_intersect( $folders, SwitchRecovery::being_replaced() ) ) {
			return $validate;
		}
		self::settle();
		// The job may have switched to another theme during the wait.
		$template   = (string) self::option( 'template' );
		$stylesheet = (string) self::option( 'stylesheet' );
		$open       = array_intersect( array( "themes/$template", "themes/$stylesheet" ), SwitchRecovery::being_replaced() );
		return array() === $open && ! self::theme_is_there( $template, $stylesheet );
	}

	/** Wait for a switch that is open now, and finish one whose request died. */
	public static function settle(): void {
		if ( array() !== SwitchRecovery::being_replaced() ) {
			// This request read the options before the switch began.
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			SwitchRecovery::recover_safely();
		}
		clearstatcache();
	}

	/**
	 * An option as the database has it now.
	 *
	 * @param string $name Option.
	 */
	private static function option( string $name ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The cached options are older than the switch.
	}

	/**
	 * Whether validate_active_plugins() itself makes this change, and not a plugin that answers to one. Asked only when a
	 * plugin leaves the list.
	 */
	private static function is_the_look_for_missing_files(): bool {
		$calls = array();
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $call ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- WordPress says nowhere else why it switches a plugin off.
			$calls[] = ( isset( $call['class'] ) ? $call['class'] . '::' : '' ) . $call['function'];
		}
		$write = array_search( 'update_option', $calls, true );
		return false !== $write && array( 'deactivate_plugins', 'validate_active_plugins' ) === array_slice( $calls, $write + 1, 2 );
	}

	/**
	 * Whether the files are there that validate_current_theme() asks for.
	 *
	 * @param string $template   Folder of the theme, or of the parent of a child theme.
	 * @param string $stylesheet Folder of the theme.
	 */
	private static function theme_is_there( string $template, string $stylesheet ): bool {
		$parent = get_theme_root( $template ) . '/' . $template;
		foreach ( array( '/templates/index.html', '/block-templates/index.html', '/index.php' ) as $index ) {
			if ( file_exists( $parent . $index ) ) {
				return file_exists( $parent . '/style.css' ) && file_exists( get_theme_root( $stylesheet ) . '/' . $stylesheet . '/style.css' );
			}
		}
		return false;
	}
}
