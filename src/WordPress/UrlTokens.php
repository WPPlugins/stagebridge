<?php
/**
 * Site URL tokens.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces the site's own URLs in payloads with tokens and back.
 *
 * The site URL and home URL are environment values: a link to
 * https://live.example.com/about/ must become a link to the staging host on
 * staging. Exports replace both URLs, in either scheme and in plain or JSON
 * escaped form, with tokens. Applies replace the tokens with the URLs of the
 * receiving site. Two sites with the same content then export the same
 * payload and the same fingerprint.
 *
 * Only whole URLs are replaced: the next character must end the host or path
 * segment, so https://live.example.com.evil.org is left alone.
 */
final class UrlTokens {

	public const HOME         = '{{stagebridge:home}}';
	public const SITEURL      = '{{stagebridge:siteurl}}';
	public const HOME_JSON    = '{{stagebridge:home:json}}';
	public const SITEURL_JSON = '{{stagebridge:siteurl:json}}';

	/**
	 * Characters that may follow a complete URL.
	 */
	private const BOUNDARY = '(?=$|[\/?#"\'<>\s\\\\),;&\]])';

	/**
	 * Regular expressions mapped to tokens, longest URL first.
	 *
	 * @var array<string, string>
	 */
	private $patterns = array();

	/**
	 * Tokens mapped to this site's URLs.
	 *
	 * @var array<string, string>
	 */
	private $urls = array();

	/**
	 * Constructor.
	 *
	 * @param string               $home    Home URL.
	 * @param string               $siteurl WordPress address.
	 * @param array<string,string> $partner The other site's "home" and "siteurl", empty outside a pair.
	 */
	public function __construct( string $home, string $siteurl, array $partner = array() ) {
		$home    = rtrim( $home, '/' );
		$siteurl = rtrim( $siteurl, '/' );

		$candidates = array(
			array( $home, self::HOME, self::HOME_JSON, true, 0 ),
		);
		if ( $siteurl !== $home ) {
			$candidates[] = array( $siteurl, self::SITEURL, self::SITEURL_JSON, true, 1 );
		}

		// The other site's address inside this site's content is read as this site's own
		// address, so the same content with only the address swapped compares equal.
		// This only changes what is compared and exported: detokenize still gives back
		// this site's own address only. The partner's WordPress address is used only
		// when this site has a separate one too, as PairUrls does.
		$partner_home    = rtrim( (string) ( $partner['home'] ?? '' ), '/' );
		$partner_siteurl = rtrim( (string) ( $partner['siteurl'] ?? '' ), '/' );
		if ( '' !== $partner_home ) {
			$candidates[] = array( $partner_home, self::HOME, self::HOME_JSON, false, 2 );
			if ( $siteurl !== $home && '' !== $partner_siteurl && $partner_siteurl !== $partner_home ) {
				$candidates[] = array( $partner_siteurl, self::SITEURL, self::SITEURL_JSON, false, 3 );
			}
		}

		// Longest first, so staging inside live's folder is not read as live's address
		// followed by a path. On equal length this site's own address comes first.
		usort(
			$candidates,
			static function ( array $a, array $b ): int {
				return array( strlen( $b[0] ), $a[4] ) <=> array( strlen( $a[0] ), $b[4] );
			}
		);

		$seen = array();
		foreach ( $candidates as list( $url, $token, $json_token, $own ) ) {
			$rest = (string) preg_replace( '#^https?://#i', '', $url );
			if ( '' === $rest || $rest === $url || isset( $seen[ $rest ] ) ) {
				continue;
			}
			$seen[ $rest ] = true;

			$this->patterns[ '~https?://' . preg_quote( $rest, '~' ) . self::BOUNDARY . '~' ]                                    = $token;
			$this->patterns[ '~https?:\\\\/\\\\/' . preg_quote( str_replace( '/', '\\/', $rest ), '~' ) . self::BOUNDARY . '~' ] = $json_token;

			if ( $own ) {
				$this->urls[ $token ]      = $url;
				$this->urls[ $json_token ] = str_replace( '/', '\\/', $url );
			}
		}
	}

	/**
	 * Tokens for the site WordPress is running.
	 *
	 * @param array<string,string> $partner The other site's "home" and "siteurl", empty outside a pair.
	 */
	public static function for_current_site( array $partner = array() ): self {
		return new self( (string) get_option( 'home' ), (string) get_option( 'siteurl' ), $partner );
	}

	/**
	 * Replace this site's URLs with tokens in every string of a value.
	 *
	 * @param mixed $value Portable value.
	 * @return mixed
	 */
	public function tokenize( $value ) {
		return $this->walk(
			$value,
			function ( string $text ): string {
				foreach ( $this->patterns as $pattern => $token ) {
					$text = (string) preg_replace( $pattern, $token, $text );
				}
				return $text;
			}
		);
	}

	/**
	 * Replace tokens with this site's URLs in every string of a value.
	 *
	 * @param mixed $value Portable value.
	 * @return mixed
	 */
	public function detokenize( $value ) {
		return $this->walk(
			$value,
			function ( string $text ): string {
				return false === strpos( $text, '{{stagebridge:' ) ? $text : strtr( $text, $this->urls );
			}
		);
	}

	/**
	 * Apply a callback to every string in a value. Array keys are kept.
	 *
	 * @param mixed                    $value    Portable value.
	 * @param callable(string): string $callback String transformation.
	 * @return mixed
	 */
	private function walk( $value, callable $callback ) {
		if ( is_string( $value ) ) {
			return $callback( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = $this->walk( $item, $callback );
			}
		}
		return $value;
	}
}
