<?php
/**
 * Which parts of the site a pull or push copies.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

defined( 'ABSPATH' ) || exit;

/**
 * The scope groups chosen on the Settings screen, used for every pull and push.
 *
 * Stored in one small option that is not autoloaded. Every group is on until
 * someone turns one off.
 */
final class SyncScope {

	public const OPTION = 'stagebridge_sync_scope';

	/**
	 * The chosen groups, always at least one.
	 *
	 * @return list<string>
	 */
	public static function get(): array {
		$all    = array_keys( DeploymentService::scopes() );
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) ) {
			return $all;
		}
		$chosen = array_values( array_intersect( $all, array_map( 'strval', $stored ) ) );
		return array() === $chosen ? $all : $chosen;
	}

	/**
	 * Whether someone chose the groups in Settings. Until then every check Home starts copies all of them.
	 */
	public static function saved(): bool {
		return is_array( get_option( self::OPTION, null ) );
	}

	/**
	 * Save the chosen groups.
	 *
	 * @param string[] $groups Groups.
	 * @return list<string> What was saved.
	 * @throws Refusal When no known group is chosen.
	 */
	public static function save( array $groups ): array {
		$chosen = array_values( array_intersect( array_keys( DeploymentService::scopes() ), array_map( 'strval', $groups ) ) );
		if ( array() === $chosen ) {
			throw new Refusal( __( 'Choose at least one part of the site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		// WordPress saves nothing when an older copy it remembers already says the same.
		\StageBridge\WordPress\StoredOption::read_again( self::OPTION );
		update_option( self::OPTION, $chosen, false );
		return $chosen;
	}
}
