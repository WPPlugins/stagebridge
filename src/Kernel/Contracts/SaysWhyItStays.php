<?php
/**
 * Resources that Undo never removes, in the words of an Undo.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose ResourceGuard refuses a removal. The guard words its refusal for a
 * deletion in a review. In an Undo nothing was deleted: what Undo never removes simply stays.
 */
interface SaysWhyItStays {

	/**
	 * Why a resource the undone pull or push created stays, or null to say what the ResourceGuard says.
	 * Asked only when the guard refuses its removal.
	 */
	public function stays_note(): ?string;
}
