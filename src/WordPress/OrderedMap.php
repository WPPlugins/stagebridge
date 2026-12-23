<?php
/**
 * Maps whose order means something.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * A fingerprint sorts the keys of a map, so two maps that differ only in their order read alike. Where a plugin
 * shows the entries of a map in their order, such as the fields of a form or the choices of a list, the payload
 * holds the keys and the entries as two lists, whose order counts.
 */
final class OrderedMap {

	private const KEYS = '@keys';

	private const ENTRIES = '@entries';

	/**
	 * A map as two lists. A list stays as it is.
	 *
	 * @param array<mixed> $map Map.
	 * @return array<mixed>
	 */
	public static function export( array $map ): array {
		return array_keys( $map ) === array_keys( array_keys( $map ) ) ? $map : array(
			self::KEYS    => array_keys( $map ),
			self::ENTRIES => array_values( $map ),
		);
	}

	/**
	 * The map again.
	 *
	 * @param array<mixed> $value What export() gave.
	 * @return array<mixed>
	 */
	public static function import( array $value ): array {
		$keys    = $value[ self::KEYS ] ?? null;
		$entries = $value[ self::ENTRIES ] ?? null;
		if ( ! is_array( $keys ) || ! is_array( $entries ) || count( $value ) !== 2 || count( $keys ) !== count( $entries ) || array_filter( $keys, 'is_scalar' ) !== $keys ) {
			return $value;
		}
		return array_combine( $keys, $entries );
	}

	/**
	 * Every map with numbers for keys, at any depth, as export() gives it, or back.
	 *
	 * @param array<mixed> $value  Value.
	 * @param bool         $export Direction.
	 * @return array<mixed>
	 */
	public static function numbered( array $value, bool $export ): array {
		if ( ! $export ) {
			$value = self::import( $value );
		}
		$numbered = array() !== $value;
		foreach ( $value as $key => $entry ) {
			$numbered      = $numbered && is_int( $key );
			$value[ $key ] = is_array( $entry ) ? self::numbered( $entry, $export ) : $entry;
		}
		return $export && $numbered ? self::export( $value ) : $value;
	}

	/**
	 * A map and the maps in it, as export() gives them, or back.
	 *
	 * @param array<mixed> $value  Value.
	 * @param bool         $export Direction.
	 * @return array<mixed>
	 */
	public static function nested( array $value, bool $export ): array {
		if ( ! $export ) {
			$value = self::import( $value );
		}
		foreach ( $value as $key => $entry ) {
			$value[ $key ] = is_array( $entry ) ? self::nested( $entry, $export ) : $entry;
		}
		return $export ? self::export( $value ) : $value;
	}
}
