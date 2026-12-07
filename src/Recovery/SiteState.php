<?php
/**
 * Versions and activation state of the local site.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

defined( 'ABSPATH' ) || exit;

/**
 * What a restore point records about the site besides its data: WordPress,
 * PHP and database versions, plugin and theme versions, and which plugins and
 * theme are active (section 19.2).
 *
 * Activation state is read straight from the site's options table, so it is
 * the state of the tables the restore point holds. It is only ever reported:
 * StageBridge never activates or deactivates anything.
 */
final class SiteState {

	/**
	 * Versions of WordPress, PHP, the database schema, MySQL, plugins and themes.
	 *
	 * @param LocalDatabase $database Site tables.
	 * @return array<string, mixed>
	 */
	public static function versions( LocalDatabase $database ): array {
		global $wp_version, $wpdb;

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = array();
		foreach ( get_plugins() as $file => $data ) {
			$plugins[ (string) $file ] = (string) ( $data['Version'] ?? '' );
		}
		$themes = array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$themes[ (string) $stylesheet ] = (string) $theme->get( 'Version' );
		}

		return array(
			'wordpress'   => (string) $wp_version,
			'php'         => PHP_VERSION,
			'db_version'  => (string) $database->option( 'db_version' ),
			'mysql'       => (string) $wpdb->db_version(),
			'stagebridge' => defined( 'STAGEBRIDGE_VERSION' ) ? (string) STAGEBRIDGE_VERSION : '',
			'plugins'     => $plugins,
			'themes'      => $themes,
		);
	}

	/**
	 * Active plugins and theme, as stored in the options table.
	 *
	 * @param LocalDatabase $database Site tables.
	 * @return array{active_plugins: list<string>, template: string, stylesheet: string}
	 */
	public static function activation( LocalDatabase $database ): array {
		$plugins = maybe_unserialize( (string) $database->option( 'active_plugins' ) );
		return array(
			'active_plugins' => is_array( $plugins ) ? array_values( array_map( 'strval', $plugins ) ) : array(),
			'template'       => (string) $database->option( 'template' ),
			'stylesheet'     => (string) $database->option( 'stylesheet' ),
		);
	}
}
