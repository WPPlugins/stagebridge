<?php
/**
 * Plain names for the parts of a full backup.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

defined( 'ABSPATH' ) || exit;

/**
 * Names the parts of a full backup in a sentence, such as "Themes only" or
 * "Database, plugins and uploads", for the restore confirmation, the message
 * when a restore ends and the size of each backup.
 */
final class PartNames {

	/**
	 * A part's name at the start of a sentence.
	 *
	 * @return array<string, string>
	 */
	public static function first(): array {
		return array(
			RestorePoints::DATABASE => __( 'Database', 'stagebridge' ),
			'uploads'               => __( 'Uploads', 'stagebridge' ),
			'plugins'               => __( 'Plugins', 'stagebridge' ),
			'themes'                => __( 'Themes', 'stagebridge' ),
			'mu-plugins'            => __( 'Must use plugins', 'stagebridge' ),
		);
	}

	/**
	 * A part's name later in a sentence.
	 *
	 * @return array<string, string>
	 */
	public static function later(): array {
		return array(
			RestorePoints::DATABASE => _x( 'database', 'part of a backup, later in a list', 'stagebridge' ),
			'uploads'               => _x( 'uploads', 'part of a backup, later in a list', 'stagebridge' ),
			'plugins'               => _x( 'plugins', 'part of a backup, later in a list', 'stagebridge' ),
			'themes'                => _x( 'themes', 'part of a backup, later in a list', 'stagebridge' ),
			'mu-plugins'            => _x( 'must use plugins', 'part of a backup, later in a list', 'stagebridge' ),
		);
	}

	/**
	 * Strings the browser needs to say the same, for the restore confirmation.
	 *
	 * @return array<string, mixed>
	 */
	public static function for_script(): array {
		return array(
			'first' => self::first(),
			'later' => self::later(),
			/* translators: %s: one part of a backup, such as Themes. */
			'only'  => _x( '%s only', 'parts of a backup', 'stagebridge' ),
			/* translators: 1: the parts before, 2: the last part. Such as: Database, plugins and uploads. */
			'last'  => _x( '%1$s and %2$s', 'parts of a backup', 'stagebridge' ),
			/* translators: 1: the parts before, 2: the next part. Such as: Database, plugins. */
			'next'  => _x( '%1$s, %2$s', 'parts of a backup', 'stagebridge' ),
		);
	}

	/**
	 * The parts in a sentence: "Themes only", "Database and uploads", "Database, plugins and uploads".
	 *
	 * Parts are named in the order a backup lists them; unknown names are left out.
	 *
	 * @param string[] $parts Parts.
	 */
	public static function phrase( array $parts ): string {
		$names = array_values( array_intersect( RestorePoints::PARTS, array_map( 'strval', $parts ) ) );
		if ( array() === $names ) {
			return '';
		}
		$first   = self::first();
		$later   = self::later();
		$strings = self::for_script();
		if ( 1 === count( $names ) ) {
			return sprintf( $strings['only'], $first[ $names[0] ] );
		}
		$text  = $first[ $names[0] ];
		$count = count( $names );
		for ( $i = 1; $i < $count; ++$i ) {
			$text = sprintf( $i === $count - 1 ? $strings['last'] : $strings['next'], $text, $later[ $names[ $i ] ] );
		}
		return $text;
	}
}
