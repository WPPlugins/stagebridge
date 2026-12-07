<?php
/**
 * Pinned Astra page and post layout.
 *
 * @package StageBridge
 */

namespace StageBridge\Astra;

defined( 'ABSPATH' ) || exit;

/** Scalar editor controls and their vocabularies, read from Astra 4.14.0; never a prefix claim. */
final class Manifest {
	/** Astra release the vocabularies were read from. Information only: any version is admitted. */
	public const TESTED_VERSION = '4.14.0';
	/** Astra's storage from before 4.2 and its migration flag; both stay local. */
	public const LEGACY_LAYOUT = 'site-content-layout';
	public const MIGRATED_FLAG = 'astra-migrate-meta-layouts';
	/** Fields Astra ignores on a page whose legacy storage it has not migrated yet. */
	public const CONTAINER_FIELDS = array( 'ast-site-content-layout', 'site-content-style', 'site-sidebar-style' );
	/** Owned keys, without translating labels: checked on every metadata write. */
	private const KEYS = array( 'site-sidebar-layout', 'ast-site-content-layout', 'site-content-style', 'site-sidebar-style', 'site-post-title', 'theme-transparent-header-meta', 'ast-featured-img', 'ast-main-header-display', 'ast-hfb-above-header-display', 'ast-hfb-below-header-display', 'ast-hfb-mobile-header-display', 'footer-sml-layout' );
	/**
	 * Astra's default of each layout field: the value the block editor writes for a control nobody
	 * touched. Read from Astra 4.14.0: Astra_Meta_Boxes::post_meta_options() gives "default" to
	 * the sidebar layout, container layout, container style and sidebar style, and nothing to the
	 * others; register_meta_settings() registers each key with that default, or "" when there is
	 * none (inc/metabox/class-astra-meta-boxes.php). theme-transparent-header-meta is registered
	 * without one, so the REST API and the editor give "" for it too.
	 */
	public const DEFAULTS = array(
		'site-sidebar-layout'           => 'default',
		'ast-site-content-layout'       => 'default',
		'site-content-style'            => 'default',
		'site-sidebar-style'            => 'default',
		'site-post-title'               => '',
		'theme-transparent-header-meta' => '',
		'ast-featured-img'              => '',
		'ast-main-header-display'       => '',
		'ast-hfb-above-header-display'  => '',
		'ast-hfb-below-header-display'  => '',
		'ast-hfb-mobile-header-display' => '',
		'footer-sml-layout'             => '',
	);
	/**
	 * Values Astra reads as "not set on this page", like no metadata at all: "" and "default".
	 * astra_get_option_meta() (inc/core/common-functions.php) falls back to the Customizer when the
	 * page value is empty() or "default"; the visibility fields are only acted on when "disabled"
	 * (for example astra_get_option_meta( 'ast-featured-img' ) in inc/blog/blog.php and the
	 * get_post_meta() checks in inc/compatibility). Only these two strings; any other value
	 * stays a value. (WordPress stores false and null as "", so they are "" here.)
	 */
	private const UNSET_VALUES = array( '', 'default' );
	/** Owned keys in manifest order, without translating labels.
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		return self::KEYS;
	}
	/** Whether a stored value of a layout field means the same as no value (Daniel, 2026-11-02):
	 * Astra's default for the field (DEFAULTS), or another value Astra reads as unset (UNSET_VALUES).
	 * Compared, recorded and listed as an absent field.
	 *
	 * @param string $key Field.
	 * @param mixed  $value Stored value.
	 */
	public static function is_unset( string $key, $value ): bool {
		return self::owns( $key ) && is_string( $value ) && ( in_array( $value, self::UNSET_VALUES, true ) || self::DEFAULTS[ $key ] === $value );
	}
	/** Whether a metadata key is a layout field.
	 *
	 * @param string $key Metadata key.
	 */
	public static function owns( string $key ): bool {
		return in_array( $key, self::KEYS, true );
	}
	/** Readable field names.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'site-sidebar-layout'           => __( 'Sidebar layout', 'stagebridge' ),
			'ast-site-content-layout'       => __( 'Container layout', 'stagebridge' ),
			'site-content-style'            => __( 'Container style', 'stagebridge' ),
			'site-sidebar-style'            => __( 'Sidebar style', 'stagebridge' ),
			'site-post-title'               => __( 'Page title visibility', 'stagebridge' ),
			'theme-transparent-header-meta' => __( 'Transparent header', 'stagebridge' ),
			'ast-featured-img'              => __( 'Featured image visibility', 'stagebridge' ),
			'ast-main-header-display'       => __( 'Primary header visibility', 'stagebridge' ),
			'ast-hfb-above-header-display'  => __( 'Above header visibility', 'stagebridge' ),
			'ast-hfb-below-header-display'  => __( 'Below header visibility', 'stagebridge' ),
			'ast-hfb-mobile-header-display' => __( 'Mobile header visibility', 'stagebridge' ),
			'footer-sml-layout'             => __( 'Footer bar visibility', 'stagebridge' ),
		);
	}
	/** Validate stored selections without coercing numbers or structured extensions.
	 *
	 * @param string $key Field.
	 * @param mixed  $value Stored value.
	 */
	public static function valid( string $key, $value ): bool {
		$choices = array(
			'site-sidebar-layout'           => array( 'left-sidebar', 'right-sidebar', 'no-sidebar' ),
			'ast-site-content-layout'       => array( 'normal-width-container', 'narrow-width-container', 'full-width-container' ),
			'site-content-style'            => array( 'boxed', 'unboxed' ),
			'site-sidebar-style'            => array( 'boxed', 'unboxed' ),
			'theme-transparent-header-meta' => array( 'enabled', 'disabled' ),
		);
		return self::owns( $key ) && is_string( $value ) && in_array( $value, array_merge( array( '', 'default' ), $choices[ $key ] ?? array( 'disabled' ) ), true );
	}
	/** Human-readable scalar values, never arbitrary extension content.
	 *
	 * @param mixed $value Scalar selection.
	 */
	public static function display( $value ): string {
		$labels = array(
			''                       => __( 'Empty', 'stagebridge' ),
			'default'                => __( 'Customizer setting', 'stagebridge' ),
			'no-sidebar'             => __( 'No sidebar', 'stagebridge' ),
			'left-sidebar'           => __( 'Left sidebar', 'stagebridge' ),
			'right-sidebar'          => __( 'Right sidebar', 'stagebridge' ),
			'normal-width-container' => __( 'Normal width', 'stagebridge' ),
			'narrow-width-container' => __( 'Narrow width', 'stagebridge' ),
			'full-width-container'   => __( 'Full width', 'stagebridge' ),
			'boxed'                  => __( 'Boxed', 'stagebridge' ),
			'unboxed'                => __( 'Unboxed', 'stagebridge' ),
			'enabled'                => __( 'Enabled', 'stagebridge' ),
			'disabled'               => __( 'Disabled', 'stagebridge' ),
		);
		return is_string( $value ) && isset( $labels[ $value ] ) ? $labels[ $value ] : __( 'Unsupported value', 'stagebridge' );
	}

	/** Whether a recorded version is a release before Astra 4.2, which added the container layout,
	 * container style and sidebar style settings (changelog 4.2.0). Pre-releases of 4.2 count as 4.2.
	 *
	 * @param string $version Checked version, '' when unknown.
	 */
	public static function before_containers( string $version ): bool {
		if ( 1 !== preg_match( '/^(\d+)\.(\d+)/', $version, $parts ) ) {
			return false;
		}
		return (int) $parts[1] < 4 || ( 4 === (int) $parts[1] && (int) $parts[2] < 2 );
	}

	/** Astra's version as it recorded it in this site's database, or '' when missing or not a version.
	 *
	 * Admission rule (Daniel, 2026-10-30): any version that passes this format check.
	 */
	public static function version(): string {
		$settings = get_option( 'astra-settings', array() );
		return self::checked_version( is_array( $settings ) && isset( $settings['theme-auto-version'] ) && is_string( $settings['theme-auto-version'] ) ? $settings['theme-auto-version'] : '' );
	}

	/** A version that passes the format check (major.minor, then version characters), or ''.
	 *
	 * @param string $version Recorded version.
	 */
	public static function checked_version( string $version ): string {
		$version = trim( $version );
		return 1 === preg_match( '/^\d+\.\d+[0-9A-Za-z.\-]*$/D', $version ) ? $version : '';
	}

	/** Template is the parent theme for active child themes too. */
	public static function active(): bool {
		return 'astra' === get_option( 'template', '' );
	}
	/** Storage facts of the site whose database is loaded (also in a staging scope).
	 *
	 * The version is the one Astra itself recorded in this site's settings when it
	 * last ran there (version()); no theme files are read.
	 *
	 * @return array<string,string>
	 */
	public static function platform(): array {
		return array(
			'plugin'        => 'astra',
			'name'          => 'Astra',
			'resource_name' => __( 'Astra layouts', 'stagebridge' ),
			'resource_noun' => __( 'layouts', 'stagebridge' ),
			'active'        => self::active() ? 'yes' : 'no',
			'version'       => self::version(),
		);
	}
}
