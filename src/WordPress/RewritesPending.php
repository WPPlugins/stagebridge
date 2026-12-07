<?php
/**
 * Adapters that can finish waiting references.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter that wrote a resource with references that were not resolvable
 * yet and can write it again once they are.
 */
interface RewritesPending {

	/**
	 * Write the resource again from its own export if this adapter manages it.
	 *
	 * The export still names every waiting reference by UUID, so writing it
	 * again resolves the references that have arrived without changing the
	 * fingerprint.
	 *
	 * @param string $local_key Local key.
	 * @return bool False when this adapter does not manage the resource.
	 */
	public function rewrite_pending( string $local_key ): bool;
}
