<?php
/**
 * Attribute values cross sites only through definition and term identities.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\Kernel\Uuid;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/**
 * Bounded reads and writes of one product's attribute manifest.
 *
 * Portable shape: a global attribute is keyed by its definition UUID and
 * lists term UUIDs; a local attribute is keyed by WooCommerce's sanitized
 * name and keeps its literal options. Variation choices and parent defaults
 * map definition UUIDs to term UUIDs (empty for "any"), and local names to
 * their literal values. No numeric ID or pa_ taxonomy name is exported.
 * Reads never need the taxonomy to be registered in the running request, so
 * they also work in a staging database scope.
 */
final class ProductAttributes {
	/** Local services.
	 *
	 * @var LocalSite */
	private $site;

	/** Constructor.
	 *
	 * @param LocalSite $site Pair services.
	 */
	public function __construct( LocalSite $site ) {
		$this->site = $site;
	}

	/**
	 * Portable attributes and defaults of a product, or the choices of a variation.
	 *
	 * A value this site cannot express by identity (an unrecognised stored
	 * shape, a chosen term that no longer exists, a definition or term
	 * without an identity during read-only discovery) leaves that field out
	 * and names it under unsupported.
	 *
	 * @param int  $id     Product or variation ID.
	 * @param bool $create Assign missing identities (never during discovery).
	 * @return array{values: array<string,mixed>, unsupported: array<string,string>}
	 */
	public function read( int $id, bool $create ): array {
		$values      = array();
		$unsupported = array();
		if ( 'product_variation' === get_post_type( $id ) ) {
			try {
				// As wc_get_product_variation_attributes(): only the parent's variation
				// attributes count, a missing value means any, other meta is ignored.
				$choices = array();
				$parent  = get_post_meta( (int) wp_get_post_parent_id( $id ), '_product_attributes', true );
				foreach ( is_array( $parent ) ? $parent : array() as $name => $row ) {
					if ( is_array( $row ) && ! empty( $row['is_variation'] ) ) {
						$key             = sanitize_title( (string) $name );
						$value           = get_post_meta( $id, 'attribute_' . $key, true );
						$choices[ $key ] = is_string( $value ) ? $value : '';
					}
				}
				$values['attributes'] = $this->choices( $choices, $create );
			} catch ( CatalogFailure $error ) {
				$unsupported['attributes'] = $error->getMessage();
			}
			return array(
				'values'      => $values,
				'unsupported' => $unsupported,
			);
		}
		try {
			$values['attributes'] = $this->rows( $id, $create );
		} catch ( CatalogFailure $error ) {
			$unsupported['attributes'] = $error->getMessage();
		}
		try {
			$defaults                     = get_post_meta( $id, '_default_attributes', true );
			$values['default_attributes'] = $this->choices( is_array( $defaults ) ? array_map( 'strval', $defaults ) : array(), $create );
		} catch ( CatalogFailure $error ) {
			$unsupported['default_attributes'] = $error->getMessage();
		}
		return array(
			'values'      => $values,
			'unsupported' => $unsupported,
		);
	}

	/**
	 * Portable attribute rows of a product.
	 *
	 * @param int  $id     Product ID.
	 * @param bool $create Assign missing identities.
	 * @return array<string,array<string,mixed>>
	 * @throws CatalogFailure When the stored rows are not admitted.
	 */
	private function rows( int $id, bool $create ): array {
		$attributes = array();
		$raw        = get_post_meta( $id, '_product_attributes', true );
		if ( '' !== $raw && ! is_array( $raw ) ) {
			throw new CatalogFailure( esc_html__( 'This product stores its attributes in a format StageBridge does not recognise, so its attributes are not copied. Its other fields still are.', 'stagebridge' ) );
		}
		foreach ( is_array( $raw ) ? $raw : array() as $key => $row ) {
			if ( ! is_array( $row ) || ! isset( $row['name'] ) ) {
				throw new CatalogFailure( esc_html__( 'This product stores its attributes in a format StageBridge does not recognise, so its attributes are not copied. Its other fields still are.', 'stagebridge' ) );
			}
			$name   = (string) $row['name'];
			$global = ! empty( $row['is_taxonomy'] );
			if ( $global ) {
				$definition = AttributeTaxonomies::by_taxonomy( $name );
				if ( null === $definition ) {
					throw new CatalogFailure( esc_html__( 'This product uses a global attribute whose definition no longer exists, so its attributes are not copied. Its other fields still are.', 'stagebridge' ) );
				}
				$options = array();
				foreach ( AttributeTaxonomies::object_terms( $id, $name ) as $term ) {
					$options[] = $this->identity( AttributeTermAdapter::TYPE, $term, $create );
				}
				sort( $options, SORT_STRING );
				$identity = $this->identity( AttributeAdapter::TYPE, $definition['id'], $create );
			} else {
				$options  = array_values(
					array_filter(
						array_map( 'trim', explode( '|', (string) ( $row['value'] ?? '' ) ) ),
						static function ( string $option ): bool {
							return '' !== $option;
						}
					)
				);
				$identity = (string) $key;
				if ( Uuid::is_valid( $identity ) ) {
					// A local name could never be told apart from a definition identity.
					throw new CatalogFailure( esc_html__( 'This product stores its attributes in a format StageBridge does not recognise, so its attributes are not copied. Its other fields still are.', 'stagebridge' ) );
				}
			}
			$attributes[ $identity ] = array(
				'name'      => $global ? '' : $name,
				'global'    => $global,
				'options'   => $options,
				'position'  => (int) ( $row['position'] ?? 0 ),
				'visible'   => ! empty( $row['is_visible'] ),
				'variation' => ! empty( $row['is_variation'] ),
			);
		}
		ksort( $attributes, SORT_STRING );
		return $attributes;
	}

	/**
	 * Resolve every attribute value before invoking any setter. A definition
	 * or term that has not arrived by identity stops the whole product.
	 *
	 * @param \WC_Product         $product CRUD instance.
	 * @param array<string,mixed> $values  Selected values.
	 */
	public function patch( $product, array $values ): void {
		if ( $product instanceof \WC_Product_Variation ) {
			if ( array_key_exists( 'attributes', $values ) ) {
				$product->set_attributes( $this->resolve_choices( (array) $values['attributes'] ) );
			}
			return;
		}
		$attributes = null;
		if ( array_key_exists( 'attributes', $values ) ) {
			$attributes = array();
			foreach ( (array) $values['attributes'] as $identity => $row ) {
				$row       = (array) $row;
				$attribute = new \WC_Product_Attribute();
				$options   = array_values( array_map( 'strval', (array) ( $row['options'] ?? array() ) ) );
				if ( ! empty( $row['global'] ) ) {
					$definition = $this->local_definition( (string) $identity );
					$name       = AttributeTaxonomies::taxonomy( $definition['slug'] );
					$attribute->set_id( $definition['id'] );
					$options = array_map(
						function ( string $uuid ) use ( $name ): int {
							return $this->local_term( $uuid, $name );
						},
						$options
					);
				} else {
					$name = (string) ( $row['name'] ?? '' );
					if ( '' === $name ) {
						self::missing();
					}
				}
				$attribute->set_name( $name );
				$attribute->set_options( $options );
				$attribute->set_position( (int) ( $row['position'] ?? 0 ) );
				$attribute->set_visible( ! empty( $row['visible'] ) );
				$attribute->set_variation( ! empty( $row['variation'] ) );
				$attributes[] = $attribute;
			}
		}
		$defaults = array_key_exists( 'default_attributes', $values ) ? $this->resolve_choices( (array) $values['default_attributes'] ) : null;
		if ( null !== $attributes ) {
			$product->set_attributes( $attributes );
		}
		if ( null !== $defaults ) {
			$product->set_default_attributes( $defaults );
		}
	}

	/**
	 * Whether every definition and term a selected value names is on this site.
	 * A read: nothing is registered or written.
	 *
	 * @param array<string,mixed> $values Selected values.
	 * @param bool                $variation Whether the values are a variation's.
	 */
	public function arrived( array $values, bool $variation ): bool {
		$definitions = array();
		$terms       = array();
		if ( array_key_exists( 'attributes', $values ) && ! $variation ) {
			foreach ( (array) $values['attributes'] as $identity => $row ) {
				if ( ! empty( ( (array) $row )['global'] ) ) {
					$definitions[] = (string) $identity;
					$terms         = array_merge( $terms, array_map( 'strval', (array) ( ( (array) $row )['options'] ?? array() ) ) );
				}
			}
		}
		foreach ( array( $variation ? 'attributes' : 'default_attributes' ) as $field ) {
			foreach ( (array) ( $values[ $field ] ?? array() ) as $name => $value ) {
				if ( Uuid::is_valid( (string) $name ) ) {
					$definitions[] = (string) $name;
					if ( '' !== (string) $value ) {
						$terms[] = (string) $value;
					}
				}
			}
		}
		foreach ( $definitions as $uuid ) {
			if ( null === AttributeAdapter::local( $this->site, $uuid ) ) {
				return false;
			}
		}
		foreach ( $terms as $uuid ) {
			if ( null === AttributeTermAdapter::local( $this->site, $uuid ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Portable choices, including the any-value empty string.
	 *
	 * @param array<string,string> $choices Local choices by attribute key.
	 * @param bool                 $create  Assign missing identities.
	 * @return array<string,string>
	 * @throws CatalogFailure When a chosen term no longer exists.
	 */
	private function choices( array $choices, bool $create ): array {
		$result = array();
		foreach ( $choices as $name => $value ) {
			$name       = (string) $name;
			$definition = AttributeTaxonomies::by_taxonomy( $name );
			if ( null === $definition ) {
				if ( 0 === strpos( $name, 'pa_' ) || Uuid::is_valid( $name ) ) {
					throw new CatalogFailure( esc_html__( 'A variation or default choice uses a global attribute whose definition no longer exists, so the choices are not copied.', 'stagebridge' ) );
				}
				$result[ $name ] = $value;
				continue;
			}
			$term = '' === $value ? null : AttributeTaxonomies::term_by_slug( $name, $value );
			if ( '' !== $value && null === $term ) {
				throw new CatalogFailure( esc_html__( 'A variation or default choice uses an attribute term that no longer exists, so the choices are not copied.', 'stagebridge' ) );
			}
			$result[ $this->identity( AttributeAdapter::TYPE, $definition['id'], $create ) ] = null === $term ? '' : $this->identity( AttributeTermAdapter::TYPE, $term, $create );
		}
		ksort( $result, SORT_STRING );
		return $result;
	}

	/**
	 * UUID of a local definition or term, assigning one only outside discovery.
	 *
	 * @param string $type   Resource type.
	 * @param int    $id     Local ID.
	 * @param bool   $create Assign a missing identity.
	 * @throws CatalogFailure When it has none and none may be assigned now.
	 */
	private function identity( string $type, int $id, bool $create ): string {
		$references = $this->site->references();
		$uuid       = $references->known( $type, (string) $id );
		if ( null === $uuid && $create ) {
			$uuid = Uuid::v4();
			$references->map( $uuid, $type, (string) $id );
		}
		if ( null === $uuid ) {
			// Discovery is a read: the kernel maps the definition or term, then the product is read again.
			throw new CatalogFailure( esc_html__( 'A product attribute this item uses has not arrived on this site yet. Include the attribute in the deployment and plan again.', 'stagebridge' ) );
		}
		return $uuid;
	}

	/**
	 * Resolve choices by identity; local labels are literal editor values.
	 *
	 * @param array<string,mixed> $choices Portable choices.
	 * @return array<string,string>
	 */
	private function resolve_choices( array $choices ): array {
		$result = array();
		foreach ( $choices as $name => $value ) {
			$name = (string) $name;
			if ( ! Uuid::is_valid( $name ) ) {
				if ( 0 === strpos( $name, 'pa_' ) ) {
					self::missing();
				}
				$result[ $name ] = (string) $value;
				continue;
			}
			$definition = $this->local_definition( $name );
			$taxonomy   = AttributeTaxonomies::taxonomy( $definition['slug'] );
			$slug       = '';
			if ( '' !== (string) $value ) {
				$term = AttributeTaxonomies::term( $this->local_term( (string) $value, $taxonomy ) );
				$slug = null === $term ? '' : $term->slug;
			}
			$result[ $taxonomy ] = $slug;
		}
		return $result;
	}

	/** Destination definition of an identity, registered for this request.
	 *
	 * @param string $uuid Definition UUID.
	 * @return array{id:int,slug:string,label:string,type:string,order_by:string,public:int}
	 */
	private function local_definition( string $uuid ): array {
		$definition = AttributeAdapter::local( $this->site, $uuid );
		if ( null === $definition ) {
			self::missing();
		}
		AttributeTaxonomies::register( AttributeTaxonomies::taxonomy( $definition['slug'] ) );
		return $definition;
	}

	/** Destination term of an identity in the expected taxonomy.
	 *
	 * @param string $uuid     Term UUID.
	 * @param string $taxonomy Expected taxonomy.
	 */
	private function local_term( string $uuid, string $taxonomy ): int {
		$term = AttributeTermAdapter::local( $this->site, $uuid );
		if ( null === $term || $term->taxonomy !== $taxonomy ) {
			self::missing();
		}
		return $term->term_id;
	}

	/**
	 * Fail before any product write when a required definition or term is absent.
	 *
	 * @return never
	 * @throws CatalogFailure Always.
	 */
	public static function missing(): void {
		throw new CatalogFailure( esc_html__( 'A product attribute or attribute term this item uses has not arrived on this site yet. Include it in the deployment and plan again.', 'stagebridge' ) );
	}

	/**
	 * Whether a product's stored attributes use a global definition.
	 *
	 * @param array<string,mixed> $payload Portable product values.
	 */
	public static function uses_global( array $payload ): bool {
		foreach ( (array) ( $payload['attributes'] ?? array() ) as $identity => $row ) {
			if ( ! empty( ( (array) $row )['global'] ) || Uuid::is_valid( (string) $identity ) ) {
				return true;
			}
		}
		foreach ( (array) ( $payload['default_attributes'] ?? array() ) as $name => $value ) {
			if ( Uuid::is_valid( (string) $name ) ) {
				return true;
			}
		}
		return false;
	}
}
