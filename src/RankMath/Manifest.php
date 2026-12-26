<?php
/**
 * Rank Math post editor storage formats, first verified against Rank Math 1.0.280.
 *
 * Admission: a recorded Rank Math version that passes the format check on both
 * sites, and every stored value must match the format below; a value that does
 * not is left alone on both sites.
 *
 * @package StageBridge
 */

namespace StageBridge\RankMath;

use StageBridge\WordPress\CharacterForms;

defined( 'ABSPATH' ) || exit;

/** Exact allowlist; schema, scores, analysis, links and term inputs stay local. */
final class Manifest {
	public const PLUGIN = 'seo-by-rank-math/rank-math.php';
	/** Release whose storage these formats were taken from. Information only. */
	public const TESTED_VERSION = '1.0.280';
	/** Prefix of every post key Rank Math stores (its own is_protected_meta check). */
	public const PREFIX = 'rank_math_';
	public const FIELDS = array(
		'title'                => array( 'rank_math_title' ),
		'description'          => array( 'rank_math_description' ),
		'focus_keyword'        => array( 'rank_math_focus_keyword' ),
		'canonical'            => array( 'rank_math_canonical_url' ),
		'robots'               => array( 'rank_math_robots' ),
		'advanced_robots'      => array( 'rank_math_advanced_robots' ),
		'primary_category'     => array( 'rank_math_primary_category' ),
		'facebook_title'       => array( 'rank_math_facebook_title' ),
		'facebook_description' => array( 'rank_math_facebook_description' ),
		'facebook_image'       => array( 'rank_math_facebook_image', 'rank_math_facebook_image_id' ),
		'twitter_title'        => array( 'rank_math_twitter_title' ),
		'twitter_description'  => array( 'rank_math_twitter_description' ),
		'twitter_image'        => array( 'rank_math_twitter_image', 'rank_math_twitter_image_id' ),
		'twitter_use_facebook' => array( 'rank_math_twitter_use_facebook' ),
	);
	/** Robots directives the editor offers (includes/helpers/class-choices.php). */
	public const ROBOTS = array( 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet', 'notranslate', 'noydir', 'noodp' );
	/** Advanced robots keys (includes/admin/class-cmb2-fields.php advanced_robots()). */
	public const ADVANCED_ROBOTS = array( 'max-snippet', 'max-video-preview', 'max-image-preview' );
	/** Image preview choices of the advanced robots. */
	public const IMAGE_PREVIEW = array( '', 'none', 'standard', 'large' );

	/**
	 * Field of each claimed key, built once.
	 *
	 * @var array<string,string>|null
	 */
	private static $fields_by_key = null;

	/**
	 * Every claimed metadata key, without translating anything.
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		return array_keys( self::by_key() );
	}

	/**
	 * Field a claimed metadata key belongs to, or null for any other key (scores,
	 * schema, links, analytics and everything else Rank Math computes or keeps
	 * for itself). Untranslated, so metadata hooks stay cheap.
	 *
	 * @param string $key Metadata key.
	 */
	public static function field_of( string $key ): ?string {
		if ( 0 !== strpos( $key, self::PREFIX ) ) {
			return null;
		}
		return self::by_key()[ $key ] ?? null;
	}

	/**
	 * Claimed keys to their field.
	 *
	 * @return array<string,string>
	 */
	private static function by_key(): array {
		if ( null === self::$fields_by_key ) {
			self::$fields_by_key = array();
			foreach ( self::FIELDS as $field => $keys ) {
				foreach ( $keys as $key ) {
					self::$fields_by_key[ $key ] = $field;
				}
			}
		}
		return self::$fields_by_key;
	}

	/** Keys holding a local term or attachment ID, where '0' means none. */
	public const ID_KEYS = array( 'rank_math_primary_category', 'rank_math_facebook_image_id', 'rank_math_twitter_image_id' );
	/** Text keys Rank Math's editor stores through wp_filter_nohtml_kses() (includes/rest/class-sanitize.php). */
	public const TEXT_KEYS = array( 'rank_math_title', 'rank_math_description', 'rank_math_facebook_title', 'rank_math_facebook_description', 'rank_math_twitter_title', 'rank_math_twitter_description' );

	/**
	 * Stored value of a claimed key, or null when absent or empty. Rank Math 1.0.280's
	 * editor deletes every empty submitted value instead of storing it
	 * (includes/rest/class-shared.php update_metadata(): `empty( $meta_value )`), so a
	 * stored '' or empty list (left by the Posts list editor, an import or an older
	 * release) is read as absent, and so is '0' for a term or image ID, which means none.
	 * A '0' typed as text (the Posts list stores it) is a real value.
	 *
	 * @param int    $id Owner.
	 * @param string $key Claimed metadata key.
	 * @return mixed
	 */
	public static function stored( int $id, string $key ) {
		if ( ! metadata_exists( 'post', $id, $key ) ) {
			return null;
		}
		$value = get_post_meta( $id, $key, true );
		return self::absent( $key, $value ) ? null : $value;
	}

	/**
	 * Whether a value of a claimed key means nothing is stored.
	 *
	 * @param string $key Claimed metadata key.
	 * @param mixed  $value Value.
	 */
	public static function absent( string $key, $value ): bool {
		return null === $value || false === $value || '' === $value || array() === $value || ( '0' === $value && in_array( $key, self::ID_KEYS, true ) );
	}

	/**
	 * Whether a claimed key has more than one row: Rank Math reads only the first,
	 * so such storage is not a format StageBridge recognises.
	 *
	 * @param int    $id Owner.
	 * @param string $key Claimed metadata key.
	 */
	public static function repeated( int $id, string $key ): bool {
		return count( get_post_meta( $id, $key, false ) ) > 1;
	}

	/**
	 * Authorship state of one field: a hash of its own stored keys, read the same way
	 * by the editor-save recorder and by the planner. No identities, URL tokens or
	 * translations, so both always agree.
	 *
	 * @param int    $id Owner.
	 * @param string $field Field.
	 */
	public static function stored_state( int $id, string $field ): string {
		$raw = array();
		foreach ( self::FIELDS[ $field ] ?? array() as $key ) {
			$value = self::stored( $id, $key );
			if ( null !== $value ) {
				$raw[ $key ] = $value;
			}
		}
		return array() === $raw ? \StageBridge\WordPress\PersonChanges::DELETED : \StageBridge\Kernel\Fingerprint::value( $raw );
	}

	/**
	 * Whether a stored value looks like a key, password, token or licence: a secret
	 * looking value or key at any depth, or a web address carrying credentials.
	 *
	 * @param mixed $value Raw stored value.
	 */
	public static function secret( $value ): bool {
		if ( \StageBridge\WordPress\ContentPolicy::is_secret_setting( '', $value ) ) {
			return true;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '#^[a-z][a-z0-9+.-]*://#i', $value ) ) {
			return false;
		}
		$url = parse_url( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The manifest checks run without WordPress loaded too; PHP 7.4 parses absolute URLs consistently.
		if ( ! is_array( $url ) ) {
			return false;
		}
		$query = array();
		parse_str( (string) ( $url['query'] ?? '' ), $query );
		return isset( $url['user'] ) || isset( $url['pass'] ) || \StageBridge\WordPress\ContentPolicy::is_secret_setting( '', $query );
	}

	/**
	 * Validate the pinned storage shape without loading plugin PHP.
	 *
	 * @param string $key Claimed metadata key.
	 * @param mixed  $value Raw stored value.
	 */
	public static function valid( string $key, $value ): bool {
		if ( self::secret( $value ) ) {
			return false;
		}
		switch ( $key ) {
			case 'rank_math_robots':
				if ( ! is_array( $value ) ) {
					return false;
				}
				// Rank Math's admin bar toggle can leave gaps and empty entries (Admin_Bar_Menu::normalize_robots()).
				foreach ( $value as $index => $directive ) {
					if ( ! is_int( $index ) || ! in_array( $directive, array_merge( array( '' ), self::ROBOTS ), true ) ) {
						return false;
					}
				}
				return true;
			case 'rank_math_advanced_robots':
				if ( ! is_array( $value ) ) {
					return false;
				}
				foreach ( $value as $directive => $part ) {
					if ( 'max-image-preview' === $directive ) {
						if ( ! in_array( $part, self::IMAGE_PREVIEW, true ) ) {
							return false;
						}
					} elseif ( ! in_array( $directive, self::ADVANCED_ROBOTS, true ) || ! is_string( $part ) || 1 !== preg_match( '/^(?:|-1|[0-9]+)$/D', $part ) ) {
						return false;
					}
				}
				return true;
			case 'rank_math_primary_category':
			case 'rank_math_facebook_image_id':
			case 'rank_math_twitter_image_id':
				return is_string( $value ) && ( '' === $value || ctype_digit( $value ) );
			case 'rank_math_twitter_use_facebook':
				return in_array( $value, array( 'on', 'off' ), true );
			case 'rank_math_canonical_url':
			case 'rank_math_facebook_image':
			case 'rank_math_twitter_image':
				return is_string( $value ) && ( '' === $value || self::url( $value ) ) && self::sanitized( $key, $value );
		}
		return is_string( $value ) && self::sanitized( $key, $value );
	}

	/**
	 * Whether Rank Math's editor would store a text value exactly as it is, reproduced with
	 * WordPress's own functions (RankMath\Rest\Sanitize::sanitize() in 1.0.280: titles and
	 * descriptions through wp_filter_nohtml_kses(), which slashes, the canonical through
	 * esc_url_raw(), everything else through RankMath\CMB2::sanitize_textfield(), copied
	 * in textfield()). Such a value is a format problem of its own field only.
	 * Later versions store less (1.0.284 decodes entities in titles and cleans keywords),
	 * but leave what is stored as it is, so what 1.0.280 stored stays a known format.
	 * Without WordPress loaded (kernel tests) only the shape above is checked.
	 *
	 * @param string $key Claimed metadata key.
	 * @param string $value Stored value.
	 */
	private static function sanitized( string $key, string $value ): bool {
		if ( ! function_exists( 'wp_filter_nohtml_kses' ) ) {
			return true;
		}
		if ( in_array( $key, self::TEXT_KEYS, true ) ) {
			// The version of WordPress decides how a character is written by its number, which is no other text.
			return CharacterForms::numbered( (string) wp_unslash( wp_filter_nohtml_kses( $value ) ) ) === CharacterForms::numbered( $value );
		}
		if ( 'rank_math_canonical_url' === $key ) {
			return esc_url_raw( $value ) === $value;
		}
		return self::textfield( $value ) === $value;
	}

	/**
	 * Whether a key holds plain text a person typed: a title, a description or the focus keywords.
	 *
	 * How Rank Math cleans these as it saves them depends on its version, and an update never cleans
	 * what is stored. So the format checked here decides, not the version that runs on this site.
	 *
	 * @param string $key Claimed metadata key.
	 */
	public static function plain_text( string $key ): bool {
		return 'rank_math_focus_keyword' === $key || in_array( $key, self::TEXT_KEYS, true );
	}

	/**
	 * Whether a plain text value holds markup written as entities (`&lt;img&gt;`, at any depth). Rank Math strips it
	 * since 1.0.284, so no pull or push brings it to the other site. It is a value the site itself may hold,
	 * so it is still read, and an Undo still removes it or puts it back.
	 *
	 * @param string $key Claimed metadata key.
	 * @param mixed  $value Stored value.
	 */
	public static function hides_markup( string $key, $value ): bool {
		if ( ! is_string( $value ) || ! self::plain_text( $key ) ) {
			return false;
		}
		for ( $round = 0; $round < 10; $round++ ) {
			$decoded = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( 1 === preg_match( '#<[a-z!/?]#i', $decoded ) ) {
				return true;
			}
			if ( $decoded === $value ) {
				return false;
			}
			$value = $decoded;
		}
		// Encoded deeper than any editor writes it.
		return true;
	}

	/**
	 * RankMath\CMB2::sanitize_textfield() of Rank Math 1.0.280 (includes/class-cmb2.php),
	 * step for step. It differs from sanitize_text_field() only in which percent octets
	 * it removes: two digits (`%20`), never letters, so `caf%C3%A9.jpg`, `%2F` and a
	 * keyword such as `100%ab` are stored as they are.
	 *
	 * @param string $value Value.
	 */
	private static function textfield( string $value ): string {
		$filtered = wp_check_invalid_utf8( $value );
		if ( false !== strpos( $filtered, '<' ) ) {
			$filtered = wp_pre_kses_less_than( $filtered );
			$filtered = wp_strip_all_tags( $filtered, false );
			$filtered = str_replace( "<\n", "&lt;\n", $filtered );
		}
		$filtered = trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $filtered ) );
		$found    = false;
		while ( preg_match( '/%[0-9]{2}/i', $filtered, $match ) ) {
			$filtered = str_replace( $match[0], '', $filtered );
			$found    = true;
		}
		if ( $found ) {
			$filtered = trim( (string) preg_replace( '/ +/', ' ', $filtered ) );
		}
		return (string) apply_filters( 'sanitize_text_field', $filtered, $value ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, as Rank Math applies it.
	}

	/**
	 * A web address as Rank Math stores it (esc_url_raw()): absolute with http or https
	 * and a host, or a path from the site root.
	 *
	 * @param string $value Stored value.
	 */
	private static function url( string $value ): bool {
		if ( 1 === preg_match( '/[\s\x00-\x1f\x7f]/', $value ) ) {
			return false;
		}
		if ( '/' === $value[0] && ( ! isset( $value[1] ) || '/' !== $value[1] ) ) {
			return true;
		}
		return 1 === preg_match( '#^https?://[^/?\#@:]+#i', $value );
	}

	/**
	 * Editorial labels, never raw metadata names.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'title'                => __( 'SEO title', 'stagebridge' ),
			'description'          => __( 'Meta description', 'stagebridge' ),
			'focus_keyword'        => __( 'Focus keywords', 'stagebridge' ),
			'canonical'            => __( 'Canonical URL', 'stagebridge' ),
			'robots'               => __( 'Robots directives', 'stagebridge' ),
			'advanced_robots'      => __( 'Advanced robots directives', 'stagebridge' ),
			'primary_category'     => __( 'Primary category', 'stagebridge' ),
			'facebook_title'       => __( 'Facebook title', 'stagebridge' ),
			'facebook_description' => __( 'Facebook description', 'stagebridge' ),
			'facebook_image'       => __( 'Facebook image', 'stagebridge' ),
			'twitter_title'        => __( 'Twitter title', 'stagebridge' ),
			'twitter_description'  => __( 'Twitter description', 'stagebridge' ),
			'twitter_image'        => __( 'Twitter image', 'stagebridge' ),
			'twitter_use_facebook' => __( 'Twitter uses Facebook settings', 'stagebridge' ),
		);
	}

	/** Read only activation storage from the site in scope. */
	public static function active(): bool {
		return in_array( self::PLUGIN, (array) get_option( 'active_plugins', array() ), true );
	}

	/**
	 * Rank Math's version as it recorded it in the database of the site in scope
	 * (`rank_math_version`, written by its installer and updater), or '' when missing
	 * or not a version. No plugin files or constants are read.
	 *
	 * Admission rule (Daniel, 2026-10-30): any version that passes this format check.
	 */
	public static function version(): string {
		$version = get_option( 'rank_math_version', '' );
		return self::checked_version( is_string( $version ) ? $version : '' );
	}

	/**
	 * A version that passes the format check (major.minor, then version characters), or ''.
	 *
	 * @param string $version Recorded version.
	 */
	public static function checked_version( string $version ): string {
		$version = trim( $version );
		return 1 === preg_match( '/^\d+\.\d+[0-9A-Za-z.\-]*$/D', $version ) ? $version : '';
	}
}
