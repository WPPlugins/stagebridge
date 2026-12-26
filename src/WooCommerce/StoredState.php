<?php
/**
 * The stored state of one product or variation field, as WooCommerce keeps it.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\Kernel\Fingerprint;
use StageBridge\WordPress\PersonChanges;
use StageBridge\WordPress\StagingValues;

defined( 'ABSPATH' ) || exit;

/**
 * Authorship is recorded and compared on this state, never on the portable
 * export: the person-change recorder (CatalogChanges) notes it when a
 * person's catalog save leaves a field, and ProductAdapter::authored_fields()
 * compares the same state now. The state holds local values only (meta,
 * post columns and term IDs), so it does not depend on whether a category,
 * image, attribute or term had a StageBridge identity yet when the person
 * saved. Generated values (the variation title, effective price, stock,
 * totals, lookup rows and transients) are not part of any field's state.
 * Reads work in a staging database scope.
 */
final class StoredState {
	/** Meta keys holding each field's stored value. */
	private const META = array(
		'sku'            => array( '_sku' ),
		'pricing'        => array( '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to' ),
		'featured_image' => array( '_thumbnail_id' ),
		'gallery'        => array( '_product_image_gallery' ),
		'weight'         => array( '_weight' ),
		'length'         => array( '_length' ),
		'width'          => array( '_width' ),
		'height'         => array( '_height' ),
		'tax_status'     => array( '_tax_status' ),
		'tax_class'      => array( '_tax_class' ),
		'upsells'        => array( '_upsell_ids' ),
		'cross_sells'    => array( '_crosssell_ids' ),
	);

	/** Term relationships holding each field's stored value. */
	private const TAXONOMIES = array(
		'categories'     => 'product_cat',
		'tags'           => 'product_tag',
		'shipping_class' => 'product_shipping_class',
		'product_type'   => 'product_type',
	);

	/**
	 * State of one field of a product or variation, or DELETED when it is gone.
	 *
	 * @param int    $id    Product or variation ID.
	 * @param string $field Field.
	 */
	public static function of( int $id, string $field ): string {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			return PersonChanges::DELETED;
		}
		return Fingerprint::of( array( $field => self::raw( $post, $field ) ) );
	}

	/**
	 * Stored local value of a field.
	 *
	 * @param \WP_Post $post  Product or variation.
	 * @param string   $field Field.
	 * @return mixed
	 */
	private static function raw( \WP_Post $post, string $field ) {
		$id = (int) $post->ID;
		switch ( $field ) {
			case 'title':
				return $post->post_title;
			case 'description':
				return 'product_variation' === $post->post_type ? self::meta( $id, array( '_variation_description' ) ) : $post->post_content;
			case 'short_description':
				return $post->post_excerpt;
			case 'status':
				return $post->post_status;
			case 'slug':
				return $post->post_name;
			case 'date_created':
				return $post->post_date_gmt;
			case 'menu_order':
				return (int) $post->menu_order;
			case 'parent':
				return (int) $post->post_parent;
			case 'attributes':
				return 'product_variation' === $post->post_type ? self::choices( $id ) : self::attributes( $id );
			case 'default_attributes':
				$defaults = get_post_meta( $id, '_default_attributes', true );
				return is_array( $defaults ) ? self::by_definition( $defaults ) : $defaults;
		}
		if ( isset( self::TAXONOMIES[ $field ] ) ) {
			return self::terms( $id, self::TAXONOMIES[ $field ] );
		}
		return self::meta( $id, self::META[ $field ] ?? array() );
	}

	/**
	 * Stored meta values, with absent keys told apart from empty ones.
	 *
	 * @param int      $id   Post ID.
	 * @param string[] $keys Meta keys.
	 * @return array<string,mixed>
	 */
	private static function meta( int $id, array $keys ): array {
		$values = array();
		foreach ( $keys as $key ) {
			$values[ $key ] = metadata_exists( 'post', $id, $key ) ? get_post_meta( $id, $key, true ) : null;
		}
		return $values;
	}

	/**
	 * Assigned term IDs of a taxonomy, read without needing it registered.
	 *
	 * @param int    $id       Post ID.
	 * @param string $taxonomy Taxonomy.
	 * @return list<int>
	 */
	private static function terms( int $id, string $taxonomy ): array {
		if ( taxonomy_exists( $taxonomy ) ) {
			// The object term cache, primed for a discovery page like the export's own reads.
			$terms = get_the_terms( $id, $taxonomy );
			if ( is_wp_error( $terms ) ) {
				return array( -1 );
			}
			$ids = is_array( $terms ) ? array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) ) : array();
			sort( $ids, SORT_NUMERIC );
			return $ids;
		}
		try {
			return AttributeTaxonomies::object_terms( $id, $taxonomy );
		} catch ( CatalogFailure $error ) {
			return array( -1 );
		}
	}

	/**
	 * A product's stored attribute rows and the terms of each global one.
	 *
	 * A global attribute is named by its definition ID, never by its pa_
	 * taxonomy name, so renaming a definition's slug (which WooCommerce writes
	 * into these rows itself) leaves the state of a person's earlier edit as
	 * it was.
	 *
	 * @param int $id Product ID.
	 * @return mixed
	 */
	private static function attributes( int $id ) {
		$raw = get_post_meta( $id, '_product_attributes', true );
		if ( ! is_array( $raw ) ) {
			return $raw;
		}
		$rows = array();
		foreach ( $raw as $key => $row ) {
			if ( ! is_array( $row ) ) {
				$rows[ 'raw:' . (string) $key ] = $row;
				continue;
			}
			$name = (string) ( $row['name'] ?? '' );
			if ( ! empty( $row['is_taxonomy'] ) ) {
				$definition = AttributeTaxonomies::by_taxonomy( $name );
				$identity   = null === $definition ? 'taxonomy:' . $name : 'definition:' . $definition['id'];
				unset( $row['name'] );
				// Read from storage, like the export (ProductAttributes): a rename moves these rows with direct queries.
				try {
					$row['terms'] = AttributeTaxonomies::object_terms( $id, $name );
				} catch ( CatalogFailure $error ) {
					$row['terms'] = array( -1 );
				}
				$rows[ $identity ] = $row;
				continue;
			}
			$rows[ 'local:' . (string) $key ] = $row;
		}
		ksort( $rows, SORT_STRING );
		return $rows;
	}

	/**
	 * A variation's stored attribute choices (its attribute_* meta), global ones by definition and term ID.
	 *
	 * @param int $id Variation ID.
	 * @return array<string,mixed>
	 */
	private static function choices( int $id ): array {
		$choices = array();
		foreach ( StagingValues::raw( $id ) as $key => $values ) {
			if ( 0 === strpos( (string) $key, 'attribute_' ) ) {
				$value                                  = array_map( 'strval', (array) $values );
				$choices[ substr( (string) $key, 10 ) ] = 1 === count( $value ) ? $value[0] : $value;
			}
		}
		return self::by_definition( $choices );
	}

	/**
	 * Choices keyed by attribute name, with global attributes named by
	 * definition ID and their chosen term by term ID where it exists.
	 *
	 * @param array<mixed> $choices Value by attribute name (pa_ taxonomy or local key).
	 * @return array<string,mixed>
	 */
	private static function by_definition( array $choices ): array {
		$state = array();
		foreach ( $choices as $name => $value ) {
			$name       = (string) $name;
			$definition = AttributeTaxonomies::by_taxonomy( $name );
			if ( null === $definition ) {
				$state[ 'local:' . $name ] = $value;
				continue;
			}
			$term                                       = is_string( $value ) && '' !== $value ? AttributeTaxonomies::term_by_slug( $name, $value ) : null;
			$state[ 'definition:' . $definition['id'] ] = null === $term ? $value : 'term:' . $term;
		}
		ksort( $state, SORT_STRING );
		return $state;
	}
}
