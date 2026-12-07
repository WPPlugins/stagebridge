<?php
/**
 * What this site's own WordPress knows about one installed plugin or theme.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Runs inside the staging site's own request (adapter runtime method
 * package_health), where its plugins and safety profile are loaded. Reads
 * only: it activates, includes and changes nothing. A plugin whose main
 * file stopped the request with a fatal error never gets here: the caller
 * sees HTTP 500.
 */
final class PackageHealth {

	/**
	 * Report one package.
	 *
	 * @param string $kind "plugin" or "theme".
	 * @param string $slug Folder name, already validated.
	 * @return array{exists: bool, name: string, version: string, active: bool, loaded: bool, paused: bool, error: string}
	 */
	public static function report( string $kind, string $slug ): array {
		return 'theme' === $kind ? self::theme( $slug ) : self::plugin( $slug );
	}

	/**
	 * Plugin.
	 *
	 * @param string $slug Folder name.
	 * @return array{exists: bool, name: string, version: string, active: bool, loaded: bool, paused: bool, error: string}
	 */
	private static function plugin( string $slug ): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		wp_cache_delete( 'plugins', 'plugins' );
		$report = self::blank();
		foreach ( get_plugins() as $file => $data ) {
			if ( dirname( $file ) !== $slug ) {
				continue;
			}
			$path   = wp_normalize_path( WP_PLUGIN_DIR . '/' . $file );
			$loaded = false;
			foreach ( get_included_files() as $included ) {
				if ( wp_normalize_path( $included ) === $path ) {
					$loaded = true;
					break;
				}
			}
			$active = is_plugin_active( $file );
			$paused = function_exists( 'wp_paused_plugins' ) && array_key_exists( $slug, wp_paused_plugins()->get_all() );

			$report['exists']  = true;
			$report['name']    = (string) $data['Name'];
			$report['version'] = (string) $data['Version'];
			$report['active']  = $active;
			$report['paused']  = $paused;
			$report['loaded']  = $active && $loaded && ! $paused;
			break;
		}
		return $report;
	}

	/**
	 * Theme.
	 *
	 * @param string $slug Folder name.
	 * @return array{exists: bool, name: string, version: string, active: bool, loaded: bool, paused: bool, error: string}
	 */
	private static function theme( string $slug ): array {
		$report = self::blank();
		wp_clean_themes_cache( false );
		$theme = new \WP_Theme( $slug, get_theme_root() );
		if ( ! $theme->exists() ) {
			return $report;
		}
		$errors = $theme->errors();

		$report['exists']  = true;
		$report['name']    = (string) $theme->get( 'Name' );
		$report['version'] = (string) $theme->get( 'Version' );
		$report['active']  = get_stylesheet() === $slug || get_template() === $slug;
		$report['paused']  = function_exists( 'wp_paused_themes' ) && array_key_exists( $slug, wp_paused_themes()->get_all() );
		$report['error']   = $errors instanceof \WP_Error ? $errors->get_error_message() : '';
		$report['loaded']  = '' === $report['error'] && ! $report['paused'];
		return $report;
	}

	/**
	 * A package that is not there.
	 *
	 * @return array{exists: bool, name: string, version: string, active: bool, loaded: bool, paused: bool, error: string}
	 */
	private static function blank(): array {
		return array(
			'exists'  => false,
			'name'    => '',
			'version' => '',
			'active'  => false,
			'loaded'  => false,
			'paused'  => false,
			'error'   => '',
		);
	}
}
