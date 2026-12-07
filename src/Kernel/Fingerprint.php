<?php
/**
 * Resource and field fingerprints.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * Hashes portable data so two sites can compare it without moving it.
 *
 * Associative keys are sorted, list order is kept and types are significant,
 * so the same data gives the same fingerprint on every site and PHP version.
 */
final class Fingerprint {

	/**
	 * Fingerprint of a whole resource payload.
	 *
	 * Adapters must return this value from discover() and fingerprint() for the
	 * payload export() would return, so the kernel can verify writes.
	 *
	 * @param array<mixed> $payload Portable payload.
	 */
	public static function of( array $payload ): string {
		return self::value( $payload );
	}

	/**
	 * One fingerprint per top level field, sorted by field name.
	 *
	 * @param array<mixed> $payload Portable payload.
	 * @return array<string, string>
	 */
	public static function fields( array $payload ): array {
		$fields = array();
		foreach ( $payload as $field => $value ) {
			$fields[ (string) $field ] = self::value( $value );
		}
		ksort( $fields, SORT_STRING );
		return $fields;
	}

	/**
	 * Fingerprint of any portable value.
	 *
	 * @param mixed $value Scalar, null or array of those.
	 */
	public static function value( $value ): string {
		return hash( 'sha256', self::canonical( $value ) );
	}

	/**
	 * Canonical JSON for a portable value.
	 *
	 * Plain json_encode is used on purpose: wp_json_encode may repair invalid
	 * UTF-8, which would let two different values share a fingerprint, and the
	 * kernel must also run without WordPress loaded.
	 *
	 * @param mixed $value Portable value.
	 * @throws \InvalidArgumentException When the value cannot be encoded.
	 */
	private static function canonical( $value ): string {
		$json = json_encode( self::normalize( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- See the method comment.

		if ( false === $json ) {
			throw new \InvalidArgumentException( 'Payload cannot be fingerprinted: ' . json_last_error_msg() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		return $json;
	}

	/**
	 * Sort associative keys recursively and reject objects and resources.
	 *
	 * @param mixed $value Portable value.
	 * @return mixed
	 * @throws \InvalidArgumentException When the value is not portable.
	 */
	private static function normalize( $value ) {
		if ( null === $value || is_scalar( $value ) ) {
			return $value;
		}

		if ( ! is_array( $value ) ) {
			throw new \InvalidArgumentException( 'Payloads may only hold scalars, null and arrays.' );
		}

		$is_list = array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! $is_list ) {
			ksort( $value, SORT_STRING );
		}

		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::normalize( $item );
		}

		return $is_list ? $value : (object) $value;
	}
}
