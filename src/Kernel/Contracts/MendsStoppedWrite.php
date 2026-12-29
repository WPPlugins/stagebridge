<?php
/**
 * An adapter that puts right what a stopped request left beside a resource.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress does some of the work of a write after the resource itself is stored: it shows the comments of a post
 * that came back from the trash, and makes its list of child categories again. When a request dies in between, the
 * resource already reads as written, so nothing would do that work any more.
 */
interface MendsStoppedWrite {

	/**
	 * Do what an earlier attempt of an item did not come to. Asked before the item is tried again, whatever the
	 * resource holds by now. It never changes what the adapter reads of the resource, and does nothing the second time.
	 *
	 * @param string                $local_key Local key, also of a resource that is gone.
	 * @param array<string, string> $mark      What write_mark() returned for the write (FinishesOwnWrite), empty for none.
	 */
	public function mend_write( string $local_key, array $mark ): void;
}
