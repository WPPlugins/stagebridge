<?php
/**
 * A write whose address (slug) another item already has on the destination.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\ChecksAddress;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * Decides what happens to it before anything is written.
 *
 * An address its holder keeps is refused. One its holder gives up later in the same job (removed, renamed or moved)
 * is not: the resource is written in its place in the run order, so what belongs to it finds it there, under a free
 * address of StageBridge's own, and its item stays open. Once the holder's item ran, the item runs again and gives
 * the resource its address. Only then is it checked, committed and given a baseline.
 *
 * @phpstan-type Left array{slug: string, wanted: string, fields: array<string, string>, written: string, since: string}
 * @phpstan-type Holder array{uuids: list<string|null>, fields: list<string>, label: string, slug: string, address: string, needs_parent: bool, meanwhile: array<string, mixed>, beside?: bool}
 */
final class TakenAddress {

	/**
	 * Result key: fingerprint of the resource as written under its free address.
	 */
	private const MEANWHILE = 'meanwhile_fingerprint';

	/**
	 * Result key: the item's place in the run order before it was put after the holder.
	 */
	private const OWN_SEQ = 'own_seq';

	/**
	 * Result key: the free address, the one the item waits for and, where the type compares fields, their fingerprints
	 * as written.
	 */
	private const FREE = 'meanwhile_address';

	/**
	 * Result key of an item that ended with its resource written under its free address and not given its own: that
	 * address.
	 */
	public const LEFT = 'left_address';

	/**
	 * What a person did to a resource while its item waited: gave it another address, moved it to the trash, or deleted
	 * it for good.
	 */
	private const MOVED   = 'moved';
	private const TRASHED = 'trashed';
	private const DELETED = 'deleted';

	/**
	 * What holds the address a write needs, or null when it is free or the type has none.
	 *
	 * @param ResourceAdapter      $destination Destination adapter.
	 * @param JobItem              $item        Item.
	 * @param string|null          $key         Local key the write goes to.
	 * @param array<string, mixed> $payload     Payload.
	 * @return array<string, mixed>|null
	 * @phpstan-return Holder|null
	 */
	public static function holder( ResourceAdapter $destination, JobItem $item, ?string $key, array $payload ): ?array {
		return $destination instanceof ChecksAddress ? $destination->taken_address( $item->uuid, $key, $payload, $item->operation_id ) : null;
	}

	/**
	 * Whether writing one payload over another may need another address: its slug, or for a post also the parent it is
	 * under or its status, differs. A term has its slug alone.
	 *
	 * @param array<string, mixed> $from Payload there now.
	 * @param array<string, mixed> $to   Payload to write.
	 */
	public static function changes( array $from, array $to ): bool {
		foreach ( isset( $to['taxonomy'] ) ? array( 'slug' ) : array( 'slug', 'parent', 'status' ) as $field ) {
			if ( ( $from[ $field ] ?? null ) !== ( $to[ $field ] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Place in the run order after which the address is free, or null when a holder keeps it.
	 *
	 * Everything that has the address must still have an item to run in this job that takes it away: a removal, or an
	 * update. Two items of one site never have the same address, so writing a holder as the other site has it, where
	 * this item has the address, gives the address up. Only fields left out can keep it, and an item of another type,
	 * which may share it there: that one is asked.
	 *
	 * @param JobStore             $jobs   Job store.
	 * @param Job                  $job    Job.
	 * @param JobItem              $wants  Item that needs the address.
	 * @param array<string, mixed> $holder Holder of the address.
	 * @param Site|null            $source Site the holders are written from, null for an Undo.
	 * @phpstan-param Holder $holder
	 */
	public static function free_after( JobStore $jobs, Job $job, JobItem $wants, array $holder, ?Site $source ): ?int {
		$last = null;
		foreach ( $holder['uuids'] as $uuid ) {
			$item = null === $uuid ? null : $jobs->find_item( $job->id, $uuid );
			if ( null === $item || ! in_array( $item->status, ItemStatus::RUNNABLE, true ) ) {
				return null;
			}
			if ( Action::DELETE !== $item->action && ! self::moves( $item, $wants, $holder, $source ) ) {
				return null;
			}
			$last = max( (int) $last, $item->seq );
		}
		return $last;
	}

	/**
	 * Whether a holder's own write takes the address from it.
	 *
	 * @param JobItem              $item   Item of the holder.
	 * @param JobItem              $wants  Item that needs the address.
	 * @param array<string, mixed> $holder Holder of the address.
	 * @param Site|null            $source Site it is written from, null for an Undo.
	 * @phpstan-param Holder $holder
	 */
	private static function moves( JobItem $item, JobItem $wants, array $holder, ?Site $source ): bool {
		if ( Action::UPDATE !== $item->action && Action::MERGE !== $item->action ) {
			return false;
		}
		$written = Action::MERGE === $item->action ? ( $item->plan['merge_fields'] ?? array() ) : ( $item->plan['selected_fields'] ?? null );
		if ( null !== $written && array() === array_intersect( $holder['fields'], (array) $written ) ) {
			return false;
		}
		$key = $item->plan_string( 'source_key' );
		if ( $item->type === $wants->type || null === $source || null === $key ) {
			return true;
		}
		// WordPress lets a page and a picture share an address when the page came second.
		return ( $source->adapter( $item->type )->export( $key )['slug'] ?? null ) !== $holder['slug'];
	}

	/**
	 * Keep the item open and run it again after the last holder's item.
	 *
	 * @param JobStore    $jobs        Job store.
	 * @param JobItem     $item        Item, its resource written under its free address.
	 * @param int         $after       Place in the run order (free_after()).
	 * @param string|null $fingerprint Resource as it is on the destination now, which is as this item wrote it.
	 */
	public static function park( JobStore $jobs, JobItem $item, int $after, ?string $fingerprint ): void {
		$item->result[ self::MEANWHILE ] = $fingerprint;
		$item->result[ self::OWN_SEQ ]   = $item->result[ self::OWN_SEQ ] ?? $item->seq;
		$item->seq                       = max( $item->seq, $after + 1 );
		$jobs->save_item( $item );
	}

	/**
	 * Whether what is on the destination is this item's own write under its free address, unchanged since.
	 *
	 * @param JobItem     $item    Item.
	 * @param string|null $current Fingerprint on the destination.
	 */
	public static function parked( JobItem $item, ?string $current ): bool {
		return null !== $current && ( $item->result[ self::MEANWHILE ] ?? null ) === $current;
	}

	/**
	 * Operation ID of the item's next write: its own, or one derived from it for the write that gives a parked
	 * resource its address. An adapter writes once for each, and takes the first write for a finished one.
	 *
	 * @param JobItem $item   Item.
	 * @param bool    $parked Whether its resource is there under its free address (parked()).
	 */
	public static function operation( JobItem $item, bool $parked ): string {
		return $parked ? Uuid::derive( $item->operation_id, 'address' ) : $item->operation_id;
	}

	/**
	 * Note, before the write, how it will read under its free address, so a request that dies in it is continued.
	 *
	 * @param JobItem              $item    Item.
	 * @param array<string, mixed> $payload Payload with the free address.
	 * @param array<string, mixed> $holder  Holder of the address.
	 * @phpstan-param Holder $holder
	 */
	public static function expect( JobItem $item, array $payload, array $holder ): void {
		$item->result[ self::MEANWHILE ] = Fingerprint::of( $payload );
		$item->result[ self::FREE ]      = array(
			'slug'   => (string) ( $payload['slug'] ?? '' ),
			'wanted' => $holder['address'],
			'fields' => Fingerprint::fields( $payload ),
		);
	}

	/**
	 * Whether the item wrote, or was about to write, its resource under a free address and has not ended since. Such an
	 * item is saved as ended only together with what left() finds: a request that dies in between runs it again.
	 *
	 * @param JobItem $item Item.
	 */
	public static function waited( JobItem $item ): bool {
		return isset( $item->result[ self::FREE ] );
	}

	/**
	 * A payload as the item writes it for now: with its free address while it waits for its own.
	 *
	 * @param JobItem              $item    Item.
	 * @param array<string, mixed> $payload Payload.
	 * @return array<string, mixed>
	 */
	public static function meanwhile( JobItem $item, array $payload ): array {
		$free = $item->result[ self::FREE ] ?? null;
		return is_array( $free ) ? array_merge( $payload, array( 'slug' => $free['slug'] ) ) : $payload;
	}

	/**
	 * Whether the resource an item waits with is no longer there: a person removed it meanwhile.
	 *
	 * @param JobItem     $item    Item.
	 * @param string|null $current Fingerprint on the destination.
	 */
	public static function gone( JobItem $item, ?string $current ): bool {
		return null === $current && isset( $item->result[ self::OWN_SEQ ] );
	}

	/**
	 * What a waiting item that ended leaves under its free address, or null when nothing is there under it: it got its
	 * own, a person gave it another or removed it.
	 *
	 * With what the resource was before the item wrote over it, one a person has given another address, trashed or
	 * deleted since is left too ("since"): what it was before is only in the recovery copy, so Undo must list it. It
	 * counts only when the item did write it, which park() records.
	 *
	 * @param JobItem                   $item    Item.
	 * @param ResourceAdapter           $adapter Destination adapter.
	 * @param string|null               $key     Local key.
	 * @param array<string, mixed>|null $before  Payload before the item's first write, empty when it cannot be read,
	 *                                          null to ask only what is there under the free address.
	 * @return array{slug: string, wanted: string, fields: array<string, string>, written: string, since: string}|null
	 * @phpstan-return Left|null
	 */
	public static function left( JobItem $item, ResourceAdapter $adapter, ?string $key, ?array $before = null ): ?array {
		$free = $item->result[ self::FREE ] ?? null;
		if ( ! is_array( $free ) || null === $key ) {
			return null;
		}
		$free['written'] = (string) ( $item->result[ self::MEANWHILE ] ?? '' );
		$free['since']   = '';
		if ( null === $adapter->fingerprint( $key ) ) {
			$now           = null === $before ? null : KeptRemoved::copy_at( $adapter, $key );
			$free['since'] = null === $now ? self::DELETED : self::TRASHED;
			$now           = KeptRemoved::comparable( $now ?? array() );
		} else {
			$now           = $adapter->export( $key );
			$free['since'] = ( $now['slug'] ?? null ) === $free['slug'] ? '' : self::MOVED;
			if ( '' === $free['since'] ) {
				return $free;
			}
		}
		return null !== $before && ( isset( $item->result[ self::OWN_SEQ ] ) || self::holds( $now, $before, $free['fields'] ) ) ? $free : null;
	}

	/**
	 * Whether a resource holds something the item wrote. Its request can have died between the write and park(), and a
	 * failed write leaves none of it.
	 *
	 * @param array<string, mixed>  $now     Payload there now.
	 * @param array<string, mixed>  $before  Payload before the write.
	 * @param array<string, string> $written Field fingerprints as written.
	 */
	private static function holds( array $now, array $before, array $written ): bool {
		if ( array() === $before ) {
			return false;
		}
		$now    = Fingerprint::fields( $now );
		$before = Fingerprint::fields( $before );
		foreach ( $written as $field => $fingerprint ) {
			if ( ( $now[ $field ] ?? null ) === $fingerprint && ( $before[ $field ] ?? null ) !== $fingerprint ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a resource that is left is in the trash.
	 *
	 * @param array<string, mixed> $left What it leaves (left()).
	 * @phpstan-param Left $left
	 */
	public static function trashed( array $left ): bool {
		return self::TRASHED === $left['since'];
	}

	/**
	 * End an item that leaves its resource without its own address as failed, with a message that names it and the
	 * address it has or, from the trash, can come back with.
	 *
	 * @param JobItem              $item   Item, ended for a reason of its own. The caller saves it.
	 * @param array<string, mixed> $left   What it leaves (left()).
	 * @param string               $site   Name of the site it is on.
	 * @param bool                 $undo   Whether an Undo put it there.
	 * @phpstan-param Left $left
	 */
	public static function tell( JobItem $item, array $left, string $site, bool $undo ): void {
		$label   = (string) $item->plan_string( 'label' );
		$label   = '' !== $label ? $label : __( '(no title)', 'stagebridge' );
		$address = urldecode( $left['slug'] );
		if ( '' !== $left['since'] ) {
			self::ended( $item, $left['slug'], self::changed_since( $left['since'], $label, self::site( $site ), $address, $undo ) );
			return;
		}
		/* translators: 1: title of a page or another item, 2: live or staging, 3: temporary address (slug), such as about-us-0a1b2c3d4e5f. */
		$text = sprintf( __( '"%1$s" is on %2$s under another address for now: "%3$s".', 'stagebridge' ), $label, self::site( $site ), $address );
		if ( ! empty( $item->result['user_facing'] ) && isset( $item->result['error_message'] ) ) {
			$text .= ' ' . (string) $item->result['error_message'];
		} elseif ( ItemStatus::CONFLICT === $item->status ) {
			/* translators: %s: address (slug), such as about-us. */
			$text .= ' ' . sprintf( __( 'It was changed on one of the sites while it waited for its own address "%s", so StageBridge left it as it is.', 'stagebridge' ), $left['wanted'] );
		} else {
			/* translators: %s: address (slug), such as about-us. */
			$text .= ' ' . sprintf( __( 'Something stopped it before it got its own address "%s".', 'stagebridge' ), $left['wanted'] );
		}
		$text .= ' ' . ( $undo ? __( 'Change its address (slug) there yourself.', 'stagebridge' ) : __( 'Check again to finish it, or change its address (slug) there yourself.', 'stagebridge' ) );

		self::ended( $item, $left['slug'], $text );
	}

	/**
	 * End an item as failed, its resource recorded as left by it.
	 *
	 * @param JobItem $item Item.
	 * @param string  $slug Free address.
	 * @param string  $text What to tell the person.
	 */
	private static function ended( JobItem $item, string $slug, string $text ): void {
		$item->status                  = ItemStatus::FAILED;
		$item->error                   = Executor::ERROR_APPLY;
		$item->conflict_type           = '';
		$item->conflict_data           = array();
		$item->result['error_message'] = $text;
		$item->result['user_facing']   = true;
		$item->result[ self::LEFT ]    = $slug;
	}

	/**
	 * What to say about a resource a person changed or removed while it waited.
	 *
	 * @param string $since   What they did: MOVED, TRASHED or DELETED.
	 * @param string $label   Its title.
	 * @param string $site    Site, in a sentence.
	 * @param string $address Its free address.
	 * @param bool   $undo    Whether an Undo put it there. That one writes what was there before, so nothing is out of reach.
	 */
	private static function changed_since( string $since, string $label, string $site, string $address, bool $undo ): string {
		if ( self::MOVED === $since ) {
			/* translators: 1: title of a page or another item, 2: live or staging. */
			$text = __( '"%1$s" was already written on %2$s when someone changed it there, so StageBridge left it as it is now.', 'stagebridge' );
		} elseif ( self::TRASHED === $since ) {
			/* translators: 1: title of a page or another item, 2: live or staging. */
			$text = __( '"%1$s" was already written on %2$s when someone moved it to the trash there, so StageBridge left it in the trash.', 'stagebridge' );
		} else {
			/* translators: 1: title of a page or another item, 2: live or staging. */
			$text = __( '"%1$s" was already written on %2$s when someone deleted it there, so StageBridge did not make it again.', 'stagebridge' );
		}
		$text = sprintf( $text, $label, $site );
		if ( ! $undo ) {
			$text .= ' ' . __( 'Undo can still put back what was there before.', 'stagebridge' );
		}
		if ( self::TRASHED === $since ) {
			/* translators: %s: temporary address (slug), such as about-us-0a1b2c3d4e5f. */
			$text .= ' ' . sprintf( __( 'If you take it out of the trash yourself, change its address (slug) "%s", which was only for now.', 'stagebridge' ), $address );
		}
		return $text;
	}

	/**
	 * Name of a site in a sentence.
	 *
	 * @param string $site Site name.
	 */
	private static function site( string $site ): string {
		$sites = array(
			'live'    => __( 'live', 'stagebridge' ),
			'staging' => __( 'staging', 'stagebridge' ),
		);
		return $sites[ $site ] ?? $site;
	}

	/**
	 * Give an item that ended its own place in the run order back: Undo goes by it. The caller saves the item.
	 *
	 * @param JobItem $item Item.
	 */
	public static function settle( JobItem $item ): void {
		if ( isset( $item->result[ self::OWN_SEQ ] ) ) {
			$item->seq = (int) $item->result[ self::OWN_SEQ ];
		}
		unset( $item->result[ self::OWN_SEQ ], $item->result[ self::MEANWHILE ], $item->result[ self::FREE ] );
	}

	/**
	 * Why the write is refused, for people.
	 *
	 * @param array<string, mixed> $holder  Holder of the address.
	 * @param string               $site    Name of the destination.
	 * @param bool                 $written Whether it is already there under another address, which tell() or the caller names.
	 * @phpstan-param Holder $holder
	 */
	public static function message( array $holder, string $site, bool $written = false ): string {
		$label = '' !== $holder['label'] ? $holder['label'] : __( '(no title)', 'stagebridge' );
		$name  = self::site( $site );
		if ( $written ) {
			/* translators: 1: address (slug), such as about-us, 2: title of the item that has it, 3: live or staging. */
			return sprintf( __( 'Its own address "%1$s" still belongs to "%2$s" on %3$s. Change the address (slug) of "%2$s", or remove it.', 'stagebridge' ), $holder['address'], $label, $name );
		}
		if ( $holder['needs_parent'] ) {
			/* translators: %s: live or staging. */
			return sprintf( __( 'Nothing was written. The item it belongs under is not on %s yet. Copy that one first, then check again.', 'stagebridge' ), $name );
		}
		/* translators: 1: address (slug), such as about-us, 2: title of the item that has it, 3: live or staging. */
		return sprintf( __( 'Nothing was written. The address "%1$s" already belongs to "%2$s" on %3$s, and two items cannot share it. Change the address (slug) of one of them, or remove the one you do not need, then check again.', 'stagebridge' ), $holder['address'], $label, $name );
	}
}
