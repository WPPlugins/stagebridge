<?php
/**
 * Harmless stand-ins for the objects in staging's raw values.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\Answered;

defined( 'ABSPATH' ) || exit;

/**
 * Some plugins ask for raw values and unserialize them by themselves: Yoast SEO reads all fields of a post so,
 * Polylang before 3.9 the descriptions of its terms. For StagingValues, while live works on staging, each object
 * in such a value is a small array here that names it. No class is built from it, and nothing is hidden: a plugin
 * takes a field it can't find for one that was removed, and would remove or replace it elsewhere.
 *
 * A plugin that writes the value again, whole or changed, writes the object itself (field(), description()).
 */
final class StandIns {

	/**
	 * Only entry of a stand-in, with the hash of what it stands for.
	 */
	private const NAME = 'stagebridge_object';

	/**
	 * Why a write stops.
	 */
	private const REFUSED = 'A plugin saves a stored value again that can\'t be written as it was.';

	/**
	 * Raw values that stand-ins of this request stand for, by hash.
	 *
	 * @var array<string, string>
	 */
	private static $objects = array();

	/**
	 * Raw values by the text given for them.
	 *
	 * @var array<string, string>
	 */
	private static $given = array();

	/**
	 * Raw descriptions that got one stand-in as a whole.
	 *
	 * @var array<string, bool>
	 */
	private static $whole = array();

	/**
	 * Type of the fields each filter is for.
	 *
	 * @var array<string, array{0: string, 1: bool}>
	 */
	private const WRITES = array(
		'add_post_metadata'       => array( 'post', false ),
		'add_term_metadata'       => array( 'term', false ),
		'add_user_metadata'       => array( 'user', false ),
		'add_comment_metadata'    => array( 'comment', false ),
		'update_post_metadata'    => array( 'post', true ),
		'update_term_metadata'    => array( 'term', true ),
		'update_user_metadata'    => array( 'user', true ),
		'update_comment_metadata' => array( 'comment', true ),
	);

	/**
	 * Filters of a field taken away.
	 */
	private const DELETES = array( 'delete_post_metadata', 'delete_term_metadata', 'delete_user_metadata', 'delete_comment_metadata' );

	/**
	 * Part of every hash, new in each request, so nobody can store something that is taken for a stand-in.
	 *
	 * @var string
	 */
	private static $key = '';

	/**
	 * Live now works on staging.
	 */
	public static function begin(): void {
		foreach ( array_keys( self::WRITES ) as $filter ) {
			// First, so no plugin sees a write that is not the real one.
			add_filter( $filter, array( self::class, 'field' ), PHP_INT_MIN, 5 );
			add_filter( $filter . '_by_mid', array( self::class, 'row' ), PHP_INT_MIN, 3 );
		}
		foreach ( self::DELETES as $filter ) {
			add_filter( $filter, array( self::class, 'removed' ), PHP_INT_MIN, 4 );
		}
		add_action( 'pre_delete_term', array( self::class, 'deleted' ), PHP_INT_MIN, 2 );
		foreach ( StagingValues::SERIALIZED_TERMS as $taxonomy ) {
			// Last: Polylang 3.9 empties a description with an object in it.
			add_filter( 'pre_' . $taxonomy . '_description', array( self::class, 'description' ), PHP_INT_MAX );
		}
	}

	/**
	 * Live is back.
	 */
	public static function end(): void {
		foreach ( array_keys( self::WRITES ) as $filter ) {
			remove_filter( $filter, array( self::class, 'field' ), PHP_INT_MIN );
			remove_filter( $filter . '_by_mid', array( self::class, 'row' ), PHP_INT_MIN );
		}
		foreach ( self::DELETES as $filter ) {
			remove_filter( $filter, array( self::class, 'removed' ), PHP_INT_MIN );
		}
		remove_action( 'pre_delete_term', array( self::class, 'deleted' ), PHP_INT_MIN );
		foreach ( StagingValues::SERIALIZED_TERMS as $taxonomy ) {
			remove_filter( 'pre_' . $taxonomy . '_description', array( self::class, 'description' ), PHP_INT_MAX );
		}
	}

	/**
	 * Raw values with stand-ins for their objects.
	 *
	 * @param array<int|string, mixed> $rows Raw values by key.
	 * @return array<int|string, mixed>
	 */
	public static function rows( array $rows ): array {
		foreach ( $rows as $key => $values ) {
			foreach ( is_array( $values ) ? $values : array() as $place => $raw ) {
				$text = self::text( $raw );
				if ( $text !== $raw ) {
					$rows[ $key ][ $place ] = $text;
				}
			}
		}
		return $rows;
	}

	/**
	 * A raw value with stand-ins for its objects. Without an object of a plugin's class it is the same value.
	 *
	 * @param mixed $raw Raw value.
	 * @return mixed
	 */
	public static function text( $raw ) {
		if ( ! StagingValues::builds( $raw ) ) {
			return $raw;
		}
		$raw   = (string) $raw;
		$value = StagingValues::plain( $raw );
		// Members that refer to each other can go round in circles, so such a value gets one stand-in as a whole.
		$whole = ! is_array( $value ) || StagingValues::unreadable( $raw ) || 1 === preg_match( '/[rR]:\+?[0-9]+;/', $raw );
		$text  = serialize( $whole ? self::stand_in( $raw ) : self::without( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- As WordPress stores it, and what is in it is plain.

		if ( $text !== $raw ) {
			// A value that needs no stand-in is not one: written again as this very text, field() would call itself without end.
			self::$given[ $text ] = $raw;
		}
		return $text;
	}

	/**
	 * The description of a language or translation group, with stand-ins for its objects.
	 *
	 * With only one stand-in for all of it nobody would find a language in it, and Polylang and StageBridge would delete
	 * the group as an empty one. So its plain members stay beside that stand-in. Written back unchanged it is the stored
	 * text again, and changed it is refused, because object() allows no other member.
	 *
	 * @param string $raw Raw description.
	 */
	public static function described( string $raw ): string {
		$text = (string) self::text( $raw );
		$name = StagingValues::plain( $text );
		if ( $text === $raw || ! is_array( $name ) || null === self::object( $name ) ) {
			return $text;
		}
		self::$whole[ $raw ] = true;

		$members = array();
		$value   = StagingValues::plain( $raw );
		foreach ( is_array( $value ) ? $value : array() as $key => $member ) {
			if ( null === $member || is_scalar( $member ) ) {
				$members[ $key ] = $member;
			}
		}
		// The stand-in first: a member with its name never takes its place.
		$text = serialize( $name + $members ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- As WordPress stores it, and what is in it is plain.

		self::$given[ $text ] = $raw;
		return $text;
	}

	/**
	 * A language or translation group about to be deleted: one whose description could not be read whole may only look
	 * empty, so the work stops, and it stays. Public for the action only.
	 *
	 * @param int    $term     Term.
	 * @param string $taxonomy Taxonomy.
	 * @throws \RuntimeException When its description got one stand-in as a whole, or the database did not answer.
	 */
	public static function deleted( $term, $taxonomy ): void {
		global $wpdb;
		if ( array() === self::$whole || ! in_array( $taxonomy, StagingValues::SERIALIZED_TERMS, true ) ) {
			return;
		}
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT description FROM %i WHERE term_id = %d AND taxonomy = %s', $wpdb->term_taxonomy, $term, $taxonomy ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- As it is stored now.
		Answered::check( $wpdb );
		if ( isset( self::$whole[ (string) $raw ] ) ) {
			throw new \RuntimeException( self::REFUSED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text.
		}
	}

	/**
	 * A field written with a stand-in: written again with the object itself. Public for the filter only.
	 *
	 * @param mixed  $check     Answer of an earlier filter, or null.
	 * @param int    $object_id Owner.
	 * @param string $key       Metadata key.
	 * @param mixed  $value     Value, without slashes.
	 * @param mixed  $last      Previous value, or for a new field whether it is the only one.
	 * @return mixed
	 */
	public static function field( $check, $object_id, $key, $value, $last ) {
		if ( null !== $check || array() === self::$objects || ! self::stands( $value ) ) {
			return $check;
		}
		list( $type, $update ) = self::WRITES[ (string) current_filter() ];
		// WordPress takes slashes away from each value first, and PHP 8 refuses that on the placeholder of an object.
		// So the object takes its place right after that.
		$filters = array( "sanitize_{$type}_meta_{$key}" );
		$subtype = get_object_subtype( $type, (int) $object_id );
		if ( '' !== $subtype && has_filter( $filters[0] . '_for_' . $subtype ) ) {
			$filters[] = $filters[0] . '_for_' . $subtype;
		}
		foreach ( $filters as $filter ) {
			add_filter( $filter, array( self::class, 'back' ), PHP_INT_MAX );
		}
		try {
			return $update
				? update_metadata( $type, (int) $object_id, wp_slash( $key ), wp_slash( $value ), self::stands( $last ) ? self::back( $last ) : $last )
				: add_metadata( $type, (int) $object_id, wp_slash( $key ), wp_slash( $value ), (bool) $last );
		} finally {
			foreach ( $filters as $filter ) {
				remove_filter( $filter, array( self::class, 'back' ), PHP_INT_MAX );
			}
		}
	}

	/**
	 * A field written by its row number, which no plugin is known to do with a value it read among all fields: the
	 * work stops, and the row stays. Public for the filter only.
	 *
	 * @param mixed $check   Answer of an earlier filter, or null.
	 * @param int   $meta_id Row number.
	 * @param mixed $value   Value.
	 * @return mixed
	 * @throws \RuntimeException When the value holds a stand-in.
	 */
	public static function row( $check, $meta_id, $value ) {
		if ( null === $check && self::stands( $value ) ) {
			throw new \RuntimeException( self::REFUSED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text.
		}
		return $check;
	}

	/**
	 * A field taken away by its value: WordPress would look for the stand-in, find no such row and leave the field, so
	 * the work stops. Public for the filter only.
	 *
	 * @param mixed  $check     Answer of an earlier filter, or null.
	 * @param int    $object_id Owner.
	 * @param string $key       Metadata key.
	 * @param mixed  $value     Value, empty for any.
	 * @return mixed
	 * @throws \RuntimeException When the value holds a stand-in.
	 */
	public static function removed( $check, $object_id, $key, $value ) {
		return self::row( $check, 0, $value );
	}

	/**
	 * A term's description written with a stand-in: with the object itself. Public for the filter only.
	 *
	 * @param mixed $description Description, with slashes.
	 * @return mixed
	 * @throws \RuntimeException When the object can't be written.
	 */
	public static function description( $description ) {
		if ( ! is_string( $description ) || array() === self::$objects || false === strpos( $description, self::NAME ) ) {
			return $description;
		}
		// Polylang forgets the slashes WordPress takes away, so the text as it came counts too.
		foreach ( array( (string) wp_unslash( $description ), $description ) as $text ) {
			if ( isset( self::$given[ $text ] ) ) {
				return wp_slash( self::$given[ $text ] );
			}
			$value = StagingValues::plain( $text );
			if ( is_array( $value ) && self::stands( $value ) ) {
				return wp_slash( serialize( self::back( $value ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- As it was stored.
			}
		}
		self::refuse_parts( $description );
		return $description;
	}

	/**
	 * A value with placeholders of the objects where it has stand-ins. Saved, they are the objects. Public for the filter only.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 * @throws \RuntimeException When the object can't be written.
	 */
	public static function back( $value ) {
		if ( is_string( $value ) ) {
			return self::$given[ $value ] ?? $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$raw = self::object( $value );
		if ( null === $raw ) {
			return array_map( array( self::class, 'back' ), $value );
		}
		$object = StagingValues::plain( $raw );
		if ( false === $object || StagingValues::unreadable( $raw ) || 1 === preg_match( '/R:[0-9]+;/', $raw ) ) {
			// The placeholder doesn't hold all of it, or it goes round in circles, which WordPress can't save.
			// The work stops, and staging keeps the value as it is.
			throw new \RuntimeException( self::REFUSED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text.
		}
		return $object;
	}

	/**
	 * Whether a value is, or holds, a stand-in of this request.
	 *
	 * @param mixed $value Value.
	 * @throws \RuntimeException When it holds a stand-in a plugin changed, or wrote into a text.
	 */
	private static function stands( $value ): bool {
		if ( is_string( $value ) ) {
			if ( isset( self::$given[ $value ] ) ) {
				return true;
			}
			self::refuse_parts( $value );
			return false;
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		if ( null !== self::object( $value ) ) {
			return true;
		}
		foreach ( $value as $member ) {
			if ( self::stands( $member ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * An array with stand-ins for the objects in it.
	 *
	 * @param array<int|string, mixed> $value Array.
	 * @return array<int|string, mixed>
	 */
	private static function without( array $value ): array {
		foreach ( $value as $key => $member ) {
			if ( is_array( $member ) ) {
				$value[ $key ] = self::without( $member );
			} elseif ( is_object( $member ) ) {
				$value[ $key ] = self::stand_in( serialize( $member ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- A placeholder, stored as the object it stands for.
			}
		}
		return $value;
	}

	/**
	 * The stand-in for a raw value.
	 *
	 * @param string $raw Raw value.
	 * @return array<string, string>
	 */
	private static function stand_in( string $raw ): array {
		if ( '' === self::$key ) {
			self::$key = random_bytes( 32 );
		}
		$hash                   = hash_hmac( 'sha256', $raw, self::$key );
		self::$objects[ $hash ] = $raw;
		return array( self::NAME => $hash );
	}

	/**
	 * The raw value a stand-in stands for, or null for any other array.
	 *
	 * @param array<int|string, mixed> $value Array.
	 * @throws \RuntimeException When a plugin added a member to a stand-in.
	 */
	private static function object( array $value ): ?string {
		$hash = $value[ self::NAME ] ?? null;
		$raw  = is_string( $hash ) ? ( self::$objects[ $hash ] ?? null ) : null;
		if ( null !== $raw && 1 !== count( $value ) ) {
			// A plugin added a member: what the stand-in stands for would be lost.
			throw new \RuntimeException( self::REFUSED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text.
		}
		return $raw;
	}

	/**
	 * Stop when a text holds a stand-in, for example as JSON.
	 *
	 * @param string $text Text.
	 * @throws \RuntimeException When it does.
	 */
	private static function refuse_parts( string $text ): void {
		if ( false === strpos( $text, self::NAME ) ) {
			return;
		}
		foreach ( array_keys( self::$objects ) as $hash ) {
			if ( false !== strpos( $text, (string) $hash ) ) {
				throw new \RuntimeException( self::REFUSED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed text.
			}
		}
	}
}
