<?php
/**
 * Relinking of a group member follows the removal or bring back of the member it links to.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Compare\Reason;
use StageBridge\Kernel\Contracts\LinksGroupMembers;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * Members of a group (LinksGroupMembers, such as translations) are linked through one of them, so
 * one member's removal or bring back changes how the others link:
 *
 * - A member the source removed (its removal, or a conflict whose source side is gone) makes the
 *   source relink the others without it. Each other member whose link changes is tied to that
 *   removal: one choice with it, left out and counted with it while it is not taken, ticked with
 *   it, and run right after it, so live's group is never broken without a tick.
 * - A member the destination deleted and the source still has (BringBack) made the destination
 *   relink the others without it. Each other member whose only change on the destination is that
 *   link is tied to the offer: ticking the offer writes the source's link back to it, right after
 *   the bring back, so the member rejoins its group and a later pull copies no unlinking back.
 *   A member a person linked elsewhere on the destination stays there: it is not tied, and the
 *   offer and its tied members are written linked through none of those members (LINKS_WITHOUT),
 *   so they never join the group the person made.
 *
 * A member without a UUID (local:<ID>) is named by its local ID on its own site, so it is never
 * matched across the sites: it is no member of the offer's group on the source, and on the
 * destination it is a member from outside that group.
 *
 * Only a row this class held is put back, so a row a person unticked stays unticked.
 */
final class GroupFollowers {

	/**
	 * Plan entry of a member: UUIDs of the removals its relinking follows.
	 */
	public const FOLLOWS = 'follows_removal';

	/**
	 * Plan entry of a removal: UUIDs of the members whose relinking follows it.
	 */
	public const FOLLOWERS = 'removal_followers';

	/**
	 * Plan flag of a member this class left out with its removal.
	 */
	public const HELD = 'deferred_with_removal';

	/**
	 * Plan entry of a member: UUID of the offer it relinks with.
	 */
	public const WITH_OFFER = 'links_with_offer';

	/**
	 * Plan entry of an offer: UUIDs of the members that relink with it.
	 */
	public const OFFER_LINKS = 'offer_links';

	/**
	 * Plan entry of an offer: UUIDs of its group's members a person linked elsewhere on the destination,
	 * which stay where they are.
	 */
	public const KEEPS = 'keeps_links';

	/**
	 * Plan entry of an offer and of each member tied to it: UUIDs of its group's members the
	 * destination keeps linked elsewhere, which the written link never names (LinksGroupMembers::link_without()).
	 */
	public const LINKS_WITHOUT = 'links_without';

	/** Prefix of a group member without a UUID, followed by its local ID on its own site. */
	private const LOCAL = 'local:';

	/**
	 * Job metric set while planning when a removal or an offer of a linked type was planned.
	 */
	public const METRIC = 'group_leaders';

	/**
	 * Tie members to removals and offers, align them and put each right after what it follows.
	 * Reads only the groups of removals and offers of a type that links groups.
	 *
	 * @param SyncContext $context Sites and baseline.
	 * @param JobItem[]   $ordered Items in run order, a list.
	 * @return list<JobItem>
	 */
	public static function tie( SyncContext $context, array $ordered ): array {
		$by_uuid = array();
		foreach ( $ordered as $item ) {
			$by_uuid[ $item->uuid ] = $item;
		}
		$leaders = array();
		foreach ( $ordered as $item ) {
			if ( self::removes( $context, $item ) ) {
				self::tie_removal( $context, $item, $by_uuid, $leaders );
			} elseif ( BringBack::offered( $item ) ) {
				self::tie_offer( $context, $item, $by_uuid, $leaders );
			}
		}
		if ( array() === $leaders ) {
			return $ordered;
		}

		foreach ( $leaders as $uuid => $of ) {
			$member = $by_uuid[ $uuid ];
			if ( isset( $member->plan[ self::WITH_OFFER ] ) ) {
				self::align_offer( $by_uuid[ (string) $member->plan[ self::WITH_OFFER ] ], $member );
			} else {
				self::align_removal(
					array_map(
						static function ( string $leader ) use ( $by_uuid ): JobItem {
							return $by_uuid[ $leader ];
						},
						$of
					),
					$member
				);
			}
		}

		// Each member runs right after the last of what it follows. The member the destination's group
		// is linked through runs after the others: each of them leaves that group without changing how
		// another member reads, and it leaves last.
		$position = array();
		foreach ( $ordered as $index => $item ) {
			$position[ $item->uuid ] = $index;
		}
		$after = array();
		$late  = array();
		foreach ( $leaders as $uuid => $of ) {
			$last = $of[0];
			foreach ( $of as $leader ) {
				if ( $position[ $leader ] > $position[ $last ] ) {
					$last = $leader;
				}
			}
			$member = $by_uuid[ $uuid ];
			if ( self::links_here( $context, $member ) ) {
				$after[ $last ][] = $member;
			} else {
				$late[ $last ][] = $member;
			}
		}
		foreach ( $late as $last => $members ) {
			$after[ $last ] = array_merge( $after[ $last ] ?? array(), $members );
		}
		$result = array();
		foreach ( $ordered as $item ) {
			if ( isset( $leaders[ $item->uuid ] ) ) {
				continue;
			}
			self::place( $item, $after, $result );
		}
		return $result;
	}

	/**
	 * Whether planned items hold a removal or a bring back offer of a type that links groups, so
	 * ordering needs the linked items whole. Nothing else is read.
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem[]   $items   Planned items.
	 */
	public static function leads( SyncContext $context, array $items ): bool {
		$linked = array();
		foreach ( $items as $item ) {
			if ( ! isset( $linked[ $item->type ] ) ) {
				$linked[ $item->type ] = array() !== self::types( $context, array( $item->type ) );
			}
			if ( $linked[ $item->type ] && ( BringBack::offered( $item ) || self::removes( $context, $item ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Types whose resources the destination links in groups: their items need their plan data in tie().
	 *
	 * @param SyncContext $context Sites.
	 * @param string[]    $types   Types.
	 * @return array<string, true>
	 */
	public static function types( SyncContext $context, array $types ): array {
		$linked = array();
		foreach ( $types as $type ) {
			$adapter = $context->destination()->adapter( (string) $type );
			if ( $adapter instanceof LinksGroupMembers && '' !== $adapter->group_field() ) {
				$linked[ (string) $type ] = true;
			}
		}
		return $linked;
	}

	/**
	 * Whether a removal is taken: it will be applied.
	 *
	 * @param JobItem $removal Removal item.
	 */
	public static function takes( JobItem $removal ): bool {
		return ItemStatus::PENDING === $removal->status && Action::DELETE === $removal->action;
	}

	/**
	 * Whether an offer is ticked.
	 *
	 * @param JobItem $offer Offer item.
	 */
	public static function ticked( JobItem $offer ): bool {
		return BringBack::is( $offer ) && empty( $offer->plan['deferred'] ) && ItemStatus::PENDING === $offer->status;
	}

	/**
	 * Leave a member's relinking out or put it back so it matches its removals.
	 *
	 * @param JobItem[] $removals Removals it follows.
	 * @param JobItem   $member   Member.
	 * @return bool Whether the member changed.
	 */
	public static function align_removal( array $removals, JobItem $member ): bool {
		if ( '' !== $member->conflict_type ) {
			return false;
		}
		$taken = true;
		foreach ( $removals as $removal ) {
			$taken = $taken && self::takes( $removal );
		}
		$held = ! empty( $member->plan[ self::HELD ] );
		if ( ! $taken ) {
			if ( $held || ! empty( $member->plan['deferred'] ) || ItemStatus::PENDING !== $member->status || ! in_array( $member->action, array( Action::UPDATE, Action::MERGE ), true ) ) {
				return false;
			}
			$member->plan['deferred']       = true;
			$member->plan[ self::HELD ]     = true;
			$member->plan['planned_action'] = $member->action;
			$member->action                 = Action::SKIP;
			$member->status                 = ItemStatus::SKIPPED;
			return true;
		}
		if ( ! $held ) {
			return false;
		}
		$member->action = (string) $member->plan['planned_action'];
		$member->status = ItemStatus::PENDING;
		unset( $member->plan['deferred'], $member->plan[ self::HELD ], $member->plan['planned_action'] );
		return true;
	}

	/**
	 * Write the source's link of a member with its offer, or leave it as the destination has it.
	 *
	 * @param JobItem $offer  Offer.
	 * @param JobItem $member Member.
	 * @return bool Whether the member changed.
	 */
	public static function align_offer( JobItem $offer, JobItem $member ): bool {
		if ( '' !== $member->conflict_type ) {
			return false;
		}
		if ( self::ticked( $offer ) ) {
			if ( ! empty( $member->plan['deferred'] ) || ( Action::UPDATE === $member->action && ItemStatus::PENDING === $member->status ) ) {
				return false;
			}
			$member->action = Action::UPDATE;
			$member->status = ItemStatus::PENDING;
			return true;
		}
		if ( Action::SKIP === $member->action && ItemStatus::SKIPPED === $member->status && empty( $member->plan['deferred'] ) ) {
			return false;
		}
		unset( $member->plan['deferred'], $member->plan['planned_action'] );
		$member->action = Action::SKIP;
		$member->status = ItemStatus::SKIPPED;
		return true;
	}

	/**
	 * Whether an item removes a group member from the destination, or may (a conflict whose source side is gone).
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem     $item    Item.
	 */
	private static function removes( SyncContext $context, JobItem $item ): bool {
		if ( null !== $item->plan_string( 'source_fingerprint' ) || null === $item->plan_string( 'destination_key' ) ) {
			return false;
		}
		if ( Action::DELETE !== $item->action && '' === $item->conflict_type ) {
			return false;
		}
		$adapter = $context->destination()->adapter( $item->type );
		return $adapter instanceof LinksGroupMembers && '' !== $adapter->group_field();
	}

	/**
	 * Tie the members whose link changes to a removal.
	 *
	 * @param SyncContext                 $context Sites.
	 * @param JobItem                     $removal Removal.
	 * @param array<string, JobItem>      $by_uuid Every item.
	 * @param array<string, list<string>> $leaders Members tied so far, with what they follow.
	 */
	private static function tie_removal( SyncContext $context, JobItem $removal, array $by_uuid, array &$leaders ): void {
		$adapter = $context->destination()->adapter( $removal->type );
		if ( ! $adapter instanceof LinksGroupMembers ) {
			return;
		}
		foreach ( $adapter->group_members( (string) $removal->plan_string( 'destination_key' ) ) as $uuid ) {
			$member = $by_uuid[ $uuid ] ?? null;
			if ( null === $member || isset( $member->plan[ self::WITH_OFFER ] ) || '' !== $member->conflict_type ) {
				continue;
			}
			// A member held with this removal already is tied again when the plan is ordered once more.
			$writes = ItemStatus::PENDING === $member->status && in_array( $member->action, array( Action::UPDATE, Action::MERGE ), true );
			if ( ! ( $writes && self::relinks( $context, $member ) ) && empty( $member->plan[ self::HELD ] ) ) {
				continue;
			}
			$member->plan[ self::FOLLOWS ]    = array_values( array_unique( array_merge( (array) ( $member->plan[ self::FOLLOWS ] ?? array() ), array( $removal->uuid ) ) ) );
			$removal->plan[ self::FOLLOWERS ] = array_values( array_unique( array_merge( (array) ( $removal->plan[ self::FOLLOWERS ] ?? array() ), array( $member->uuid ) ) ) );
			$leaders[ $member->uuid ]         = array_map( 'strval', (array) $member->plan[ self::FOLLOWS ] );
		}
	}

	/**
	 * Tie the members the destination relinked without an offered resource to that offer.
	 *
	 * @param SyncContext                 $context Sites and baseline.
	 * @param JobItem                     $offer   Offer.
	 * @param array<string, JobItem>      $by_uuid Every item.
	 * @param array<string, list<string>> $leaders Members tied so far, with what they follow.
	 */
	private static function tie_offer( SyncContext $context, JobItem $offer, array $by_uuid, array &$leaders ): void {
		$source = $context->source()->adapter( $offer->type );
		$key    = $offer->plan_string( 'source_key' );
		if ( ! $source instanceof LinksGroupMembers || '' === $source->group_field() || null === $key ) {
			return;
		}
		$group   = array_values( array_filter( $source->group_members( $key ), array( self::class, 'identified' ) ) );
		$old     = array_merge( $group, array( $offer->uuid ) );
		$tied    = array();
		$without = array();
		foreach ( $group as $uuid ) {
			$member = $by_uuid[ $uuid ] ?? null;
			if ( null !== $member && ! isset( $leaders[ $uuid ] ) && self::only_unlinked( $context, $member ) ) {
				if ( self::still_in( $context, $member->type, $member->plan_string( 'destination_key' ), $old ) ) {
					$tied[] = $member;
					continue;
				}
				// A person linked it to another translation on the destination: it stays there, and the offer's row says so.
				$offer->plan[ self::KEEPS ] = array_values( array_unique( array_merge( (array) ( $offer->plan[ self::KEEPS ] ?? array() ), array( $member->uuid ) ) ) );
				$without[]                  = $uuid;
				continue;
			}
			// Not tied: its link on the destination stays as it is, so the written links never name it when it is in another group there.
			$destination_key = null === $member ? $context->destination()->identities()->local_key_for( $uuid ) : $member->plan_string( 'destination_key' );
			if ( null !== $destination_key && ! self::still_in( $context, $offer->type, $destination_key, $old ) ) {
				$without[] = $uuid;
			}
		}
		if ( array() !== $without ) {
			$offer->plan[ self::LINKS_WITHOUT ] = $without;
		}
		foreach ( $tied as $member ) {
			$member->plan[ self::WITH_OFFER ] = $offer->uuid;
			if ( array() !== $without ) {
				$member->plan[ self::LINKS_WITHOUT ] = $without;
			}
			$offer->plan[ self::OFFER_LINKS ] = array_values( array_unique( array_merge( (array) ( $offer->plan[ self::OFFER_LINKS ] ?? array() ), array( $member->uuid ) ) ) );
			$leaders[ $member->uuid ]         = array( $offer->uuid );
		}
	}

	/**
	 * Members of its group a write's link must not name (LINKS_WITHOUT).
	 *
	 * @param JobItem $item Offer or member tied to it.
	 * @return list<string>
	 */
	public static function links_without( JobItem $item ): array {
		return array_values( array_map( 'strval', (array) ( $item->plan[ self::LINKS_WITHOUT ] ?? array() ) ) );
	}

	/**
	 * Whether a group member is named by its UUID, not by its local ID on one site.
	 *
	 * @param string $member Member as group_members() lists it.
	 */
	private static function identified( string $member ): bool {
		return 0 !== strpos( $member, self::LOCAL );
	}

	/**
	 * Whether a member's write changes its link.
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem     $member  Member.
	 */
	private static function relinks( SyncContext $context, JobItem $member ): bool {
		$source      = $context->source()->adapter( $member->type );
		$destination = $context->destination()->adapter( $member->type );
		$source_key  = $member->plan_string( 'source_key' );
		$key         = $member->plan_string( 'destination_key' );
		if ( ! $destination instanceof LinksGroupMembers || null === $source_key || null === $key ) {
			return false;
		}
		$field = $destination->group_field();
		return ( $source->field_fingerprints( $source_key )[ $field ] ?? null ) !== ( $destination->field_fingerprints( $key )[ $field ] ?? null );
	}

	/**
	 * Whether a member was left as it was on the source, but for its link the destination changed.
	 *
	 * @param SyncContext $context Sites and baseline.
	 * @param JobItem     $member  Member.
	 */
	private static function only_unlinked( SyncContext $context, JobItem $member ): bool {
		if ( Action::SKIP !== $member->action || ItemStatus::SKIPPED !== $member->status || '' !== $member->conflict_type || ! empty( $member->plan['deferred'] )
			|| Reason::DESTINATION_MODIFIED !== $member->plan_string( 'reason' ) ) {
			return false;
		}
		$destination = $context->destination()->adapter( $member->type );
		$key         = $member->plan_string( 'destination_key' );
		$entry       = $context->baseline()->get( $member->uuid );
		if ( ! $destination instanceof LinksGroupMembers || null === $key || null === $member->plan_string( 'source_key' ) || null === $entry ) {
			return false;
		}
		$was     = $entry->fields();
		$now     = $destination->field_fingerprints( $key );
		$changed = array();
		foreach ( array_keys( $was + $now ) as $field ) {
			if ( ( $was[ $field ] ?? null ) !== ( $now[ $field ] ?? null ) ) {
				$changed[] = (string) $field;
			}
		}
		return array( $destination->group_field() ) === $changed;
	}

	/**
	 * Whether a member's group on the destination holds only members of the offer's group on the source:
	 * the destination re-anchored it after the deletion, or left it alone, and no person linked it elsewhere.
	 * A member there without a UUID is from outside that group.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type.
	 * @param string|null $key     The member's local key on the destination.
	 * @param string[]    $old     The offer and its group's members on the source, by UUID.
	 */
	private static function still_in( SyncContext $context, string $type, ?string $key, array $old ): bool {
		$destination = $context->destination()->adapter( $type );
		if ( ! $destination instanceof LinksGroupMembers || null === $key ) {
			return false;
		}
		foreach ( $destination->group_members( $key ) as $member ) {
			if ( ! self::identified( $member ) || ! in_array( $member, $old, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a member is linked through another member on the destination (its group field is set there).
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem     $member  Member.
	 */
	private static function links_here( SyncContext $context, JobItem $member ): bool {
		$destination = $context->destination()->adapter( $member->type );
		$key         = $member->plan_string( 'destination_key' );
		if ( ! $destination instanceof LinksGroupMembers || null === $key ) {
			return false;
		}
		return isset( $destination->field_fingerprints( $key )[ $destination->group_field() ] );
	}

	/**
	 * Append an item and, recursively, what runs right after it.
	 *
	 * @param JobItem                  $item   Item.
	 * @param array<string, JobItem[]> $after  Members by what they follow.
	 * @param JobItem[]                $result Run order so far, a list.
	 */
	private static function place( JobItem $item, array $after, array &$result ): void {
		$result[] = $item;
		foreach ( $after[ $item->uuid ] ?? array() as $member ) {
			self::place( $member, $after, $result );
		}
	}
}
