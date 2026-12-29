<?php
/**
 * Items the destination deleted, offered to bring back.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Compare\Reason;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * A resource the destination deleted while the source kept it unchanged (Reason::DESTINATION_DELETED) is
 * listed in the review as its own row, unticked (Daniel, 2026-12-06). Left unticked it stays exactly as
 * before: skipped, nothing written, the baseline kept, so the next check lists it again. Ticked, it is the
 * same create a "Use the source" choice makes for a delete versus modify conflict: the source version is
 * written with the same UUID, children (ParentFollowers) and overlays come along, and Undo removes it.
 *
 * An offer is a change left out (SyncKernel::defer()) whose planned action is a create, so ticking and
 * unticking go through the same route, lease and selection version as any other change. Only the planner
 * makes an offer. It withdraws one where a create would not be the normal one: a child whose parent is
 * gone too (the parent's offer carries it), a resource whose name another one on the destination has now
 * (HasNaturalKey, the twin rule). The deployment layer withdraws more by type (plugin and theme parts,
 * plugin settings, files outside an image).
 */
final class BringBack {

	/**
	 * Plan flag of an offer, kept while it is ticked.
	 */
	public const FLAG = 'bring_back';

	/**
	 * Plan entry of a row that cannot be brought back, with why: one of the constants below.
	 */
	public const BLOCKED = 'bring_back_blocked';

	/**
	 * Another resource on the destination has its name now.
	 */
	public const TWIN = 'twin';

	/**
	 * The destination would refuse to write it (LinksGroupMembers): the plan entry refusal says why.
	 */
	public const REFUSED = 'refused';

	/**
	 * Plan entry of an overlay offer that follows its owner's offer: the owner's UUID.
	 */
	public const WITH = 'bring_back_with';

	/**
	 * Plan entry of an owner offer: UUIDs of the overlay offers that follow it.
	 */
	public const FOLLOWERS = 'bring_back_followers';

	/**
	 * Whether a planned item is one the destination deleted that could be offered.
	 *
	 * @param JobItem $item Planned item.
	 */
	public static function candidate( JobItem $item ): bool {
		return Action::SKIP === $item->action && ItemStatus::SKIPPED === $item->status && '' === $item->conflict_type
			&& Reason::DESTINATION_DELETED === $item->plan_string( 'reason' )
			&& null !== $item->plan_string( 'source_key' ) && null !== $item->plan_string( 'source_fingerprint' )
			&& null === $item->plan_string( 'destination_fingerprint' )
			&& empty( $item->plan['deferred'] ) && ! isset( $item->plan['blocked'] ) && empty( $item->plan['baseline_only'] )
			&& empty( $item->plan['internal'] ) && empty( $item->plan['restored_aside'] );
	}

	/**
	 * Offer it, unticked.
	 *
	 * @param JobItem $item Candidate item.
	 */
	public static function offer( JobItem $item ): void {
		$item->plan[ self::FLAG ]     = true;
		$item->plan['deferred']       = true;
		$item->plan['planned_action'] = Action::CREATE;
		$item->action                 = Action::SKIP;
		$item->status                 = ItemStatus::SKIPPED;
		unset( $item->plan[ self::BLOCKED ] );
	}

	/**
	 * Whether an item is an offer, ticked or not.
	 *
	 * @param JobItem $item Item.
	 */
	public static function is( JobItem $item ): bool {
		return ! empty( $item->plan[ self::FLAG ] );
	}

	/**
	 * Whether an item is an offer that is not ticked.
	 *
	 * @param JobItem $item Item.
	 */
	public static function offered( JobItem $item ): bool {
		return self::is( $item ) && ! empty( $item->plan['deferred'] );
	}

	/**
	 * Take an offer back before review: the item is skipped as the destination's deletion, as before.
	 *
	 * @param JobItem $item Item.
	 * @param string  $why  Why it cannot be brought back, shown on its row, or empty for no row.
	 */
	public static function withdraw( JobItem $item, string $why = '' ): void {
		unset( $item->plan[ self::FLAG ], $item->plan['deferred'], $item->plan['planned_action'], $item->plan[ self::WITH ], $item->plan[ self::FOLLOWERS ] );
		$item->action = Action::SKIP;
		$item->status = ItemStatus::SKIPPED;
		if ( '' !== $why ) {
			$item->plan[ self::BLOCKED ] = $why;
		}
	}

	/**
	 * Make an overlay offer follow its owner's offer: ticked with it, left out with it.
	 *
	 * @param JobItem $owner    Owner offer.
	 * @param JobItem $follower Overlay offer.
	 * @return bool Whether the follower changed.
	 */
	public static function align( JobItem $owner, JobItem $follower ): bool {
		if ( ! self::is( $follower ) ) {
			return false;
		}
		return self::follow( self::is( $owner ) && empty( $owner->plan['deferred'] ) && ItemStatus::PENDING === $owner->status, $follower );
	}

	/**
	 * Create an item left out so far with what it belongs to, or leave it out again.
	 *
	 * @param bool    $ticked   Whether what it belongs to arrives.
	 * @param JobItem $follower Item that belongs to it.
	 * @return bool Whether the follower changed.
	 */
	public static function follow( bool $ticked, JobItem $follower ): bool {
		$follows = empty( $follower->plan['deferred'] );
		if ( $follows === $ticked ) {
			return false;
		}
		if ( $ticked ) {
			$follower->action = Action::CREATE;
			$follower->status = ItemStatus::PENDING;
			unset( $follower->plan['deferred'], $follower->plan['planned_action'] );
			return true;
		}
		$follower->plan['deferred']       = true;
		$follower->plan['planned_action'] = Action::CREATE;
		$follower->action                 = Action::SKIP;
		$follower->status                 = ItemStatus::SKIPPED;
		return true;
	}
}
