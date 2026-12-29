<?php
/**
 * What one job removed from a site, while it removes the rest.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\IdentityMap;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Jobs\ItemStatus;

defined( 'ABSPATH' ) || exit;

/**
 * A page and its child page removed by one push or pull: once the parent is in the trash, the child reads as a
 * page without a parent, though nobody changed it. The same goes for a picture and the page it was uploaded to,
 * and for pages that name each other in their text, which no order of the removals can put right.
 *
 * So while a job removes a resource, a reference to one the same job already removed from that site still reads as
 * that resource. What the check read is then compared with the same reading, any change a person made still
 * differs, and the recovery copy keeps the references, so Undo puts them back.
 *
 * An Undo that removes what a job created reads the same way, for what it removed itself.
 *
 * Only what the job itself removed counts (a committed removal with its recovery copy), and only on the site it removes
 * from: a resource a person trashed after the check is a change as before.
 */
final class RemovedInJob {

	/**
	 * Identities of the site being removed from, null when no removal runs.
	 *
	 * @var IdentityMap|null
	 */
	private static $identities = null;

	/**
	 * Tells whether the running job removed the resource of a UUID at a local key.
	 *
	 * @var (callable(string, string): bool)|null
	 */
	private static $removed = null;

	/**
	 * Run the removal of one resource.
	 *
	 * @param JobStore         $jobs       Job store.
	 * @param int              $job_id     Job.
	 * @param IdentityMap      $identities Identities of the site removed from.
	 * @param callable(): void $work       The removal.
	 */
	public static function during( JobStore $jobs, int $job_id, IdentityMap $identities, callable $work ): void {
		$before           = array( self::$identities, self::$removed );
		self::$identities = $identities;
		self::$removed    = static function ( string $uuid, string $local_key ) use ( $jobs, $job_id ): bool {
			$item = $jobs->find_item( $job_id, $uuid );
			if ( null === $item || ItemStatus::COMMITTED !== $item->status ) {
				return false;
			}
			if ( Action::DELETE !== $item->action ) {
				// An Undo moved it back to the trash the deployment took it from (Rollback).
				return ! empty( $item->plan['removed'] ) && isset( $item->plan['rollback'] ) && ( isset( $item->result['recovery_ref'] ) || 'already_restored' !== ( $item->plan['reason'] ?? null ) )
					&& ( $item->result['local_key'] ?? null ) === $local_key;
			}
			// A request that died right after the removal left its recovery copy, but not yet the key it removed.
			$removed = $item->result['removed_key'] ?? ( isset( $item->result['recovery_ref'] ) ? $item->plan_string( 'destination_key' ) : null );
			return $removed === $local_key;
		};
		try {
			$work();
		} finally {
			list( self::$identities, self::$removed ) = $before;
		}
	}

	/**
	 * Whether a removal runs on the site of these identities.
	 *
	 * @param IdentityMap $identities Identities of a site.
	 */
	public static function runs_on( IdentityMap $identities ): bool {
		return self::$identities === $identities;
	}

	/**
	 * Whether the running job removed the resource of a UUID at a local key.
	 *
	 * @param string $uuid      Resource UUID.
	 * @param string $local_key Local key on the site removed from.
	 */
	public static function holds( string $uuid, string $local_key ): bool {
		return null !== self::$removed && ( self::$removed )( $uuid, $local_key );
	}
}
