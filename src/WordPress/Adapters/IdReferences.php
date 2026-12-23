<?php
/**
 * Post and term IDs inside a plugin's own settings, as portable references.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\References;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the IDs a plugin keeps in a rule into markers both sites read alike, and back.
 *
 * - An item StageBridge copies travels under its StageBridge identity.
 * - An ID nothing on the site has any more is left out: it names nothing, and on the other site the
 *   same number could be another item.
 * - An item StageBridge does not copy is marked with its number here (LOCAL). The adapter holds such
 *   a resource back (has_local()), so the number never reaches the other site.
 *
 * Writing never guesses. A marker whose item is not on this site stops the write with a message for
 * people (MissingRuleTarget), before anything is saved: a rule that lost one of its items could show
 * hidden content or run code on more pages.
 */
final class IdReferences {

	private const POST = 'stagebridge-post:';

	private const TERM = 'stagebridge-term:';

	private const LOCAL = 'stagebridge-local:';

	/**
	 * The site.
	 *
	 * @var LocalSite
	 */
	private $site;

	/**
	 * Constructor.
	 *
	 * @param LocalSite $site The site.
	 */
	public function __construct( LocalSite $site ) {
		$this->site = $site;
	}

	/**
	 * Whether a stored value is an ID, never a number that only looks like one, such as "3.5".
	 *
	 * @param mixed $value Value.
	 */
	public static function is_id( $value ): bool {
		return ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && (int) $value > 0;
	}

	/**
	 * Whether a value holds a reference, which only a field for such references can store.
	 *
	 * @param mixed $value Payload value.
	 */
	public static function has_marker( $value ): bool {
		if ( is_array( $value ) ) {
			return array() !== array_filter( $value, array( self::class, 'has_marker' ) );
		}
		return is_string( $value ) && ( 0 === strpos( $value, self::POST ) || 0 === strpos( $value, self::TERM ) );
	}

	/**
	 * Markers of a list of IDs, in order, each once.
	 *
	 * @param mixed $ids  IDs: a list, one ID, or text with commas or spaces.
	 * @param bool  $term Whether they are terms. Posts, pages and media otherwise.
	 * @return list<string>
	 */
	public function export( $ids, bool $term ): array {
		$markers = array();
		foreach ( wp_parse_id_list( is_array( $ids ) ? array_filter( $ids, 'is_scalar' ) : (string) ( is_scalar( $ids ) ? $ids : '' ) ) as $id ) {
			$marker = $id > 0 ? $this->marker( $id, $term ) : null;
			if ( null !== $marker && ! in_array( $marker, $markers, true ) ) {
				$markers[] = $marker;
			}
		}
		return $markers;
	}

	/**
	 * This site's IDs of a list of markers.
	 *
	 * @param mixed $markers Markers.
	 * @return list<int>
	 * @throws MissingRuleTarget When an item is not on this site.
	 */
	public function import( $markers ): array {
		$ids = array();
		foreach ( is_array( $markers ) ? $markers : array() as $marker ) {
			$id = is_string( $marker ) ? $this->local( $marker ) : null;
			if ( null === $id ) {
				throw new MissingRuleTarget();
			}
			$ids[] = $id;
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Markers of IDs StageBridge never copies, such as users.
	 *
	 * @param mixed  $ids  IDs, as export() takes them.
	 * @param string $kind Kind of item.
	 * @return list<string>
	 */
	public static function not_copied( $ids, string $kind ): array {
		$markers = array();
		foreach ( wp_parse_id_list( is_array( $ids ) ? array_filter( $ids, 'is_scalar' ) : (string) ( is_scalar( $ids ) ? $ids : '' ) ) as $id ) {
			$markers[] = self::LOCAL . $kind . ':' . $id;
		}
		return $markers;
	}

	/**
	 * Whether a payload value names an item StageBridge does not copy.
	 *
	 * @param mixed $value Payload value.
	 */
	public static function has_local( $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $part ) {
				if ( self::has_local( $part ) ) {
					return true;
				}
			}
			return false;
		}
		return is_string( $value ) && 0 === strpos( $value, self::LOCAL );
	}

	/**
	 * Marker of one ID, null when nothing on this site has it.
	 *
	 * @param int  $id   ID.
	 * @param bool $term Whether it is a term.
	 */
	private function marker( int $id, bool $term ): ?string {
		$references = $this->site->references();
		if ( $term ) {
			if ( ! get_term( $id ) instanceof \WP_Term ) {
				return null;
			}
			$uuid = $references->term_uuid( $id );
			return null === $uuid ? self::LOCAL . 'term:' . $id : self::TERM . $uuid;
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		// A post in the trash keeps its identity, so a rule that names it reads the same as before.
		$uuid = $references->post_uuid( $id ) ?? $references->known_post( $post );
		return null === $uuid ? self::LOCAL . 'post:' . $id : self::POST . $uuid;
	}

	/**
	 * This site's ID of a marker, null when its item is not here.
	 *
	 * @param string $marker Marker.
	 */
	private function local( string $marker ): ?int {
		if ( 0 === strpos( $marker, self::TERM ) ) {
			return $this->site->references()->local_term( substr( $marker, strlen( self::TERM ) ) );
		}
		if ( 0 !== strpos( $marker, self::POST ) ) {
			return null;
		}
		$uuid = substr( $marker, strlen( self::POST ) );
		$id   = $this->site->references()->local_post( $uuid );
		if ( null !== $id ) {
			return $id;
		}
		$key = $this->site->references()->key_of( $uuid );
		return null !== $key && get_post( (int) $key ) instanceof \WP_Post ? (int) $key : null;
	}
}
