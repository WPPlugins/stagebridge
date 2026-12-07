<?php
/**
 * Field-level recovery material.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * Format and checks for material returned by RestoresSelectedFields.
 *
 * Material is a flat map of strings and integers. Each field of the mask has
 * one entry under field_key( $field ), holding JSON from encode(). Adapters
 * may add other entries. The kernel records hash() when it captures material
 * and passes it back with the material; check() refuses material that does
 * not match its recorded hash or misses a field of the mask, before anything
 * is written.
 */
final class RecoveryMaterial {

	/**
	 * Prefix of the entry that holds one field's material.
	 */
	public const FIELD_PREFIX = 'field:';

	/**
	 * Entry name of one field.
	 *
	 * @param string $field Field.
	 */
	public static function field_key( string $field ): string {
		return self::FIELD_PREFIX . $field;
	}

	/**
	 * Material entries for field values.
	 *
	 * @param array<string,mixed> $values Field to its destination-local before-image.
	 * @return array<string,string>
	 * @throws \InvalidArgumentException When a value cannot be encoded.
	 */
	public static function encode( array $values ): array {
		$material = array();
		foreach ( $values as $field => $value ) {
			// The kernel runs without WordPress loaded, as in Fingerprint.
			$json = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- See Fingerprint::canonical().
			if ( false === $json ) {
				throw new \InvalidArgumentException( 'Recovery material must be JSON encodable.' );
			}
			$material[ self::field_key( (string) $field ) ] = $json;
		}
		ksort( $material, SORT_STRING );
		return $material;
	}

	/**
	 * One field's before-image from checked material.
	 *
	 * @param array<string,int|string> $material Material.
	 * @param string                   $field    Field.
	 * @return mixed
	 * @throws \UnexpectedValueException When the field has no readable material.
	 */
	public static function decode( array $material, string $field ) {
		$raw = $material[ self::field_key( $field ) ] ?? null;
		if ( ! is_string( $raw ) ) {
			throw new \UnexpectedValueException( 'The recovery material has no entry for a selected field.' );
		}
		$value = json_decode( $raw, true );
		if ( null === $value && 'null' !== $raw ) {
			throw new \UnexpectedValueException( 'The recovery material of a selected field is unreadable.' );
		}
		return $value;
	}

	/**
	 * Hash recorded with the job item when the material is captured.
	 *
	 * @param array<string,int|string> $material Material.
	 */
	public static function hash( array $material ): string {
		ksort( $material, SORT_STRING );
		return Fingerprint::of( $material );
	}

	/**
	 * Refuse material that changed since capture or misses a field of the mask.
	 *
	 * @param array<mixed> $material Material.
	 * @param string[]     $fields   Approved mask.
	 * @param string|null  $hash     Hash recorded at capture.
	 * @return array<string,int|string> The checked material.
	 * @throws \UnexpectedValueException When the material cannot be used.
	 */
	public static function check( array $material, array $fields, ?string $hash ): array {
		$checked = array();
		foreach ( $material as $key => $value ) {
			if ( ! is_string( $key ) || ( ! is_string( $value ) && ! is_int( $value ) ) ) {
				throw new \UnexpectedValueException( 'The recovery material has an unexpected shape.' );
			}
			$checked[ $key ] = $value;
		}
		if ( null === $hash || ! hash_equals( $hash, self::hash( $checked ) ) ) {
			throw new \UnexpectedValueException( 'The recovery material does not match the copy recorded before the change.' );
		}
		foreach ( $fields as $field ) {
			self::decode( $checked, (string) $field );
		}
		return $checked;
	}
}
