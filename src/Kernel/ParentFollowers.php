<?php
/**
 * Children follow their parent.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\HasNaturalKey;
use StageBridge\Kernel\Contracts\NeedsParent;
use StageBridge\Kernel\Contracts\ReadsTogether;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Jobs\Resolution;

defined( 'ABSPATH' ) || exit;

/**
 * A child (NeedsParent, such as a menu item) is written only where its parent is, or arrives in the same job.
 *
 * While its parent does not arrive (a conflict not decided yet, left out, kept deleted, blocked or simply not on
 * the destination) the child is held: skipped, with the reason on its row. When the parent's create or update is
 * applied the child gets its planned change back. A child the destination lost together with its parent is
 * created again when the parent is put back (a resurrection, as for any resource the destination deleted). When
 * the person keeps the parent deleted, a changed child records the source's state in the baseline and writes
 * nothing, so the next check does not ask again.
 *
 * The planned state of a child is kept in its plan the first time it is aligned (parent_planned), so aligning
 * again always starts from what the comparison found. A child a person left out stays left out.
 */
final class ParentFollowers {

	/**
	 * The parent is a conflict waiting for the person's choice.
	 */
	public const DECIDE = 'decide';

	/**
	 * The parent is not on the destination and this job does not add it.
	 */
	public const MISSING = 'missing';

	/**
	 * The person left the parent out of this job.
	 */
	public const LEFT_OUT = 'left_out';

	/**
	 * Children whose parents are read together.
	 */
	private const PAGE = 100;

	/**
	 * The receiving site has another parent with the same name, so this one is not added (Planner::follow_parents()).
	 */
	public const TWIN = 'twin';

	/**
	 * The declaration of a child type, asked of either site (the declarations are the same on both).
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type.
	 */
	public static function adapter( SyncContext $context, string $type ): ?NeedsParent {
		foreach ( array( $context->destination(), $context->source() ) as $site ) {
			$adapter = $site->adapters()->get( $type );
			if ( $adapter instanceof NeedsParent ) {
				return $adapter;
			}
		}
		return null;
	}

	/**
	 * The natural key declaration of a type, asked of either site.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type.
	 */
	public static function natural( SyncContext $context, string $type ): ?HasNaturalKey {
		foreach ( array( $context->destination(), $context->source() ) as $site ) {
			$adapter = $site->adapters()->get( $type );
			if ( $adapter instanceof HasNaturalKey ) {
				return $adapter;
			}
		}
		return null;
	}

	/**
	 * Parent type of each child type among some types.
	 *
	 * @param SyncContext $context Sites.
	 * @param string[]    $types   Types.
	 * @return array<string, string> Child type to parent type.
	 */
	public static function links( SyncContext $context, array $types ): array {
		$links = array();
		foreach ( $types as $type ) {
			$adapter = self::adapter( $context, (string) $type );
			if ( null !== $adapter && in_array( $adapter->parent_type(), $types, true ) ) {
				$links[ (string) $type ] = $adapter->parent_type();
			}
		}
		return $links;
	}

	/**
	 * Child and parent types among some types, and those with a natural key (HasNaturalKey, Planner::check_new_names()):
	 * their items are planned with their plan data.
	 *
	 * @param SyncContext $context Sites.
	 * @param string[]    $types   Types.
	 * @return array<string, true>
	 */
	public static function types( SyncContext $context, array $types ): array {
		$related = array();
		foreach ( self::links( $context, $types ) as $child => $parent_item ) {
			$related[ $child ]       = true;
			$related[ $parent_item ] = true;
		}
		foreach ( $types as $type ) {
			if ( null !== self::natural( $context, (string) $type ) ) {
				$related[ (string) $type ] = true;
			}
		}
		return $related;
	}

	/**
	 * The parent UUID an export names.
	 *
	 * @param NeedsParent          $adapter Declaration.
	 * @param array<string, mixed> $payload Export of the child.
	 */
	public static function parent_in( NeedsParent $adapter, array $payload ): ?string {
		$uuid = $payload[ $adapter->parent_field() ] ?? null;
		return is_string( $uuid ) && Uuid::is_valid( $uuid ) ? $uuid : null;
	}

	/**
	 * The parent UUID of a resource on a site.
	 *
	 * @param ResourceAdapter $site_adapter That site's adapter of the child type.
	 * @param NeedsParent     $adapter      Declaration.
	 * @param string          $local_key    Local key of the child on that site.
	 */
	public static function parent_of( ResourceAdapter $site_adapter, NeedsParent $adapter, string $local_key ): ?string {
		return self::parent_in( $adapter, $site_adapter->export( $local_key ) );
	}

	/**
	 * The parent UUIDs of many resources on a site, read a page at a time where its adapter can.
	 *
	 * @param ResourceAdapter $site_adapter That site's adapter of the child type.
	 * @param NeedsParent     $adapter      Declaration.
	 * @param string[]        $keys         Local keys of the children on that site.
	 * @return array<string, string|null> By local key.
	 */
	public static function parents_of( ResourceAdapter $site_adapter, NeedsParent $adapter, array $keys ): array {
		$parents = array();
		if ( ! $site_adapter instanceof ReadsTogether || ! $site_adapter->reads_together() ) {
			foreach ( $keys as $key ) {
				$parents[ $key ] = self::parent_of( $site_adapter, $adapter, $key );
			}
			return $parents;
		}
		foreach ( array_chunk( $keys, self::PAGE ) as $page ) {
			$parents += $site_adapter->read_together(
				$page,
				static function ( ResourceAdapter $reader, string $key ) use ( $adapter ): ?string {
					return self::parent_of( $reader, $adapter, $key );
				}
			);
		}
		return $parents;
	}

	/**
	 * Whether a resource is on the destination now.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Its type.
	 * @param string      $uuid    Its UUID.
	 */
	public static function present( SyncContext $context, string $type, string $uuid ): bool {
		$key = $context->destination()->identities()->local_key_for( $uuid );
		return null !== $key && null !== $context->destination()->adapter( $type )->fingerprint( $key );
	}

	/**
	 * What the comparison planned for a child, before any parent held it.
	 *
	 * @param JobItem $child Child item.
	 * @return array{action: string, status: string, conflict_type: string, conflict_data: array<string, mixed>, reason: string}
	 */
	public static function original( JobItem $child ): array {
		$kept = $child->plan['parent_planned'] ?? null;
		if ( is_array( $kept ) && isset( $kept['action'], $kept['status'] ) ) {
			return array(
				'action'        => (string) $kept['action'],
				'status'        => (string) $kept['status'],
				'conflict_type' => (string) ( $kept['conflict_type'] ?? '' ),
				'conflict_data' => (array) ( $kept['conflict_data'] ?? array() ),
				'reason'        => (string) ( $kept['reason'] ?? '' ),
			);
		}
		return array(
			'action'        => $child->action,
			'status'        => $child->status,
			'conflict_type' => $child->conflict_type,
			'conflict_data' => $child->conflict_data,
			'reason'        => (string) $child->plan_string( 'reason' ),
		);
	}

	/**
	 * Whether a planned state writes the child or asks about it.
	 *
	 * @param array{action: string, status: string, conflict_type: string} $original Planned state.
	 */
	public static function writes( array $original ): bool {
		return ItemStatus::CONFLICT === $original['status'] || '' !== $original['conflict_type']
			|| ( ItemStatus::PENDING === $original['status'] && in_array( $original['action'], array( Action::CREATE, Action::UPDATE, Action::MERGE ), true ) );
	}

	/**
	 * Whether the job puts the parent on the destination (or keeps it there).
	 *
	 * @param JobItem $parent_item Parent item.
	 */
	public static function arrives( JobItem $parent_item ): bool {
		return ItemStatus::PENDING === $parent_item->status && in_array( $parent_item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE ), true );
	}

	/**
	 * Whether the person chose to keep the parent deleted on the destination.
	 *
	 * @param JobItem $parent_item Parent item.
	 */
	private static function kept_deleted( JobItem $parent_item ): bool {
		return ItemStatus::PENDING === $parent_item->status && Action::ADOPT === $parent_item->action
			&& in_array( $parent_item->plan_string( 'resolution' ), array( Resolution::KEEP_DESTINATION, Resolution::PRESERVE_DESTINATION ), true );
	}

	/**
	 * Make a child follow its parent's item.
	 *
	 * @param JobItem|null $parent_item Parent item, null when the parent has no item and is not on the destination.
	 * @param JobItem      $child  Child item.
	 * @return bool Whether the child changed.
	 */
	public static function align( ?JobItem $parent_item, JobItem $child ): bool {
		if ( ! empty( $child->plan['deferred'] ) ) {
			// Left out by the person: it stays left out.
			return false;
		}
		$before                        = serialize( array( $child->action, $child->status, $child->conflict_type, $child->conflict_data, $child->plan ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Compared in memory only.
		$original                      = self::original( $child );
		$child->plan['parent_planned'] = $original;
		if ( null !== $parent_item ) {
			$child->plan['follows_parent'] = $parent_item->uuid;
		}
		unset( $child->plan['held_with_parent'], $child->plan['parent_state'] );
		$writes = self::writes( $original );
		$absent = null === $child->plan_string( 'destination_fingerprint' ) && null !== $child->plan_string( 'source_fingerprint' );

		if ( null !== $parent_item && self::arrives( $parent_item ) ) {
			if ( Action::CREATE === $parent_item->action && $absent ) {
				// Created with its parent: every child the source holds in it comes along.
				self::set( $child, Action::CREATE, ItemStatus::PENDING, '', array() );
			} else {
				self::set( $child, $original['action'], $original['status'], $original['conflict_type'], $original['conflict_data'] );
			}
		} elseif ( null !== $parent_item && self::kept_deleted( $parent_item ) && $writes && null !== $child->plan_string( 'source_fingerprint' ) ) {
			// Kept deleted with its parent: the baseline learns the source's state, nothing is written.
			self::set( $child, Action::ADOPT, ItemStatus::PENDING, '', array() );
		} elseif ( null !== $parent_item && self::kept_deleted( $parent_item ) ) {
			self::set( $child, $original['action'], $original['status'], $original['conflict_type'], $original['conflict_data'] );
		} else {
			self::set( $child, Action::SKIP, ItemStatus::SKIPPED, '', array() );
			if ( null === $parent_item || ( ItemStatus::CONFLICT !== $parent_item->status && empty( $parent_item->plan['deferred'] ) ) ) {
				$state = self::MISSING;
			} else {
				$state = ItemStatus::CONFLICT === $parent_item->status ? self::DECIDE : self::LEFT_OUT;
			}
			if ( null !== $parent_item && isset( $parent_item->plan['twin'] ) ) {
				$state = self::TWIN;
			}
			$child->plan['parent_state'] = $state;
			if ( $writes ) {
				// Listed in the review as held with its parent. Unchanged children are not changes.
				$child->plan['held_with_parent'] = true;
			}
		}

		return serialize( array( $child->action, $child->status, $child->conflict_type, $child->conflict_data, $child->plan ) ) !== $before; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Compared in memory only.
	}

	/**
	 * Set an item's planned state.
	 *
	 * @param JobItem              $item          Item.
	 * @param string               $action        Action.
	 * @param string               $status        Status.
	 * @param string               $conflict_type Conflict type.
	 * @param array<string, mixed> $conflict_data Conflict data.
	 */
	private static function set( JobItem $item, string $action, string $status, string $conflict_type, array $conflict_data ): void {
		$item->action        = $action;
		$item->status        = $status;
		$item->conflict_type = $conflict_type;
		$item->conflict_data = $conflict_data;
	}
}
