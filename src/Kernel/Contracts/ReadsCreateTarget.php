<?php
/**
 * What a create would write over.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose create writes at a place the payload names on this site, such as an option's
 * name, a plugin's switch or the post an Elementor design belongs to, instead of inserting a new
 * object. The review saw nothing there, so the create has no destination key and the executor's
 * "changed after review" test compares nothing with nothing: what a person put there since would
 * be written over with no recovery copy, and Undo would then remove it (D2, as D1 for files).
 *
 * The executor asks this before such a create writes: nothing there is written as before, the
 * reviewed content already there is left to Undo, and anything else is a late conflict (Executor).
 * Types that always insert a new object, or whose create refuses one that is already there, need
 * not implement it.
 */
interface ReadsCreateTarget extends ResourceAdapter {

	/**
	 * What is on this site where apply() would create this payload with no local key: null when nothing is
	 * there, otherwise its local key and fingerprint, comparable with the source's. The fingerprint is null
	 * when something is there that this adapter does not read, which is never written over.
	 *
	 * @param array<string, mixed> $payload Portable payload of the source.
	 * @return array{key: string, fingerprint: string|null}|null
	 */
	public function create_target( array $payload ): ?array;
}
