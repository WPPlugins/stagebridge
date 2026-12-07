<?php
/**
 * Data attached to another resource.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An overlay: data that belongs to an owner resource, such as SEO fields or
 * theme layout settings of a post. The overlay's UUID derives from its
 * owner's UUID, and the owner always arrives first.
 *
 * Kernel rule: an overlay is never deleted on its own. While its owner exists
 * on a site the adapter keeps discovering the overlay there, even when every
 * field is empty, so clearing a field is an ordinary field change. When the
 * owner is gone or in the trash, fingerprint() returns null and discovery
 * skips the overlay. A planned overlay removal therefore always comes from
 * its owner's removal on the source: the planner attaches it to the owner's
 * item, it runs right after the owner, writes nothing and only records the
 * overlay as gone once the owner's removal committed. WordPress keeps the
 * overlay's metadata with the trashed owner, so undoing the owner brings it
 * back. If the owner's removal is unticked, deferred, blocked or a conflict,
 * the overlay is left untouched. An overlay removal without a planned owner
 * removal is held back.
 *
 * remove() is only used to reset an overlay the kernel created, for example
 * when undoing a deployment that added it. It resets the overlay's own
 * claimed fields and never removes, trashes or edits the owner.
 */
interface OverlayAdapter extends ResourceAdapter {

	/**
	 * UUID of the owner resource, read from this site's identities.
	 *
	 * @param string $local_key Local key of the overlay.
	 * @return string|null Null when the owner has no StageBridge identity.
	 */
	public function owner_uuid( string $local_key ): ?string;

	/**
	 * Export field that holds the owner's UUID; every other field is a setting.
	 *
	 * A new owner whose overlay has no settings gets no overlay row: the
	 * planner records the empty state in the baseline without writing.
	 */
	public function owner_field(): string;
}
