<?php
/**
 * Adapters that can read a page of resources together.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter. Undo reads thousands of known resources one after another: its list names and
 * compares them, its planning compares them again. This loads what those reads need for a whole page into the
 * request's caches with a few queries. What is read afterwards goes through the same methods and answers the same.
 */
interface ReadsTogether {

	/**
	 * Whether this adapter loads anything for a page.
	 */
	public function reads_together(): bool;

	/**
	 * Load what fingerprint() and export() of these resources read. Changes nothing, creates no identities, and
	 * never throws: what could not be loaded is read by the resource's own read, which reports a failure as before.
	 *
	 * @param string[] $keys Local keys. Unknown ones are ignored.
	 */
	public function warm( array $keys ): void;

	/**
	 * Read resources a page at a time, each page loaded first, on the site this adapter reads.
	 *
	 * @template T
	 * @param string[]                             $keys Local keys.
	 * @param callable(ResourceAdapter, string): T $read Reads one resource with the adapter given, and nothing else.
	 * @return array<string, T> What was read, by local key.
	 */
	public function read_together( array $keys, callable $read ): array;
}
