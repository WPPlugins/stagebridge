<?php
/**
 * Deleted resources a site still keeps (KeepsRemoved).
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\KeepsRemoved;
use StageBridge\Kernel\Contracts\ResourceAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * A resource in a site's trash keeps its identity on that site (R19-3). Before, a deletion both sites
 * made, or one a job made, forgot the local keys of the resource on both sites. A post restored from
 * the trash then got a new identity: staging listed it as new and a pull created a second post on live
 * beside the one still in live's trash, which kept its translation links.
 *
 * Its tombstone stays a tombstone: nothing is ever deleted because of it. But while the destination still
 * keeps the resource in its trash, a source that has it again is compared with the version both sites
 * last agreed on (the tombstone's fingerprint), as before the deletion: unchanged it is offered to bring
 * back (BringBack), changed it is the choice "deleted on the destination, edited on the source", and
 * "Use the source" writes the same post again. A resource the destination deleted for good is still
 * created as new.
 */
final class KeptRemoved {

	/**
	 * Whether a site keeps the resource of a UUID deleted, under the local key its identity map gives.
	 *
	 * @param Site   $site Site.
	 * @param string $type Resource type.
	 * @param string $uuid Resource UUID.
	 */
	public static function on( Site $site, string $type, string $uuid ): bool {
		$adapter = $site->adapters()->get( $type );
		if ( ! $adapter instanceof KeepsRemoved || ! $adapter->keeps_removed() ) {
			return false;
		}
		$key = $site->identities()->local_key_for( $uuid );
		return null !== $key && '' !== $key && $adapter->kept_removed( $key );
	}

	/**
	 * Whether a site keeps the resource of a UUID removed only because StageBridge undid its own creation
	 * there, unchanged since (O20-2): nobody deleted it on that site, so the next sync creates it again as
	 * the same resource, a plain create, never an offer to bring it back.
	 *
	 * @param Site   $site Site.
	 * @param string $type Resource type.
	 * @param string $uuid Resource UUID.
	 */
	public static function undone( Site $site, string $type, string $uuid ): bool {
		$adapter = $site->adapters()->get( $type );
		if ( ! $adapter instanceof KeepsRemoved || ! $adapter->keeps_removed() ) {
			return false;
		}
		$key = $site->identities()->local_key_for( $uuid );
		return null !== $key && '' !== $key && $adapter->undone( $key );
	}

	/**
	 * Whether an adapter keeps a resource removed at a local key, asked without reading its payload.
	 *
	 * @param ResourceAdapter $adapter   Adapter.
	 * @param string          $local_key Local key.
	 */
	public static function kept_at( ResourceAdapter $adapter, string $local_key ): bool {
		return $adapter instanceof KeepsRemoved && $adapter->keeps_removed() && $adapter->kept_removed( $local_key );
	}

	/**
	 * The payload of a resource an adapter keeps removed at a local key (KeepsRemoved::export_removed()), or
	 * null when it does not keep it removed there.
	 *
	 * @param ResourceAdapter $adapter   Adapter.
	 * @param string          $local_key Local key.
	 * @return array<string, mixed>|null
	 */
	public static function copy_at( ResourceAdapter $adapter, string $local_key ): ?array {
		if ( ! $adapter instanceof KeepsRemoved || ! $adapter->keeps_removed() || ! $adapter->kept_removed( $local_key ) ) {
			return null;
		}
		return $adapter->export_removed( $local_key );
	}

	/**
	 * Fingerprint of a resource an adapter keeps removed at a local key, or null when it does not keep it removed there.
	 *
	 * @param ResourceAdapter $adapter   Adapter.
	 * @param string          $local_key Local key.
	 */
	public static function fingerprint_at( ResourceAdapter $adapter, string $local_key ): ?string {
		$copy = self::copy_at( $adapter, $local_key );
		return null === $copy ? null : Fingerprint::of( self::comparable( $copy ) );
	}

	/**
	 * A copy of a resource kept removed (copy_at()) as its fingerprint reads it: without what the site keeps
	 * for itself (KeepsRemoved::LOCAL_FIELD), which the copy holds only so Undo puts it back.
	 *
	 * @param array<string, mixed> $copy Copy.
	 * @return array<string, mixed>
	 */
	public static function comparable( array $copy ): array {
		unset( $copy[ KeepsRemoved::LOCAL_FIELD ] );
		return $copy;
	}

	/**
	 * Fingerprint a resource a site keeps removed had in use (ComparesRemoved), under the local key its
	 * identity map gives, or null when the site does not keep it removed or cannot tell.
	 *
	 * @param Site   $site Site.
	 * @param string $type Resource type.
	 * @param string $uuid Resource UUID.
	 */
	public static function fingerprint_in_use( Site $site, string $type, string $uuid ): ?string {
		$adapter = $site->adapters()->get( $type );
		if ( ! $adapter instanceof Contracts\ComparesRemoved || ! $adapter instanceof KeepsRemoved || ! $adapter->keeps_removed() ) {
			return null;
		}
		$key = $site->identities()->local_key_for( $uuid );
		return null === $key || '' === $key ? null : $adapter->removed_fingerprint( $key );
	}

	/**
	 * Fingerprint of what keeps a resource removed at a local key (KeepsRemoved::removed_state()), or null when
	 * the adapter does not keep it removed there.
	 *
	 * @param ResourceAdapter $adapter   Adapter.
	 * @param string          $local_key Local key.
	 */
	public static function state_at( ResourceAdapter $adapter, string $local_key ): ?string {
		if ( ! $adapter instanceof KeepsRemoved || ! $adapter->keeps_removed() ) {
			return null;
		}
		return $adapter->removed_state( $local_key );
	}

	/**
	 * Whether a site's adapter of a type keeps deleted resources at all.
	 *
	 * @param Site   $site Site.
	 * @param string $type Resource type.
	 */
	public static function kept_by( Site $site, string $type ): bool {
		$adapter = $site->adapters()->get( $type );
		return $adapter instanceof KeepsRemoved && $adapter->keeps_removed();
	}
}
