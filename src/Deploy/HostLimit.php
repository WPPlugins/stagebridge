<?php
/**
 * A host capability StageBridge requires is missing.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown before any change when the host cannot run the job safely, for
 * example without reliable local file locking. The message is for people.
 */
final class HostLimit extends \RuntimeException {

	/**
	 * Whether pack storage refused to start because local flock is unreliable.
	 *
	 * @param \RuntimeException $e Failure from the writer guard.
	 */
	public static function is_unreliable_flock( \RuntimeException $e ): bool {
		$raw = 'Reliable local flock is required for pack storage.';
		return $raw === $e->getMessage() || ( function_exists( '__' ) && __( $raw, 'stagebridge' ) === $e->getMessage() ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- Compares with the exact translated text PackIO throws.
	}
}
