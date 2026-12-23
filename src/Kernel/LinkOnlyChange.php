<?php
/**
 * A group member whose link moved only because another member changed.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\LinksGroupMembers;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * A member of a group (LinksGroupMembers, such as a translation) names the member its group is
 * linked through, chosen from the other members as each site holds them: for Polylang, the oldest
 * post by its date that is not in the trash. So writing, trashing or bringing back one member can
 * change which member another one names, without anything of that other one changing (rc.19,
 * R19-1 and R19-2): a push that writes the original with a later date, or an Undo that moves the
 * original to the trash, leaves its translation naming itself.
 *
 * That is no edit of the other member. Where a pull, push or Undo finds a member changed since it
 * was checked, and only its link differs, the member is handled as checked: its own fields are
 * compared without the link. Any other field that differs is still a change, so a person's edit is
 * never overwritten.
 *
 * Only while the group's members are the same, trash included (members()): which member the group
 * goes through then moved by itself. A person who links a member into another group, or adds one
 * to or takes one out of its group, changed the group, and that is a change like any other (rc.20
 * review). Members are compared by their local keys on the one site, which stay through the trash
 * and an Undo. The membership changes accepted are those the same job (or the same Undo) made
 * itself (moved_by_job()): a member it removed, which a deleted term is (rc.20 review round 2, F3),
 * and a member its own committed write left in or out of the group, created, re-created or
 * updated (F4). A member it created elsewhere that a person linked in later is a change (F5).
 */
final class LinkOnlyChange {

	/**
	 * Fingerprint of a payload's fields apart from its group link, or null when the adapter links no groups.
	 *
	 * @param ResourceAdapter      $adapter Adapter of the site the payload was read on.
	 * @param array<string, mixed> $payload Payload, as export() gives it.
	 */
	public static function of_payload( ResourceAdapter $adapter, array $payload ): ?string {
		return self::of_fields( $adapter, Fingerprint::fields( $payload ) );
	}

	/**
	 * Fingerprint of field fingerprints apart from the group link, or null when the adapter links no groups.
	 *
	 * @param ResourceAdapter       $adapter Adapter.
	 * @param array<string, string> $fields  Field fingerprints (Fingerprint::fields()).
	 */
	public static function of_fields( ResourceAdapter $adapter, array $fields ): ?string {
		$field = self::field( $adapter );
		if ( null === $field ) {
			return null;
		}
		unset( $fields[ $field ] );
		ksort( $fields, SORT_STRING );
		return Fingerprint::of( $fields );
	}

	/**
	 * Fingerprint of a resource here apart from its group link, or null when it is not here or the adapter links no groups.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string          $key     Local key.
	 */
	public static function of_resource( ResourceAdapter $adapter, string $key ): ?string {
		if ( null === self::field( $adapter ) ) {
			return null;
		}
		try {
			return self::of_payload( $adapter, $adapter->export( $key ) );
		} catch ( \RuntimeException $e ) {
			// Not here, or no longer one this adapter manages.
			return null;
		}
	}

	/**
	 * A payload with the group link another payload of the same resource reads, or none when that one names none.
	 *
	 * An Undo puts back a copy whose link only moved before it was taken (Executor): that link said which
	 * member the group was linked through at that moment, not what the resource was. So the resource is
	 * put back linked as it reads here now, in the group it is in, and only its own fields go back.
	 *
	 * @param ResourceAdapter      $adapter Adapter.
	 * @param array<string, mixed> $payload Payload to write.
	 * @param array<string, mixed> $now     The resource's payload here now.
	 * @return array<string, mixed>
	 */
	public static function linked_as( ResourceAdapter $adapter, array $payload, array $now ): array {
		$field = self::field( $adapter );
		if ( null === $field ) {
			return $payload;
		}
		unset( $payload[ $field ] );
		if ( array_key_exists( $field, $now ) ) {
			$payload[ $field ] = $now[ $field ];
		}
		return $payload;
	}

	/**
	 * Whether a resource differs from what was recorded of it only in its group link.
	 *
	 * @param string|null $recorded Recorded fingerprint without the link (of_payload(), of_fields()).
	 * @param string|null $now      The same of the resource now.
	 */
	public static function only_link( ?string $recorded, ?string $now ): bool {
		return null !== $recorded && $recorded === $now;
	}

	/**
	 * Local keys of the members of a resource's group here apart from itself, trash included, sorted.
	 * Null when it is not here or the adapter links no groups.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string          $key     Local key.
	 * @return list<string>|null
	 */
	public static function members( ResourceAdapter $adapter, string $key ): ?array {
		if ( ! $adapter instanceof LinksGroupMembers || null === self::field( $adapter ) ) {
			return null;
		}
		try {
			$members = array_values( array_unique( array_map( 'strval', $adapter->group_member_keys( $key ) ) ) );
		} catch ( \RuntimeException $e ) {
			// Not here, or no longer one this adapter manages.
			return null;
		}
		sort( $members, SORT_STRING );
		return $members;
	}

	/**
	 * Whether a group has the members recorded of it: none taken out and none added, but by the
	 * same job itself ($ours, moved_by_job()).
	 *
	 * @param mixed                        $recorded Members recorded (members()), anything else when none were.
	 * @param list<string>|null            $now      Members now (members()).
	 * @param callable(string, bool): bool $ours     Whether the same job itself added (true) or took out (false) the member at a local key.
	 */
	public static function same_members( $recorded, ?array $now, callable $ours ): bool {
		if ( ! is_array( $recorded ) || null === $now ) {
			return false;
		}
		$recorded = array_map( 'strval', $recorded );
		foreach ( array_diff( $recorded, $now ) as $removed ) {
			if ( ! $ours( (string) $removed, false ) ) {
				return false;
			}
		}
		foreach ( array_diff( $now, $recorded ) as $added ) {
			if ( ! $ours( (string) $added, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a job's own committed items moved a member into or out of the group of the resource at a
	 * local key (same_members()):
	 *
	 * - a member the job removed left the group with it (a term is deleted outright, F3);
	 * - a member the job wrote, created, re-created or updated is in the group exactly as its group read
	 *   when that item committed (`deployed_members`, recorded by the Executor and the Undo alike): joined
	 *   if that group held the resource, left if it did not (F4). So a member the job created elsewhere,
	 *   that a person linked in later, is still a person's change (F5).
	 *
	 * Read only when a membership differs: a member whose identity is mapped by its item, any other
	 * (a deleted term has none) from the job's committed items of the type, once.
	 *
	 * @param JobStore                  $jobs     Job store.
	 * @param int                       $job_id   The job: the deployment, or the Undo being run.
	 * @param string                    $type     Resource type.
	 * @param string                    $key      Local key of the resource whose group is compared.
	 * @param callable(string): ?string $uuid_for UUID mapped at a local key here, null when none.
	 * @return callable(string, bool): bool
	 */
	public static function moved_by_job( JobStore $jobs, int $job_id, string $type, string $key, callable $uuid_for ): callable {
		$scanned = null;
		return static function ( string $member, bool $added ) use ( $jobs, $job_id, $type, $key, $uuid_for, &$scanned ): bool {
			$uuid  = $uuid_for( $member );
			$found = null === $uuid ? null : $jobs->find_item( $job_id, $uuid );
			if ( null === $found || ! self::committed_at( $found, $type, $member ) ) {
				if ( null === $scanned ) {
					$scanned = array();
					foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job_id, array( ItemStatus::COMMITTED ), array( $type ) ) as $item ) {
						$at = self::item_key( $item );
						if ( null !== $at ) {
							$scanned[ $at ] = $item;
						}
					}
				}
				$found = $scanned[ $member ] ?? null;
			}
			if ( null === $found || ! self::committed_at( $found, $type, $member ) ) {
				return false;
			}
			if ( Action::DELETE === $found->action ) {
				return ! $added;
			}
			$members = $found->result['deployed_members'] ?? null;
			return is_array( $members ) && in_array( $key, array_map( 'strval', $members ), true ) === $added;
		};
	}

	/**
	 * Whether an item committed for a resource type at a local key.
	 *
	 * @param JobItem $item Item.
	 * @param string  $type Resource type.
	 * @param string  $key  Local key.
	 */
	private static function committed_at( JobItem $item, string $type, string $key ): bool {
		return ItemStatus::COMMITTED === $item->status && $type === $item->type && self::item_key( $item ) === $key;
	}

	/**
	 * Local key an item wrote or removed: a removal's from its plan, a write's from its result.
	 *
	 * @param JobItem $item Item.
	 */
	private static function item_key( JobItem $item ): ?string {
		$key = Action::DELETE === $item->action ? ( $item->result['removed_key'] ?? $item->plan['destination_key'] ?? null ) : ( $item->result['local_key'] ?? null );
		return is_scalar( $key ) && '' !== (string) $key ? (string) $key : null;
	}

	/**
	 * The field carrying the group link, or null when the adapter links no groups.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 */
	private static function field( ResourceAdapter $adapter ): ?string {
		if ( ! $adapter instanceof LinksGroupMembers ) {
			return null;
		}
		$field = $adapter->group_field();
		return '' === $field ? null : $field;
	}
}
