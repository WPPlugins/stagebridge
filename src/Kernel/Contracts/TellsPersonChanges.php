<?php
/**
 * Person change contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose resources a plugin may change by itself, and which can
 * tell whether the current state of one on its site is one a person left
 * there (docs/internal-changes.md).
 *
 * The executor asks it when the destination changed after the review: a
 * change the plugin made by itself does not stop the reviewed write, a
 * person's change still does.
 */
interface TellsPersonChanges extends ResourceAdapter {

	/**
	 * Whether the resource's current state on this site counts as a person's change made at or after a time.
	 *
	 * @param string $local_key Local key. The resource may be absent now.
	 * @param int    $since     Unix time.
	 */
	public function person_changed( string $local_key, int $since ): bool;

	/**
	 * Whether the resource holds exactly what a person last saved there on this site, however long ago.
	 *
	 * @param string $local_key Local key. The resource may be absent now.
	 */
	public function left_by_person( string $local_key ): bool;
}
