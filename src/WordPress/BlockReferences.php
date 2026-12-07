<?php
/**
 * Numeric IDs inside post content.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Translates the post, attachment and term IDs that block markup and classic
 * content hold into UUID markers, and back.
 *
 * Only the parts that hold IDs are rewritten, so the rest of the markup is
 * byte for byte what the source site stored:
 *
 * - Attributes of block comment delimiters, by block name and attribute path.
 *   Plugins declare their own blocks with the stagebridge_block_references filter.
 * - The wp-image-{ID} class and data-id attribute of img tags.
 * - The ids and include attributes of gallery shortcodes.
 *
 * In a payload a reference reads stagebridge-ref-{UUID}. When the receiving
 * site does not have the target yet, the marker stays in its content and the
 * UUID is reported as unresolved, so it can be replaced once the target arrives.
 */
final class BlockReferences {

	public const MARKER_PREFIX = 'stagebridge-ref-';

	/**
	 * Reference kinds of attribute paths.
	 */
	public const KIND_POST = 'post';
	public const KIND_TERM = 'term';
	public const KIND_LINK = 'link';

	/**
	 * Core blocks and the attribute paths that hold IDs. "*" matches every element.
	 */
	private const CORE = array(
		'core/image'              => array( 'id' => self::KIND_POST ),
		'core/cover'              => array( 'id' => self::KIND_POST ),
		'core/media-text'         => array( 'mediaId' => self::KIND_POST ),
		'core/video'              => array( 'id' => self::KIND_POST ),
		'core/audio'              => array( 'id' => self::KIND_POST ),
		'core/file'               => array( 'id' => self::KIND_POST ),
		'core/gallery'            => array( 'ids.*' => self::KIND_POST ),
		'core/block'              => array( 'ref' => self::KIND_POST ),
		'core/navigation'         => array( 'ref' => self::KIND_POST ),
		'core/navigation-link'    => array( 'id' => self::KIND_LINK ),
		'core/navigation-submenu' => array( 'id' => self::KIND_LINK ),
		'core/page-list'          => array( 'parentPageID' => self::KIND_POST ),
		'core/latest-posts'       => array( 'categories.*.id' => self::KIND_TERM ),
		'core/query'              => array(
			'query.exclude.*'    => self::KIND_POST,
			'query.parents.*'    => self::KIND_POST,
			'query.taxQuery.*.*' => self::KIND_TERM,
		),
	);

	/**
	 * Block comment delimiter, the same expression WP_Block_Parser uses.
	 */
	private const DELIMITER = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

	/**
	 * Identity translation.
	 *
	 * @var References
	 */
	private $references;

	/**
	 * Block definitions, read on first use.
	 *
	 * @var array<string, array<string, string>>|null
	 */
	private $definitions = null;

	/**
	 * Constructor.
	 *
	 * @param References $references Identity translation.
	 */
	public function __construct( References $references ) {
		$this->references = $references;
	}

	/**
	 * Marker for a UUID.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public static function marker( string $uuid ): string {
		return self::MARKER_PREFIX . $uuid;
	}

	/**
	 * Content with local IDs replaced by markers.
	 *
	 * @param string $content Stored content.
	 */
	public function export( string $content ): string {
		$to_marker = function ( $value, string $kind ) {
			if ( ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) || (int) $value <= 0 ) {
				return $value;
			}
			$uuid = self::KIND_TERM === $kind ? $this->references->term_uuid( (int) $value ) : $this->references->post_uuid( (int) $value );
			return null === $uuid ? null : self::marker( $uuid );
		};

		return $this->translate( $content, $to_marker );
	}

	/**
	 * Local IDs export() would look up, so a caller can load them in one go. Changes nothing.
	 *
	 * @param string $content Stored content.
	 * @return array{post: list<int>, term: list<int>}
	 */
	public function referenced( string $content ): array {
		$found = array(
			'post' => array(),
			'term' => array(),
		);
		$this->translate(
			$content,
			static function ( $value, string $kind ) use ( &$found ) {
				if ( ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && (int) $value > 0 ) {
					$found[ self::KIND_TERM === $kind ? 'term' : 'post' ][] = (int) $value;
				}
				return $value;
			}
		);
		return array(
			'post' => array_values( array_unique( $found['post'] ) ),
			'term' => array_values( array_unique( $found['term'] ) ),
		);
	}

	/**
	 * Content with markers replaced by this site's local IDs.
	 *
	 * @param string     $content    Payload content.
	 * @param Unresolved $unresolved Collects markers whose target is not here yet.
	 */
	public function import( string $content, Unresolved $unresolved ): string {
		if ( false === strpos( $content, self::MARKER_PREFIX ) ) {
			return $content;
		}

		$to_local = function ( $value, string $kind ) use ( $unresolved ) {
			$uuid = is_string( $value ) ? self::uuid_of( $value ) : null;
			if ( null === $uuid ) {
				return $value;
			}
			$local = self::KIND_TERM === $kind ? $this->references->local_term( $uuid ) : $this->references->local_post( $uuid );
			if ( null === $local ) {
				$unresolved->add( 'content', $uuid );
				return $value;
			}
			return $local;
		};

		return $this->translate( $content, $to_local );
	}

	/**
	 * UUID of a marker, or null.
	 *
	 * @param string $value Value.
	 */
	private static function uuid_of( string $value ): ?string {
		return 1 === preg_match( '/^' . self::MARKER_PREFIX . '([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/', $value, $found ) ? $found[1] : null;
	}

	/**
	 * Apply a value translation everywhere content holds IDs.
	 *
	 * @param string                                     $content   Content.
	 * @param callable(mixed, string): (int|string|null) $translate Translates one value of a kind.
	 */
	private function translate( string $content, callable $translate ): string {
		if ( false !== strpos( $content, '<!-- wp:' ) ) {
			$content = (string) preg_replace_callback(
				self::DELIMITER,
				function ( array $found ) use ( $translate ): string {
					return $this->translate_delimiter( $found, $translate );
				},
				$content
			);
		}

		if ( false !== strpos( $content, '<img' ) ) {
			$content = (string) preg_replace_callback(
				'/<img\b[^>]*>/i',
				static function ( array $found ) use ( $translate ): string {
					return (string) preg_replace_callback(
						'/(\bwp-image-|\bdata-id=")((?:\d+)|(?:' . self::MARKER_PREFIX . '[0-9a-f-]{36}))(?=["\s]|$)/',
						static function ( array $part ) use ( $translate ): string {
							$value = ctype_digit( $part[2] ) ? (int) $part[2] : $part[2];
							$new   = $translate( $value, self::KIND_POST );
							return $part[1] . ( null === $new ? '0' : (string) $new );
						},
						$found[0]
					);
				},
				$content
			);
		}

		if ( false !== strpos( $content, '[gallery' ) ) {
			$content = (string) preg_replace_callback(
				'/\[gallery\b[^\]]*\]/',
				static function ( array $found ) use ( $translate ): string {
					return (string) preg_replace_callback(
						'/\b(ids|include)="([^"]*)"/',
						static function ( array $part ) use ( $translate ): string {
							$values = array();
							foreach ( explode( ',', $part[2] ) as $value ) {
								$value    = trim( $value );
								$new      = $translate( ctype_digit( $value ) ? (int) $value : $value, self::KIND_POST );
								$values[] = null === $new ? '0' : (string) $new;
							}
							return $part[1] . '="' . implode( ',', $values ) . '"';
						},
						$found[0]
					);
				},
				$content
			);
		}

		return $content;
	}

	/**
	 * Rewrite the attributes of one block delimiter when they hold IDs.
	 *
	 * @param array<int|string, string>                  $found     Delimiter match.
	 * @param callable(mixed, string): (int|string|null) $translate Value translation.
	 */
	private function translate_delimiter( array $found, callable $translate ): string {
		$json = isset( $found['attrs'] ) ? trim( $found['attrs'] ) : '';
		if ( '' === $json || '' !== ( $found['closer'] ?? '' ) ) {
			return $found[0];
		}

		$name  = ( '' === ( $found['namespace'] ?? '' ) ? 'core/' : $found['namespace'] ) . $found['name'];
		$paths = $this->definitions()[ $name ] ?? array();
		if ( array() === $paths ) {
			return $found[0];
		}

		$attrs = json_decode( $json );
		if ( ! $attrs instanceof \stdClass ) {
			return $found[0];
		}

		$changed = false;
		foreach ( $paths as $path => $kind ) {
			if ( self::KIND_LINK === $kind ) {
				$link = $attrs->kind ?? '';
				if ( 'taxonomy' !== $link && 'post-type' !== $link ) {
					continue;
				}
				$kind = 'taxonomy' === $link ? self::KIND_TERM : self::KIND_POST;
			}
			$attrs = $this->walk( $attrs, explode( '.', $path ), $kind, $translate, $changed );
		}

		if ( ! $changed ) {
			return $found[0];
		}

		return str_replace( $json, serialize_block_attributes( (array) $attrs ), $found[0] );
	}

	/**
	 * Translate the values at a path.
	 *
	 * @param mixed                                      $node      Current node.
	 * @param string[]                                   $segments  Remaining path segments.
	 * @param string                                     $kind      Reference kind.
	 * @param callable(mixed, string): (int|string|null) $translate Value translation.
	 * @param bool                                       $changed   Set when a value changed.
	 * @return mixed
	 */
	private function walk( $node, array $segments, string $kind, callable $translate, bool &$changed ) {
		if ( array() === $segments ) {
			$new = $translate( $node, $kind );
			if ( $new !== $node ) {
				$changed = true;
			}
			return $new;
		}

		$segment = array_shift( $segments );

		if ( $node instanceof \stdClass ) {
			foreach ( get_object_vars( $node ) as $key => $child ) {
				if ( '*' === $segment || (string) $key === $segment ) {
					$node->{$key} = $this->walk( $child, $segments, $kind, $translate, $changed );
				}
			}
		} elseif ( is_array( $node ) ) {
			foreach ( $node as $key => $child ) {
				if ( '*' === $segment || (string) $key === $segment ) {
					$node[ $key ] = $this->walk( $child, $segments, $kind, $translate, $changed );
				}
			}
		}

		return $node;
	}

	/**
	 * Block names and the attribute paths that hold IDs.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function definitions(): array {
		if ( null === $this->definitions ) {
			/**
			 * Block attributes that hold numeric IDs of posts, attachments or terms.
			 *
			 * Keys are block names. Values map an attribute path to "post" (any
			 * post, page or attachment) or "term". Path segments are separated by
			 * dots and "*" matches every element of a list or object.
			 *
			 * @param array<string, array<string, string>> $references Block references.
			 */
			$this->definitions = self::valid_definitions( (array) apply_filters( 'stagebridge_block_references', self::CORE ) );
		}
		return $this->definitions;
	}

	/**
	 * Keep only well formed definitions from filtered data.
	 *
	 * @param array<mixed> $definitions Filtered definitions.
	 * @return array<string, array<string, string>>
	 */
	private static function valid_definitions( array $definitions ): array {
		$clean = array();
		foreach ( $definitions as $block => $paths ) {
			foreach ( is_array( $paths ) ? $paths : array() as $path => $kind ) {
				if ( in_array( $kind, array( self::KIND_POST, self::KIND_TERM, self::KIND_LINK ), true ) && '' !== (string) $path ) {
					$clean[ (string) $block ][ (string) $path ] = $kind;
				}
			}
		}
		return $clean;
	}
}
