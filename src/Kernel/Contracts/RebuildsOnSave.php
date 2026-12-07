<?php
/**
 * Lets plugins on a destination rebuild what they generate on save.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A destination that tells its plugins, after a job applied its items,
 * which resources it created or updated, the way a person's save would, so
 * plugins that rebuild generated files on save do so there.
 */
interface RebuildsOnSave {

	/**
	 * Resource types whose local keys this destination can announce.
	 *
	 * @return list<string>
	 */
	public function types(): array;

	/**
	 * Announce resources as saved. Must be safe to repeat, and must never
	 * throw for one resource: a failure is returned for it and the rest
	 * still run.
	 *
	 * @param string[]   $keys  Local keys of created or updated resources.
	 * @param float|null $until microtime(true) by which a call to another site should give up waiting; null for no limit. Code running in this request cannot be bounded.
	 * @return array<string, string> Failure message per local key, nothing for the ones that worked or were skipped.
	 * @throws \StageBridge\Kernel\RebuildUnavailable When the destination cannot run save events at all.
	 */
	public function rebuild( array $keys, ?float $until = null ): array;

	/**
	 * Translated note for a finished job in which some rebuilds failed.
	 *
	 * @param int $failed Number of resources whose rebuild failed.
	 */
	public function note( int $failed ): string;

	/**
	 * Translated note for a job whose destination could not run save events at all.
	 */
	public function unavailable_note(): string;

	/**
	 * Translated note naming a resource a plugin changed while reacting to the save events.
	 *
	 * @param string $label Resource label.
	 */
	public function drift_note( string $label ): string;
}
