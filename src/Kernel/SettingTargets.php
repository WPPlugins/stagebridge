<?php
/**
 * A setting that names a page stays as it is where that page is not.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Compare\Reason;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\NamesOtherResources;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * A pull or push never makes the destination's homepage, posts page or another setting that names one resource
 * (NamesOtherResources) point at something that is not there.
 *
 * Until 2.3.0 such a setting was written as "none" and filled in when the page came later. Live then showed the
 * list of posts as its homepage. Now the setting is left as the destination has it, its baseline stays, and the
 * next check lists it again. A page the destination's settings still name is not removed either: WordPress would
 * clear the setting with it.
 *
 * The executor decides at the moment of writing (problem(), named()). What the review says beforehand comes from
 * note(), kept on the item when planning ends, and waits(), which follows the ticks.
 */
final class SettingTargets {

	/**
	 * What the setting names is not on the destination.
	 */
	public const MISSING = 'missing';

	/**
	 * The source's setting points at something the source itself does not have any more. Nobody cleared it.
	 */
	public const LOST = 'lost';

	/**
	 * The page is on the destination, but visitors cannot open it there.
	 */
	public const UNPUBLISHED = 'unpublished';

	/**
	 * The page already is the destination's homepage, or its posts page, and stays that.
	 */
	public const TAKEN = 'taken';

	/**
	 * The switch to a fixed homepage, while the homepage itself does not come along (NamesOtherResources::relies_on()).
	 */
	public const HOMEPAGE = 'homepage';

	/**
	 * Only a link of a page, picture or category differs, and what it names is not on the destination (AbsentLinks).
	 */
	public const LINK = 'link';

	/**
	 * A removal: a setting of the destination still names the page.
	 */
	public const IN_USE = 'in_use';

	/**
	 * Plan key of what note() found.
	 */
	public const PLAN = 'setting_target';

	/**
	 * Why a setting cannot be written now, or ''.
	 *
	 * @param SyncContext          $context Sites.
	 * @param JobStore             $jobs    Job store.
	 * @param Job                  $job     Job.
	 * @param JobItem              $item    Item about to be written.
	 * @param array<string, mixed> $payload Payload to write.
	 */
	public static function problem( SyncContext $context, JobStore $jobs, Job $job, JobItem $item, array $payload ): string {
		$destination = $context->destination()->adapter( $item->type );
		$source      = $context->source()->adapter( $item->type );
		if ( ! $destination instanceof NamesOtherResources || ! $source instanceof NamesOtherResources ) {
			return '';
		}
		$key = (string) $item->plan_string( 'source_key' );
		if ( $source->points_nowhere( $key ) && $destination->points( $key ) ) {
			return self::LOST;
		}
		$relies = $destination->relies_on( $payload );
		if ( '' !== $relies ) {
			$other = self::beside( $context, $jobs, $job, $item->type, $relies );
			if ( null === $other || ! self::changes( $context, $item->type, $relies ) ) {
				return '';
			}
			return self::arrives( $other ) && '' === self::problem( $context, $jobs, $job, $other, $source->export( $relies ) ) ? '' : self::HOMEPAGE;
		}
		$problem = $destination->target_problem( $payload );
		$beside  = $destination->counterpart( $key );
		if ( '' !== $problem || '' === $beside ) {
			return $problem;
		}
		$other   = self::beside( $context, $jobs, $job, $item->type, $beside );
		$becomes = null;
		if ( null !== $other && self::arrives( $other ) && null !== $source->fingerprint( $beside ) ) {
			// Still to be written in this job: judged by the value it will have, if that one can be written.
			$becomes = $source->export( $beside );
			$becomes = '' === $destination->target_problem( $becomes ) ? $becomes : null;
		}
		return $destination->names_same( $payload, $becomes ) ? self::TAKEN : '';
	}

	/**
	 * The item of another setting in the same job, or null.
	 *
	 * @param SyncContext $context Sites.
	 * @param JobStore    $jobs    Job store.
	 * @param Job         $job     Job.
	 * @param string      $type    Resource type.
	 * @param string      $key     Local key of the setting on the source.
	 */
	private static function beside( SyncContext $context, JobStore $jobs, Job $job, string $type, string $key ): ?JobItem {
		$uuid = $context->source()->identities()->uuid_for( $type, $key );
		return null === $uuid ? null : $jobs->find_item( $job->id, $uuid );
	}

	/**
	 * Whether the source changed a setting since the last baseline and the destination does not have that value yet.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type.
	 * @param string      $key     Local key of the setting on the source.
	 */
	private static function changes( SyncContext $context, string $type, string $key ): bool {
		$uuid  = $context->source()->identities()->uuid_for( $type, $key );
		$now   = $context->source()->adapter( $type )->fingerprint( $key );
		$entry = null === $uuid ? null : $context->baseline()->get( $uuid );
		return null !== $now && $now !== $context->destination()->adapter( $type )->fingerprint( $key ) && ( null === $entry || $entry->fingerprint() !== $now );
	}

	/**
	 * The settings of the destination that name a page, by its "type:local key".
	 *
	 * @param SyncContext $context Sites.
	 * @return array<string, list<string>> UUIDs of the settings.
	 */
	public static function named( SyncContext $context ): array {
		$named = array();
		foreach ( $context->destination()->adapters()->types() as $type ) {
			$adapter = $context->destination()->adapter( $type );
			if ( ! $adapter instanceof NamesOtherResources ) {
				continue;
			}
			foreach ( $adapter->named_pages() as $page => $settings ) {
				foreach ( $settings as $setting ) {
					$named[ $page ][] = (string) $context->destination()->identities()->uuid_for( $type, $setting );
				}
			}
		}
		return $named;
	}

	/**
	 * Keep on an item what the review needs to say when what it depends on is left out.
	 *
	 * @param SyncContext                 $context Sites.
	 * @param JobItem                     $item    Planned item, changed in place.
	 * @param array<string, list<string>> $named   What named() found.
	 * @return bool Whether something was kept.
	 */
	public static function note( SyncContext $context, JobItem $item, array $named ): bool {
		unset( $item->plan[ self::PLAN ] );
		$key = $item->plan_string( 'source_key' );
		if ( null === $item->plan_string( 'source_fingerprint' ) || null === $key ) {
			$page = $item->type . ':' . $item->plan_string( 'destination_key' );
			if ( ! isset( $named[ $page ] ) || ( Action::DELETE !== $item->action && '' === $item->conflict_type ) ) {
				return false;
			}
			$item->plan[ self::PLAN ] = array(
				'state' => self::IN_USE,
				'needs' => $named[ $page ],
				'name'  => '',
			);
			return true;
		}
		$source      = $context->source()->adapter( $item->type );
		$destination = $context->destination()->adapter( $item->type );
		if ( ! $source instanceof NamesOtherResources || ! $destination instanceof NamesOtherResources ) {
			return false;
		}
		if ( $source->points_nowhere( $key ) && $destination->points( $key ) ) {
			$item->plan[ self::PLAN ] = array(
				'state' => self::LOST,
				'needs' => array(),
				'name'  => '',
			);
			return true;
		}
		$relies = $destination->relies_on( $source->export( $key ) );
		if ( '' !== $relies ) {
			$uuid = $context->source()->identities()->uuid_for( $item->type, $relies );
			if ( null === $uuid || ! self::changes( $context, $item->type, $relies ) ) {
				return false;
			}
			$item->plan[ self::PLAN ] = array(
				'state' => self::HOMEPAGE,
				'needs' => array( $uuid ),
				'name'  => '',
			);
			return true;
		}
		$targets = $source->targets( $key );
		if ( array() === $targets ) {
			return false;
		}
		$payload = $source->export( $key );
		$state   = $destination->target_problem( $payload );
		$needs   = self::MISSING === $state ? $destination->lacks( $payload ) : array_map( 'strval', array_keys( $targets ) );
		$name    = (string) ( $targets[ $needs[0] ?? '' ] ?? '' );
		$beside  = $destination->counterpart( $key );
		if ( '' === $state && '' !== $beside && $destination->names_same( $payload, null ) ) {
			// Fine only when the other setting stops naming this page in the same job.
			$state = self::TAKEN;
			$needs = array( (string) $context->source()->identities()->uuid_for( $item->type, $beside ) );
		}
		if ( '' === $state ) {
			return false;
		}
		$item->plan[ self::PLAN ] = array(
			'state' => $state,
			'needs' => $needs,
			'name'  => $name,
		);
		return true;
	}

	/**
	 * Whether an item would be left as it is, with the job as it is ticked now.
	 *
	 * @param JobStore $jobs  Job store.
	 * @param JobItem  $item  Item.
	 * @param int      $depth How many settings were followed to get here.
	 */
	public static function waits( JobStore $jobs, JobItem $item, int $depth = 0 ): bool {
		$plan = $item->plan[ self::PLAN ] ?? null;
		if ( ! is_array( $plan ) || $depth > 2 ) {
			return false;
		}
		if ( self::LOST === ( $plan['state'] ?? '' ) ) {
			return true;
		}
		foreach ( (array) ( $plan['needs'] ?? array() ) as $uuid ) {
			$needed = $jobs->find_item( $item->job_id, (string) $uuid );
			if ( null === $needed || ! self::arrives( $needed ) || self::waits( $jobs, $needed, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Hold an item: nothing is written or removed, its baseline stays, and the next check lists it again.
	 *
	 * @param JobItem $item  Item.
	 * @param string  $state Why.
	 */
	public static function hold( JobItem $item, string $state ): void {
		$name                     = $item->plan[ self::PLAN ]['name'] ?? '';
		$item->conflict_data      = array( 'held_action' => $item->action ) + $item->conflict_data;
		$item->action             = Action::SKIP;
		$item->status             = ItemStatus::SKIPPED;
		$item->plan['reason']     = Reason::TARGET_MISSING;
		$item->plan[ self::PLAN ] = array(
			'state' => $state,
			'needs' => array(),
			'name'  => $name,
		);
		// Ticked and left when the job came to it.
		$item->plan['late'] = true;
	}

	/**
	 * Whether a job is still to write an item.
	 *
	 * @param JobItem $item Item.
	 */
	public static function arrives( JobItem $item ): bool {
		return in_array( $item->status, ItemStatus::RUNNABLE, true ) && empty( $item->plan['blocked'] ) && in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE ), true );
	}
}
