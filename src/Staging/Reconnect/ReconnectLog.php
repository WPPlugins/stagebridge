<?php
/**
 * The record of staging being reconnected.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Reconnect;

defined( 'ABSPATH' ) || exit;

/**
 * A short list kept in one option: when staging was reconnected, for which pair and which
 * stored details changed. Never a password, a user name or a path.
 */
final class ReconnectLog {

	/**
	 * Option holding the list.
	 */
	public const OPTION = 'stagebridge_reconnect_log';

	/**
	 * Most entries kept.
	 */
	private const KEEP = 10;

	/**
	 * Add an entry.
	 *
	 * @param int      $pair_id Live pair ID.
	 * @param string[] $changed Which stored details changed, such as db_host or root.
	 */
	public static function record( int $pair_id, array $changed ): void {
		$all   = self::all();
		$all[] = array(
			'at'      => time(),
			'pair'    => $pair_id,
			'changed' => array_values( array_map( 'strval', $changed ) ),
		);
		update_option( self::OPTION, array_slice( $all, -self::KEEP ), false );
	}

	/**
	 * Entries, oldest first.
	 *
	 * @return array<int, array{at: int, pair: int, changed: array<int, string>}>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$list   = array();
		foreach ( is_array( $stored ) ? $stored : array() as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['at'], $entry['pair'] ) ) {
				continue;
			}
			$changed = array();
			foreach ( (array) ( $entry['changed'] ?? array() ) as $key ) {
				if ( is_string( $key ) && 1 === preg_match( '/^[a-z_]{1,32}$/D', $key ) ) {
					$changed[] = $key;
				}
			}
			$list[] = array(
				'at'      => (int) $entry['at'],
				'pair'    => (int) $entry['pair'],
				'changed' => $changed,
			);
		}
		return $list;
	}
}
