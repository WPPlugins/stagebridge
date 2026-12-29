<?php
/**
 * Whether a site still uses a picture or file.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * For the adapter of the Media Library. A picture removed on one site can be shown on the other by a post only
 * that site has. The kernel asks before it removes one there, and leaves it when it is used. A few are looked up
 * together, because one search through the site answers for all of them. On a large site it does not fit in one
 * request, so it goes on where the last request stopped. The state is kept by the caller, with its job. It is
 * plain data that only the adapter reads, but for keys (what is searched for, as texts), done and steps.
 */
interface KnowsPictureUse {

	/**
	 * Begin or continue a search. At least one step is made, so repeated calls always finish.
	 *
	 * @param string[]                $keys  Local keys of Media Library items, or portable paths under uploads/, for a new search.
	 * @param bool                    $files Whether they are paths. A file is in use itself or through its Media Library item.
	 * @param array<string, mixed>    $state What the last call returned, empty for a new search.
	 * @param (callable(): bool)|null $spent Whether this request should stop, asked between steps. Null never stops.
	 * @return array<string, mixed> State.
	 * @throws \RuntimeException When the site cannot be read: never taken for no use.
	 */
	public function search_picture_use( array $keys, bool $files, array $state, ?callable $spent ): array;

	/**
	 * Bring a finished search up to date with what changed on the site since. Cheap when nothing did. It can come back
	 * unfinished, when part of the site must be read again: then it goes on as any search.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>|null State, or null when it is too old and must begin again.
	 * @throws \RuntimeException When the site cannot be read.
	 */
	public function refresh_picture_use( array $state ): ?array;

	/**
	 * Whether something on this site uses one of them now, by a finished search. What it found is read again.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $key   Key.
	 * @throws \RuntimeException When the site cannot be read.
	 */
	public function picture_in_use( array $state, string $key ): bool;

	/**
	 * Drop what this request has read of a Media Library item, so it is read from the site again. The search can take
	 * seconds, and another request can have changed the item meanwhile.
	 *
	 * @param string $local_key Local key.
	 */
	public function forget_picture( string $local_key ): void;
}
