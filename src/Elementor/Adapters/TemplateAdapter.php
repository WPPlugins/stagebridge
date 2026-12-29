<?php
/**
 * Elementor library templates of the free plugin.
 *
 * @package StageBridge
 */

namespace StageBridge\Elementor\Adapters;

use StageBridge\Elementor\CssCache;
use StageBridge\Elementor\Documents;
use StageBridge\Elementor\Elementor;
use StageBridge\Kernel\Contracts\PluginAdapter;
use StageBridge\WordPress\Adapters\PostRecords;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Saved page, section and container templates in Elementor's library
 * (elementor_library posts), with their Elementor data.
 *
 * Payload fields: title, status, slug, date, date_gmt, menu_order, content,
 * and the Elementor fields data, page_settings, template_type and version
 * (see Documents). The library type term follows the template type.
 *
 * Templates of every other type belong to Elementor Pro (theme builder
 * parts such as headers and footers, popups, loop items) and are never
 * discovered, exported or written. Neither are their display conditions.
 * unsupported() lists them for the review, unless an extension's registered
 * adapters carry them (the stagebridge_elementor_handled filter).
 */
final class TemplateAdapter extends PostRecords implements PluginAdapter {

	public const TYPE = 'elementor_template';

	/**
	 * Elementor fields.
	 *
	 * @var Documents
	 */
	private $documents;

	/**
	 * Generated CSS.
	 *
	 * @var CssCache
	 */
	private $css;

	/**
	 * Constructor.
	 *
	 * @param LocalSite $site      The site.
	 * @param Documents $documents Elementor fields.
	 * @param CssCache  $css       Generated CSS of this site.
	 */
	public function __construct( LocalSite $site, Documents $documents, CssCache $css ) {
		parent::__construct( $site );
		$this->documents = $documents;
		$this->css       = $css;
	}

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * Fields merge independently.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}

	/**
	 * Whether a post is an active template of the free plugin.
	 *
	 * @param \WP_Post  $post Post.
	 * @param LocalSite $site The site.
	 */
	public static function is_template( \WP_Post $post, LocalSite $site ): bool {
		return Elementor::LIBRARY === $post->post_type
			&& in_array( $post->post_status, $site->policy()->post_statuses(), true )
			&& Elementor::is_free_template_type( Elementor::template_type( $post->ID ) );
	}

	/**
	 * Whether the post is a template this adapter manages.
	 *
	 * @param \WP_Post $post Post.
	 */
	protected function owns( \WP_Post $post ): bool {
		return self::is_template( $post, $this->site );
	}

	/**
	 * Library posts in any state belong here or to the kit adapter.
	 *
	 * @param string $post_type Post type.
	 */
	protected function handles_post_type( string $post_type ): bool {
		return Elementor::LIBRARY === $post_type;
	}

	/**
	 * Active statuses.
	 *
	 * @return string[]
	 */
	protected function writable_statuses(): array {
		return $this->site->policy()->post_statuses();
	}

	/**
	 * Library post IDs. Discovery keeps the templates this adapter owns.
	 *
	 * @return list<int>
	 */
	protected function discovery_ids(): array {
		return $this->ids_parents_first( array( Elementor::LIBRARY ), $this->site->policy()->post_statuses() );
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Post $post, array $pending ): array {
		$payload = array(
			'title'      => $post->post_title,
			'status'     => $post->post_status,
			'slug'       => $post->post_name,
			'date'       => $post->post_date,
			'date_gmt'   => $post->post_date_gmt,
			'menu_order' => (int) $post->menu_order,
			'content'    => $this->site->blocks()->export( $post->post_content, $pending, 'content' ),
		) + $this->documents->read( $post->ID );
		ksort( $payload, SORT_STRING );
		return $payload;
	}

	/**
	 * Write the template and its Elementor data.
	 *
	 * @param \WP_Post|null        $existing     Template to replace.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Collects references not here yet.
	 * @param string               $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the template type belongs to Elementor Pro.
	 */
	protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int {
		$type = (string) ( $payload['template_type'] ?? '' );
		if ( ! Elementor::is_free_template_type( $type ) ) {
			throw new \InvalidArgumentException( sprintf( 'Elementor template type "%s" is not handled by StageBridge Community.', $type ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$id = $this->save_post(
			array(
				'post_type'     => Elementor::LIBRARY,
				'post_status'   => (string) ( $payload['status'] ?? 'publish' ),
				'post_title'    => (string) ( $payload['title'] ?? '' ),
				'post_name'     => (string) ( $payload['slug'] ?? '' ),
				'post_content'  => $this->site->blocks()->import( (string) ( $payload['content'] ?? '' ), $unresolved, null === $existing ? '' : $existing->post_content, 'content' ),
				'menu_order'    => (int) ( $payload['menu_order'] ?? 0 ),
				'post_date'     => (string) ( $payload['date'] ?? '' ),
				'post_date_gmt' => (string) ( $payload['date_gmt'] ?? '' ),
			),
			$existing,
			$operation_id
		);

		$this->documents->write( $id, $payload, $unresolved );
		if ( taxonomy_exists( Elementor::TYPE_TAXONOMY ) ) {
			wp_set_object_terms( $id, $type, Elementor::TYPE_TAXONOMY );
		}

		return $id;
	}

	/**
	 * Elementor on this site.
	 *
	 * @return array<string, string>
	 */
	public function platform(): array {
		return Elementor::platform();
	}

	/**
	 * Same major Elementor version on both sites.
	 *
	 * @param array<string, string> $source Source platform.
	 */
	public function requirement( array $source ): ?string {
		return Elementor::requirement( $source );
	}

	/**
	 * Fields and nodes are understood.
	 */
	public function compatibility_tier(): string {
		return self::TIER_STRUCTURAL;
	}

	/**
	 * Elementor and Elementor Pro data on this site that StageBridge Community leaves alone.
	 *
	 * @return list<string>
	 */
	public function unsupported(): array {
		global $wpdb;

		/**
		 * Elementor data an extension's registered adapters carry, so the review does not call it left alone.
		 *
		 * Recognised values: "theme_templates" (library templates of every type that is
		 * not a free type or a kit, with their display conditions) and "widget_ids" (IDs
		 * inside widgets of other Elementor plugins, added through the
		 * stagebridge_elementor_references filter). Module contract 1.3.
		 *
		 * @param list<string> $handled Handled parts, none by default.
		 */
		$handled   = (array) apply_filters( 'stagebridge_elementor_handled', array() );
		$templates = ! in_array( 'theme_templates', $handled, true );
		$notes     = array();
		$count     = $templates ? $this->library_count( 'IN', Elementor::PRO_TEMPLATE_TYPES ) : 0;
		if ( $count > 0 ) {
			/* translators: %d: number of templates. */
			$notes[] = sprintf( _n( '%d Elementor Pro template (theme builder parts, popups or loop items) and its display conditions stay as they are on each site.', '%d Elementor Pro templates (theme builder parts, popups or loop items) and their display conditions stay as they are on each site.', $count, 'stagebridge' ), $count );
		} elseif ( $templates && array() !== (array) get_option( Elementor::PRO_CONDITIONS_OPTION, array() ) ) {
			$notes[] = __( 'Elementor Pro display conditions stay as they are on each site.', 'stagebridge' );
		}

		// Types Elementor registers itself, such as its atomic templates, are Elementor's, not Elementor Pro's.
		$other = $templates ? $this->library_count( 'NOT IN', array_merge( Elementor::FREE_TEMPLATE_TYPES, array( Elementor::KIT_TYPE ), Elementor::PRO_TEMPLATE_TYPES ) ) : 0;
		if ( $other > 0 ) {
			/* translators: %d: number of templates. */
			$notes[] = sprintf( _n( '%d Elementor template of a kind StageBridge does not copy stays as it is on each site.', '%d Elementor templates of a kind StageBridge does not copy stay as they are on each site.', $other, 'stagebridge' ), $other );
		}

		$table = $wpdb->prefix . 'e_submissions';
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Runs once when a review is prepared.
			$notes[] = __( 'Elementor Pro form submissions are never copied.', 'stagebridge' );
		}

		if ( '' !== Elementor::pro_version() && ! in_array( 'widget_ids', $handled, true ) ) {
			$notes[] = __( 'Elementor Pro widgets inside pages are copied as they are stored. IDs inside them are not translated, so check them after the deployment.', 'stagebridge' );
		}

		return $notes;
	}

	/**
	 * Library templates in the statuses StageBridge compares whose type is (IN) or is not (NOT IN) one of the given types.
	 *
	 * @param string   $compare IN or NOT IN.
	 * @param string[] $types   Template types.
	 */
	private function library_count( string $compare, array $types ): int {
		return count(
			get_posts(
				array(
					'post_type'      => Elementor::LIBRARY,
					'post_status'    => $this->site->policy()->post_statuses(),
					'fields'         => 'ids',
					'posts_per_page' => -1,
					'no_found_rows'  => true,
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Runs once when a review is prepared.
						array(
							'key'     => Elementor::META_TEMPLATE_TYPE,
							'value'   => $types,
							'compare' => $compare,
						),
					),
				)
			)
		);
	}

	/**
	 * Elementor widgets of the template whose numeric IDs are copied as stored.
	 *
	 * @param string $local_key Post ID.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		try {
			return Documents::warnings( $this->export( $local_key ) );
		} catch ( \RuntimeException $e ) {
			return array();
		}
	}

	/**
	 * Clear the generated CSS of the templates that changed.
	 *
	 * @param string[] $local_keys Post IDs.
	 */
	public function regenerate( array $local_keys ): void {
		$this->css->posts( array_map( 'intval', $local_keys ) );
	}

	/**
	 * The template's title.
	 *
	 * @param string $local_key Post ID.
	 */
	public function label( string $local_key ): string {
		$post = $this->post( $local_key );
		return null !== $post && '' !== $post->post_title ? $post->post_title : $local_key;
	}

	/**
	 * Post type whose addresses these share.
	 *
	 * @param array<string, mixed> $payload Payload.
	 */
	protected function address_type( array $payload ): string {
		unset( $payload );
		return Elementor::LIBRARY;
	}
}
