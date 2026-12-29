<?php
/**
 * Resources whose data can stay on a page that does not use it.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter that keeps its data on a row of another type. Elementor's "Back to WordPress
 * Editor" leaves the design on the page, unused: the page reads as one without a design, and its own text is what
 * visitors see. Putting a design there takes the place of both, so an Undo asks first (Rollback).
 */
interface KeepsUnused {

	/**
	 * Fingerprint of the data a row keeps without using it, as fingerprint() would give it were it used. Null when
	 * it keeps none, or uses it.
	 *
	 * @param string $local_key Local key.
	 */
	public function kept_unused( string $local_key ): ?string;
}
