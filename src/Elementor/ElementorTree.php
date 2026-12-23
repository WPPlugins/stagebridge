<?php
/**
 * Numeric IDs inside Elementor's JSON tree.
 *
 * @package StageBridge
 */

namespace StageBridge\Elementor;

use StageBridge\WordPress\BlockReferences;
use StageBridge\WordPress\OlderForm;
use StageBridge\WordPress\References;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Translates the local IDs an Elementor document holds into UUID markers, and back.
 *
 * Elementor stores a page as a tree of elements (containers, sections,
 * columns and widgets), each with an "id" of its own, a "settings" object
 * and child "elements". Element IDs are Elementor's own strings and are
 * kept. Inside settings, these hold local IDs of other resources:
 *
 * - Every media control value: an object with both "url" and "id", for
 *   example an image, a background image or each image of a gallery. The
 *   ID is an attachment.
 * - Widget settings by widget type and path, for example the template ID
 *   of the Template widget or the menu of the WordPress menu widget.
 *   Plugins can add theirs with the stagebridge_elementor_references filter.
 *   A setting can name a term by its term ID or by its term_taxonomy_id
 *   (KIND_TERM_TAXONOMY, as Elementor Pro's query controls store terms).
 *   Either way the term travels as its UUID and is written back in the same
 *   form with the receiving site's numbers.
 * - HTML settings, such as the text editor, whose images carry wp-image-{ID}
 *   classes. These are translated like post content (BlockReferences).
 *
 * In a payload a reference reads stagebridge-ref-{UUID} when Elementor
 * stored a number and stagebridge-refstr-{UUID} when it stored a numeric
 * string, so the destination stores the same type. A reference whose
 * target is gone, such as a deleted image, travels as an empty string. A
 * reference whose target is on the site but that no adapter carries (an
 * Elementor atomic template, an Elementor Pro template without StageBridge
 * Pro, a term of a taxonomy StageBridge does not copy) is copied as stored,
 * like every ID StageBridge does not translate, and pro_references() lists
 * its widget so the review says so. It is never blanked: the page would lose
 * an embed that is still there. A reference whose target is not on the
 * receiving site yet keeps its marker there and is reported as unresolved,
 * to be replaced when the target arrives. Everything else in the tree is
 * kept as Elementor stored it.
 *
 * Widgets of Elementor Pro are kept as stored. Their references are not
 * translated, because Pro adapters belong to StageBridge Pro, apart from
 * media controls and any rule a site adds with the filter. pro_references()
 * finds the Pro widgets of an exported tree that still name other content
 * by numeric ID, so the review can say so.
 */
final class ElementorTree {

	public const KIND_POST          = 'post';
	public const KIND_TERM          = 'term';
	public const KIND_TERM_TAXONOMY = 'term_taxonomy';
	public const KIND_HTML          = 'html';

	private const PREFIX_NUMBER = 'stagebridge-ref-';
	private const PREFIX_STRING = 'stagebridge-refstr-';

	/**
	 * Widget types of Elementor Pro. Types starting with PRO_PREFIXES are Pro widgets too.
	 */
	private const PRO_WIDGETS = array(
		'animated-headline',
		'archive-posts',
		'author-box',
		'blockquote',
		'breadcrumbs',
		'call-to-action',
		'code-highlight',
		'countdown',
		'facebook-button',
		'facebook-comments',
		'facebook-embed',
		'facebook-page',
		'flip-box',
		'form',
		'gallery',
		'global',
		'hotspot',
		'login',
		'loop-carousel',
		'loop-grid',
		'lottie',
		'media-carousel',
		'mega-menu',
		'nav-menu',
		'nested-carousel',
		'off-canvas',
		'paypal-button',
		'portfolio',
		'post-comments',
		'post-info',
		'post-navigation',
		'posts',
		'price-list',
		'price-table',
		'progress-tracker',
		'reviews',
		'search',
		'search-form',
		'share-buttons',
		'sitemap',
		'slides',
		'stripe-button',
		'table-of-contents',
		'taxonomy-filter',
		'template',
		'testimonial-carousel',
		'video-playlist',
	);

	/**
	 * Widget type prefixes of Elementor Pro: theme builder and WooCommerce widgets.
	 */
	private const PRO_PREFIXES = array( 'theme-', 'woocommerce-', 'wc-' );

	/**
	 * Settings that look like IDs but are not references: repeater item IDs and the CSS ID.
	 */
	private const NOT_REFERENCES = array( '_id', '_element_id' );

	/**
	 * Widget settings of the free plugin that hold IDs, by widget type and path. "*" matches every element.
	 */
	private const WIDGETS = array(
		'template'              => array( 'template_id' => self::KIND_POST ),
		'text-editor'           => array( 'editor' => self::KIND_HTML ),
		'shortcode'             => array( 'shortcode' => self::KIND_HTML ),
		'wp-widget-nav_menu'    => array( 'wp.nav_menu' => self::KIND_TERM ),
		'wp-widget-media_image' => array( 'wp.attachment_id' => self::KIND_POST ),
		'wp-widget-text'        => array( 'wp.text' => self::KIND_HTML ),
	);

	/**
	 * Identity translation.
	 *
	 * @var References
	 */
	private $references;

	/**
	 * HTML translation.
	 *
	 * @var BlockReferences
	 */
	private $blocks;

	/**
	 * Widget definitions, read on first use.
	 *
	 * @var array<string, array<string, string>>|null
	 */
	private $widgets = null;

	/**
	 * Constructor.
	 *
	 * @param References      $references Identity translation.
	 * @param BlockReferences $blocks     HTML translation.
	 */
	public function __construct( References $references, BlockReferences $blocks ) {
		$this->references = $references;
		$this->blocks     = $blocks;
	}

	/**
	 * Marker of a UUID.
	 *
	 * @param string $uuid   Resource UUID.
	 * @param bool   $as_string Whether Elementor stored the ID as a numeric string.
	 */
	public static function marker( string $uuid, bool $as_string ): string {
		return ( $as_string ? self::PREFIX_STRING : self::PREFIX_NUMBER ) . $uuid;
	}

	/**
	 * Elements with local IDs replaced by markers.
	 *
	 * @param array<mixed> $elements Stored elements.
	 * @return array<mixed>
	 */
	public function export( array $elements ): array {
		return $this->elements( $elements, $this->exporter(), array( $this->blocks, 'export' ) );
	}

	/**
	 * Page or kit settings with local IDs replaced by markers.
	 *
	 * @param array<mixed> $settings Stored settings.
	 * @return array<mixed>
	 */
	public function export_settings( array $settings ): array {
		return $this->media( $settings, $this->exporter() );
	}

	/**
	 * Local IDs export() and export_settings() would look up, so they can be loaded in one go. Changes nothing.
	 *
	 * @param array<mixed> $elements Stored elements.
	 * @param array<mixed> $settings Stored page or kit settings.
	 * @return array{post: list<int>, term: list<int>}
	 */
	public function referenced( array $elements, array $settings = array() ): array {
		$found  = array(
			'post'          => array(),
			'term'          => array(),
			'term_taxonomy' => array(),
		);
		$value  = static function ( $value, string $kind ) use ( &$found ) {
			if ( ( is_int( $value ) || ( is_string( $value ) && '' !== $value && ctype_digit( $value ) ) ) && (int) $value > 0 ) {
				$bucket                           = self::KIND_TERM === $kind ? 'term' : ( self::KIND_TERM_TAXONOMY === $kind ? 'term_taxonomy' : 'post' );
				$found[ $bucket ][ (int) $value ] = true;
			}
			return $value;
		};
		$blocks = $this->blocks;
		$this->elements(
			$elements,
			$value,
			static function ( string $html ) use ( $blocks, &$found ): string {
				foreach ( $blocks->referenced( $html ) as $kind => $ids ) {
					foreach ( $ids as $id ) {
						$found[ $kind ][ $id ] = true;
					}
				}
				return $html;
			}
		);
		$this->media( $settings, $value );
		if ( array() !== $found['term_taxonomy'] ) {
			// The terms behind term_taxonomy_ids, in one query.
			$terms = get_terms(
				array(
					'term_taxonomy_id' => array_keys( $found['term_taxonomy'] ),
					'hide_empty'       => false,
					'fields'           => 'ids',
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term_id ) {
				$found['term'][ (int) $term_id ] = true;
			}
		}
		return array(
			'post' => array_keys( $found['post'] ),
			'term' => array_keys( $found['term'] ),
		);
	}

	/**
	 * Widget types in an exported tree whose settings still name content by numeric ID.
	 *
	 * Every reference StageBridge translates is a marker or an empty string
	 * in an exported tree, so a positive number left under an ID setting
	 * (a key "id" or "ids", ending in "_id" or "_ids", or the "templateID"
	 * of a global widget) of an Elementor Pro widget is copied as stored.
	 * Dynamic tags are an Elementor Pro feature, and their settings are
	 * never translated, so an ID inside a dynamic tag (the popup of a link,
	 * a fallback image) counts in every widget. So does a positive number at
	 * a path the widget definitions map or in a media control: the exporter
	 * copies it as stored only when its target is on the site but no adapter
	 * carries it.
	 *
	 * @param array<mixed>                         $elements Exported elements.
	 * @param array<string, array<string, string>> $widgets  Widget definitions the tree was exported with (definitions()).
	 * @return list<string> Widget types, sorted.
	 */
	public static function pro_references( array $elements, array $widgets = self::WIDGETS ): array {
		$found = array();
		self::collect_pro( $elements, $widgets, $found );
		$types = array_keys( $found );
		sort( $types, SORT_STRING );
		return $types;
	}

	/**
	 * Collect the widget types of pro_references().
	 *
	 * @param array<mixed>                         $elements Elements.
	 * @param array<string, array<string, string>> $widgets  Widget definitions.
	 * @param array<string, bool>                  $found    Widget types found so far.
	 */
	private static function collect_pro( array $elements, array $widgets, array &$found ): void {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$widget   = isset( $element['widgetType'] ) && is_string( $element['widgetType'] ) ? $element['widgetType'] : '';
			$settings = isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : array();
			if ( '' !== $widget ) {
				$pro = self::is_pro_widget( $widget );
				if ( ( $pro && ( self::holds_ids( $settings ) || self::is_id( $element['templateID'] ?? null ) ) ) || self::dynamic_holds_ids( $settings ) || self::keeps_ids( $settings, $widgets[ $widget ] ?? array() ) ) {
					$found[ $widget ] = true;
				}
			}
			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				self::collect_pro( $element['elements'], $widgets, $found );
			}
		}
	}

	/**
	 * Whether a widget type belongs to Elementor Pro.
	 *
	 * @param string $widget Widget type.
	 */
	private static function is_pro_widget( string $widget ): bool {
		if ( in_array( $widget, self::PRO_WIDGETS, true ) ) {
			return true;
		}
		foreach ( self::PRO_PREFIXES as $prefix ) {
			if ( 0 === strpos( $widget, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether settings or part of them hold a numeric ID under an ID setting.
	 *
	 * @param array<mixed> $node Settings or part of them.
	 */
	private static function holds_ids( array $node ): bool {
		foreach ( $node as $key => $child ) {
			if ( is_string( $key ) && self::is_id_key( $key ) && self::is_id( $child ) ) {
				return true;
			}
			if ( is_array( $child ) && '__dynamic__' !== $key && self::holds_ids( $child ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether exported settings still hold a numeric ID at a mapped path or in a media control: one copied as stored.
	 *
	 * @param array<mixed>          $settings Exported widget settings.
	 * @param array<string, string> $paths    The widget's mapped paths and their kinds.
	 */
	private static function keeps_ids( array $settings, array $paths ): bool {
		foreach ( $paths as $path => $kind ) {
			if ( self::KIND_HTML !== $kind && self::path_holds_id( $settings, explode( '.', $path ) ) ) {
				return true;
			}
		}
		return self::media_holds_ids( $settings );
	}

	/**
	 * Whether a value at a path is a numeric ID.
	 *
	 * @param mixed    $node     Current node.
	 * @param string[] $segments Remaining path segments; "*" matches every key.
	 */
	private static function path_holds_id( $node, array $segments ): bool {
		if ( array() === $segments ) {
			return self::is_id( $node );
		}
		if ( ! is_array( $node ) ) {
			return false;
		}
		$segment = array_shift( $segments );
		foreach ( $node as $key => $child ) {
			if ( ( '*' === $segment || (string) $key === $segment ) && self::path_holds_id( $child, $segments ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a media control value (an object with "url" and "id") in settings or part of them holds a numeric ID.
	 *
	 * @param array<mixed> $node Settings or part of them.
	 */
	private static function media_holds_ids( array $node ): bool {
		if ( array_key_exists( 'id', $node ) && array_key_exists( 'url', $node ) && ! is_array( $node['id'] ) && self::is_id( $node['id'] ) ) {
			return true;
		}
		foreach ( $node as $child ) {
			if ( is_array( $child ) && self::media_holds_ids( $child ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the dynamic tags of a widget's settings hold a numeric ID.
	 *
	 * A dynamic tag is stored as a shortcode like string whose settings
	 * attribute is URL encoded JSON. Popup tags name the popup under "popup".
	 *
	 * @param array<mixed> $settings Widget settings.
	 */
	private static function dynamic_holds_ids( array $settings ): bool {
		$dynamic = isset( $settings['__dynamic__'] ) && is_array( $settings['__dynamic__'] ) ? $settings['__dynamic__'] : array();
		foreach ( $dynamic as $tag ) {
			if ( ! is_string( $tag ) || ! preg_match_all( '/settings="([^"]*)"/', $tag, $found ) ) {
				continue;
			}
			foreach ( $found[1] as $encoded ) {
				$decoded = json_decode( rawurldecode( $encoded ), true );
				if ( ! is_array( $decoded ) ) {
					continue;
				}
				if ( self::is_id( $decoded['popup'] ?? null ) || self::holds_ids( $decoded ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a settings key names IDs.
	 *
	 * @param string $key Settings key.
	 */
	private static function is_id_key( string $key ): bool {
		if ( in_array( $key, self::NOT_REFERENCES, true ) ) {
			return false;
		}
		return 1 === preg_match( '/(^|_)ids?$/', $key ) || 'templateID' === $key;
	}

	/**
	 * Whether a value is a positive numeric ID, a comma separated list of them or a list holding one.
	 *
	 * @param mixed $value Value.
	 */
	private static function is_id( $value ): bool {
		if ( is_int( $value ) ) {
			return $value > 0;
		}
		if ( is_string( $value ) ) {
			return 1 === preg_match( '/^\s*\d+(\s*,\s*\d+)*\s*$/', $value ) && 0 < (int) max( array_map( 'intval', explode( ',', $value ) ) );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $child ) {
				if ( ( is_int( $child ) || is_string( $child ) ) && self::is_id( $child ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Elements with markers replaced by this site's local IDs.
	 *
	 * @param array<mixed> $elements   Payload elements.
	 * @param Unresolved   $unresolved Collects markers whose target is not here yet.
	 * @param string       $field      Payload field, for the unresolved record.
	 * @return array<mixed>
	 */
	public function import( array $elements, Unresolved $unresolved, string $field ): array {
		$blocks = $this->blocks;
		return $this->elements(
			$elements,
			$this->importer( $unresolved, $field ),
			static function ( string $html ) use ( $blocks, $unresolved ): string {
				return $blocks->import( $html, $unresolved );
			}
		);
	}

	/**
	 * Page or kit settings with markers replaced by this site's local IDs.
	 *
	 * @param array<mixed> $settings   Payload settings.
	 * @param Unresolved   $unresolved Collects markers whose target is not here yet.
	 * @param string       $field      Payload field.
	 * @return array<mixed>
	 */
	public function import_settings( array $settings, Unresolved $unresolved, string $field ): array {
		return $this->media( $settings, $this->importer( $unresolved, $field ) );
	}

	/**
	 * Value translation for exports.
	 *
	 * @return callable(mixed, string): mixed
	 */
	private function exporter(): callable {
		return function ( $value, string $kind ) {
			$string = is_string( $value );
			if ( ! ( is_int( $value ) || ( $string && '' !== $value && ctype_digit( $value ) ) ) || (int) $value <= 0 ) {
				return $value;
			}
			$id = (int) $value;
			if ( self::KIND_TERM_TAXONOMY === $kind ) {
				// False means no such entry. Anything else is a term that is here, also a WP_Error for one whose taxonomy this request has not registered.
				$term = get_term_by( 'term_taxonomy_id', $id );
				$here = false !== $term;
				$uuid = $term instanceof \WP_Term ? $this->references->term_uuid( (int) $term->term_id ) : null;
			} elseif ( self::KIND_TERM === $kind ) {
				$term = get_term( $id );
				$here = $term instanceof \WP_Term || is_wp_error( $term );
				$uuid = $here ? $this->references->term_uuid( $id ) : null;
			} else {
				$here = get_post( $id ) instanceof \WP_Post;
				$uuid = ( $here ? $this->references->post_uuid( $id ) : null ) ?? $this->references->removed_record_uuid( $id, BlockReferences::named_type( $kind ) );
			}
			if ( null !== $uuid ) {
				return self::marker( $uuid, $string );
			}
			// Gone travels as nothing. Here but carried by no adapter is copied as stored, and the review lists its widget.
			return $here ? $value : '';
		};
	}

	/**
	 * Value translation for imports.
	 *
	 * @param Unresolved $unresolved Collects markers whose target is not here yet.
	 * @param string     $field      Payload field.
	 * @return callable(mixed, string): mixed
	 */
	private function importer( Unresolved $unresolved, string $field ): callable {
		return function ( $value, string $kind ) use ( $unresolved, $field ) {
			if ( ! is_string( $value ) || 1 !== preg_match( '/^stagebridge-ref(str)?-([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/', $value, $found ) ) {
				return $value;
			}
			$local = self::KIND_TERM === $kind || self::KIND_TERM_TAXONOMY === $kind ? $this->references->local_term( $found[2] ) : ( $this->references->local_post( $found[2] ) ?? $this->references->trashed_record( $found[2], BlockReferences::named_type( $kind ) ) );
			if ( null !== $local && self::KIND_TERM_TAXONOMY === $kind ) {
				$term  = get_term( $local );
				$local = $term instanceof \WP_Term ? (int) $term->term_taxonomy_id : null;
			}
			if ( null === $local ) {
				$unresolved->add( $field, $found[2] );
				return $value;
			}
			return '' === $found[1] ? $local : (string) $local;
		};
	}

	/**
	 * Translate a list of elements and their children.
	 *
	 * @param array<mixed>                   $elements Elements.
	 * @param callable(mixed, string): mixed $value    Value translation.
	 * @param callable(string): string       $html     HTML translation.
	 * @return array<mixed>
	 */
	private function elements( array $elements, callable $value, callable $html ): array {
		foreach ( $elements as $index => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( isset( $element['settings'] ) && is_array( $element['settings'] ) ) {
				$widget = isset( $element['widgetType'] ) && is_string( $element['widgetType'] ) ? $element['widgetType'] : '';
				$paths  = OlderForm::is_on() && in_array( $widget, OlderForm::WIDGETS, true ) ? array() : $this->widgets()[ $widget ] ?? array();
				foreach ( $paths as $path => $kind ) {
					$element['settings'] = $this->walk( $element['settings'], explode( '.', $path ), $kind, $value, $html );
				}
				$element['settings'] = $this->media( $element['settings'], $value );
			}
			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$element['elements'] = $this->elements( $element['elements'], $value, $html );
			}
			$elements[ $index ] = $element;
		}
		return $elements;
	}

	/**
	 * Translate the ID of every media control value: any object with both "url" and "id".
	 *
	 * @param array<mixed>                   $node  Settings or part of them.
	 * @param callable(mixed, string): mixed $value Value translation.
	 * @return array<mixed>
	 */
	private function media( array $node, callable $value ): array {
		if ( array_key_exists( 'id', $node ) && array_key_exists( 'url', $node ) && ! is_array( $node['id'] ) ) {
			$node['id'] = $value( $node['id'], self::KIND_POST );
		}
		foreach ( $node as $key => $child ) {
			if ( is_array( $child ) ) {
				$node[ $key ] = $this->media( $child, $value );
			}
		}
		return $node;
	}

	/**
	 * Translate the values at a path.
	 *
	 * @param mixed                          $node     Current node.
	 * @param string[]                       $segments Remaining path segments.
	 * @param string                         $kind     Reference kind.
	 * @param callable(mixed, string): mixed $value    Value translation.
	 * @param callable(string): string       $html     HTML translation.
	 * @return mixed
	 */
	private function walk( $node, array $segments, string $kind, callable $value, callable $html ) {
		if ( array() === $segments ) {
			if ( self::KIND_HTML === $kind ) {
				return is_string( $node ) ? $html( $node ) : $node;
			}
			return $value( $node, $kind );
		}
		if ( ! is_array( $node ) ) {
			return $node;
		}

		$segment = array_shift( $segments );
		foreach ( $node as $key => $child ) {
			if ( '*' === $segment || (string) $key === $segment ) {
				$node[ $key ] = $this->walk( $child, $segments, $kind, $value, $html );
			}
		}
		return $node;
	}

	/**
	 * Widget types and the setting paths that hold IDs.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function widgets(): array {
		if ( null === $this->widgets ) {
			$this->widgets = self::definitions();
		}
		return $this->widgets;
	}

	/**
	 * Widget types and the setting paths that hold IDs, as the filter returns them now.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function definitions(): array {
		/**
		 * Elementor widget settings that hold numeric IDs of posts, attachments or terms, or HTML.
		 *
		 * Keys are widget types. Values map a settings path to "post" (any
		 * post, template or attachment), "term" (a term or menu by its term
		 * ID), "term_taxonomy" (a term by its term_taxonomy_id, since module
		 * contract 1.4) or "html" (markup with wp-image classes).
		 * "post:" and a post type names a plugin's own record, such as a form. Path segments are separated by
		 * dots and "*" matches every element of a list or object. Media
		 * controls (objects with "url" and "id") are translated anyway.
		 *
		 * @param array<string, array<string, string>> $widgets Widget references.
		 */
		return self::clean_widgets( apply_filters( 'stagebridge_elementor_references', self::WIDGETS ) );
	}

	/**
	 * Widget definitions a filter returned, with everything malformed dropped.
	 *
	 * @param mixed $filtered Whatever the filter callbacks returned.
	 * @return array<string, array<string, string>>
	 */
	private static function clean_widgets( $filtered ): array {
		$clean = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $widget => $paths ) {
			foreach ( is_array( $paths ) ? $paths : array() as $path => $kind ) {
				if ( ( in_array( $kind, array( self::KIND_POST, self::KIND_TERM, self::KIND_TERM_TAXONOMY, self::KIND_HTML ), true ) || ( is_string( $kind ) && 1 === preg_match( '/^post:./', $kind ) ) ) && '' !== (string) $path ) {
					$clean[ (string) $widget ][ (string) $path ] = $kind;
				}
			}
		}
		return $clean;
	}
}
