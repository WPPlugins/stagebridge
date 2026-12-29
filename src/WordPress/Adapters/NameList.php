<?php
/**
 * A few names in one sentence.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * Plain text, escaped where it is shown.
 */
final class NameList {

	/**
	 * Most names listed. Ask for one more, so the list can say that there are others.
	 */
	public const MOST = 5;

	/**
	 * The names in quotes with commas between, and that there are more when there are.
	 *
	 * @param string[] $names Names, at most MOST + 1 needed.
	 */
	public static function of( array $names ): string {
		$list = array();
		foreach ( array_slice( array_values( $names ), 0, self::MOST ) as $name ) {
			$name   = trim( wp_strip_all_tags( $name ) );
			$list[] = '' === $name ? __( '(no title)', 'stagebridge' ) : '"' . $name . '"';
		}
		$list = implode( ', ', $list );
		/* translators: %s: comma separated names. */
		return count( $names ) > self::MOST ? sprintf( __( '%s and others', 'stagebridge' ), $list ) : $list;
	}
}
