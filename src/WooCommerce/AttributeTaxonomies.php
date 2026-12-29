<?php
/**
 * Global attribute definitions and their terms, read from this site's storage.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Raw reads work in a staging database scope, where the running WordPress
 * has registered the coordinator's taxonomies, not the scoped site's. A
 * definition is never matched by name or slug across sites: callers resolve
 * definitions through pair-local identities and use these reads only for the
 * site they are running on.
 */
final class AttributeTaxonomies {
	/** Definition table name without the site prefix. */
	private const TABLE = 'woocommerce_attribute_taxonomies';

	/** Definitions per site (Catalog::site_key()) for this request, cleared by forget() and invalidate().
	 *
	 * @var array<string,array<int,array{id:int,slug:string,label:string,type:string,order_by:string,public:int}>> */
	private static $definitions = array();

	/** Terms choice() found, for the state of this site's terms they were read in.
	 *
	 * @var array{stamp:string,ids:array<string,int|null>} */
	private static $choices = array(
		'stamp' => '',
		'ids'   => array(),
	);

	/** Most choices kept. */
	private const CHOICES = 2000;

	/** Every definition of this site, by ID.
	 *
	 * @return array<int,array{id:int,slug:string,label:string,type:string,order_by:string,public:int}>
	 * @throws CatalogFailure When the table cannot be read.
	 */
	public static function all(): array {
		global $wpdb;
		$site = Catalog::site_key();
		if ( isset( self::$definitions[ $site ] ) ) {
			return self::$definitions[ $site ];
		}
		$table = $wpdb->prefix . self::TABLE;
		if ( ! self::exists() ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT attribute_id, attribute_name, attribute_label, attribute_type, attribute_orderby, attribute_public FROM %i ORDER BY attribute_id', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Small definition table of the scoped site; WooCommerce's cache belongs to the coordinator.
		if ( '' !== $wpdb->last_error ) {
			throw new CatalogFailure( esc_html__( 'Product attribute definitions could not be read. Nothing was copied.', 'stagebridge' ) );
		}
		$all = array();
		foreach ( (array) $rows as $row ) {
			$all[ (int) $row['attribute_id'] ] = array(
				'id'       => (int) $row['attribute_id'],
				'slug'     => (string) $row['attribute_name'],
				'label'    => (string) $row['attribute_label'],
				'type'     => (string) $row['attribute_type'],
				'order_by' => (string) $row['attribute_orderby'],
				'public'   => (int) $row['attribute_public'],
			);
		}
		self::$definitions[ $site ] = $all;
		return $all;
	}

	/** Whether this site has the definition table, even with WooCommerce inactive. */
	public static function exists(): bool {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema presence of the scoped site.
	}

	/** Definition by ID.
	 *
	 * @param int $id Definition ID.
	 * @return array{id:int,slug:string,label:string,type:string,order_by:string,public:int}|null
	 */
	public static function by_id( int $id ): ?array {
		return self::all()[ $id ] ?? null;
	}

	/** Definition of a pa_ taxonomy on this site.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return array{id:int,slug:string,label:string,type:string,order_by:string,public:int}|null
	 */
	public static function by_taxonomy( string $taxonomy ): ?array {
		if ( 0 !== strpos( $taxonomy, 'pa_' ) ) {
			return null;
		}
		foreach ( self::all() as $definition ) {
			if ( self::taxonomy( $definition['slug'] ) === $taxonomy ) {
				return $definition;
			}
		}
		return null;
	}

	/** Taxonomy name of a definition slug, as WooCommerce derives it.
	 *
	 * @param string $slug Definition slug.
	 */
	public static function taxonomy( string $slug ): string {
		return 'pa_' . $slug;
	}

	/** Term IDs of every definition, in definition then ID order.
	 *
	 * @return list<int>
	 */
	public static function term_ids(): array {
		$taxonomies = array();
		foreach ( self::all() as $definition ) {
			$taxonomies[] = self::taxonomy( $definition['slug'] );
		}
		if ( array() === $taxonomies ) {
			return array();
		}
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholders are generated for each taxonomy.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM %i WHERE taxonomy IN ($placeholders) ORDER BY taxonomy, term_id", array_merge( array( $wpdb->term_taxonomy ), $taxonomies ) ) );
		return array_map( 'intval', (array) $ids );
	}

	/** Which of these definitions, or of these terms of definitions, are there, read afresh.
	 *
	 * @param string[] $keys  Definition or term IDs.
	 * @param bool     $terms Whether they are terms.
	 * @return list<string>
	 */
	public static function present( array $keys, bool $terms ): array {
		global $wpdb;
		self::forget();
		$ids = $terms ? self::term_ids() : array_keys( self::all() );
		// No answer is not the same as none.
		\StageBridge\Database\Answer::sure( $wpdb );
		return array_values( array_intersect( array_map( 'strval', $keys ), array_map( 'strval', $ids ) ) );
	}

	/** Terms of one taxonomy assigned to a product, without needing a registered taxonomy.
	 *
	 * @param int    $object_id Product ID.
	 * @param string $taxonomy  Taxonomy.
	 * @return list<int>
	 * @throws CatalogFailure When assignments cannot be read.
	 */
	public static function object_terms( int $object_id, string $taxonomy ): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT tt.term_id FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id', $wpdb->term_relationships, $wpdb->term_taxonomy, $object_id, $taxonomy ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The scoped site's assignments; taxonomy registration belongs to the coordinator.
		if ( '' !== $wpdb->last_error ) {
			throw new CatalogFailure( esc_html__( 'Product attribute terms could not be read. Nothing was copied.', 'stagebridge' ) );
		}
		return array_map( 'intval', (array) $ids );
	}

	/** A term of a definition's taxonomy, read without needing the taxonomy registered.
	 *
	 * @param int $id Term ID.
	 */
	public static function term( int $id ): ?\WP_Term {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT t.term_id, t.name, t.slug, t.term_group, tt.term_taxonomy_id, tt.taxonomy, tt.description, tt.parent, tt.count FROM %i t INNER JOIN %i tt ON tt.term_id = t.term_id WHERE t.term_id = %d AND tt.taxonomy LIKE %s LIMIT 1', $wpdb->terms, $wpdb->term_taxonomy, $id, $wpdb->esc_like( 'pa_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress refuses terms of taxonomies the running request has not registered.
		if ( ! is_object( $row ) || null === self::by_taxonomy( (string) $row->taxonomy ) ) {
			return null;
		}
		foreach ( array( 'term_id', 'term_group', 'term_taxonomy_id', 'parent', 'count' ) as $number ) {
			// The database answers in strings, WordPress's own terms hold numbers.
			$row->$number = (int) $row->$number;
		}
		$row->filter = 'raw';
		return new \WP_Term( $row );
	}

	/** An attribute value a menu link opens, null for anything else. Read the same while WooCommerce is off,
	 * so a link never looks changed by that.
	 *
	 * @param int    $id       Term ID.
	 * @param string $taxonomy Taxonomy the link names.
	 * @throws CatalogFailure When the database does not answer.
	 */
	public static function linked( int $id, string $taxonomy ): ?\WP_Term {
		global $wpdb;
		if ( 0 !== strpos( $taxonomy, 'pa_' ) ) {
			return null;
		}
		$term = self::term( $id );
		if ( null === $term ) {
			// The attribute itself may be newer than the definitions this request has read.
			self::forget();
			$term = self::term( $id );
		}
		if ( null === $term && '' !== $wpdb->last_error ) {
			throw new CatalogFailure( esc_html__( 'Product attribute terms could not be read. Nothing was copied.', 'stagebridge' ) );
		}
		return null !== $term && $term->taxonomy === $taxonomy ? $term : null; // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Both sides are variables.
	}

	/** Term of a taxonomy by slug, as variation choices and defaults store it.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $slug     Term slug.
	 */
	public static function term_by_slug( string $taxonomy, string $slug ): ?int {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT t.term_id FROM %i t INNER JOIN %i tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.slug = %s LIMIT 1', $wpdb->terms, $wpdb->term_taxonomy, $taxonomy, sanitize_title( $slug ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One stored choice of the scoped site.
		return null === $id ? null : (int) $id;
	}

	/** The term of a stored choice (term_by_slug()), for reading many products: the same few choices repeat on every variation, so each is looked
	 * up once until a term of this site changes in this request.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $slug     Term slug.
	 */
	public static function choice( string $taxonomy, string $slug ): ?int {
		$stamp = Catalog::site_key() . ':' . wp_cache_get_last_changed( 'terms' );
		if ( self::$choices['stamp'] !== $stamp || count( self::$choices['ids'] ) >= self::CHOICES ) {
			self::$choices = array(
				'stamp' => $stamp,
				'ids'   => array(),
			);
		}
		$key = $taxonomy . ':' . $slug;
		if ( ! array_key_exists( $key, self::$choices['ids'] ) ) {
			self::$choices['ids'][ $key ] = self::term_by_slug( $taxonomy, $slug );
		}
		return self::$choices['ids'][ $key ];
	}

	/** Term of a taxonomy by name, compared as the database compares names. WordPress allows a second
	 * term with the same name in a non-hierarchical taxonomy; AttributeTermAdapter refuses it itself.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $name     Term name.
	 */
	public static function term_by_name( string $taxonomy, string $name ): ?int {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT t.term_id FROM %i t INNER JOIN %i tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.name = %s LIMIT 1', $wpdb->terms, $wpdb->term_taxonomy, $taxonomy, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One name of the scoped site.
		return null === $id ? null : (int) $id;
	}

	/**
	 * Register a definition's taxonomy for the rest of this request.
	 *
	 * WooCommerce registers attribute taxonomies at init from its definitions.
	 * A definition created earlier in the same request needs this so WordPress
	 * term functions accept it. Later requests use WooCommerce's own
	 * registration. Only called in the destination's own runtime.
	 *
	 * @param string $taxonomy Taxonomy of an existing definition on this site.
	 * @throws CatalogFailure When this site has no such definition.
	 */
	public static function register( string $taxonomy ): void {
		if ( taxonomy_exists( $taxonomy ) ) {
			return;
		}
		$definition = self::by_taxonomy( $taxonomy );
		if ( null === $definition ) {
			throw new CatalogFailure( esc_html__( 'A product attribute this item uses has not arrived on this site yet. Include the attribute in the deployment and plan again.', 'stagebridge' ) );
		}
		register_taxonomy(
			$taxonomy,
			array( 'product' ),
			array(
				'hierarchical' => false,
				'label'        => $definition['label'],
				'public'       => 1 === $definition['public'],
				'query_var'    => false,
				'rewrite'      => false,
				'show_ui'      => false,
				'sort'         => false,
			)
		);
	}

	/** Forget this request's definitions and WooCommerce's own cache after a definition write. */
	public static function invalidate(): void {
		self::forget();
		delete_transient( 'wc_attribute_taxonomies' );
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
		}
	}

	/** Forget only this request's definitions, for example after another request wrote. */
	public static function forget(): void {
		self::$definitions      = array();
		self::$choices['stamp'] = '';
		AttributeIdentities::forget();
	}
}
