<?php
/**
 * Plain names of what the check reads, for messages about where it stopped.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

defined( 'ABSPATH' ) || exit;

/**
 * Plural, translated names of resource types.
 */
final class PlanningLabels {

	/**
	 * Name of a resource type as the check reads it, for example "Elementor page designs".
	 * An unknown type (an adapter another plugin added) is "other items".
	 *
	 * @param string $type Resource type.
	 */
	public static function of( string $type ): string {
		$names = array(
			'file'                       => __( 'files', 'stagebridge' ),
			'term'                       => __( 'categories and tags', 'stagebridge' ),
			'attachment'                 => __( 'media', 'stagebridge' ),
			'post'                       => __( 'posts and pages', 'stagebridge' ),
			'menu'                       => __( 'menus', 'stagebridge' ),
			'menu_item'                  => __( 'menu links', 'stagebridge' ),
			'option'                     => __( 'settings', 'stagebridge' ),
			'plugin_setting'             => __( 'plugin settings', 'stagebridge' ),
			'plugin_state'               => __( 'plugins', 'stagebridge' ),
			'theme_state'                => __( 'themes', 'stagebridge' ),
			'elementor_document'         => __( 'Elementor page designs', 'stagebridge' ),
			'elementor_template'         => __( 'Elementor templates', 'stagebridge' ),
			'elementor_kit'              => __( 'Elementor site style', 'stagebridge' ),
			'astra_post_settings'        => __( 'Astra page settings', 'stagebridge' ),
			'yoast_post_seo'             => __( 'Yoast SEO fields', 'stagebridge' ),
			'rankmath_post_seo'          => __( 'Rank Math SEO fields', 'stagebridge' ),
			'wpcode_snippet'             => __( 'WPCode snippets', 'stagebridge' ),
			'content_control_rule'       => __( 'Content Control rules', 'stagebridge' ),
			'contact_form_7_form'        => __( 'Contact Form 7 forms', 'stagebridge' ),
			'wpforms_form'               => __( 'WPForms forms', 'stagebridge' ),
			'acf_field_group'            => __( 'ACF field groups', 'stagebridge' ),
			'event_venue'                => __( 'Event venues', 'stagebridge' ),
			'event_organizer'            => __( 'Event organizers', 'stagebridge' ),
			'acf_values'                 => __( 'ACF field values', 'stagebridge' ),
			'woocommerce_product'        => __( 'WooCommerce products', 'stagebridge' ),
			'woocommerce_variation'      => __( 'WooCommerce product variations', 'stagebridge' ),
			'woocommerce_attribute'      => __( 'WooCommerce product attributes', 'stagebridge' ),
			'woocommerce_attribute_term' => __( 'WooCommerce attribute values', 'stagebridge' ),
		);
		// A type another plugin added is named by its key only in the technical details.
		if ( '' === $type ) {
			return __( 'your site', 'stagebridge' );
		}
		return $names[ $type ] ?? __( 'other items', 'stagebridge' );
	}
}
