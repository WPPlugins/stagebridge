<?php
/**
 * Resources that can hold a key or password among ordinary content.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A change of such a resource starts unticked in the review, with a note, like a plugin setting whose value looks
 * like a key: nothing that looks like a credential is copied unless a person ticks it.
 */
interface LooksForSecrets {

	/**
	 * Whether a resource holds what looks like a key, password, token or licence.
	 *
	 * @param string $local_key Local key on this site.
	 */
	public function looks_secret( string $local_key ): bool;
}
