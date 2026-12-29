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
 * - The attributes of other shortcodes that name one record of a plugin, such as a form. Plugins declare
 *   theirs with the stagebridge_shortcode_references filter.
 *
 * In a payload a reference reads stagebridge-ref-{UUID}. When the receiving
 * site does not have the target yet, the UUID is reported as unresolved, so it
 * can be filled in once the target arrives. A picture or file is then left out
 * of the content, as if it came from another site, and what the tag said is kept
 * beside the unresolved UUID (HeldTags). Any other marker stays in the content:
 * a query or navigation block without its target would show something else.
 */
final class BlockReferences {

	public const MARKER_PREFIX = 'stagebridge-ref-';

	/**
	 * Reference kinds of attribute paths.
	 */
	public const KIND_POST = 'post';
	/** A post whose ID the block keeps as text. */
	public const KIND_POST_TEXT = 'post-text';
	public const KIND_TERM      = 'term';
	public const KIND_LINK      = 'link';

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

	/** Blocks that show a picture or file by its address, and work without its ID. */
	private const MEDIA = array( 'core/image', 'core/cover', 'core/media-text', 'core/video', 'core/audio', 'core/file', 'core/gallery' );

	/** Stands for a value that is left out, while content is translated. */
	private const OMITTED = 'stagebridge-omitted';

	/** Digits from which a number under a shortcode's ID may be a code instead, as Contact Form 7's hashes are. */
	private const CODE_LENGTH = 7;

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
	 * Shortcodes that name a record, read on first use: tag, attribute, post type.
	 *
	 * @var array<string, array<string, string>>|null
	 */
	private $shortcodes = null;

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
	 * @param string                      $content Stored content.
	 * @param array<string, list<string>> $pending Waiting references of the resource.
	 * @param string                      $part    Part of the resource this content is, as given to import().
	 */
	public function export( string $content, array $pending = array(), string $part = '' ): string {
		return $this->translate( HeldTags::restore( $content, $pending, $part ), $this->to_marker() );
	}

	/**
	 * Translation of a local ID into a marker: null for an ID that names nothing StageBridge knows.
	 *
	 * @return callable(mixed, string): (int|string|null)
	 */
	private function to_marker(): callable {
		return function ( $value, string $kind ) {
			if ( ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) || (int) $value <= 0 ) {
				return $value;
			}
			$uuid = self::KIND_TERM === $kind ? $this->references->term_uuid( (int) $value ) : ( $this->references->post_uuid( (int) $value ) ?? $this->references->removed_record_uuid( (int) $value, self::named_type( $kind ) ) );
			return null === $uuid ? null : self::marker( $uuid );
		};
	}

	/**
	 * Tags of stored content that name an ID StageBridge does not know, such as a picture deleted from the
	 * library long ago, by what export() makes of them. A payload cannot carry such an ID, because on another
	 * site it could name something else.
	 *
	 * @param string $content Stored content.
	 * @return array<string, list<string>>
	 */
	private function unknown_tags( string $content ): array {
		$found     = array();
		$unknown   = false;
		$to_marker = $this->to_marker();
		$this->translate(
			$content,
			static function ( $value, string $kind ) use ( $to_marker, &$unknown ) {
				$new     = $to_marker( $value, $kind );
				$unknown = $unknown || ( null === $new && null !== $value );
				return $new;
			},
			static function ( string $before, string $after ) use ( &$found, &$unknown ): string {
				/**
				 * Set by the translation of this tag.
				 *
				 * @var bool $unknown
				 */
				if ( $unknown ) {
					$found[ $after ][] = $before;
				}
				$unknown = false;
				return $after;
			}
		);
		return $found;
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
	 * @param string      $content    Payload content.
	 * @param Unresolved  $unresolved Collects markers whose target is not here yet.
	 * @param string|null $existing   Content this replaces: a tag that stays as it is keeps an ID StageBridge does not know.
	 * @param string      $part       Part of the resource this content is, when the caller gives the resource's
	 *                                waiting references to export(). Without it every marker stays in the content.
	 */
	public function import( string $content, Unresolved $unresolved, ?string $existing = null, string $part = '' ): string {
		$known = null === $existing || '' === $existing || 1 !== preg_match( '/null|(?:(?<!\d)|u002[27])0(?!\d)/', $content ) ? array() : $this->unknown_tags( $existing );
		if ( array() === $known && false === strpos( $content, self::MARKER_PREFIX ) ) {
			return $content;
		}

		$omit     = '' !== $part;
		$omitted  = false;
		$to_local = function ( $value, string $kind, bool $media ) use ( $unresolved, &$omit, &$omitted ) {
			$uuid = is_string( $value ) ? self::uuid_of( $value ) : null;
			if ( null === $uuid ) {
				return $value;
			}
			$local = self::KIND_TERM === $kind ? $this->references->local_term( $uuid ) : ( $this->references->local_post( $uuid ) ?? $this->references->trashed_record( $uuid, self::named_type( $kind ) ) );
			if ( null === $local ) {
				$unresolved->add( 'content', $uuid );
				if ( ! $media || ! $omit ) {
					return $value;
				}
				$omitted = true;
				return self::OMITTED;
			}
			return 0 === strpos( $kind, self::KIND_POST_TEXT ) ? (string) $local : $local;
		};

		$tags  = new HeldTags();
		$left  = $known;
		$each  = static function ( string $before, string $after ) use ( $tags, &$left, &$omitted ): string {
			if ( ! empty( $left[ $before ] ) ) {
				$after   = (string) array_shift( $left[ $before ] );
				$omitted = false;
			}
			$tags->add( $before, $after, $omitted );
			$omitted = false;
			return $after;
		};
		$local = $this->translate( $content, $to_local, $each );
		if ( ! $tags->holds() ) {
			return $local;
		}

		// Only when the content reads as the payload again: otherwise the site would look changed.
		$held = array( HeldTags::FIELD . $part => $tags->stored() );
		if ( $this->export( $local, $held, $part ) === $content ) {
			$unresolved->hold( HeldTags::FIELD . $part, $tags->stored() );
			return $local;
		}
		$omit = false;
		$left = $known;
		return $this->translate( $content, $to_local, $each );
	}

	/**
	 * Post type a kind names, as in "post:wpforms", or ''.
	 *
	 * @param string $kind Kind.
	 */
	public static function named_type( string $kind ): string {
		$parts = explode( ':', $kind, 2 );
		return $parts[1] ?? '';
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
	 * @param string                                           $content   Content.
	 * @param callable(mixed, string, bool): (int|string|null) $translate Translates one value of a kind. The last
	 *                                                                    argument says that the place can do without it.
	 * @param callable(string, string): string|null            $each      Sees every tag before and after, returns what to write.
	 */
	private function translate( string $content, callable $translate, ?callable $each = null ): string {
		$each = $each ?? static function ( string $before, string $after ): string {
			return $after;
		};
		if ( false !== strpos( $content, '<!-- wp:' ) ) {
			$content = (string) preg_replace_callback(
				self::DELIMITER,
				function ( array $found ) use ( $translate, $each ): string {
					return $each( $found[0], $this->translate_delimiter( $found, $translate ) );
				},
				$content
			);
		}

		if ( false !== strpos( $content, '<img' ) ) {
			$content = (string) preg_replace_callback(
				'/<img\b[^>]*>/i',
				static function ( array $found ) use ( $translate, $each ): string {
					$tag = (string) preg_replace_callback(
						'/(\bwp-image-|\bdata-id=")((?:\d+)|(?:' . self::MARKER_PREFIX . '[0-9a-f-]{36}))(?=["\s]|$)/',
						static function ( array $part ) use ( $translate ): string {
							$value = ctype_digit( $part[2] ) ? (int) $part[2] : $part[2];
							$new   = $translate( $value, self::KIND_POST, true );
							return $part[1] . ( null === $new ? '0' : (string) $new );
						},
						$found[0]
					);
					return $each( $found[0], self::without_omitted( $tag ) );
				},
				$content
			);
		}

		if ( false !== strpos( $content, '[gallery' ) ) {
			$content = (string) preg_replace_callback(
				'/\[gallery\b[^\]]*\]/',
				static function ( array $found ) use ( $translate, $each ): string {
					$tag = (string) preg_replace_callback(
						'/\b(ids|include)="([^"]*)"/',
						static function ( array $part ) use ( $translate ): string {
							$values = array();
							foreach ( explode( ',', $part[2] ) as $value ) {
								$value    = trim( $value );
								$new      = $translate( ctype_digit( $value ) ? (int) $value : $value, self::KIND_POST, true );
								$values[] = null === $new ? '0' : (string) $new;
							}
							return $part[1] . '="' . implode( ',', array_diff( $values, array( self::OMITTED ) ) ) . '"';
						},
						$found[0]
					);
					return $each( $found[0], $tag );
				},
				$content
			);
		}

		return OlderForm::is_on() || false === strpos( $content, '[' ) ? $content : $this->translate_shortcodes( $content, $translate, $each );
	}

	/**
	 * An img tag without the parts whose value is left out.
	 *
	 * @param string $tag Tag.
	 */
	private static function without_omitted( string $tag ): string {
		if ( false === strpos( $tag, self::OMITTED ) ) {
			return $tag;
		}
		$tag = (string) preg_replace( array( '/\s*\bdata-id="' . self::OMITTED . '"/', '/\s*\bwp-image-' . self::OMITTED . '/' ), '', $tag );
		return (string) preg_replace( array( '/\sclass="\s*"/', '/(\sclass=")\s+/' ), array( '', '$1' ), $tag );
	}

	/**
	 * Translate the declared shortcode attributes.
	 *
	 * @param string                                           $content   Content.
	 * @param callable(mixed, string, bool): (int|string|null) $translate Translates one value of a kind.
	 * @param callable(string, string): string                 $each      Sees every shortcode before and after.
	 */
	private function translate_shortcodes( string $content, callable $translate, callable $each ): string {
		foreach ( $this->shortcodes() as $tag => $attributes ) {
			if ( false === strpos( $content, '[' . $tag ) ) {
				continue;
			}
			$content = (string) preg_replace_callback(
				'/\[' . preg_quote( $tag, '/' ) . '(?=\s)[^\]]*\]/',
				static function ( array $found ) use ( $attributes, $translate, $each ): string {
					$text = $found[0];
					foreach ( $attributes as $name => $post_type ) {
						// Quoted either way, bare, or with the quotes a block's attributes escape.
						$text = (string) preg_replace_callback(
							'/(\s' . preg_quote( $name, '/' ) . '\s*=\s*(?:"|\'|\\\\"|\\\\u0022)?)(\d+|' . self::MARKER_PREFIX . '[0-9a-f-]{36})(?=["\'\\\\\s\]]|$)/',
							static function ( array $part ) use ( $post_type, $translate ): string {
								if ( ctype_digit( $part[2] ) && strlen( $part[2] ) >= self::CODE_LENGTH && get_post_type( (int) $part[2] ) !== $post_type ) {
									return $part[0];
								}
								$new = $translate( ctype_digit( $part[2] ) ? (int) $part[2] : $part[2], self::KIND_POST . ':' . $post_type, false );
								return $part[1] . ( null === $new ? '0' : (string) $new );
							},
							$text
						);
					}
					return $each( $found[0], $text );
				},
				$content
			);
		}
		return $content;
	}

	/**
	 * Shortcodes that name one record of a plugin by its number.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function shortcodes(): array {
		if ( null === $this->shortcodes ) {
			/**
			 * Shortcode attributes that hold the numeric ID of a post.
			 *
			 * Keys are shortcode tags. Values map an attribute to the post type its number names.
			 *
			 * @param array<string, array<string, string>> $references Shortcode references.
			 */
			$filtered         = apply_filters( 'stagebridge_shortcode_references', array() );
			$this->shortcodes = array();
			foreach ( (array) $filtered as $tag => $attributes ) {
				foreach ( (array) $attributes as $name => $post_type ) {
					if ( '' !== (string) $tag && '' !== (string) $name && '' !== (string) $post_type ) {
						$this->shortcodes[ (string) $tag ][ (string) $name ] = (string) $post_type;
					}
				}
			}
		}
		return $this->shortcodes;
	}

	/**
	 * Rewrite the attributes of one block delimiter when they hold IDs.
	 *
	 * @param array<int|string, string>                        $found     Delimiter match.
	 * @param callable(mixed, string, bool): (int|string|null) $translate Value translation.
	 */
	private function translate_delimiter( array $found, callable $translate ): string {
		$json = isset( $found['attrs'] ) ? trim( $found['attrs'] ) : '';
		if ( '' === $json || '' !== ( $found['closer'] ?? '' ) ) {
			return $found[0];
		}

		$name  = ( '' === ( $found['namespace'] ?? '' ) ? 'core/' : $found['namespace'] ) . $found['name'];
		$paths = $this->definitions()[ $name ] ?? array();
		if ( array() === $paths || ( OlderForm::is_on() && in_array( $name, OlderForm::BLOCKS, true ) ) ) {
			return $found[0];
		}

		$attrs = json_decode( $json );
		if ( ! $attrs instanceof \stdClass ) {
			return $found[0];
		}

		$changed = false;
		$media   = in_array( $name, self::MEDIA, true );
		$value   = static function ( $node, string $kind ) use ( $translate, $media ) {
			return $translate( $node, $kind, $media );
		};
		foreach ( $paths as $path => $kind ) {
			if ( self::KIND_LINK === $kind ) {
				$link = $attrs->kind ?? '';
				if ( 'taxonomy' !== $link && 'post-type' !== $link ) {
					continue;
				}
				$kind = 'taxonomy' === $link ? self::KIND_TERM : self::KIND_POST;
			}
			$attrs = $this->walk( $attrs, explode( '.', $path ), $kind, $value, $changed );
		}

		if ( ! $changed ) {
			return $found[0];
		}

		if ( array() === (array) $attrs ) {
			return str_replace( (string) $found['attrs'], '', $found[0] );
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
					if ( self::OMITTED === $node->{$key} ) {
						unset( $node->{$key} );
					}
				}
			}
		} elseif ( is_array( $node ) ) {
			foreach ( $node as $key => $child ) {
				if ( '*' === $segment || (string) $key === $segment ) {
					$node[ $key ] = $this->walk( $child, $segments, $kind, $translate, $changed );
				}
			}
			$kept = array_filter(
				$node,
				static function ( $child ): bool {
					return self::OMITTED !== $child;
				}
			);
			$node = count( $kept ) === count( $node ) ? $node : array_values( $kept );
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
			 * post, page or attachment), "post-text" (one the block keeps as
			 * text) or "term". "post:" or "post-text:" and a post type names a
			 * plugin's own record, such as a form, which the page still names
			 * while it is in the trash. Path segments are separated by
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
				if ( ( in_array( $kind, array( self::KIND_POST, self::KIND_POST_TEXT, self::KIND_TERM, self::KIND_LINK ), true ) || ( is_string( $kind ) && 1 === preg_match( '/^post(-text)?:./', $kind ) ) ) && '' !== (string) $path ) {
					$clean[ (string) $block ][ (string) $path ] = $kind;
				}
			}
		}
		return $clean;
	}
}
