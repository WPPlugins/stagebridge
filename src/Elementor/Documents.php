<?php
/**
 * Elementor document meta of a post.
 *
 * @package StageBridge
 */

namespace StageBridge\Elementor;

use StageBridge\WordPress\Portable;
use StageBridge\WordPress\PostCaches;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the Elementor data of one post as portable fields.
 *
 * Fields: data (the decoded _elementor_data tree, references as markers),
 * page_settings (_elementor_page_settings, references as markers),
 * template_type (_elementor_template_type) and version (_elementor_version,
 * the Elementor version that last saved it). Writing also sets the post's
 * edit mode to the builder.
 *
 * Generated data (_elementor_css, _elementor_element_cache, files in
 * uploads/elementor/css) is never read or written here. CssCache clears it
 * once the job has finished, so Elementor rebuilds it.
 *
 * _elementor_data is stored as slashed JSON, exactly as Elementor saves it.
 * Data that is not valid JSON travels as the stored string.
 */
final class Documents {

	/**
	 * Tree translation.
	 *
	 * @var ElementorTree
	 */
	private $tree;

	/**
	 * Constructor.
	 *
	 * @param ElementorTree $tree Tree translation.
	 */
	public function __construct( ElementorTree $tree ) {
		$this->tree = $tree;
	}

	/**
	 * Whether a post is built with Elementor.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function is_built( int $post_id ): bool {
		return Elementor::BUILDER === get_post_meta( $post_id, Elementor::META_EDIT_MODE, true );
	}

	/**
	 * Meta keys read() needs, for a caller that reads them itself.
	 */
	public const META_KEYS = array(
		Elementor::META_EDIT_MODE,
		Elementor::META_DATA,
		Elementor::META_PAGE_SETTINGS,
		Elementor::META_TEMPLATE_TYPE,
		Elementor::META_VERSION,
	);

	/**
	 * A stored template type as Elementor::template_type() gives it.
	 *
	 * @param mixed $type Stored value.
	 */
	private static function clean_type( $type ): string {
		return is_string( $type ) ? $type : '';
	}

	/**
	 * Whether raw meta values say the post is built with Elementor.
	 *
	 * @param array<string, list<string>> $rows Raw meta values of the post by key.
	 */
	public static function rows_built( array $rows ): bool {
		return Elementor::BUILDER === PostCaches::single( $rows, Elementor::META_EDIT_MODE );
	}

	/**
	 * Portable Elementor fields of a post, sorted by name.
	 *
	 * @param int                              $post_id Post ID.
	 * @param array<string, list<string>>|null $rows    Raw meta values of the post by key, when the caller already read them (see META_KEYS); null reads them through WordPress.
	 * @return array{data: array<mixed>|string, page_settings: array<mixed>, template_type: string, version: string}
	 */
	public function read( int $post_id, ?array $rows = null ): array {
		$raw  = null === $rows ? get_post_meta( $post_id, Elementor::META_DATA, true ) : PostCaches::single( $rows, Elementor::META_DATA );
		$data = array();
		if ( is_array( $raw ) ) {
			$data = $raw;
		} elseif ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			$data    = is_array( $decoded ) ? $decoded : $raw;
		}
		if ( is_array( $data ) ) {
			$data = Portable::is_portable( $data ) ? $this->tree->export( $data ) : array();
		}

		$settings = null === $rows ? get_post_meta( $post_id, Elementor::META_PAGE_SETTINGS, true ) : PostCaches::single( $rows, Elementor::META_PAGE_SETTINGS );
		$type     = null === $rows ? Elementor::template_type( $post_id ) : self::clean_type( PostCaches::single( $rows, Elementor::META_TEMPLATE_TYPE ) );
		if ( is_array( $settings ) && Elementor::KIT_TYPE === $type ) {
			$settings = self::portable_kit_settings( $settings );
		}
		$settings = is_array( $settings ) && Portable::is_portable( $settings ) ? $this->tree->export_settings( $settings ) : array();

		$version = null === $rows ? get_post_meta( $post_id, Elementor::META_VERSION, true ) : PostCaches::single( $rows, Elementor::META_VERSION );

		return array(
			'data'          => $data,
			'page_settings' => $settings,
			'template_type' => $type,
			'version'       => is_string( $version ) ? $version : '',
		);
	}

	/**
	 * Local IDs read() would look up for a post, from the raw meta values it was given. Changes nothing.
	 *
	 * @param array<string, list<string>> $rows Raw meta values of the post by key (see META_KEYS).
	 * @return array{post: list<int>, term: list<int>}
	 */
	public function referenced( array $rows ): array {
		$raw  = PostCaches::single( $rows, Elementor::META_DATA );
		$data = array();
		if ( is_array( $raw ) ) {
			$data = $raw;
		} elseif ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			$data    = is_array( $decoded ) ? $decoded : array();
		}
		$settings = PostCaches::single( $rows, Elementor::META_PAGE_SETTINGS );
		// A design read() would drop as not portable is looked up for nothing here, which costs no more than reading it.
		return $this->tree->referenced( $data, is_array( $settings ) ? $settings : array() );
	}

	/**
	 * Review warnings about an exported document: widgets whose numeric IDs are copied as stored (ElementorTree::pro_references()).
	 *
	 * @param array<string, mixed> $payload Exported fields.
	 * @return list<string>
	 */
	public static function warnings( array $payload ): array {
		$data    = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
		$widgets = ElementorTree::pro_references( $data, ElementorTree::definitions() );
		if ( array() === $widgets ) {
			return array();
		}
		return array(
			/* translators: %s: comma separated Elementor widget types, such as posts, loop-grid. */
			sprintf( __( 'Some Elementor widgets here point to items by their number on this site (%s). StageBridge copies those numbers as they are, so they may point to other content or to nothing on the destination. Check this design after the deployment.', 'stagebridge' ), implode( ', ', $widgets ) ),
		);
	}

	/**
	 * Write the Elementor fields of a payload to a post, with this site's IDs.
	 *
	 * Only values that differ are written.
	 *
	 * @param int                  $post_id    Post ID.
	 * @param array<string, mixed> $payload    Payload holding the fields, URLs already detokenized.
	 * @param Unresolved           $unresolved Collects references whose target is not here yet.
	 */
	public function write( int $post_id, array $payload, Unresolved $unresolved ): void {
		$data = $payload['data'] ?? array();
		$json = is_array( $data ) ? (string) wp_json_encode( $this->tree->import( $data, $unresolved, 'data' ) ) : (string) $data;
		if ( get_post_meta( $post_id, Elementor::META_DATA, true ) !== $json ) {
			update_post_meta( $post_id, Elementor::META_DATA, wp_slash( $json ) );
		}

		$settings = isset( $payload['page_settings'] ) && is_array( $payload['page_settings'] ) ? $payload['page_settings'] : array();
		$is_kit   = Elementor::KIT_TYPE === ( $payload['template_type'] ?? '' );
		if ( $is_kit ) {
			$settings = self::portable_kit_settings( $settings );
		}
		$settings = $this->tree->import_settings( $settings, $unresolved, 'page_settings' );
		if ( $is_kit ) {
			$current = get_post_meta( $post_id, Elementor::META_PAGE_SETTINGS, true );
			if ( is_array( $current ) ) {
				// Preserve even empty values, and never introduce absent mirror keys.
				$settings += array_diff_key( $current, self::portable_kit_settings( $current ) );
			}
		}
		if ( array() === $settings ) {
			delete_post_meta( $post_id, Elementor::META_PAGE_SETTINGS );
		} elseif ( get_post_meta( $post_id, Elementor::META_PAGE_SETTINGS, true ) !== $settings ) {
			update_post_meta( $post_id, Elementor::META_PAGE_SETTINGS, wp_slash( $settings ) );
		}

		self::string_meta( $post_id, Elementor::META_TEMPLATE_TYPE, $payload['template_type'] ?? '' );
		self::string_meta( $post_id, Elementor::META_VERSION, $payload['version'] ?? '' );
		self::string_meta( $post_id, Elementor::META_EDIT_MODE, Elementor::BUILDER );
	}

	/**
	 * Kit settings excluding Elementor's automatic mirrors of core options.
	 *
	 * Logo and favicon have option defaults, but are not automatically mirrored
	 * on option updates like blogname and blogdescription (Elementor's kit manager).
	 *
	 * @param array<mixed> $settings Kit settings.
	 * @return array<mixed>
	 */
	private static function portable_kit_settings( array $settings ): array {
		unset( $settings['site_name'], $settings['site_description'] );
		return $settings;
	}

	/**
	 * Set a string meta value, or delete it when empty.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value.
	 */
	private static function string_meta( int $post_id, string $key, $value ): void {
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( '' === $value ) {
			delete_post_meta( $post_id, $key );
		} elseif ( get_post_meta( $post_id, $key, true ) !== $value ) {
			update_post_meta( $post_id, $key, wp_slash( $value ) );
		}
	}
}
