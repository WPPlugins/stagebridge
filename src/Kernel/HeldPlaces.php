<?php
/**
 * Places that move from one resource to another within a job.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\HoldsPlaces;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Jobs\ItemPages;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Resources\BaselineEntry;

defined( 'ABSPATH' ) || exit;

/**
 * A theme shows one menu in a place, so writing a menu into it takes the place from another menu (HoldsPlaces).
 * Each write notes with its item which places it took and what held them. From these notes:
 *
 * - a menu that lost a place to another item of the same job is no person's change, so its own item still runs,
 *   and its recovery copy holds the place, so Undo gives it back;
 * - Undo also gives a place back to a menu that has no item of its own to run;
 * - a place a person gave to a menu since the review (or, for an Undo, since the deployment) stays theirs;
 * - the next check does not list the menu that lost the place as changed on this site.
 */
final class HeldPlaces {

	/**
	 * Plan key: what held each place the item asks for when it was reviewed, place => local key, '' for nothing.
	 */
	private const REVIEWED = 'places_reviewed';

	/**
	 * Result key: the places the item's write took, place => what held it before (local key and UUID, '' for nothing).
	 */
	public const TOOK = 'places_took';

	/**
	 * Whether a type has places at all. Staging's adapters all answer the contract (ScopedAdapter), and only one
	 * that names a field holds places: nothing of the others is read for this.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 * @phpstan-assert-if-true HoldsPlaces $adapter
	 */
	public static function has( ResourceAdapter $adapter ): bool {
		return $adapter instanceof HoldsPlaces && '' !== $adapter->places_field();
	}

	/**
	 * Note what holds the places an item asks for, as the person reviews it.
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem     $item    Planned item.
	 */
	public static function review( SyncContext $context, JobItem $item ): void {
		$key         = $item->plan_string( 'source_key' );
		$destination = $context->destination()->adapters()->get( $item->type );
		if ( null === $key || ! self::has( $destination ) ) {
			return;
		}
		$source = $context->source()->adapter( $item->type );
		if ( null === $source->fingerprint( $key ) ) {
			return;
		}
		$places = $destination->places_in( $source->export( $key ) );
		if ( array() !== $places ) {
			$item->plan[ self::REVIEWED ] = $destination->place_holders( $places );
		}
	}

	/**
	 * The resource with the places other items of a job took from it, when that is what was expected: nobody but
	 * the job changed it. Null when it is not, or when it lost none.
	 *
	 * @param JobStore             $jobs     Job store.
	 * @param int                  $job_id   Job whose items took them.
	 * @param string               $type     Resource type.
	 * @param string               $uuid     UUID of the resource.
	 * @param ResourceAdapter      $adapter  Destination adapter.
	 * @param array<string, mixed> $payload  The resource as it is now.
	 * @param string|null          $expected Fingerprint it was expected to have.
	 * @return array{payload: array<string, mixed>, fingerprint: string}|null
	 */
	public static function whole( JobStore $jobs, int $job_id, string $type, string $uuid, ResourceAdapter $adapter, array $payload, ?string $expected ): ?array {
		if ( null === $expected || ! self::has( $adapter ) ) {
			return null;
		}
		$lost = array();
		foreach ( self::moves( $jobs, $job_id, $type ) as $move ) {
			if ( $move['from_uuid'] !== $uuid || $move['uuid'] === $uuid ) {
				continue;
			}
			// An item that did not end well may have stopped before it took the place: only if it has it now.
			if ( $move['done'] || ( '' !== $move['key'] && array( $move['place'] => $move['key'] ) === $adapter->place_holders( array( $move['place'] ) ) ) ) {
				$lost[] = $move['place'];
			}
		}
		$lost = array_values( array_diff( $lost, $adapter->places_in( $payload ) ) );
		if ( array() === $lost ) {
			return null;
		}
		$whole = $adapter->with_places( $payload, $lost );
		return Fingerprint::of( $whole ) === $expected ? array(
			'payload'     => $whole,
			'fingerprint' => $expected,
		) : null;
	}

	/**
	 * Whether a person gave a place the item asks for to something else since the review.
	 *
	 * @param JobStore             $jobs    Job store.
	 * @param Job                  $job     Job.
	 * @param JobItem              $item    Item about to be written.
	 * @param ResourceAdapter      $adapter Destination adapter.
	 * @param string|null          $key     Destination local key.
	 * @param array<string, mixed> $payload Payload to write.
	 */
	public static function given_since_review( JobStore $jobs, Job $job, JobItem $item, ResourceAdapter $adapter, ?string $key, array $payload ): bool {
		$reviewed = $item->plan[ self::REVIEWED ] ?? null;
		if ( ! is_array( $reviewed ) || ! self::has( $adapter ) ) {
			return false;
		}
		$took = null;
		foreach ( $adapter->place_holders( $adapter->places_in( $payload ), $item->operation_id ) as $place => $holder ) {
			if ( '' === $holder || $holder === (string) $key || ! isset( $reviewed[ $place ] ) || (string) $reviewed[ $place ] === $holder ) {
				continue;
			}
			$took = $took ?? self::last_taken( $jobs, $job->id, $item->type );
			if ( ! isset( $took[ $place ] ) || $took[ $place ]['key'] !== $holder ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Note the places a write is about to take and what holds them. The caller saves the item before it writes.
	 *
	 * What an earlier attempt noted stays: it may have written since. A place that was given up by the item of what
	 * had it at the review, earlier in this job, is noted as that one's.
	 *
	 * @param JobStore             $jobs    Job store.
	 * @param SyncContext          $context Sites.
	 * @param JobItem              $item    Item about to be written.
	 * @param ResourceAdapter      $adapter Destination adapter.
	 * @param string|null          $key     Destination local key.
	 * @param array<string, mixed> $payload Payload to write.
	 * @return bool Whether the item has something new to save.
	 */
	public static function take( JobStore $jobs, SyncContext $context, JobItem $item, ResourceAdapter $adapter, ?string $key, array $payload ): bool {
		if ( ! self::has( $adapter ) ) {
			return false;
		}
		$took = (array) ( $item->result[ self::TOOK ] ?? array() );
		foreach ( $adapter->place_holders( $adapter->places_in( $payload ), $item->operation_id ) as $place => $holder ) {
			if ( isset( $took[ $place ] ) || ( '' !== $holder && $holder === (string) $key ) ) {
				continue;
			}
			$before = '' === $holder ? (string) ( $item->plan[ self::REVIEWED ][ $place ] ?? '' ) : $holder;
			$uuid   = '' === $before ? '' : (string) $context->destination()->identities()->uuid_for( $item->type, $before );
			if ( '' === $holder ) {
				$own = '' === $uuid || $uuid === $item->uuid ? null : $jobs->find_item( $item->job_id, $uuid );
				if ( null === $own || ! in_array( $own->status, array( ItemStatus::COMMITTED, ItemStatus::FAILED ), true ) ) {
					// Free before this job, or emptied by a person since.
					$before = '';
					$uuid   = '';
				}
			}
			$took[ $place ] = array(
				'key'  => $before,
				'uuid' => $uuid,
			);
		}
		$changed                    = ! isset( $item->result[ self::TOOK ] ) || $took !== $item->result[ self::TOOK ];
		$item->result[ self::TOOK ] = $took;
		return $changed;
	}

	/**
	 * After a write: what lost a place to it holds its other places as StageBridge left them, which is no change
	 * on this site for the next check (BaselineEntry::held()). One that has its places again ends that.
	 *
	 * @param SyncContext     $context Sites.
	 * @param JobItem         $item    Written item.
	 * @param ResourceAdapter $adapter Destination adapter.
	 */
	public static function settle( SyncContext $context, JobItem $item, ResourceAdapter $adapter ): void {
		if ( ! self::has( $adapter ) ) {
			return;
		}
		$lost = array();
		foreach ( (array) ( $item->result[ self::TOOK ] ?? array() ) as $place => $from ) {
			if ( '' !== (string) ( $from['uuid'] ?? '' ) && $from['uuid'] !== $item->uuid ) {
				$lost[ (string) $from['uuid'] ][] = (string) $place;
			}
		}
		foreach ( $lost as $uuid => $places ) {
			self::hold( $context, $adapter, (string) $uuid, $places );
		}
	}

	/**
	 * The places of a recovery copy that stay as they are on an Undo: a person gave them to something else since
	 * the deployment.
	 *
	 * @param JobStore             $jobs       Job store.
	 * @param int                  $deployment Deployment that is undone.
	 * @param JobItem              $item       Undo item.
	 * @param ResourceAdapter      $adapter    Destination adapter.
	 * @param string|null          $key        Destination local key.
	 * @param array<string, mixed> $payload    Recovery copy.
	 * @return list<string>
	 */
	public static function given_since( JobStore $jobs, int $deployment, JobItem $item, ResourceAdapter $adapter, ?string $key, array $payload ): array {
		if ( ! self::has( $adapter ) ) {
			return array();
		}
		$places = $adapter->places_in( $payload );
		$done   = array() === $places ? null : $jobs->find_item( $deployment, $item->uuid );
		if ( null === $done || ! isset( $done->result[ self::TOOK ] ) ) {
			// Deployed before these notes were kept: nothing tells who has the place now.
			return array();
		}
		$given = array();
		$took  = null;
		foreach ( $adapter->place_holders( $places, $item->operation_id ) as $place => $holder ) {
			if ( '' === $holder || $holder === (string) $key ) {
				continue;
			}
			$took = $took ?? self::last_taken( $jobs, $deployment, $item->type );
			if ( ! isset( $took[ $place ] ) || $took[ $place ]['key'] !== $holder ) {
				$given[] = (string) $place;
			}
		}
		return $given;
	}

	/**
	 * After an item is undone: a place its deployment took goes back to what held it, when nothing holds it now and
	 * no item of this Undo is still to do that.
	 *
	 * @param JobStore        $jobs    Job store.
	 * @param Job             $job     Undo.
	 * @param SyncContext     $context Sites.
	 * @param JobItem         $item    Undone item.
	 * @param ResourceAdapter $adapter Destination adapter.
	 */
	public static function give_back( JobStore $jobs, Job $job, SyncContext $context, JobItem $item, ResourceAdapter $adapter ): void {
		if ( ! self::has( $adapter ) ) {
			return;
		}
		$done = $jobs->find_item( (int) ( $job->scope['deployment'] ?? 0 ), $item->uuid );
		$took = null === $done ? array() : array_filter(
			(array) ( $done->result[ self::TOOK ] ?? array() ),
			static function ( $from ): bool {
				return is_array( $from ) && '' !== (string) ( $from['key'] ?? '' );
			}
		);
		if ( array() === $took ) {
			return;
		}
		$give = array();
		foreach ( $adapter->place_holders( array_map( 'strval', array_keys( $took ) ) ) as $place => $holder ) {
			$uuid = (string) $took[ $place ]['uuid'];
			$own  = '' === $uuid ? null : $jobs->find_item( $job->id, $uuid );
			if ( '' !== $holder || ( null !== $own && Recovery\Rollback::REOPEN !== $own->plan_string( 'rollback' ) && in_array( $own->status, ItemStatus::RUNNABLE, true ) ) ) {
				continue;
			}
			$key = '' === $uuid ? (string) $took[ $place ]['key'] : (string) $context->destination()->identities()->local_key_for( $uuid );
			if ( '' !== $key && null !== $adapter->fingerprint( $key ) ) {
				$give[ $uuid ][ $place ] = $key;
			}
		}
		foreach ( $give as $uuid => $places ) {
			$adapter->give_places( $places );
			if ( '' !== $uuid ) {
				self::hold( $context, $adapter, (string) $uuid, array_map( 'strval', array_keys( $places ) ), true );
			}
		}
	}

	/**
	 * After an Undo put a resource's earlier baseline back: a hold this job's deployment left in it ends when the
	 * resource has the baseline's places again.
	 *
	 * @param SyncContext     $context Sites.
	 * @param JobItem         $item    Undone item.
	 * @param ResourceAdapter $adapter Destination adapter.
	 */
	public static function release( SyncContext $context, JobItem $item, ResourceAdapter $adapter ): void {
		if ( self::has( $adapter ) ) {
			self::hold( $context, $adapter, $item->uuid, array() );
		}
	}

	/**
	 * Record in a baseline the places a resource has on this site after StageBridge moved some of them, where it
	 * had the baseline's, or those already held, before. What a person changed keeps reading as their change.
	 *
	 * @param SyncContext $context Sites.
	 * @param HoldsPlaces $adapter Destination adapter.
	 * @param string      $uuid    Resource.
	 * @param string[]    $places  Places it lost, or was given.
	 * @param bool        $given   Whether it was given them.
	 */
	private static function hold( SyncContext $context, HoldsPlaces $adapter, string $uuid, array $places, bool $given = false ): void {
		$entry = $context->baseline()->get( $uuid );
		$key   = $context->destination()->identities()->local_key_for( $uuid );
		if ( null === $entry || $entry->is_tombstoned() || null === $key || null === $adapter->fingerprint( $key ) ) {
			return;
		}
		$site   = $context->destination()->name();
		$field  = $adapter->places_field();
		$now    = $adapter->export( $key );
		$before = Fingerprint::fields( $given ? $adapter->without_places( $now, $places ) : $adapter->with_places( $now, $places ) )[ $field ] ?? '';
		$after  = Fingerprint::fields( $now )[ $field ] ?? '';
		$base   = $entry->fields()[ $field ] ?? '';
		$held   = $entry->held()[ $site ][ $field ] ?? null;
		if ( $before !== $base && $before !== $held && $after !== $base ) {
			return;
		}
		$fields = $entry->stored_fields();
		$name   = BaselineEntry::held_key( $site, $field );
		if ( $after === $base ) {
			unset( $fields[ $name ] );
		} else {
			$fields[ $name ] = $after;
		}
		if ( $fields !== $entry->stored_fields() ) {
			$context->baseline()->commit( BaselineEntry::active( $entry->uuid(), $entry->type(), $entry->fingerprint(), array_map( 'strval', $fields ), $entry->job_id() ) );
		}
	}

	/**
	 * The last item of a job that took each place: its local key.
	 *
	 * @param JobStore $jobs   Job store.
	 * @param int      $job_id Job.
	 * @param string   $type   Resource type.
	 * @return array<string, array{key: string}>
	 */
	private static function last_taken( JobStore $jobs, int $job_id, string $type ): array {
		$taken = array();
		foreach ( self::moves( $jobs, $job_id, $type ) as $move ) {
			$taken[ $move['place'] ] = array( 'key' => $move['key'] );
		}
		return $taken;
	}

	/**
	 * Every place the items of a job took, or began to take, in run order.
	 *
	 * Read only for a type with places, and only when a resource is not as expected or a place is not free.
	 *
	 * @param JobStore $jobs   Job store.
	 * @param int      $job_id Job.
	 * @param string   $type   Resource type.
	 * @return list<array{place: string, uuid: string, key: string, from_uuid: string, done: bool}>
	 */
	private static function moves( JobStore $jobs, int $job_id, string $type ): array {
		$moves = array();
		foreach ( ItemPages::of( $jobs, $job_id, array(), array( $type ) ) as $item ) {
			foreach ( (array) ( $item->result[ self::TOOK ] ?? array() ) as $place => $from ) {
				$moves[] = array(
					'place'     => (string) $place,
					'uuid'      => $item->uuid,
					'key'       => (string) ( $item->result['local_key'] ?? $item->plan['destination_key'] ?? '' ),
					'from_uuid' => (string) ( $from['uuid'] ?? '' ),
					'done'      => ItemStatus::COMMITTED === $item->status,
				);
			}
		}
		return $moves;
	}
}
