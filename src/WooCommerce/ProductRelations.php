<?php
/**
 * Portable product relationships and field-local pending state.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\Uuid;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/** No local numeric value crosses an identity domain. */
final class ProductRelations {
	public const KIND        = 'woocommerce_product';
	public const META        = '_stagebridge_wc_pending';
	private const STAMPS     = '_stagebridge_wc_pending_states';
	public const FIELDS      = array( 'categories', 'tags', 'shipping_class', 'featured_image', 'gallery', 'upsells', 'cross_sells' );
	private const TAXONOMIES = array(
		'categories'     => 'product_cat',
		'tags'           => 'product_tag',
		'shipping_class' => 'product_shipping_class',
	);

	/** Local services.
	 *
	 * @var LocalSite */
	private $site;

	/** The default product category this request found, by the option value it was read for.
	 *
	 * @var array<int,int|null> */
	private $default_category = array();

	/** Construct relationship services.
	 *
	 * @param LocalSite $site Local services.
	 */
	public function __construct( LocalSite $site ) {
		$this->site = $site;
		$site->pending()->register_post_meta_kind( self::KIND, self::META );
	}

	/** Raw local assignments, never exported.
	 *
	 * @param int    $id Product.
	 * @param string $field Field.
	 * @return list<int>
	 * @throws \RuntimeException When a taxonomy cannot be read.
	 */
	private function ids( int $id, string $field ): array {
		if ( isset( self::TAXONOMIES[ $field ] ) ) {
			$terms = get_the_terms( $id, self::TAXONOMIES[ $field ] );
			if ( is_wp_error( $terms ) ) {
				throw new \RuntimeException( esc_html__( 'Product relationships require the WooCommerce product taxonomies on this site.', 'stagebridge' ) );
			}
			$ids = is_array( $terms ) ? wp_list_pluck( $terms, 'term_id' ) : array();
			if ( 'categories' === $field && array() === $ids && 'product' === get_post_type( $id ) ) {
				// WooCommerce files a product without a category under its default category
				// on every save (WC_Post_Data::force_default_term), so that is what it holds.
				// A draft first saved in the editor has none yet.
				$default = $this->default_category();
				if ( null !== $default ) {
					$ids = array( $default );
				}
			}
		} else {
			$keys = array(
				'featured_image' => '_thumbnail_id',
				'gallery'        => '_product_image_gallery',
				'upsells'        => '_upsell_ids',
				'cross_sells'    => '_crosssell_ids',
			);
			$raw  = get_post_meta( $id, $keys[ $field ], true );
			$ids  = in_array( $field, array( 'gallery', 'featured_image' ), true ) ? explode( ',', (string) $raw ) : (array) $raw;
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( 'gallery' !== $field ) {
			sort( $ids, SORT_NUMERIC );
		}
		return $ids;
	}

	/** WooCommerce's default product category on this site, looked up once per option value. */
	private function default_category(): ?int {
		$option = (int) get_option( 'default_product_cat', 0 );
		if ( ! array_key_exists( $option, $this->default_category ) ) {
			$term                              = $option > 0 ? get_term( $option, self::TAXONOMIES['categories'] ) : null;
			$this->default_category[ $option ] = $term instanceof \WP_Term ? $term->term_id : null;
		}
		return $this->default_category[ $option ];
	}

	/** Pending fields whose underlying destination value has not been edited.
	 *
	 * @param int $id Product.
	 * @return array<string,list<string>>
	 */
	public function pending( int $id ): array {
		$pending = $this->site->pending()->get( self::KIND, (string) $id );
		$stamps  = get_post_meta( $id, self::STAMPS, true );
		foreach ( $pending as $field => $refs ) {
			if ( ! in_array( $field, self::FIELDS, true ) || ! is_array( $stamps ) || ( $stamps[ $field ] ?? null ) !== Fingerprint::value( $this->ids( $id, $field ) ) ) {
				unset( $pending[ $field ] );
			}
		}
		return $pending;
	}

	/** Prime all linked posts and identities once per discovery page.
	 *
	 * @param int[] $products Page IDs.
	 */
	public function prime( array $products ): void {
		$posts = $products;
		$terms = array();
		foreach ( $products as $id ) {
			foreach ( self::FIELDS as $field ) {
				if ( isset( self::TAXONOMIES[ $field ] ) ) {
					// Staging's products are read on live, where WooCommerce can be off. Each product then says so itself (ProductAdapter).
					$terms = taxonomy_exists( self::TAXONOMIES[ $field ] ) ? array_merge( $terms, $this->ids( $id, $field ) ) : $terms;
				} else {
					$posts = array_merge( $posts, $this->ids( $id, $field ) );
				}
			}
		}
		$posts = array_values( array_unique( $posts ) );
		\StageBridge\WordPress\PostCaches::load_posts( $posts, true );
		$this->site->references()->prime( $posts, array_values( array_unique( $terms ) ) );
	}

	/** Waiting references, ignoring targets deleted on this site. A read: nothing is stored.
	 *
	 * @param int $id Product.
	 * @return array<string,list<string>>
	 */
	private function live_pending( int $id ): array {
		$pending = $this->pending( $id );
		foreach ( $pending as $field => $refs ) {
			$pending[ $field ] = array_values(
				array_filter(
					$refs,
					function ( string $uuid ) use ( $field ): bool {
						return ! $this->site->references()->deleted_target( $uuid, isset( self::TAXONOMIES[ $field ] ) );
					}
				)
			);
			if ( ! $pending[ $field ] ) {
				unset( $pending[ $field ] );
			}
		}
		return $pending;
	}

	/** Drop waiting references whose target was deleted. Only called when writing the product.
	 *
	 * @param int $id Product.
	 */
	public function prune( int $id ): void {
		$pending = $this->pending( $id );
		$live    = $this->live_pending( $id );
		if ( $live !== $pending ) {
			$this->save( $id, $live );
		}
	}

	/** Read full portable fields, preserving gallery order. Never writes.
	 *
	 * A field with a target this site cannot copy is left out of the values
	 * and listed under unsupported with its note, rather than silently losing it.
	 *
	 * @param int  $id Product.
	 * @param bool $create Assign missing identities outside discovery.
	 * @return array{values: array<string,mixed>, unsupported: array<string,string>}
	 * @throws \RuntimeException When the product taxonomies cannot be read.
	 */
	public function read( int $id, bool $create = true ): array {
		$pending     = $this->live_pending( $id );
		$values      = array();
		$unsupported = array();
		foreach ( self::FIELDS as $field ) {
			$problem = null;
			$refs    = $pending[ $field ] ?? null;
			if ( null === $refs ) {
				$refs = array();
				$ids  = $this->ids( $id, $field );
				foreach ( $ids as $local ) {
					if ( ! isset( self::TAXONOMIES[ $field ] ) ) {
						$post = get_post( $local );
						if ( ! $post instanceof \WP_Post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
							continue;
						}
						if ( in_array( $field, array( 'upsells', 'cross_sells' ), true ) && ( 'product' !== $post->post_type || ! in_array( Catalog::product_type( $local ), array( 'simple', 'variable' ), true ) ) ) {
							$problem = __( 'This relationship targets a product StageBridge cannot copy yet (a single variation, or a grouped or external product).', 'stagebridge' );
							break;
						}
					}
					$uuid     = isset( self::TAXONOMIES[ $field ] ) ? $this->site->references()->term_uuid( $local, $create ) : $this->site->references()->post_uuid( $local, $create );
					$expected = in_array( $field, array( 'featured_image', 'gallery' ), true ) ? 'attachment' : 'product';
					if ( null === $uuid || ( ! isset( self::TAXONOMIES[ $field ] ) && get_post_type( $local ) !== $expected ) ) {
						$problem = __( 'This field references a resource that StageBridge cannot copy.', 'stagebridge' );
						break;
					}
					$refs[] = $uuid;
				}
			}
			if ( null !== $problem ) {
				$unsupported[ $field ] = $problem;
				continue;
			}
			if ( 'gallery' !== $field ) {
				sort( $refs, SORT_STRING );
			}
			$values[ $field ] = in_array( $field, array( 'featured_image', 'shipping_class' ), true ) ? ( $refs[0] ?? null ) : $refs;
		}
		return array(
			'values'      => $values,
			'unsupported' => $unsupported,
		);
	}

	/** Resolve by UUID and verify the exact expected resource kind.
	 *
	 * @param string $field Field.
	 * @param string $uuid Identity.
	 */
	private function resolve( string $field, string $uuid ): ?int {
		if ( isset( self::TAXONOMIES[ $field ] ) ) {
			$id   = $this->site->references()->local_term( $uuid );
			$term = null === $id ? null : get_term( $id );
			return $term instanceof \WP_Term && self::TAXONOMIES[ $field ] === $term->taxonomy ? $id : null;
		}
		$id       = $this->site->references()->local_post( $uuid );
		$expected = in_array( $field, array( 'featured_image', 'gallery' ), true ) ? 'attachment' : 'product';
		return null !== $id && get_post_type( $id ) === $expected ? $id : null;
	}

	/** Set only complete fields. Incomplete fields preserve current assignments.
	 *
	 * @param \WC_Product         $product WooCommerce product.
	 * @param array<string,mixed> $values Approved values.
	 * @return array<string,list<string>> Waiting full fields.
	 * @throws \InvalidArgumentException When incoming references are not UUIDs.
	 */
	public function patch( $product, array $values ): array {
		$pending = $this->pending( $product->get_id() );
		$setters = array(
			'categories'     => 'set_category_ids',
			'tags'           => 'set_tag_ids',
			'shipping_class' => 'set_shipping_class_id',
			'featured_image' => 'set_image_id',
			'gallery'        => 'set_gallery_image_ids',
			'upsells'        => 'set_upsell_ids',
			'cross_sells'    => 'set_cross_sell_ids',
		);
		foreach ( array_intersect_key( $values, $setters ) as $field => $value ) {
			$refs = null === $value ? array() : ( is_array( $value ) ? array_values( $value ) : array( $value ) );
			$ids  = array();
			foreach ( $refs as $uuid ) {
				if ( ! is_string( $uuid ) || ! Uuid::is_valid( $uuid ) ) {
					throw new \InvalidArgumentException( esc_html__( 'Product relationships must use resource identities.', 'stagebridge' ) );
				}
				$id = $this->resolve( $field, $uuid );
				if ( null !== $id ) {
					$ids[] = $id;
				}
			}
			unset( $pending[ $field ] );
			if ( count( $ids ) !== count( $refs ) ) {
				$pending[ $field ] = $refs;
				continue;
			}
			$setter = $setters[ $field ];
			$product->$setter( in_array( $field, array( 'featured_image', 'shipping_class' ), true ) ? ( $ids[0] ?? 0 ) : $ids );
		}
		return $pending;
	}

	/** Capture destination-only assignments and waiting state in protected recovery material.
	 *
	 * @param int $id Product.
	 * @return array<string,mixed>
	 */
	public function recovery( int $id ): array {
		$values = array();
		foreach ( self::FIELDS as $field ) {
			$values[ $field ] = $this->ids( $id, $field );
		}
		return array(
			'assignments' => $values,
			'pending'     => $this->pending( $id ),
		);
	}

	/** Persist pending fields after CRUD has normalized storage.
	 *
	 * @param int                        $id Product.
	 * @param array<string,list<string>> $pending Waiting fields.
	 */
	public function save( int $id, array $pending ): void {
		$stamps = array();
		foreach ( $pending as $field => $refs ) {
			$stamps[ $field ] = Fingerprint::value( $this->ids( $id, $field ) );
		}
		$this->site->pending()->set( self::KIND, (string) $id, $pending );
		if ( $stamps ) {
			update_post_meta( $id, self::STAMPS, $stamps );
		} else {
			delete_post_meta( $id, self::STAMPS );
		}
	}
}
