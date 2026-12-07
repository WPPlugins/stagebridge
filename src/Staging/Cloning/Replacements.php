<?php
/**
 * Environment transformation of database values.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Cloning;

use StageBridge\WordPress\UrlTokens;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites live URLs and absolute paths to the staging site's, inside
 * serialized data too.
 *
 * URLs are rewritten exactly the way the WordPress adapters tokenize them:
 * the live URL in either scheme, plain or JSON escaped, and only as a whole
 * URL. A copied value therefore tokenizes on staging exactly like the
 * original does on live, so the first sync after provisioning sees no
 * difference. Paths are rewritten on whole path segments only.
 */
final class Replacements {

	/**
	 * Characters that may end a path.
	 */
	private const PATH_END = '(?=$|[\/"\'<>\s?#&,;)\]\\\\:])';

	/**
	 * Live URL tokens.
	 *
	 * @var UrlTokens
	 */
	private $live_tokens;

	/**
	 * Staging URL tokens.
	 *
	 * @var UrlTokens
	 */
	private $staging_tokens;

	/**
	 * One pattern matching every live path, longest first, or empty for none.
	 *
	 * @var string
	 */
	private $path_pattern = '';

	/**
	 * Live paths mapped to staging paths.
	 *
	 * @var array<string, string>
	 */
	private $paths = array();

	/**
	 * Substrings at least one of which every value to rewrite contains.
	 *
	 * @var list<string>
	 */
	private $needles = array();

	/**
	 * Serialized data walker.
	 *
	 * @var SerializedReplacer
	 */
	private $serialized;

	/**
	 * Constructor.
	 *
	 * @param string                $live_home    Live home URL.
	 * @param string                $staging_home Staging home URL.
	 * @param array<string, string> $paths        Live absolute folders mapped to staging folders.
	 */
	public function __construct( string $live_home, string $staging_home, array $paths ) {
		$this->live_tokens    = new UrlTokens( $live_home, $live_home );
		$this->staging_tokens = new UrlTokens( $staging_home, $staging_home );

		$host = (string) preg_replace( '#^https?://#i', '', rtrim( $live_home, '/' ) );
		$host = explode( '/', $host )[0];
		if ( '' !== $host ) {
			$this->needles[] = $host;
		}

		uksort(
			$paths,
			static function ( $a, $b ): int {
				return strlen( (string) $b ) <=> strlen( (string) $a );
			}
		);
		$alternatives = array();
		foreach ( $paths as $from => $to ) {
			$from = rtrim( (string) $from, '/' );
			$to   = rtrim( $to, '/' );
			if ( '' === $from || $from === $to ) {
				continue;
			}
			$this->paths[ $from ] = $to;
			$this->needles[]      = $from;
			$alternatives[]       = preg_quote( $from, '~' );
		}
		if ( array() !== $alternatives ) {
			// One pass, so a staging path inside the live folder is never rewritten again.
			$this->path_pattern = '~(?<![A-Za-z0-9_.\-/])(?:' . implode( '|', $alternatives ) . ')' . self::PATH_END . '~';
		}

		$this->serialized = new SerializedReplacer( array( $this, 'text' ) );
	}

	/**
	 * Whether a value holds nothing to rewrite. Cheap, so it runs on every value.
	 *
	 * @param string $value Value.
	 */
	public function is_untouched( string $value ): bool {
		foreach ( $this->needles as $needle ) {
			if ( false !== strpos( $value, $needle ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Rewrite one database value.
	 *
	 * @param string $value Value.
	 */
	public function apply( string $value ): string {
		return $this->is_untouched( $value ) ? $value : $this->serialized->replace( $value );
	}

	/**
	 * Rewrite the contents of a copied text file, such as a generated CSS
	 * file: the same URL and path rewriting as a database value, without
	 * reading it as serialized data.
	 *
	 * @param string $contents File contents.
	 */
	public function apply_text( string $contents ): string {
		return $this->is_untouched( $contents ) ? $contents : $this->text( $contents );
	}

	/**
	 * Rewrite one piece of plain text. Public for the serialized walker only.
	 *
	 * @param string $text Text.
	 */
	public function text( string $text ): string {
		$text = (string) $this->staging_tokens->detokenize( $this->live_tokens->tokenize( $text ) );
		if ( '' === $this->path_pattern ) {
			return $text;
		}
		$paths = $this->paths;
		return (string) preg_replace_callback(
			$this->path_pattern,
			static function ( array $found ) use ( $paths ): string {
				return $paths[ $found[0] ] ?? $found[0];
			},
			$text
		);
	}
}
