<?php
/**
 * Pictures and files that stored values name, whichever plugin stored them.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the IDs and addresses of pictures in texts, page builder data and other plugins' fields, so Undo can
 * leave them with a product that stays (WooCommerce\ProductUses) and asks before it removes one the site shows
 * by now (UsesOnSite).
 *
 * No plugin's format is known here. An address in the uploads folder always counts. A number counts by the name
 * it is stored under: a field that holds nothing but numbers counts unless its name says they are something else,
 * such as a price or a counter, and a number inside builder data or a text only when its name says it is an ID or
 * a picture. When in doubt it counts: the caller looks up only pictures the same pull or push created, so a wrong
 * one leaves such a picture in the Media Library, and a missed one takes a picture out of a product.
 */
final class NamedPictures {

	/** Words that say a number is a picture or file. */
	private const PICTURES = array( 'image', 'img', 'photo', 'picture', 'pic', 'gallery', 'galleries', 'thumbnail', 'thumb', 'logo', 'icon', 'media', 'attachment', 'file', 'video', 'audio', 'poster', 'background', 'bg', 'banner', 'cover', 'slide', 'swatch', 'swatche', 'pdf', 'document' );

	/** Last words that say a number is something else, also when a picture is named before them. */
	private const OTHERS = array( 'price', 'cost', 'stock', 'quantity', 'qty', 'sales', 'count', 'counter', 'views', 'score', 'rating', 'width', 'height', 'length', 'weight', 'size', 'order', 'position', 'index', 'sku', 'slug', 'category', 'cat', 'tag', 'term', 'user', 'author', 'customer', 'form', 'time', 'timestamp', 'date', 'day', 'month', 'year', 'version', 'min', 'max', 'from', 'to', 'columns', 'column', 'rows', 'row', 'limit', 'number', 'total', 'amount', 'percent', 'ratio', 'opacity', 'speed', 'delay', 'duration', 'gap', 'spacing', 'radius', 'margin', 'padding', 'zoom' );

	/** Fields that never name a picture, for SQL: notes of WordPress, WooCommerce's own fields and what Elementor makes again by itself. */
	public const NOT_READ = "'_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_desired_post_slug', '_sku', '_global_unique_id', '_price', '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to', '_stock', '_stock_status', '_manage_stock', '_low_stock_amount', '_backorders', '_sold_individually', '_virtual', '_downloadable', '_download_limit', '_download_expiry', '_weight', '_length', '_width', '_height', '_tax_class', '_tax_status', '_upsell_ids', '_crosssell_ids', '_children', '_default_attributes', '_product_attributes', '_product_version', '_wc_average_rating', '_wc_rating_count', '_wc_review_count', '_cogs_total_value', 'total_sales', '_elementor_css', '_elementor_element_cache', '_elementor_controls_usage'";

	/** Levels followed into a value. */
	private const DEPTH = 100;

	/**
	 * Numbers that may be attachment IDs.
	 *
	 * @var array<int, true>
	 */
	private $ids = array();

	/**
	 * Uploads by portable path.
	 *
	 * @var array<string, true>
	 */
	private $paths = array();

	/**
	 * Numbers of an option that only an "id" names, by where they stand in it.
	 *
	 * @var array<string, array<int, true>>
	 */
	private $lists = array();

	/**
	 * Numbers found that may be attachment IDs.
	 *
	 * @return array<int, true>
	 */
	public function ids(): array {
		$ids = $this->ids;
		foreach ( $this->lists as $numbers ) {
			$ids += $numbers;
		}
		return $ids;
	}

	/**
	 * Those of ids() that an option holds as an "id" of something it does not name, such as the entries of a list a
	 * plugin fetched from its maker. Each list is what stands in the same place of every entry. No name on the way to
	 * it speaks of pictures or files.
	 *
	 * @return array<string, array<int, true>>
	 */
	public function lists(): array {
		return $this->lists;
	}

	/**
	 * Leave out a list of lists(), because its numbers are not pictures.
	 *
	 * @param string $place Its key in lists().
	 */
	public function leave_out( string $place ): void {
		unset( $this->lists[ $place ] );
	}

	/**
	 * Uploads found, by portable path. A name can be there twice, with and without what follows it in the text.
	 *
	 * @return array<string, true>
	 */
	public function paths(): array {
		return $this->paths;
	}

	/**
	 * Reads one stored field.
	 *
	 * @param string $name      Field name.
	 * @param string $value     Value as stored.
	 * @param bool   $described Whether a fields plugin describes the field (ACF). Its name then says nothing about it.
	 */
	public function in_field( string $name, string $value, bool $described ): void {
		$this->walk( $name, $value, $described || self::may_be_picture( $name ), 0, '' );
	}

	/**
	 * Reads one option of the site. A number in it counts only when its name says it is an ID or a picture: most
	 * options that hold a number hold a setting.
	 *
	 * @param string $name  Option name.
	 * @param string $value Value as stored.
	 */
	public function in_option( string $name, string $value ): void {
		$this->walk( $name, $value, self::is_named_picture( $name ), 0, $name );
	}

	/**
	 * Reads a text: a description, block markup or a page builder's shortcodes.
	 *
	 * @param string $text Text.
	 */
	public function in_text( string $text ): void {
		$text = str_ireplace( array( '\\/', '\\"', '%2F' ), array( '/', '"', '/' ), $text );
		if ( preg_match_all( '/wp-image-([0-9]+)/', $text, $found ) ) {
			$this->add( implode( ',', $found[1] ) );
		}
		if ( preg_match_all( '/\[(?:gallery|playlist)\b[^\]]*?\sinclude\s*+=\s*+["\']?([0-9,\s]++)/i', $text, $found ) ) {
			$this->add( implode( ',', $found[1] ) );
		}
		// Attributes of tags and shortcodes, then of blocks: a number, or a list of them.
		foreach ( array( '/(?<![\w-])([a-z_][\w-]{0,80}+)\s*+=\s*+(?:["\']([0-9,\s]++)(?:\|[^"\']*+)?["\']|([0-9][0-9,]*+)(?![\w.%-]))/i', '/"([\w-]{1,80}+)"\s*+:\s*+(?:([0-9]++)(?=\s*+[,}])|"([0-9,\s]++)"|\[([0-9,\s"]++)\])/' ) as $pattern ) {
			if ( preg_match_all( $pattern, $text, $found, PREG_SET_ORDER ) ) {
				foreach ( $found as $match ) {
					if ( self::is_named_picture( $match[1] ) ) {
						$this->add( str_replace( '"', '', (string) end( $match ) ) );
					}
				}
			}
		}
		if ( false !== strpos( $text, '%22' ) ) {
			// Settings a page builder keeps in a shortcode, encoded as in an address.
			$this->in_text( rawurldecode( $text ) );
		}
		if ( preg_match_all( '#/uploads/([^\s"\'<>()?\#\\\\,]+)#', $text, $found ) ) {
			foreach ( $found[1] as $path ) {
				// WordPress takes these characters out of file names, so they usually end the address.
				foreach ( array( $path, substr( $path, 0, strcspn( $path, '&|;[]{}' ) ) ) as $one ) {
					// A name that is not UTF-8 is written as its portable path is.
					$one = \StageBridge\Files\PortableName::encode( rawurldecode( $one ) );
					if ( '' !== $one ) {
						$this->paths[ 'uploads/' . $one ] = true;
					}
				}
			}
		}
	}

	/**
	 * Reads a value and everything in it.
	 *
	 * @param string $name  Name it is stored under, with the one above it.
	 * @param mixed  $value Value.
	 * @param bool   $named Whether a number here counts as a picture.
	 * @param int    $depth Level.
	 * @param string $place The names on the way to it, for a value whose lists() are wanted, or ''.
	 */
	private function walk( string $name, $value, bool $named, int $depth, string $place ): void {
		if ( $depth > self::DEPTH ) {
			return;
		}
		if ( is_string( $value ) ) {
			$inside = self::structure( $value );
			if ( null === $inside ) {
				if ( strlen( $value ) === strspn( $value, "0123456789, \t\r\n" ) ) {
					if ( $named ) {
						$this->add( $value, $place );
					}
				} else {
					$this->in_text( $value );
				}
				return;
			}
			if ( is_string( $inside ) ) {
				$this->walk( $name, $inside, $named, $depth + 1, $place );
				return;
			}
			$value = $inside;
		}
		if ( is_int( $value ) ) {
			if ( $named ) {
				$this->add( (string) $value, $place );
			}
			return;
		}
		if ( ! is_array( $value ) && ! is_object( $value ) ) {
			return;
		}
		foreach ( (array) $value as $key => $item ) {
			if ( is_int( $key ) ) {
				// One of a list is what the list is.
				$this->walk( $name, $item, $named, $depth + 1, $place );
				continue;
			}
			// A private property is stored with its class in front.
			$key  = (string) substr( (string) strrchr( "\0" . $key, "\0" ), 1 );
			$both = $name . '_' . $key;
			$this->walk( $key, $item, self::is_named_picture( $both ), $depth + 1, '' === $place ? '' : $place . '/' . $key );
		}
	}

	/**
	 * What a text holds, serialized or as JSON, or null. A text serialized twice gives a text. Objects are never made.
	 *
	 * @param string $value Stored text.
	 * @return array<mixed>|string|null
	 */
	private static function structure( string $value ) {
		if ( 1 === preg_match( '/^[aOs]:[0-9]+:/', $value ) ) {
			// A reference to another part of the value becomes 0. That part is read where it is, and an object that
			// names its parent would be followed in circles. The length stays the same, so the rest reads as before.
			$value = (string) preg_replace_callback(
				'/(?<=[;{])[rR]:([0-9]++);/',
				static function ( array $found ): string {
					return 'i:' . str_repeat( '0', strlen( $found[1] ) ) . ';';
				},
				$value
			);
			$found = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Another plugin's field, which may be broken; objects are disabled.
			if ( is_string( $found ) ) {
				return $found;
			}
			return is_array( $found ) || is_object( $found ) ? (array) $found : null;
		}
		if ( 1 === preg_match( '/^\s*[\[{]/', $value ) ) {
			$found = json_decode( $value, true );
			return is_array( $found ) ? $found : null;
		}
		return null;
	}

	/**
	 * Whether the name leaves open that a number is a picture.
	 *
	 * @param string $name Field name.
	 */
	private static function may_be_picture( string $name ): bool {
		$words = self::words( $name );
		return ! in_array( (string) end( $words['words'] ), self::OTHERS, true );
	}

	/**
	 * Whether the name says that a number is an ID or a picture.
	 *
	 * @param string $name Name inside builder data or a text.
	 */
	private static function is_named_picture( string $name ): bool {
		$words = self::words( $name );
		if ( in_array( (string) end( $words['words'] ), self::OTHERS, true ) ) {
			return false;
		}
		return $words['id'] || self::speaks_of_pictures( $words['words'] );
	}

	/**
	 * Whether one of these words is about pictures or files.
	 *
	 * @param string[] $words Words.
	 */
	private static function speaks_of_pictures( array $words ): bool {
		foreach ( $words as $word ) {
			if ( in_array( $word, self::PICTURES, true ) || in_array( rtrim( $word, 's' ), self::PICTURES, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The words of a name such as "_hero-image_id", "imageIds" or "photo2", without "id" at its end.
	 *
	 * @param string $name Name.
	 * @return array{words: list<string>, id: bool}
	 */
	private static function words( string $name ): array {
		$name  = strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $name ) );
		$words = (array) preg_split( '/[^a-z]+/', $name, -1, PREG_SPLIT_NO_EMPTY );
		$words = array_map( 'strval', $words );
		$id    = in_array( (string) end( $words ), array( 'id', 'ids' ), true );
		if ( $id ) {
			array_pop( $words );
		}
		return array(
			'words' => $words,
			'id'    => $id,
		);
	}

	/**
	 * Adds the numbers of a list.
	 *
	 * @param string $numbers Numbers with commas.
	 * @param string $place   Where they stand (walk()).
	 */
	private function add( string $numbers, string $place = '' ): void {
		$listed = '' !== $place && ! self::speaks_of_pictures( self::words( $place )['words'] );
		foreach ( explode( ',', $numbers ) as $number ) {
			if ( (int) $number > 0 ) {
				if ( $listed ) {
					$this->lists[ $place ][ (int) $number ] = true;
				} else {
					$this->ids[ (int) $number ] = true;
				}
			}
		}
	}
}
