<?php
/**
 * Pair-aware URL tokens for URL-valued adapter fields.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Portable form of one URL-valued field, such as a canonical URL or a
 * social image URL, on either site of a pair.
 *
 * A person on staging often types the live address into a canonical field.
 * Both sites' home URLs therefore map to the same home token. Both sites'
 * WordPress addresses map to the site URL token only when both sites have a
 * WordPress address separate from home; otherwise they are plain paths
 * under home, so every value round trips on both sites. The value then
 * exports, verifies and fingerprints the same on both sides, and applies as
 * the receiving site's own address. Hosts match without case.
 *
 * Only a URL at the start of the value is replaced, in either scheme, and
 * only when it ends at a path, query or fragment boundary, so
 * https://example.com.evil.org stays foreign. Candidates are tried longest
 * first: with staging in https://example.com/staging, a value under that
 * folder belongs to staging's home, everything else under
 * https://example.com to live's home. Foreign URLs and other text are left
 * as they are.
 *
 * Use UrlTokens for HTML and other text with URLs inside it; use this class
 * for fields whose whole value is one URL.
 */
final class PairUrls {

	/**
	 * Characters that may follow a complete site URL inside a URL.
	 */
	private const BOUNDARY = '(?=$|[\/?#])';

	/**
	 * URL without scheme mapped to its token, longest first.
	 *
	 * @var array<string, string>
	 */
	private $prefixes = array();

	/**
	 * Tokens mapped to this site's URLs.
	 *
	 * @var array<string, string>
	 */
	private $urls;

	/**
	 * Constructor.
	 *
	 * @param string               $home    This site's home URL.
	 * @param string               $siteurl This site's WordPress address.
	 * @param array<string,string> $partner The other site's "home" and "siteurl", empty outside a pair.
	 */
	public function __construct( string $home, string $siteurl, array $partner = array() ) {
		$home            = rtrim( $home, '/' );
		$siteurl         = rtrim( '' === $siteurl ? $home : $siteurl, '/' );
		$partner_home    = rtrim( (string) ( $partner['home'] ?? '' ), '/' );
		$partner_siteurl = rtrim( (string) ( $partner['siteurl'] ?? '' ), '/' );
		$partner_siteurl = '' === $partner_siteurl ? $partner_home : $partner_siteurl;

		// The site URL token is used only when every known site has a separate
		// WordPress address; otherwise one site could not give it back and a
		// value would not round trip. Everything then hangs off the home token.
		$separate = $siteurl !== $home && ( '' === $partner_home || $partner_siteurl !== $partner_home );

		$this->urls = array(
			UrlTokens::HOME    => $home,
			UrlTokens::SITEURL => $separate ? $siteurl : $home,
		);

		$candidates = array( array( $home, UrlTokens::HOME ) );
		if ( $separate ) {
			$candidates[] = array( $siteurl, UrlTokens::SITEURL );
		}
		if ( '' !== $partner_home ) {
			$candidates[] = array( $partner_home, UrlTokens::HOME );
			if ( $separate ) {
				$candidates[] = array( $partner_siteurl, UrlTokens::SITEURL );
			}
		}

		$order = array();
		foreach ( $candidates as $index => $candidate ) {
			$rest = (string) preg_replace( '#^https?://#i', '', $candidate[0] );
			if ( '' === $rest || $rest === $candidate[0] ) {
				continue;
			}
			// Hosts compare without case; paths keep theirs.
			$slash = strpos( $rest, '/' );
			$rest  = false === $slash ? strtolower( $rest ) : strtolower( substr( $rest, 0, $slash ) ) . substr( $rest, $slash );
			if ( isset( $this->prefixes[ $rest ] ) ) {
				continue;
			}
			$this->prefixes[ $rest ] = $candidate[1];
			$order[ $rest ]          = $index;
		}
		// Longest first; on equal length this site's own URLs win, home before site URL.
		uksort(
			$this->prefixes,
			static function ( $a, $b ) use ( $order ): int {
				return array( strlen( (string) $b ), $order[ $a ] ) <=> array( strlen( (string) $a ), $order[ $b ] );
			}
		);
	}

	/**
	 * Tokens for the running site, or a site inside a staging scope.
	 *
	 * @param array<string,string> $partner The other site's "home" and "siteurl".
	 */
	public static function for_current_site( array $partner = array() ): self {
		return new self( (string) get_option( 'home' ), (string) get_option( 'siteurl' ), $partner );
	}

	/**
	 * Portable form of a URL-valued field. Arrays are walked, keys kept.
	 *
	 * @param mixed $value Field value.
	 * @return mixed
	 */
	public function tokenize( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( $this, 'tokenize' ), $value );
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '#^https?://#i', $value ) ) {
			return $value;
		}
		foreach ( $this->prefixes as $rest => $token ) {
			$rest    = (string) $rest;
			$slash   = strpos( $rest, '/' );
			$host    = false === $slash ? $rest : substr( $rest, 0, $slash );
			$path    = false === $slash ? '' : substr( $rest, $slash );
			$pattern = '~^(?i:https?://' . preg_quote( $host, '~' ) . ')' . preg_quote( $path, '~' ) . self::BOUNDARY . '~';
			if ( 1 === preg_match( $pattern, $value, $match ) ) {
				return $token . substr( $value, strlen( $match[0] ) );
			}
		}
		return $value;
	}

	/**
	 * This site's form of a portable URL-valued field.
	 *
	 * @param mixed $value Portable value.
	 * @return mixed
	 */
	public function detokenize( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( $this, 'detokenize' ), $value );
		}
		if ( ! is_string( $value ) ) {
			return $value;
		}
		foreach ( $this->urls as $token => $url ) {
			if ( 0 === strpos( $value, $token ) ) {
				return $url . substr( $value, strlen( $token ) );
			}
		}
		return $value;
	}
}
