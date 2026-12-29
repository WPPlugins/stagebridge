<?php
/**
 * Database reads that failed while an item of a job ran.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * An item that fails because the database did not answer a read may already have written or removed what it was to
 * write or remove. Undo leaves a failed item out, so live would keep that change for good. Such an item is not
 * failed: the next request runs it again as one whose request died, finds what it did, and records it.
 *
 * WordPress notes every failed query of every connection in $EZSQL_ERROR, also when errors are hidden.
 */
final class FailedReads {

	/**
	 * Item result key: how often the item ran again because a read failed.
	 */
	public const TRIES = 'read_tries';

	/**
	 * How often an item runs again. It never holds a job open for ever.
	 */
	private const MOST_TRIES = 3;

	/**
	 * Error of an item recorded as done although what it left could not be read.
	 */
	public const ERROR = 'not_read_back';

	/**
	 * Errors that stay the same however often the query is sent. Other plugins cause them on every page.
	 */
	private const LASTING = '/doesn.t exist(?! in engine)|unknown (?:column|table|database)|error in your SQL syntax|denied/i';

	/**
	 * Settle an item that ended without its change recorded because a read failed: run it again, or, when that was
	 * tried often enough, record that it changed this site, so Undo offers it, with an error the person is told.
	 * The baseline stays as it was then: the next check compares both sites as they are.
	 *
	 * @param JobItem $item   Item as it ran. Saved by the caller when this returns true.
	 * @param JobItem $before The item before it ran.
	 * @param bool    $undo   Whether Undo reads the item later: true for a pull or push, false for an Undo.
	 * @return bool Whether the item changed. It is runnable again, or recorded.
	 */
	public static function settle( JobItem $item, JobItem $before, bool $undo ): bool {
		$tries = (int) ( $item->result[ self::TRIES ] ?? 0 );
		if ( ItemStatus::FAILED === $item->status && $tries < self::MOST_TRIES && self::any() ) {
			// What it kept and wrote so far stays known.
			$started      = $item->attempts > $before->attempts || ItemStatus::APPLYING === $before->status;
			$item->status = $started ? ItemStatus::APPLYING : $before->status;
			$item->error  = $before->error;
			unset( $item->result['error_message'], $item->result['user_facing'] );
			$item->result[ self::TRIES ] = $tries + 1;
			return true;
		}
		if ( ! $undo && ItemStatus::CONFLICT === $item->status && ItemStatus::PENDING === $before->status && $item->attempts === $before->attempts && ! self::began( $item )
			&& $tries < self::MOST_TRIES && self::any() ) {
			// It asks a person because something here reads as changed, which may be only what was not read. Nothing was written yet.
			// Only in an Undo: a pull or push can make a question of what belongs to the item too, and that one would stay.
			$item->status                = $before->status;
			$item->error                 = $before->error;
			$item->plan                  = $before->plan;
			$item->conflict_type         = $before->conflict_type;
			$item->conflict_data         = $before->conflict_data;
			$item->result[ self::TRIES ] = $tries + 1;
			return true;
		}
		if ( ! $undo || 0 === $tries || ! in_array( $item->status, array( ItemStatus::FAILED, ItemStatus::CONFLICT ), true ) || ! self::began( $item ) ) {
			return false;
		}
		$item->status        = ItemStatus::COMMITTED;
		$item->error         = self::ERROR;
		$item->conflict_type = $before->conflict_type;
		$item->conflict_data = $before->conflict_data;
		return true;
	}

	/**
	 * Whether the item may have changed this site: it kept a copy of what was there, which it does just before it
	 * writes or removes, or it began to make something new.
	 *
	 * @param JobItem $item Item.
	 */
	private static function began( JobItem $item ): bool {
		return isset( $item->result['recovery_ref'] ) || ( Action::CREATE === $item->action && $item->attempts > 0 );
	}

	/**
	 * Whether an error of the database stays the same however often the query is sent.
	 *
	 * @param string $error Error.
	 */
	public static function lasting( string $error ): bool {
		return 1 === preg_match( self::LASTING, $error );
	}

	/**
	 * Whether a read failed in this request, also before the item: WordPress may have kept the empty answer in its
	 * cache since. Only reads count, a refused write is a failure of its own.
	 */
	public static function any(): bool {
		return self::count() > 0;
	}

	/**
	 * How many reads failed in this request so far.
	 */
	public static function count(): int {
		global $EZSQL_ERROR; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- WordPress's own list.
		$failed = 0;
		foreach ( is_array( $EZSQL_ERROR ) ? $EZSQL_ERROR : array() as $error ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- WordPress's own list.
			if ( 1 === preg_match( '/^[\s(]*(?:SELECT|SHOW|DESCRIBE|WITH)\b/i', (string) ( $error['query'] ?? '' ) ) && ! self::lasting( (string) ( $error['error_str'] ?? '' ) ) ) {
				++$failed;
			}
		}
		return $failed;
	}
}
