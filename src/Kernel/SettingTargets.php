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
use StageBridge\Kernel\Contracts\ReadsTogether;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\WordPress\References;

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
 *
 * @phpstan-type Link array{nowhere: bool, opens: string, there: bool, payload: array<string, mixed>, targets: array<string, string>}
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
	 * The source's menu link opens something that is there, but of a kind StageBridge does not carry.
	 */
	public const UNCARRIED = 'uncarried';

	/**
	 * The page is on the destination, but visitors cannot open it there.
	 */
	public const UNPUBLISHED = 'unpublished';

	/**
	 * The page already is the destination's homepage, or its posts page, and stays that.
	 */
	public const TAKEN = 'taken';

	/**
	 * The switch to a fixed homepage, while the homepage or posts page itself does not come along (NamesOtherResources::relies_on()).
	 */
	public const HOMEPAGE = 'homepage';

	/**
	 * Only a link of a page, picture or category differs, and what it names is not on the destination (AbsentLinks).
	 */
	public const LINK = 'link';

	/**
	 * A page the destination closes to visitors only below a new page that did not arrive. Also the plan key with the
	 * UUIDs of those new pages (DeploymentService::closed_through()).
	 */
	public const ABOVE = 'limited_above';

	/**
	 * A removal: a setting of the destination still names the page.
	 */
	public const IN_USE = 'in_use';

	/**
	 * A removal the destination refused because it still uses the category, tag, menu or menu link (Contracts\StillUsed):
	 * for posts, for posts in its trash, for others below it, in a menu, for content that has no other, for links in it
	 * or for links below it.
	 */
	public const USED_BY       = 'used_by';
	public const USED_IN_TRASH = 'used_in_trash';
	public const HAS_BELOW     = 'has_below';
	public const IN_MENU       = 'in_menu';
	public const IS_DEFAULT    = 'is_default';
	public const HAS_LINKS     = 'has_links';
	public const LINKS_BELOW   = 'links_below';

	/**
	 * Result key of how often an item let others of its job go first (wait()).
	 */
	private const WAITED = 'waited_for_target';

	/**
	 * How often at most: each link of a chain waits once, two that name each other never end.
	 */
	private const WAITS = 10;

	/**
	 * Places the planner leaves free in the run order before the first removal. A link that waits for the last thing
	 * written, and the links below it, one level a place, run there. In the place of a removal, the lower ID runs first.
	 */
	public const ROOM = 100;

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
		$key  = (string) $item->plan_string( 'source_key' );
		$lost = self::lost( $context, $item, $source, $destination, $key );
		if ( '' !== $lost ) {
			return $lost;
		}
		$relies = $destination->relies_on( $payload );
		foreach ( $relies as $setting ) {
			$other = self::beside( $context, $jobs, $job, $item->type, $setting );
			if ( null === $other || ! self::changes( $context, $item->type, $setting ) ) {
				continue;
			}
			if ( ! self::arrives( $other ) || '' !== self::problem( $context, $jobs, $job, $other, $source->export( $setting ) ) ) {
				return self::HOMEPAGE;
			}
		}
		if ( array() !== $relies ) {
			return '';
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
	 * Whether the source's link cannot be read, while the destination's own copy of the item points at something. Not
	 * so when both open the same thing of a kind StageBridge does not carry: the link then stays by itself. A new menu
	 * link always needs what it opens: without it WordPress shows a link to whatever page a visitor is on.
	 *
	 * @param SyncContext               $context     Sites.
	 * @param JobItem                   $item        Item.
	 * @param NamesOtherResources       $source      Adapter of the source.
	 * @param NamesOtherResources       $destination Adapter of the destination.
	 * @param string                    $source_key  Local key on the source.
	 * @param array<string, mixed>|null $read  What read_together() found, null to read it here.
	 * @phpstan-param Link|null   $read
	 * @return string LOST, UNCARRIED, or '' when it can be read or stays by itself.
	 */
	private static function lost( SyncContext $context, JobItem $item, NamesOtherResources $source, NamesOtherResources $destination, string $source_key, ?array $read = null ): string {
		if ( ! ( null === $read ? $source->points_nowhere( $source_key ) : $read['nowhere'] ) ) {
			return '';
		}
		$key = $context->destination()->identities()->local_key_for( $item->uuid ) ?? $item->plan_string( 'destination_key' );
		$new = null === $key || null === $context->destination()->adapter( $item->type )->fingerprint( $key );
		if ( $new ? References::TYPE_MENU_ITEM !== $item->type : ! $destination->points( (string) $key ) ) {
			return '';
		}
		$opens = null === $read ? $source->opens_uncarried( $source_key ) : $read['opens'];
		if ( '' === $opens ) {
			return ( null === $read ? $source->target_is_there( $source_key ) : $read['there'] ) ? self::UNCARRIED : self::LOST;
		}
		return $new || $destination->opens_uncarried( (string) $key ) !== $opens ? self::UNCARRIED : '';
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
	 * Whether note() reads the source's resource, and the source can read many of them together.
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem     $item    Planned item.
	 */
	public static function reads_together( SyncContext $context, JobItem $item ): bool {
		if ( null === $item->plan_string( 'source_fingerprint' ) || null === $item->plan_string( 'source_key' ) || ! $context->destination()->adapter( $item->type ) instanceof NamesOtherResources ) {
			return false;
		}
		$source = $context->source()->adapter( $item->type );
		return $source instanceof NamesOtherResources && $source instanceof ReadsTogether && $source->reads_together();
	}

	/**
	 * What note() needs of resources of the source, read together. A read without an answer stops it.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type, one reads_together() is true for.
	 * @param string[]    $keys    Local keys on the source.
	 * @return array<string, array<string, mixed>> By local key.
	 * @phpstan-return array<string, Link|null>
	 */
	public static function read_together( SyncContext $context, string $type, array $keys ): array {
		$source = $context->source()->adapter( $type );
		if ( ! $source instanceof ReadsTogether ) {
			return array();
		}
		return $source->read_together(
			$keys,
			static function ( ResourceAdapter $reader, string $key ): ?array {
				if ( ! $reader instanceof NamesOtherResources ) {
					return null;
				}
				$nowhere = $reader->points_nowhere( $key );
				$opens   = $nowhere ? $reader->opens_uncarried( $key ) : '';
				return array(
					'nowhere' => $nowhere,
					'opens'   => $opens,
					'there'   => $nowhere && '' === $opens && $reader->target_is_there( $key ),
					'payload' => $reader->export( $key ),
					'targets' => $reader->targets( $key ),
				);
			}
		);
	}

	/**
	 * Keep on an item what the review needs to say when what it depends on is left out.
	 *
	 * @param SyncContext                 $context Sites.
	 * @param JobItem                     $item    Planned item, changed in place.
	 * @param array<string, list<string>> $named   What named() found.
	 * @param array<string, mixed>|null   $read    What read_together() found of it, null to read it here.
	 * @phpstan-param Link|null           $read
	 * @return bool Whether something was kept.
	 */
	public static function note( SyncContext $context, JobItem $item, array $named, ?array $read = null ): bool {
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
		$lost = self::lost( $context, $item, $source, $destination, $key, $read );
		if ( '' !== $lost ) {
			$item->plan[ self::PLAN ] = array(
				'state' => $lost,
				'needs' => array(),
				'name'  => '',
			);
			return true;
		}
		$payload = null === $read ? $source->export( $key ) : $read['payload'];
		$relies  = $destination->relies_on( $payload );
		if ( array() !== $relies ) {
			$needs = array();
			foreach ( $relies as $setting ) {
				$uuid = $context->source()->identities()->uuid_for( $item->type, $setting );
				if ( null !== $uuid && self::changes( $context, $item->type, $setting ) ) {
					$needs[] = $uuid;
				}
			}
			if ( array() === $needs ) {
				return false;
			}
			$item->plan[ self::PLAN ] = array(
				'state' => self::HOMEPAGE,
				'needs' => $needs,
				'name'  => '',
			);
			return true;
		}
		$targets = null === $read ? $source->targets( $key ) : $read['targets'];
		if ( array() === $targets ) {
			return false;
		}
		$state  = $destination->target_problem( $payload );
		$needs  = self::MISSING === $state ? $destination->lacks( $payload ) : array_map( 'strval', array_keys( $targets ) );
		$name   = (string) ( $targets[ $needs[0] ?? '' ] ?? '' );
		$beside = $destination->counterpart( $key );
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
	 * @param int      $depth How many items were followed to get here.
	 */
	public static function waits( JobStore $jobs, JobItem $item, int $depth = 0 ): bool {
		$plan = $item->plan[ self::PLAN ] ?? null;
		if ( ! is_array( $plan ) || $depth > 10 ) {
			return false;
		}
		if ( in_array( $plan['state'] ?? '', array( self::LOST, self::UNCARRIED ), true ) ) {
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
	 * Run an item later, right after what it names, when all of that still comes in the same job. Products and what
	 * other plugins add are written after menu links. Nothing is written until then, so what fails or is left out
	 * after all never leaves a link that opens nothing: the item is held at its next turn. The new place in the run
	 * order stays, so Undo takes the link away before what it opens.
	 *
	 * @param JobStore $jobs  Job store.
	 * @param JobItem  $item  Item that names something the destination does not have.
	 * @param string[] $lacks What it lacks (NamesOtherResources::lacks()).
	 * @return bool Whether it waits.
	 */
	public static function wait( JobStore $jobs, JobItem $item, array $lacks ): bool {
		$waited = (int) ( $item->result[ self::WAITED ] ?? 0 );
		if ( array() === $lacks || $waited >= self::WAITS ) {
			return false;
		}
		$after = 0;
		foreach ( $lacks as $uuid ) {
			$needed = $jobs->find_item( $item->job_id, $uuid );
			if ( null === $needed || ! self::arrives( $needed ) ) {
				return false;
			}
			$after = max( $after, $needed->seq );
		}
		$item->result[ self::WAITED ] = $waited + 1;
		$item->seq                    = max( $item->seq, $after + 1 );
		$jobs->save_item( $item );
		return true;
	}

	/**
	 * Hold an item: nothing is written or removed, its baseline stays, and the next check lists it again.
	 *
	 * @param JobItem $item  Item.
	 * @param string  $state Why.
	 * @param string  $names What it is about, '' for what the review named.
	 */
	public static function hold( JobItem $item, string $state, string $names = '' ): void {
		$name                     = '' !== $names ? $names : ( $item->plan[ self::PLAN ]['name'] ?? '' );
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
