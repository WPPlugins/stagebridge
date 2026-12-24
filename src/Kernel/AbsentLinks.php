<?php
/**
 * A link the destination has stays where the one that would replace it leads nowhere there.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\HoldsLinks;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * A pull or push never writes an empty link over one the destination has (HoldsLinks).
 *
 * A page's parent, a post's featured picture or a category's parent can name something that is left out, or that
 * the destination has in its trash. Until 2.3.0 the field was then emptied and the baseline said both sites agree.
 * Now the rest of the resource is written, the field keeps what the destination has, and the baseline keeps that
 * value too, so the next check lists the difference again. A link a person cleared on the source is still cleared.
 *
 * What still comes later in the same job is not absent: it is filled in when it arrives (PendingReferences).
 */
final class AbsentLinks {

	/**
	 * Result key of the fields that were kept.
	 */
	public const RESULT = 'kept_absent_links';

	/**
	 * The payload to write, with the destination's own links where the new ones lead nowhere.
	 *
	 * @param JobStore             $jobs            Job store.
	 * @param Job                  $job             Job.
	 * @param ResourceAdapter      $source          Source adapter.
	 * @param string               $source_key      Source local key.
	 * @param ResourceAdapter      $destination     Destination adapter.
	 * @param string|null          $destination_key Key of the resource written over, null for a new one.
	 * @param array<string, mixed> $payload         Payload to write.
	 * @return array<string, mixed>
	 */
	public static function keep( JobStore $jobs, Job $job, ResourceAdapter $source, string $source_key, ResourceAdapter $destination, ?string $destination_key, array $payload ): array {
		if ( null === $destination_key || ! $source instanceof HoldsLinks || ! $destination instanceof HoldsLinks ) {
			return $payload;
		}
		$absent = array();
		foreach ( $destination->lacking_links( $payload ) as $uuid ) {
			$item = $jobs->find_item( $job->id, $uuid );
			if ( null === $item || ! SettingTargets::arrives( $item ) ) {
				$absent[] = $uuid;
			}
		}
		$lost = $source->lost_links( $source_key );
		if ( array() === $absent && array() === $lost ) {
			return $payload;
		}
		$written = $destination->keep_links( $destination_key, $payload, $absent, $lost );
		foreach ( $lost as $field ) {
			$own  = $written[ $field ] ?? null;
			$item = is_string( $own ) && ! isset( $payload[ $field ] ) ? $jobs->find_item( $job->id, $own ) : null;
			if ( null !== $item && Action::DELETE === $item->action && in_array( $item->status, ItemStatus::RUNNABLE, true ) && empty( $item->plan['blocked'] ) ) {
				// What the destination's link names is removed by this same job, as it was on the source: written as reviewed.
				$written[ $field ] = null;
			}
		}
		return $written;
	}

	/**
	 * Fields that differ between two payloads.
	 *
	 * @param array<string, mixed> $before Payload.
	 * @param array<string, mixed> $after  Payload with kept links.
	 * @return list<string>
	 */
	public static function kept( array $before, array $after ): array {
		$fields = array();
		foreach ( $after as $field => $value ) {
			if ( ( $before[ $field ] ?? null ) !== $value ) {
				$fields[] = (string) $field;
			}
		}
		return $fields;
	}

	/**
	 * The source's payload as the baseline records it: a kept field as the destination has it, so the baseline never
	 * says both sites agree on it. A field the source did not change since the last baseline stays the source's:
	 * the difference is the destination's own, and the next check reads it as that.
	 *
	 * @param SyncContext          $context  Sites and baseline.
	 * @param JobItem              $item     Item.
	 * @param array<string, mixed> $exported The source's payload.
	 * @param array<string, mixed> $written  The payload written.
	 * @param string[]             $kept     Fields kept (kept()).
	 * @return array<string, mixed>
	 */
	public static function for_baseline( SyncContext $context, JobItem $item, array $exported, array $written, array $kept ): array {
		$entry = $context->baseline()->get( $item->uuid );
		$base  = null === $entry || $entry->is_tombstoned() ? array() : $entry->fields();
		$from  = Fingerprint::fields( $exported );
		foreach ( $kept as $field ) {
			if ( ( $base[ $field ] ?? null ) !== ( $from[ $field ] ?? '' ) ) {
				$exported[ $field ] = $written[ $field ];
			}
		}
		return $exported;
	}
}
