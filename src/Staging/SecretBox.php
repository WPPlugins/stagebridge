<?php
/**
 * Encryption for stored staging credentials.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * Seals the staging database password and the HTTP authentication password
 * before they are stored in the jobs and pairs tables.
 *
 * Uses libsodium's secretbox (XSalsa20 and Poly1305) with a key derived from
 * the site's secret keys, so a database dump alone does not reveal them. The
 * staging wp-config.php necessarily holds its own database password in plain
 * text, like every wp-config.php.
 */
final class SecretBox {

	/**
	 * Prefix of sealed values.
	 */
	private const PREFIX = 'sb1:';

	/**
	 * Key.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Constructor.
	 *
	 * @param string $material Key material, for example the site's salts.
	 */
	public function __construct( string $material ) {
		$this->key = hash( 'sha256', 'stagebridge-staging-secrets' . "\n" . $material, true );
	}

	/**
	 * Box keyed with the running site's AUTH_KEY and AUTH_SALT.
	 */
	public static function for_current_site(): self {
		return new self( wp_salt( 'auth' ) );
	}

	/**
	 * Seal a value. Empty stays empty.
	 *
	 * @param string $value Plain value.
	 */
	public function seal( string $value ): string {
		if ( '' === $value ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $value, $nonce, $this->key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Stores binary ciphertext as text.
	}

	/**
	 * Open a sealed value, or null when it was sealed with another key or changed.
	 *
	 * @param string $sealed Sealed value.
	 */
	public function open( string $sealed ): ?string {
		if ( '' === $sealed ) {
			return '';
		}
		if ( 0 !== strpos( $sealed, self::PREFIX ) ) {
			return null;
		}
		$raw = base64_decode( substr( $sealed, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reads stored ciphertext.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->key );
		return false === $plain ? null : $plain;
	}
}
