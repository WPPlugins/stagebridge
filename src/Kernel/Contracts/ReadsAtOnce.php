<?php
/**
 * Adapters whose reads that belong together share one read of the site.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter that starts every read with an empty memory, such as one that reads a staging site.
 * Its fingerprint, its content and its field hashes then ask the database the same questions again each time.
 *
 * What is read together is one view of the resource. Nothing is kept once the reads are done: a later read asks the
 * database again, so a read before a write and one after it are never given to at_once() in one call.
 */
interface ReadsAtOnce {

	/**
	 * Run several reads of this adapter. Only reads: no write, and no request to the site.
	 *
	 * @template T
	 * @param callable(): T $reads Reads.
	 * @return T
	 */
	public function at_once( callable $reads );
}
