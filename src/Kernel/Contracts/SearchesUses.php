<?php
/**
 * Resources whose uses take a search through the whole site.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a NamesUses adapter whose resources can be named anywhere, such as a picture in any text. On a
 * large site that search does not fit in one request, so it goes on where the last request stopped. The state is
 * kept by the caller, with its job, and only the adapter reads it. It is plain data and has:
 *
 * - keys: the local keys searched for, as texts
 * - done: whether the search is finished
 * - steps: how many steps it took so far
 */
interface SearchesUses extends NamesUses {

	/**
	 * Begin or continue a search. At least one step is made, so repeated calls always finish.
	 *
	 * @param string[]                $local_keys Local keys, for a new search.
	 * @param array<string, mixed>    $state      What the last call returned, empty for a new search.
	 * @param (callable(): bool)|null $spent      Whether this request should stop, asked between steps. Null never stops.
	 * @return array<string, mixed> State.
	 * @throws \RuntimeException When the site cannot be read: never taken for no use.
	 */
	public function search_uses( array $local_keys, array $state, ?callable $spent ): array;

	/**
	 * Bring a finished search up to date with what changed on the site since. Cheap when nothing did. It can come back
	 * unfinished, when part of the site must be read again: then it goes on as any search.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>|null State, or null when it is too old and must begin again.
	 * @throws \RuntimeException When the site cannot be read.
	 */
	public function refresh_uses( array $state ): ?array;

	/**
	 * What a finished search found, in the form of uses_of().
	 *
	 * @param array<string, mixed> $state      State.
	 * @param string[]             $local_keys Local keys asked about.
	 * @param bool                 $still      Read what was found again, and leave out what no longer uses them.
	 * @return array<int|string, list<array{as: string, of: string, keys: list<string>, name: string}>>
	 * @throws \RuntimeException When the site cannot be read.
	 */
	public function found_uses( array $state, array $local_keys, bool $still ): array;
}
