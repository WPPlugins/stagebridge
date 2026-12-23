<?php
/**
 * Keys and passwords written into code.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a piece of code, such as a WPCode snippet, holds what looks like a key, password, token or licence.
 *
 * A setting or a form keeps its values under names, code writes them down beside a name: a variable, a constant,
 * an array entry, a header or an address. So a text beside a name of a secret is looked at, and texts whose own
 * form gives them away. A snippet it finds starts unticked in the review, so a person decides (LooksForSecrets).
 *
 * Left alone on purpose: numbers and keys that every visitor of the site reads and that are made for that, such as
 * analytics numbers, a CAPTCHA's site key and the key in the address of a Google map. Not found: a secret
 * put together from pieces, encoded, with spaces in it, or written without a name that says what it is.
 */
final class CodeSecrets {

	/** Texts that are a secret by their form, beside those of ContentPolicy::is_credential_string(). */
	private const FORMS = array(
		'/(?<![A-Za-z0-9])(?:sk-(?=[A-Za-z_\-]{0,60}[0-9])[A-Za-z0-9_\-]{20}|key-[0-9a-f]{32}|xkeysib-[0-9a-f]{20,}|GOCSPX-[A-Za-z0-9_\-]{20,}|c[ks]_[0-9a-f]{40}|github_pat_[A-Za-z0-9_]{30,}|glpat-[A-Za-z0-9_\-]{20,}|SG\.[A-Za-z0-9_\-]{16,}\.[A-Za-z0-9_\-]{16,}|AIza[A-Za-z0-9_\-]{30,}|[0-9a-f]{32}-us[0-9]{1,2}(?![0-9A-Za-z])|eyJ[A-Za-z0-9_\-]{10,500}\.eyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,})/',
		'#hooks\.slack\.com/services/[A-Z0-9]+/[A-Z0-9]+/[A-Za-z0-9]{16,}|discord(?:app)?\.com/api/webhooks/[0-9]+/[A-Za-z0-9_\-]{30,}|/bot[0-9]{6,12}:[A-Za-z0-9_\-]{30,}#',
		// The header that signs a request in, whatever it calls its kind of key.
		'/\bAuthorization["\']?\s{0,20}(?:=>|:|,)\s{0,20}["\']?(?:[A-Za-z\-]{3,30}\s)?(?=[A-Za-z_\-.]*[0-9])[A-Za-z0-9._~+\/=\-]{16,}["\']/i',
		'/\bBearer\s+(?=[A-Za-z_\-.]*[0-9])[A-Za-z0-9._~+\/\-]{16,}/',
		'/\bBasic\s+(?=[A-Za-z]*?(?:[0-9+\/]|[a-z][A-Z]))[A-Za-z0-9+\/]{12,}={0,2}(?![A-Za-z0-9+\/\s])/',
		// An address with a name and password in it.
		'#[a-z][a-z0-9+.\-]{1,20}://[^\s/:@"\'<>{}$]{1,100}:[^\s/:@"\'<>{}$]{3,200}@[A-Za-z0-9\[]#',
		// An application password of WordPress, as it is shown.
		'/["\':](?:[A-Za-z0-9]{4} ){5}[A-Za-z0-9]{4}["\']/',
		// A name and password for a request, and the password of a WordPress user.
		'/\bCURLOPT_USERPWD\b\s*(?:,|=>)\s*(["\'])[^"\':\s]+:[^"\'\s]+\1/',
		'/\b(?:base64_encode|btoa)\s*\(\s*(["\'])[^"\':\s$]+:(?!\/\/)[^"\'\s$]+\1/',
		'/\bwp_set_password\s*\(\s*(["\'])[^"\'\s]+\1/',
		'/\bwp_create_user\s*\(\s*(["\'])[^"\']*\1\s*,\s*(["\'])[^"\'\s]+\2/',
	);

	/** Public by design: Cloudflare's analytics token and the key in the address of a Google map. */
	private const PUBLIC_FORMS = '#data-cf-beacon\s*=\s*(?:\'[^\']{0,500}\'|"[^"]{0,500}")|(?:maps\.googleapis\.com|maps\.google\.com|www\.google\.com)/maps/(?:api/js|embed)[^\s"\'<>?]{0,50}\?[^\s"\'<>]{0,500}#i';

	/** A name, and a text in quotes that is given to it, compared with it, passed to it or follows it as the next argument. */
	private const NAMED_TEXT = '/(?<![A-Za-z0-9_\-])([A-Za-z_][A-Za-z0-9_\-]{1,80}+)(?:["\'`]?\s{0,20}\]?\s{0,20}(?:=>|[=!]==?|=|:|\()|["\']\s{0,20},)\s{0,20}(?:"([^"\r\n]{6,500})"|\'([^\'\r\n]{6,500})\'|`([^`\r\n]{6,500})`)/';

	/** A name, and a text in quotes at the end of what is given to it, as in $api_key = get_option( 'x' ) ?: 'text'. */
	private const NAMED_FALLBACK = '/(?<![A-Za-z0-9_\-])([A-Za-z_][A-Za-z0-9_\-]{1,80}+)["\']?\s{0,20}\]?\s{0,20}=(?!=)[^;,\r\n]{1,200}?(?:\?|:|\|\||\))\s{0,20}(?:"([^"\r\n]{6,500})"|\'([^\'\r\n]{6,500})\'|`([^`\r\n]{6,500})`)/';

	/** A name and a bare text, as in an address or in a header that is one text. */
	private const NAMED_WORD = '/(?<![A-Za-z0-9_\-])([A-Za-z_][A-Za-z0-9_\-]{1,80}+)(?:=|:\s?)([A-Za-z0-9_\-+\/]{16,500}+)(?!\s*[(:>\[.])/';

	/** A name and a value in the part of an address or of a request's body that lists them. */
	private const NAMED_ARGUMENT = '/[?&](?:amp;)?([A-Za-z_][A-Za-z0-9_\-]{1,80}+)=([^&\s"\'`<>]{6,500})/';

	/** A form field with its value. */
	private const NAMED_FIELD = '/\bname\s*=\s*["\']([A-Za-z_][A-Za-z0-9_\-]{1,80}+)["\'][^<>]{0,300}?\bvalue\s*=\s*["\']([^"\'<>]{6,500})["\']/i';

	private const PASSWORD = 'password';

	private const TOKEN = 'token';

	private const KEY = 'key';

	/**
	 * Whether code holds what looks like a secret. Code that cannot be searched counts as holding one.
	 *
	 * @param string $code Code.
	 */
	public static function holds( string $code ): bool {
		$code = preg_replace( self::PUBLIC_FORMS, ' ', $code );
		if ( ! is_string( $code ) || ContentPolicy::is_credential_string( $code ) ) {
			return true;
		}
		foreach ( self::FORMS as $form ) {
			if ( 0 !== preg_match( $form, $code ) ) {
				return true;
			}
		}
		foreach ( array( self::NAMED_TEXT, self::NAMED_FALLBACK, self::NAMED_WORD, self::NAMED_ARGUMENT, self::NAMED_FIELD ) as $pattern ) {
			$from = 0;
			// One at a time, so a long snippet needs no list of everything in it.
			while ( true ) {
				$found = preg_match( $pattern, $code, $match, PREG_OFFSET_CAPTURE, $from );
				if ( 1 !== $found ) {
					if ( false === $found ) {
						return true;
					}
					break;
				}
				list( $value, $at ) = end( $match );
				// What follows the name may be a name itself, as in array( 'x' => 'token', 'token' => '...' ).
				$from  = (int) $match[1][1] + strlen( (string) $match[1][0] );
				$kind  = self::kind( (string) $match[1][0] );
				$value = (string) $value;
				if ( self::PASSWORD === $kind && 1 === preg_match( '/^[A-Za-z_\-:\\\\]+$/', $value )
					&& ( self::NAMED_FALLBACK === $pattern || false !== strpos( substr( $code, $from, (int) $at - $from ), ',' ) )
					&& 1 !== preg_match( '/(?:\bdefine|_option)\s*\(\s*["\']$/', substr( $code, max( 0, (int) $match[1][1] - 40 ), min( 40, (int) $match[1][1] ) ) ) ) {
					// A plain word beside it, as in __( 'Lost password', 'shop' ), that nothing saves under that name.
					continue;
				}
				if ( '' !== $kind && ( self::NAMED_WORD !== $pattern || self::PASSWORD !== $kind ) && self::is_secret( $kind, $value ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * What a name says it holds, by its last word: "smtp_password", "clientSecret" and "X-Api-Key" name a secret,
	 * "password_label" and "token_url" do not.
	 *
	 * @param string $name Name of a variable, constant, entry or argument.
	 * @return string One of the constants above, or an empty text.
	 */
	private static function kind( string $name ): string {
		$name  = (string) preg_replace( array( '/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/', '/[^A-Za-z0-9]+/' ), array( '$1_$2', '$1_$2', '_' ), $name );
		$words = explode( '_', strtolower( (string) preg_replace( '/_?[0-9]+$/', '', trim( $name, '_' ) ) ) );
		$last  = (string) end( $words );
		$prior = count( $words ) > 1 ? $words[ count( $words ) - 2 ] : '';
		if ( in_array( $last, array( 'password', 'passwd', 'passphrase', 'pwd', 'pass' ), true ) ) {
			return self::PASSWORD;
		}
		if ( in_array( $last, array( 'secret', 'token', 'apikey', 'credential', 'credentials', 'salt', 'license', 'licence' ), true )
			|| ( in_array( $last, array( 'code', 'number' ), true ) && in_array( $prior, array( 'license', 'licence', 'purchase', 'activation' ), true ) )
			|| ( 'key' === $last && in_array( $prior, array( 'api', 'access', 'private', 'secret', 'client', 'auth', 'consumer', 'encryption', 'signing', 'license', 'licence', 'activation', 'purchase', 'account', 'master', 'app' ), true ) ) ) {
			return self::TOKEN;
		}
		if ( 'appid' === $last ) {
			return self::KEY;
		}
		// "key" alone names an entry (ACF, a keyboard), and these are public.
		return 'key' === $last && ! in_array( $prior, array( '', 'site', 'public', 'publishable' ), true ) ? self::KEY : '';
	}

	/**
	 * Whether a text beside such a name is a secret, not the name of a field, a label, an address or a gap to fill in.
	 *
	 * @param string $kind  What the name says it holds.
	 * @param string $value Text.
	 */
	private static function is_secret( string $kind, string $value ): bool {
		if ( self::PASSWORD === $kind && 1 === preg_match( '/^(?:[A-Za-z0-9]{4} ){3}[A-Za-z0-9]{4}$/', $value ) ) {
			// A mail password for apps, as Google shows it.
			return true;
		}
		if ( 1 === preg_match( '/\s|^pk\.eyJ|\{\{|<[?%]|^\$?\{[^{}]*\}$|^\{?\$[A-Za-z_][A-Za-z0-9_>\-]*\}?$|^%[a-z]+%?$|^https?:|^[.#][A-Za-z_\-]+$|^\[|(.)\1{5}|\*{3}/i', $value ) ) {
			return false;
		}
		if ( 1 === preg_match( '/(?:^|[^a-z])(?:your|example|placeholder|changeme|insert|replace)(?:[^a-z]|$)/i', $value ) && 1 !== preg_match( self::PASSWORD === $kind ? '/[0-9]/' : '/(?=[A-Za-z]*[0-9])[A-Za-z0-9]{12,}/', $value ) ) {
			// A gap to fill in.
			return false;
		}
		$digit = 1 === preg_match( '/[0-9]/', $value );
		if ( ! $digit && ( ContentPolicy::is_secret_name( $value ) || in_array( strtolower( $value ), array( 'required', 'optional', 'string', 'number', 'textarea', 'hidden', 'confirmed', 'nullable', 'disabled', 'enabled', 'default' ), true ) ) ) {
			// The name of a field, or a rule for one.
			return false;
		}
		if ( self::PASSWORD === $kind ) {
			return true;
		}
		if ( 1 === preg_match( '/^[A-Za-z]+(?:[_\-][A-Za-z]+)+(?:[_\-]?v?[0-9]{1,3})?$/', $value ) ) {
			// Words, as in "my_shop_menu_v2".
			return false;
		}
		$letter = 1 === preg_match( '/[A-Za-z]/', $value );
		if ( self::KEY === $kind ) {
			return $digit && $letter && 1 === preg_match( '/^[A-Za-z0-9+\/=]{20,}$/', $value );
		}
		return strlen( $value ) >= 8 && ( $digit || strlen( $value ) >= 20 || 1 === preg_match( '/^(?=.*[a-z][A-Z])[A-Za-z]{12,}$/', $value ) );
	}
}
