<?php
/**
 * Editorial post storage formats, first verified against Yoast SEO 28.8.
 *
 * Admission: a recorded Yoast version that passes the format check on both
 * sites, and every stored value must match the format below; a value that
 * does not is left alone on both sites.
 *
 * @package StageBridge
 */

namespace StageBridge\Yoast;

defined( 'ABSPATH' ) || exit;

/** Exact allowlist; scores, extension schemas and term inputs stay local. */
final class Manifest {
	public const PLUGIN = 'wordpress-seo/wp-seo.php';
	/** Release whose storage these formats were taken from. Information only. */
	public const TESTED_VERSION = '28.8';
	public const PREFIX         = '_yoast_wpseo_';
	public const FIELDS         = array(
		'seo_title'            => array( 'title' ),
		'description'          => array( 'metadesc' ),
		'focus_keyphrase'      => array( 'focuskw' ),
		'canonical'            => array( 'canonical' ),
		'robots'               => array( 'meta-robots-noindex', 'meta-robots-nofollow', 'meta-robots-adv' ),
		'primary_category'     => array( 'primary_category' ),
		'facebook_title'       => array( 'opengraph-title' ),
		'facebook_description' => array( 'opengraph-description' ),
		'facebook_image'       => array( 'opengraph-image', 'opengraph-image-id' ),
		'twitter_title'        => array( 'twitter-title' ),
		'twitter_description'  => array( 'twitter-description' ),
		'twitter_image'        => array( 'twitter-image', 'twitter-image-id' ),
		'schema'               => array( 'schema_page_type', 'schema_article_type' ),
	);

	/**
	 * Yoast 28.8's stored defaults (inc/class-wpseo-meta.php: 'default_value', '' when
	 * a field defines none). WPSEO_Meta::remove_meta_if_default() and
	 * dont_save_meta_if_default() never store a value equal to its default, so such a
	 * value is read as absent. primary_category is not a WPSEO_Meta field and has none.
	 */
	public const DEFAULTS = array(
		'title'                 => '',
		'metadesc'              => '',
		'focuskw'               => '',
		'canonical'             => '',
		'meta-robots-noindex'   => '0',
		'meta-robots-nofollow'  => '0',
		'meta-robots-adv'       => '',
		'opengraph-title'       => '',
		'opengraph-description' => '',
		'opengraph-image'       => '',
		'opengraph-image-id'    => '',
		'twitter-title'         => '',
		'twitter-description'   => '',
		'twitter-image'         => '',
		'twitter-image-id'      => '',
		'schema_page_type'      => '',
		'schema_article_type'   => '',
	);

	/** Pinned schema enums; extension types are deliberately unsupported. */
	public const PAGE_TYPES    = array( '', 'WebPage', 'ItemPage', 'AboutPage', 'FAQPage', 'QAPage', 'ProfilePage', 'ContactPage', 'MedicalWebPage', 'CollectionPage', 'CheckoutPage', 'RealEstateListing', 'SearchResultsPage' );
	public const ARTICLE_TYPES = array( '', 'Article', 'BlogPosting', 'SocialMediaPosting', 'NewsArticle', 'AdvertiserContentArticle', 'SatiricalArticle', 'ScholarlyArticle', 'TechArticle', 'Report', 'None' );

	/**
	 * Every claimed metadata key, prefixed, without translating anything: the
	 * ownership check used on metadata hooks.
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		$keys = array();
		foreach ( self::FIELDS as $suffixes ) {
			foreach ( $suffixes as $suffix ) {
				$keys[] = self::PREFIX . $suffix;
			}
		}
		return $keys;
	}

	/**
	 * Field a claimed metadata key belongs to, or null for any other key
	 * (scores, readability, links, cornerstone and other keys Yoast computes
	 * or keeps for itself). Untranslated, so metadata hooks stay cheap.
	 *
	 * @param string $key Metadata key.
	 */
	public static function field_of( string $key ): ?string {
		if ( 0 !== strpos( $key, self::PREFIX ) ) {
			return null;
		}
		$suffix = substr( $key, strlen( self::PREFIX ) );
		foreach ( self::FIELDS as $field => $suffixes ) {
			if ( in_array( $suffix, $suffixes, true ) ) {
				return $field;
			}
		}
		return null;
	}

	/**
	 * Stored value of a claimed key, or null when absent or equal to Yoast's default
	 * (which Yoast itself never stores).
	 *
	 * @param int                              $id Owner.
	 * @param string                           $suffix Manifest suffix.
	 * @param array<string, list<string>>|null $rows Raw meta values of the owner already read by key, null to read them through WordPress.
	 * @return mixed
	 */
	public static function stored( int $id, string $suffix, ?array $rows = null ) {
		if ( null !== $rows ) {
			if ( ! isset( $rows[ self::PREFIX . $suffix ] ) ) {
				return null;
			}
			$value = \StageBridge\WordPress\PostCaches::single( $rows, self::PREFIX . $suffix );
			return array_key_exists( $suffix, self::DEFAULTS ) && self::DEFAULTS[ $suffix ] === $value ? null : $value;
		}
		if ( ! metadata_exists( 'post', $id, self::PREFIX . $suffix ) ) {
			return null;
		}
		$value = get_post_meta( $id, self::PREFIX . $suffix, true );
		return array_key_exists( $suffix, self::DEFAULTS ) && self::DEFAULTS[ $suffix ] === $value ? null : $value;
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
		foreach ( self::FIELDS[ $field ] ?? array() as $suffix ) {
			$value = self::stored( $id, $suffix );
			if ( null !== $value ) {
				$raw[ $suffix ] = $value;
			}
		}
		return array() === $raw ? \StageBridge\WordPress\PersonChanges::DELETED : \StageBridge\Kernel\Fingerprint::value( $raw );
	}

	/**
	 * Whether a stored value looks like a key, password, token or licence.
	 *
	 * @param mixed $value Raw stored value.
	 */
	public static function secret( $value ): bool {
		return is_string( $value ) && \StageBridge\WordPress\ContentPolicy::is_secret_setting( '', $value );
	}

	/**
	 * Validate the pinned storage shape without loading source plugin PHP.
	 *
	 * @param string $key Manifest suffix.
	 * @param mixed  $value Raw stored value.
	 */
	public static function valid( string $key, $value ): bool {
		if ( ! is_string( $value ) || self::secret( $value ) ) {
			return false;
		}
		if ( 'schema_page_type' === $key ) {
			return in_array( $value, self::PAGE_TYPES, true );
		}
		if ( 'schema_article_type' === $key ) {
			return in_array( $value, self::ARTICLE_TYPES, true );
		}
		if ( 'meta-robots-noindex' === $key ) {
			return in_array( $value, array( '', '0', '1', '2' ), true );
		}
		if ( 'meta-robots-nofollow' === $key ) {
			return in_array( $value, array( '', '0', '1' ), true );
		}
		if ( 'meta-robots-adv' === $key ) {
			return '' === $value || ! array_diff( explode( ',', $value ), array( 'noarchive', 'nosnippet', 'noimageindex' ) );
		}
		if ( 'primary_category' === $key || '-image-id' === substr( $key, -9 ) ) {
			return '' === $value || ctype_digit( $value );
		}
		if ( in_array( $key, array( 'canonical', 'opengraph-image', 'twitter-image' ), true ) && '' !== $value && ! self::url( $value, 'canonical' === $key ? array( 'http', 'https' ) : array( 'http', 'https', 'ftp', 'ftps' ) ) ) {
			return false;
		}
		return self::sanitized( $key, $value );
	}

	/**
	 * Whether Yoast's own save would store a text value exactly as it is, reproduced with
	 * WordPress's functions from WPSEO_Meta::sanitize_post_meta() of Yoast 28.8: the
	 * canonical through WPSEO_Utils::sanitize_url(), every other claimed text field
	 * (titles, descriptions, keyphrase and, because Yoast 28.8 declares its social
	 * fields `hidden`, the social image URLs and IDs too) through
	 * WPSEO_Utils::sanitize_text_field( trim() ). No claimed field is a textarea in 28.8.
	 * Such a value is a format problem of its own field only. Enumerated keys are
	 * checked above. Without WordPress loaded (kernel tests) only the shape is checked.
	 *
	 * @param string $key Manifest suffix.
	 * @param string $value Stored value.
	 */
	private static function sanitized( string $key, string $value ): bool {
		if ( '' === $value || in_array( $key, array( 'primary_category', 'meta-robots-noindex', 'meta-robots-nofollow', 'meta-robots-adv', 'schema_page_type', 'schema_article_type' ), true ) || ! function_exists( 'wp_strip_all_tags' ) ) {
			return true;
		}
		$clean = 'canonical' === $key ? self::sanitize_url( $value ) : self::sanitize_text_field( trim( $value ) );
		$clean = apply_filters( 'wpseo_sanitize_post_meta_' . self::PREFIX . $key, $clean, $value, array(), self::PREFIX . $key ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Yoast's own filter, as its save applies it.
		return $clean === $value;
	}

	/**
	 * WPSEO_Utils::sanitize_text_field() of Yoast 28.8 (inc/class-wpseo-utils.php), step for step.
	 *
	 * @param string $value Value.
	 */
	private static function sanitize_text_field( string $value ): string {
		$filtered = wp_check_invalid_utf8( $value );
		if ( false !== strpos( $filtered, '<' ) ) {
			$filtered = wp_pre_kses_less_than( $filtered );
			$filtered = wp_strip_all_tags( $filtered, true );
		} else {
			$filtered = trim( (string) preg_replace( '`[\r\n\t ]+`', ' ', $filtered ) );
		}
		$found = false;
		while ( preg_match( '`[^%](%[a-f0-9]{2})`i', $filtered, $match ) ) {
			$filtered = str_replace( $match[1], '', $filtered );
			$found    = true;
		}
		if ( $found ) {
			$filtered = trim( (string) preg_replace( '` +`', ' ', $filtered ) );
		}
		return (string) apply_filters( 'sanitize_text_field', $filtered, $value ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, as Yoast applies it.
	}

	/**
	 * WPSEO_Utils::sanitize_url() of Yoast 28.8 for the canonical (http and https), step for step.
	 *
	 * @param string $value Value.
	 */
	private static function sanitize_url( string $value ): string {
		if ( 1 === preg_match( '/[\x80-\xff]/', $value ) ) {
			preg_match( '`^((?:[a-z][a-z0-9+.\-]*:)?//[^/?#]*)?(.*)$`is', $value, $split );
			$value = ( $split[1] ?? '' ) . preg_replace_callback(
				'/[\x80-\xff]/',
				static function ( array $bytes ): string {
					return rawurlencode( $bytes[0] );
				},
				$split[2] ?? ''
			);
		}
		$url   = '';
		$parts = wp_parse_url( $value );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		if ( isset( $parts['scheme'], $parts['host'] ) ) {
			$url = $parts['scheme'] . '://';
			if ( isset( $parts['user'] ) ) {
				$url .= rawurlencode( $parts['user'] );
				$url .= isset( $parts['pass'] ) ? ':' . rawurlencode( $parts['pass'] ) : '';
				$url .= '@';
			}
			$parts['host'] = preg_replace( '`[^a-z0-9-.:\[\]\\x80-\\xff]`', '', strtolower( $parts['host'] ) );
			$url          .= $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		}
		if ( isset( $parts['path'] ) && 0 === strpos( $parts['path'], '/' ) ) {
			$path = self::encoded_text( explode( '/', wp_strip_all_tags( $parts['path'] ) ) );
			$url .= str_replace( '%40', '@', implode( '/', $path ) );
		}
		if ( '' === $url ) {
			return '';
		}
		if ( isset( $parts['query'] ) ) {
			wp_parse_str( $parts['query'], $parsed_query );
			$parsed_query = array_combine( self::encoded_text( array_map( 'strval', array_keys( $parsed_query ) ) ), self::encoded_text( array_values( $parsed_query ) ) );
			$url          = add_query_arg( $parsed_query, $url );
		}
		if ( isset( $parts['fragment'] ) ) {
			$url .= '#' . self::encoded_text( array( $parts['fragment'] ) )[0];
		}
		if ( false !== strpos( $url, '%' ) ) {
			$url = (string) preg_replace_callback(
				'`%[a-fA-F0-9]{2}`',
				static function ( array $octets ): string {
					return strtolower( $octets[0] );
				},
				$url
			);
		}
		return esc_url_raw( $url, array( 'http', 'https' ) );
	}

	/**
	 * WPSEO_Utils::sanitize_encoded_text_field() for a list of strings (nested lists as Yoast maps them).
	 *
	 * @param array<int|string,mixed> $values Values.
	 * @return array<int|string,mixed>
	 */
	private static function encoded_text( array $values ): array {
		return array_map(
			static function ( $value ) {
				return is_array( $value ) ? self::encoded_text( $value ) : rawurlencode( sanitize_text_field( rawurldecode( (string) $value ) ) );
			},
			$values
		);
	}

	/**
	 * A web address as WPSEO_Utils::sanitize_url() stores it: absolute with an allowed
	 * scheme and a host, or a path from the site root.
	 *
	 * @param string   $value Stored value.
	 * @param string[] $schemes Allowed schemes.
	 */
	private static function url( string $value, array $schemes ): bool {
		if ( 1 === preg_match( '/[\s\x00-\x1f\x7f]/', $value ) ) {
			return false;
		}
		if ( '/' === $value[0] && ( ! isset( $value[1] ) || '/' !== $value[1] ) ) {
			return true;
		}
		return 1 === preg_match( '#^([a-z][a-z0-9+.-]*)://(?:[^/?\#@]*@)?[^/?\#@:]+#i', $value, $parts ) && in_array( strtolower( $parts[1] ), $schemes, true );
	}

	/**
	 * Editorial labels, never raw metadata names.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'seo_title'            => __( 'SEO title', 'stagebridge' ),
			'description'          => __( 'Meta description', 'stagebridge' ),
			'focus_keyphrase'      => __( 'Focus keyphrase', 'stagebridge' ),
			'canonical'            => __( 'Canonical URL', 'stagebridge' ),
			'robots'               => __( 'Robots directives', 'stagebridge' ),
			'primary_category'     => __( 'Primary category', 'stagebridge' ),
			'facebook_title'       => __( 'Facebook title', 'stagebridge' ),
			'facebook_description' => __( 'Facebook description', 'stagebridge' ),
			'facebook_image'       => __( 'Facebook image', 'stagebridge' ),
			'twitter_title'        => __( 'Twitter title', 'stagebridge' ),
			'twitter_description'  => __( 'Twitter description', 'stagebridge' ),
			'twitter_image'        => __( 'Twitter image', 'stagebridge' ),
			'schema'               => __( 'Schema page and article types', 'stagebridge' ),
		);
	}

	/** Read only activation storage from the site in scope. */
	public static function active(): bool {
		return in_array( self::PLUGIN, (array) get_option( 'active_plugins', array() ), true );
	}

	/**
	 * Yoast's version as it recorded it in the database of the site in scope,
	 * or '' when missing or not a version. No plugin files or constants are read.
	 *
	 * Admission rule (Daniel, 2026-10-30): any version that passes this format check.
	 */
	public static function version(): string {
		$options = get_option( 'wpseo', array() );
		return self::checked_version( is_array( $options ) && isset( $options['version'] ) && is_string( $options['version'] ) ? $options['version'] : '' );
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
