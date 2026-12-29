<?php
/**
 * Overlay removals follow what their owner's removal is.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * An overlay (SEO settings, a theme layout, post meta) is removed only together with its owner.
 * While the owner's removal is undecided, kept or left out, its overlay rows are left out too:
 * unticked, held and counted as nothing to apply. They come back when the owner's removal does.
 *
 * Only a row this class left out is put back, so a row a person unticked stays unticked.
 */
final class OwnerFollowers {

	/** Plan key: a person left the row out, and it waits only because its owner is being removed. */
	private const LEFT_OUT = 'left_out';

	/**
	 * Whether the owner's removal will be applied.
	 *
	 * @param JobItem $owner Owner item.
	 */
	public static function takes( JobItem $owner ): bool {
		return ItemStatus::PENDING === $owner->status && Action::DELETE === $owner->action;
	}

	/**
	 * Leave a follower out or put it back so it matches its owner.
	 *
	 * @param JobItem $owner    Owner item.
	 * @param JobItem $follower Overlay removal that follows it.
	 * @return bool Whether the follower changed.
	 */
	public static function align( JobItem $owner, JobItem $follower ): bool {
		if ( '' !== $follower->conflict_type ) {
			// A changed overlay is decided with its owner (SyncKernel::resolve()).
			return false;
		}
		$held = ! empty( $follower->plan['deferred_with_owner'] );
		if ( ! self::takes( $owner ) ) {
			if ( $held || ! empty( $follower->plan['deferred'] ) || ItemStatus::PENDING !== $follower->status || Action::DELETE !== $follower->action ) {
				return false;
			}
			$follower->plan['deferred']            = true;
			$follower->plan['deferred_with_owner'] = true;
			$follower->plan['planned_action']      = $follower->action;
			$follower->action                      = Action::SKIP;
			$follower->status                      = ItemStatus::SKIPPED;
			return true;
		}
		if ( ! $held ) {
			return false;
		}
		$follower->action = (string) $follower->plan['planned_action'];
		$follower->status = ItemStatus::PENDING;
		unset( $follower->plan['deferred'], $follower->plan['deferred_with_owner'], $follower->plan['planned_action'] );
		return true;
	}

	/**
	 * Whether a person left the removal of a follower out.
	 *
	 * @param JobItem $follower Item that follows an owner.
	 */
	public static function left_out( JobItem $follower ): bool {
		return ! empty( $follower->plan['deferred'] ) && ItemStatus::SKIPPED === $follower->status && '' === $follower->conflict_type
			&& isset( $follower->plan['follows_owner'] ) && Action::DELETE === $follower->plan_string( 'planned_action' );
	}

	/**
	 * Let a follower that was left out run after its owner, whose removal takes it along. Running it writes nothing
	 * to the site (Executor::follow_owner()): it is recorded, so that Undo brings it back with its owner.
	 *
	 * @param JobItem $follower Item left_out() is true for.
	 */
	public static function take_along( JobItem $follower ): void {
		$follower->plan[ self::LEFT_OUT ] = true;
		$follower->action                 = Action::DELETE;
		$follower->status                 = ItemStatus::PENDING;
		unset( $follower->plan['deferred'], $follower->plan['planned_action'] );
	}

	/**
	 * Leave a follower out as the person did, because its owner stays after all.
	 *
	 * @param JobItem $follower Item.
	 * @return bool Whether the person had left it out.
	 */
	public static function leave_out_again( JobItem $follower ): bool {
		if ( empty( $follower->plan[ self::LEFT_OUT ] ) ) {
			return false;
		}
		unset( $follower->plan[ self::LEFT_OUT ] );
		$follower->plan['deferred']       = true;
		$follower->plan['planned_action'] = Action::DELETE;
		$follower->action                 = Action::SKIP;
		$follower->status                 = ItemStatus::SKIPPED;
		return true;
	}
}
