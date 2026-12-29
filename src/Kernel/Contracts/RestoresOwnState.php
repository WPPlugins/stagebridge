<?php
/**
 * Resources with values of the site itself that a new row does not get.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter that preserves recovery material, such as product variations. Their stock belongs to
 * the site, so no payload holds it, and a write that makes one starts it at none. When Undo makes one again that
 * was removed here, the values it had when it was removed go back from the material.
 */
interface RestoresOwnState {

	/**
	 * Put the kept values back on a resource this Undo made again. Run again it changes nothing. Never called for one
	 * that is still there or came out of the trash.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $material  Recovery material of the removal (PreservesRecoveryMaterial).
	 * @param bool                 $again     Whether an earlier attempt may have stored them. What looks untouched can have
	 *                                        been used up since, so then it is never written over.
	 * @return string|null What a person should check, translated, '' when all is well, or null when nothing was stored
	 *                     and it can be tried as if for the first time.
	 * @throws \RuntimeException When it can be tried again, but some of it may be stored.
	 */
	public function restore_own_state( string $local_key, array $material, bool $again ): ?string;
}
