<?php
/**
 * Facts about the free Elementor plugin on a site.
 *
 * @package StageBridge
 */

namespace StageBridge\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * Where Elementor keeps its data and what StageBridge knows about it.
 *
 * Everything is read from the database of the site that is running, so it
 * also works for a staging site inside a staging scope and for a site where
 * Elementor is installed but inactive. Nothing here loads Elementor code.
 *
 * Community handles the free plugin only: page and template data, the active
 * kit and generated CSS. Elementor Pro data (theme builder templates and
 * their display conditions, popups, loop items and form submissions) is
 * left untouched and listed as unsupported, because Pro adapters belong
 * to StageBridge Pro.
 */
final class Elementor {

	public const PLUGIN = 'elementor';

	public const VERSION_OPTION     = 'elementor_version';
	public const PRO_VERSION_OPTION = 'elementor_pro_version';
	public const KIT_OPTION         = 'elementor_active_kit';

	/**
	 * Option Elementor Pro keeps theme builder display conditions in.
	 */
	public const PRO_CONDITIONS_OPTION = 'elementor_pro_theme_builder_conditions';

	/**
	 * Template library post type, which also holds kits.
	 */
	public const LIBRARY = 'elementor_library';

	/**
	 * Taxonomy Elementor files library posts under by template type.
	 */
	public const TYPE_TAXONOMY = 'elementor_library_type';

	public const META_DATA          = '_elementor_data';
	public const META_EDIT_MODE     = '_elementor_edit_mode';
	public const META_TEMPLATE_TYPE = '_elementor_template_type';
	public const META_VERSION       = '_elementor_version';
	public const META_PAGE_SETTINGS = '_elementor_page_settings';

	/**
	 * Edit mode of a post built with Elementor.
	 */
	public const BUILDER = 'builder';

	/**
	 * Generated per post data Elementor rebuilds when it is missing. Never synchronized.
	 */
	public const GENERATED_META = array( '_elementor_css', '_elementor_element_cache' );

	/**
	 * Library template types of the free plugin that Community carries.
	 *
	 * Kits are carried on their own. Elementor Pro's types are PRO_TEMPLATE_TYPES.
	 * Elementor itself registers other library types too (its atomic templates
	 * such as e-div-block, e-flexbox, e-grid and e-form, and a not-supported
	 * fallback), which Community does not carry either.
	 */
	public const FREE_TEMPLATE_TYPES = array( 'page', 'section', 'container' );

	/**
	 * Library template types Elementor Pro registers (checked against Elementor Pro 4.4.2).
	 *
	 * Used only to name them in the review. Community never carries them.
	 */
	public const PRO_TEMPLATE_TYPES = array(
		'header',
		'footer',
		'single',
		'single-post',
		'single-page',
		'product',
		'archive',
		'search-results',
		'product-archive',
		'error-404',
		'popup',
		'loop-item',
		'widget',
	);

	/**
	 * Template type of a kit.
	 */
	public const KIT_TYPE = 'kit';

	/**
	 * Elementor version recorded on this site, or an empty string when Elementor never ran here.
	 */
	public static function version(): string {
		return self::clean_version( get_option( self::VERSION_OPTION, '' ) );
	}

	/**
	 * Elementor Pro version recorded on this site, or an empty string.
	 */
	public static function pro_version(): string {
		return self::clean_version( get_option( self::PRO_VERSION_OPTION, '' ) );
	}

	/**
	 * Platform of this site for the adapter contract.
	 *
	 * @return array<string, string>
	 */
	public static function platform(): array {
		return array(
			'plugin'  => self::PLUGIN,
			'name'    => 'Elementor',
			'version' => self::version(),
		);
	}

	/**
	 * What must change before Elementor data from the source may be written to this site, or null.
	 *
	 * @param array<string, string> $source Platform of the source site.
	 */
	public static function requirement( array $source ): ?string {
		$from = self::clean_version( $source['version'] ?? '' );
		$to   = self::version();

		switch ( Versions::compare( $from, $to ) ) {
			case Versions::MISSING_SOURCE:
				return __( 'Elementor data is not copied: the source site has no Elementor version recorded. Install and activate Elementor there, then plan again.', 'stagebridge' );
			case Versions::MISSING_DESTINATION:
				/* translators: %s: Elementor version of the source site. */
				return sprintf( __( 'Elementor data is not copied: Elementor is not installed on the destination site. Install Elementor %s there, then plan again.', 'stagebridge' ), $from );
			case Versions::MAJOR_MISMATCH:
				/* translators: 1: Elementor version of the source site, 2: Elementor version of the destination site. */
				return sprintf( __( 'Elementor data is not copied: the source site runs Elementor %1$s and the destination runs Elementor %2$s. Update Elementor so both sites run the same major version, then plan again.', 'stagebridge' ), $from, $to );
		}
		return null;
	}

	/**
	 * Post ID of the active kit, 0 when there is none.
	 */
	public static function active_kit(): int {
		$id = get_option( self::KIT_OPTION, 0 );
		return is_numeric( $id ) ? max( 0, (int) $id ) : 0;
	}

	/**
	 * Template type of a post, an empty string when it has none.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function template_type( int $post_id ): string {
		$type = get_post_meta( $post_id, self::META_TEMPLATE_TYPE, true );
		return is_string( $type ) ? $type : '';
	}

	/**
	 * Whether a library template type belongs to the free plugin.
	 *
	 * @param string $type Template type.
	 */
	public static function is_free_template_type( string $type ): bool {
		return in_array( $type, self::FREE_TEMPLATE_TYPES, true );
	}

	/**
	 * A stored version string, or an empty string when it is not one.
	 *
	 * @param mixed $version Stored value.
	 */
	private static function clean_version( $version ): string {
		return is_string( $version ) && 1 === preg_match( '/^\d+\.\d+[0-9A-Za-z.\-]*$/', trim( $version ) ) ? trim( $version ) : '';
	}

	/**
	 * Constants and static methods only.
	 */
	private function __construct() {
	}
}
