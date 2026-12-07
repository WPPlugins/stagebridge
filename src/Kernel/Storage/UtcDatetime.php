<?php
/**
 * UTC datetime conversion for table columns.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Converts between Unix times and the UTC datetime columns of the StageBridge tables.
 */
final class UtcDatetime {

	/**
	 * UTC datetime for a Unix time.
	 *
	 * @param int $time Unix time.
	 */
	public static function format( int $time ): string {
		return gmdate( 'Y-m-d H:i:s', $time );
	}

	/**
	 * Unix time for a UTC datetime, or null for empty values.
	 *
	 * @param string|null $datetime UTC datetime.
	 */
	public static function parse( ?string $datetime ): ?int {
		if ( null === $datetime || '' === $datetime ) {
			return null;
		}
		$time = strtotime( $datetime . ' UTC' );
		return false === $time ? null : $time;
	}

	/**
	 * Constants only.
	 */
	private function __construct() {
	}
}
