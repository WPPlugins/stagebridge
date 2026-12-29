<?php
/**
 * Staging's stored values, read without building objects.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\Answered;
use StageBridge\Staging\Database\DbError;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps live from building PHP objects out of what staging's database holds.
 *
 * Live reads staging's fields and settings in its own requests, with live's
 * own classes loaded. WordPress unserializes what it reads, and building an
 * object runs code of its class. While live works on staging
 * (Staging\StagingScope), a value that holds an object is therefore read here
 * instead: its objects are placeholders that remember their class. Portable
 * leaves such a value out, as it does with the object itself, and a
 * placeholder saved again is stored as the same object. All other values are
 * read by WordPress as always.
 */
final class StagingValues {

	/**
	 * The one class that holds nothing but values and runs nothing when it is built.
	 */
	private const PLAIN_CLASSES = array( 'stdClass' );

	/**
	 * Metadata types whose reads are guarded.
	 */
	private const META_TYPES = array( 'post', 'term', 'user', 'comment' );

	/**
	 * Taxonomies whose terms keep serialized data as their description: Polylang's.
	 */
	public const SERIALIZED_TERMS = array( 'language', 'term_language', 'post_translations', 'term_translations' );

	/**
	 * StageBridge's own reads of all fields now running.
	 *
	 * @var int
	 */
	private static $raw = 0;

	/**
	 * Scopes now open.
	 *
	 * @var int
	 */
	private static $open = 0;

	/**
	 * Revisions being filled, the newest last: a plugin can make a revision of another post while one is filled. For
	 * each its number, its post, and the raw values held back from the code that fills it, by key.
	 *
	 * @var list<array{id: int, post: int, held: array<string, list<string>>}>
	 */
	private static $revisions = array();

	/**
	 * Guard the reads of the running WordPress, which now works on staging.
	 */
	public static function begin(): void {
		++self::$open;
		if ( self::$open > 1 ) {
			return;
		}
		// Last, so an answer another plugin or StageBridge gives counts first.
		foreach ( self::META_TYPES as $type ) {
			add_filter( 'get_' . $type . '_metadata', array( self::class, 'meta' ), PHP_INT_MAX, 5 );
			add_filter( 'get_' . $type . '_metadata_by_mid', array( self::class, $type . '_meta_by_mid' ), PHP_INT_MAX, 2 );
		}
		// First, before any plugin sees the term.
		add_filter( 'get_term', array( self::class, 'term' ), PHP_INT_MIN );
		StandIns::begin();
		// Around the default priority, at which WordPress and page builders copy fields to a new revision.
		add_action( '_wp_put_post_revision', array( self::class, 'before_revision' ), 9, 2 );
		add_action( '_wp_put_post_revision', array( self::class, 'after_revision' ), 11, 1 );
		self::guard_options();
	}

	/**
	 * Live is back.
	 */
	public static function end(): void {
		self::$open = max( 0, self::$open - 1 );
		if ( self::$open > 0 ) {
			return;
		}
		foreach ( self::META_TYPES as $type ) {
			remove_filter( 'get_' . $type . '_metadata', array( self::class, 'meta' ), PHP_INT_MAX );
			remove_filter( 'get_' . $type . '_metadata_by_mid', array( self::class, $type . '_meta_by_mid' ), PHP_INT_MAX );
		}
		remove_filter( 'pre_option', array( self::class, 'option' ), PHP_INT_MAX );
		remove_filter( 'get_term', array( self::class, 'term' ), PHP_INT_MIN );
		StandIns::end();
		remove_action( '_wp_put_post_revision', array( self::class, 'before_revision' ), 9 );
		remove_action( '_wp_put_post_revision', array( self::class, 'after_revision' ), 11 );
		self::$revisions = array();
	}

	/**
	 * What an error says to a person when it came from a placeholder: PHP 8 stops code that changes one, calls it or
	 * takes it for text. Null for any other error, which stays what it is. PHP 7.4 ends the request itself when one is
	 * called, which nothing can catch: StagingScope::died() sees to that.
	 *
	 * @param \Error $error Error thrown while live worked on staging.
	 */
	public static function stopped( \Error $error ): ?StoppedOnObject {
		return self::stopped_with( $error->getMessage(), $error );
	}

	/**
	 * The same for the text of an error PHP ended the request with (StagingScope::died()).
	 *
	 * @param string      $message PHP's text.
	 * @param \Error|null $error   The error, when there is one.
	 */
	public static function stopped_with( string $message, ?\Error $error = null ): ?StoppedOnObject {
		if ( false === strpos( $message, 'an incomplete object' ) && false === strpos( $message, '__PHP_Incomplete_Class' ) ) {
			return null;
		}
		return new StoppedOnObject( __( 'A field of it on staging holds data only a plugin can open. StageBridge does not open such data on live, and WordPress or another plugin stopped because of it. It may be saved in part, so check it on staging.', 'stagebridge' ), 0, $error );
	}

	/**
	 * Fields with objects are not read while a revision gets its copy of a post's fields. Public for the action only.
	 *
	 * WordPress takes the slashes off each value it copies, and PHP 8 refuses that on a placeholder with an error.
	 * Elementor builds what it copies by itself. Both find no such field, and after_revision() copies it.
	 *
	 * @param int $revision_id Revision.
	 * @param int $post_id     Its post, which WordPress names since 6.4.
	 */
	public static function before_revision( $revision_id, $post_id = 0 ): void {
		self::$revisions[] = array(
			'id'   => (int) $revision_id,
			'post' => $post_id > 0 ? (int) $post_id : (int) wp_is_post_revision( $revision_id ),
			'held' => array(),
		);
	}

	/**
	 * Give the revision the fields held back from it, byte for byte. Public for the action only.
	 *
	 * @param int $revision_id Revision.
	 */
	public static function after_revision( $revision_id ): void {
		global $wpdb;
		$held = array();
		if ( in_array( (int) $revision_id, array_column( self::$revisions, 'id' ), true ) ) {
			do {
				// One above it was left by an error between the two actions.
				$filled = (array) array_pop( self::$revisions );
			} while ( (int) $revision_id !== $filled['id'] );
			$held = $filled['held'];
		}
		foreach ( $held as $key => $values ) {
			foreach ( $values as $value ) {
				$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- add_metadata() would build the object, or fail on its placeholder.
					$wpdb->postmeta,
					array(
						'post_id'    => (int) $revision_id,
						'meta_key'   => (string) $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Not a query.
						'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Not a query.
					)
				);
			}
		}
		if ( array() !== $held ) {
			wp_cache_delete( (string) $revision_id, 'post_meta' );
		}
	}

	/**
	 * Guard settings while live works on staging. Also for StoredOption, which sets the pre_option filters aside.
	 */
	public static function guard_options(): void {
		if ( self::$open > 0 ) {
			add_filter( 'pre_option', array( self::class, 'option' ), PHP_INT_MAX, 2 );
		}
	}

	/**
	 * What maybe_unserialize() gives for a raw value of the site this request works on. On staging no class is built.
	 *
	 * @param mixed $raw Raw value.
	 * @return mixed
	 */
	public static function read( $raw ) {
		return self::$open > 0 ? self::plain( $raw ) : maybe_unserialize( $raw );
	}

	/**
	 * What maybe_unserialize() gives for a raw value, with placeholders for objects.
	 *
	 * @param mixed $raw Raw value.
	 * @return mixed
	 */
	public static function plain( $raw ) {
		if ( ! self::holds_object( $raw ) ) {
			return maybe_unserialize( $raw );
		}
		$raw   = trim( (string) $raw );
		$value = @unserialize( $raw, array( 'allowed_classes' => self::PLAIN_CLASSES ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- As maybe_unserialize(), and no plugin's class is ever built.
		if ( false === $value && 1 === preg_match( '/C:\+?[0-9]+:"/', $raw ) ) {
			// Only its own class can read such an object, so the value stays unread: never false, which would be a value.
			return new \__PHP_Incomplete_Class();
		}
		return $value;
	}

	/**
	 * Whether a raw value is serialized data that may hold an object of a class that is not PHP's own plain data.
	 *
	 * @param mixed $raw Raw value.
	 */
	public static function builds( $raw ): bool {
		return self::holds_object( $raw ) && self::names( '[OC]', (string) $raw );
	}

	/**
	 * Whether only its own class can read an object in a raw value.
	 *
	 * @param string $raw Raw value.
	 */
	public static function unreadable( string $raw ): bool {
		return self::names( 'C', $raw );
	}

	/**
	 * Whether a raw value may name a class that is not PHP's own plain data.
	 *
	 * @param string $mark How PHP marks the object.
	 * @param string $raw  Raw value.
	 */
	private static function names( string $mark, string $raw ): bool {
		return 1 === preg_match( '/' . $mark . ':\+?[0-9]+:"(?!(?:' . implode( '|', self::PLAIN_CLASSES ) . ')")/i', $raw );
	}

	/**
	 * Whether a raw value is serialized data that may hold an object.
	 *
	 * @param mixed $raw Raw value.
	 */
	private static function holds_object( $raw ): bool {
		return is_string( $raw ) && false !== strpos( $raw, ':"' ) && 1 === preg_match( '/[OC]:\+?[0-9]+:"/', $raw ) && is_serialized( $raw );
	}

	/**
	 * Values of a metadata key that hold objects. Public for the filter only.
	 *
	 * @param mixed  $value     Answer of an earlier filter, or null.
	 * @param int    $object_id Owner.
	 * @param string $key       Metadata key, empty for all.
	 * @param bool   $single    Whether one value is wanted.
	 * @param string $type      Metadata type.
	 * @return mixed
	 */
	public static function meta( $value, $object_id, $key, $single, $type ) {
		if ( null !== $value || ( '' === $key && self::$raw > 0 ) ) {
			return $value;
		}
		$revision = 'post' === $type && array() !== self::$revisions ? array_search( (int) $object_id, array_reverse( array_column( self::$revisions, 'post' ), true ), true ) : false;
		// As get_metadata_raw(), which finds these rows remembered afterwards.
		$rows = wp_cache_get( (string) $object_id, $type . '_meta' );
		if ( ! $rows ) {
			$read = update_meta_cache( $type, array( $object_id ) );
			$rows = is_array( $read ) ? ( $read[ $object_id ] ?? array() ) : array();
			if ( false === wp_cache_get( (string) $object_id, $type . '_meta' ) ) {
				// WordPress would ask again after this guard.
				wp_cache_set( (string) $object_id, $rows, $type . '_meta' );
			}
		}
		$rows = is_array( $rows ) ? $rows : array();
		if ( '' === $key ) {
			// While a revision is filled it gets the fields later. Without a key WordPress returns the raw values, and some
			// plugins unserialize them by themselves.
			$plain = false !== $revision ? self::without_objects( $rows, (int) $revision ) : StandIns::rows( $rows );
			if ( $plain === $rows ) {
				return null;
			}
			// WordPress takes the first element when one value is wanted, and gives all fields then too.
			return $single ? array( $plain ) : $plain;
		}
		$values = is_array( $rows[ $key ] ?? null ) ? $rows[ $key ] : array();
		if ( array() === array_filter( $single ? array_slice( $values, 0, 1 ) : $values, array( self::class, 'holds_object' ) ) ) {
			return null;
		}
		if ( false !== $revision && ! $single && in_array( $key, wp_post_revision_meta_keys( (string) get_post_type( (int) $object_id ) ), true ) ) {
			self::$revisions[ $revision ]['held'][ $key ] = array_values( $values );
			return array();
		}
		return array_map( array( self::class, 'plain' ), $values );
	}

	/**
	 * All raw fields of a post as they are stored, for StageBridge, which never builds them.
	 *
	 * @param int $post_id Post.
	 * @return array<int|string, mixed>
	 */
	public static function raw( int $post_id ): array {
		++self::$raw;
		try {
			return (array) get_post_meta( $post_id );
		} finally {
			--self::$raw;
		}
	}

	/**
	 * A language or translation group of Polylang, with stand-ins for objects in its description. Public for the filter only.
	 *
	 * Before its version 3.9 Polylang unserializes the description by itself.
	 *
	 * @param mixed $term Term.
	 * @return mixed
	 */
	public static function term( $term ) {
		if ( ! $term instanceof \WP_Term || ! in_array( $term->taxonomy, self::SERIALIZED_TERMS, true ) || ! self::builds( $term->description ) ) {
			return $term;
		}
		$term              = clone $term;
		$term->description = StandIns::described( $term->description );
		return $term;
	}

	/**
	 * Raw fields of the post whose revision is being filled, without those that hold objects.
	 *
	 * Elementor reads them so, and copies its own ones.
	 *
	 * @param array<string, array<int, string>> $rows     Raw values by key.
	 * @param int                               $revision Place of the revision in $revisions.
	 * @return array<string, array<int, string>>
	 */
	private static function without_objects( array $rows, int $revision ): array {
		foreach ( $rows as $key => $values ) {
			if ( array() !== array_filter( (array) $values, array( self::class, 'holds_object' ) ) ) {
				if ( 0 === strpos( (string) $key, '_elementor' ) ) {
					self::$revisions[ $revision ]['held'][ $key ] = array_values( $values );
				}
				unset( $rows[ $key ] );
			}
		}
		return $rows;
	}

	/**
	 * One metadata row by its number, which WordPress reads for each row it deletes. Public for the filter only.
	 *
	 * @param mixed $value   Answer of an earlier filter, or null.
	 * @param int   $meta_id Row number.
	 * @return mixed
	 */
	public static function post_meta_by_mid( $value, $meta_id ) {
		return self::by_mid( 'post', $value, (int) $meta_id );
	}

	/**
	 * As post_meta_by_mid(). Public for the filter only.
	 *
	 * @param mixed $value   Answer of an earlier filter, or null.
	 * @param int   $meta_id Row number.
	 * @return mixed
	 */
	public static function term_meta_by_mid( $value, $meta_id ) {
		return self::by_mid( 'term', $value, (int) $meta_id );
	}

	/**
	 * As post_meta_by_mid(). Public for the filter only.
	 *
	 * @param mixed $value   Answer of an earlier filter, or null.
	 * @param int   $meta_id Row number.
	 * @return mixed
	 */
	public static function user_meta_by_mid( $value, $meta_id ) {
		return self::by_mid( 'user', $value, (int) $meta_id );
	}

	/**
	 * As post_meta_by_mid(). Public for the filter only.
	 *
	 * @param mixed $value   Answer of an earlier filter, or null.
	 * @param int   $meta_id Row number.
	 * @return mixed
	 */
	public static function comment_meta_by_mid( $value, $meta_id ) {
		return self::by_mid( 'comment', $value, (int) $meta_id );
	}

	/**
	 * A setting that holds an object. Public for the filter only.
	 *
	 * @param mixed  $value Answer of an earlier filter, or false.
	 * @param string $name  Option name.
	 * @return mixed
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function option( $value, $name ) {
		global $wpdb;
		if ( false !== $value || wp_installing() ) {
			return $value;
		}
		// As get_option(), which finds what is read here remembered afterwards.
		$all = wp_load_alloptions();
		if ( ! wp_cache_get( 'alloptions', 'options' ) ) {
			// No table, or no answer, now or when WordPress first asked. It takes an empty list for "not asked yet", never
			// writes over it, and would ask again after this guard. So the list that was just read is remembered. An
			// empty one gets an entry no setting can have, and each setting is then asked for by its name.
			wp_cache_set( 'alloptions', array() === $all ? array( '' => '' ) : $all, 'options' );
		}
		if ( isset( $all[ $name ] ) ) {
			$raw = $all[ $name ];
		} else {
			$none = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $none ) && isset( $none[ $name ] ) ) {
				return $value;
			}
			$raw = wp_cache_get( $name, 'options' );
			if ( false === $raw ) {
				$row = self::row( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s LIMIT 1", $name ) );
				if ( null === $row ) {
					// The database answered that there is none: remembered as WordPress does, which then asks no more.
					$none          = is_array( $none ) ? $none : array();
					$none[ $name ] = true;
					wp_cache_set( 'notoptions', $none, 'options' );
					return $value;
				}
				$raw = $row->option_value;
				// Set, not added: WordPress remembers a setting saved as false as false, and takes that for "not asked yet".
				wp_cache_set( $name, $raw, 'options' );
			}
		}
		if ( ! self::holds_object( $raw ) ) {
			return $value;
		}
		/** This filter is documented in wp-includes/option.php */
		return apply_filters( "option_{$name}", self::plain( $raw ), $name ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.ValidHookName.UseUnderscores -- WordPress's own filter.
	}

	/**
	 * One metadata row, as get_metadata_by_mid() reads it, with placeholders for objects.
	 *
	 * @param string $type    Metadata type.
	 * @param mixed  $value   Answer of an earlier filter, or null.
	 * @param int    $meta_id Row number.
	 * @return mixed
	 * @throws \RuntimeException When the database did not answer.
	 */
	private static function by_mid( string $type, $value, int $meta_id ) {
		global $wpdb;
		$table = _get_meta_table( $type );
		if ( null !== $value || false === $table ) {
			return $value;
		}
		$row = self::row( $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %d', $table, 'user' === $type ? 'umeta_id' : 'meta_id', $meta_id ) );
		if ( null === $row ) {
			// As WordPress says it. With null it would ask once more by itself, and build a value stored in that moment.
			return false;
		}
		if ( isset( $row->meta_value ) ) {
			$row->meta_value = self::plain( $row->meta_value ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Not a query.
		}
		return $row;
	}

	/**
	 * The row of WordPress's own query, or null when the database answered that there is none.
	 *
	 * After no answer WordPress would ask by itself, and build what it then gets. So it is asked once more here, and
	 * when that is refused too the work stops, as for every other question the database refuses.
	 *
	 * A table that does not exist (1146) holds nothing to build: someone deleted staging's tables by hand, and Undo on
	 * live goes on without them.
	 *
	 * @param string $query Prepared query for one row.
	 * @throws \RuntimeException When the database did not answer.
	 */
	private static function row( string $query ): ?\stdClass {
		global $wpdb;
		$row = $wpdb->get_row( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared by the caller, who remembers the answer.
		if ( ! is_object( $row ) && '' !== (string) $wpdb->last_error ) {
			$row = $wpdb->get_row( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- As above.
		}
		if ( $row instanceof \stdClass ) {
			return $row;
		}
		if ( 1146 !== DbError::code( $wpdb ) ) {
			Answered::check( $wpdb );
		}
		return null;
	}
}
