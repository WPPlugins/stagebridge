<?php
/**
 * Save events for several resources with one call.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A destination that announces several resources with one call and keeps a
 * record of how far it came. Used where each call is a request of its own.
 *
 * The resources of a group run in the order given. An answer says how many
 * of them ended, worked or failed. The ones after those never started and,
 * once an answer was given, never will: they can be sent again and none is
 * announced twice.
 */
interface RebuildsInGroups extends RebuildsOnSave {

	/** Seconds after which a group nobody came back for may have lost its record. */
	public const KEPT = 86400;

	/**
	 * Announce a group of resources as saved.
	 *
	 * @param string     $run   ID of this group, never used before. The caller stores it first, for settle_group().
	 * @param string[]   $keys  Local keys, at least one and at most GROUP of the caller.
	 * @param float|null $until microtime(true) by which the call should give up waiting; null for no limit.
	 * @return array{ended: int, failed: array<string, string>, groups: bool} How many of the keys ended, at least one, a message for each of these that failed, and whether the destination can take more than one key at once.
	 * @throws \StageBridge\Kernel\RebuildUnavailable When the destination cannot run save events at all.
	 * @throws \StageBridge\Kernel\RebuildUnanswered When it is not known how far the group came.
	 */
	public function rebuild_group( string $run, array $keys, ?float $until = null ): array;

	/**
	 * How far a group came whose caller stopped before it got the answer. Ends the group: whatever of it did not start never will.
	 *
	 * @param string   $run  ID of the group.
	 * @param string[] $keys Local keys it was sent with.
	 * @return array{ended: int, failed: array<string, string>, groups: bool} As rebuild_group(). None ended when the group never began: its keys can be sent as a new group.
	 * @throws \StageBridge\Kernel\RebuildUnanswered When it is not known how far the group came.
	 */
	public function settle_group( string $run, array $keys ): array;

	/**
	 * Forget the record of a group. Called once the caller has stored what the group's answer said.
	 *
	 * @param string $run ID of the group.
	 */
	public function forget_group( string $run ): void;
}
