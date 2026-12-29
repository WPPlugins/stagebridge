<?php
/**
 * An adapter that can leave out its retry lookup on the first attempt of a create.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A create first asks whether an earlier attempt of its operation already made the resource, so a retry
 * never makes a second one. The executor tells the adapter when that cannot be: the item was never started
 * before, and the store confirmed it is saved as started before anything is written. Every later attempt
 * starts from that saved state, so it never gets this call and always asks.
 */
interface KnowsFirstAttempt {

	/**
	 * The next apply() with this operation ID is the operation's first attempt. Called just before it.
	 * The adapter forgets it at that apply(), whatever happens there.
	 *
	 * @param string $operation_id Operation ID of the create.
	 */
	public function first_attempt( string $operation_id ): void;
}
