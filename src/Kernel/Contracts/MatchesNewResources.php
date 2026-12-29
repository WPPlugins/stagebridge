<?php
/**
 * Resources made on both sites that are one resource.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose resources a site keeps unique by an address, such as a category by its taxonomy and
 * slug. One made on each site since the last sync cannot exist twice on one site: creating the source's
 * failed on the destination, and everything filed under it arrived without it.
 *
 * Planner::match_new() gives such a pair one StageBridge UUID on both sites before the type is compared.
 * Held alike, the check then records it as the baseline and plans nothing. Held differently, it is a
 * conflict a person chooses. The destination's own resource is never replaced or removed by the match,
 * and content that names the source's finds the destination's.
 *
 * Only resources neither of which has a baseline are matched. Both sites' adapters must implement it.
 */
interface MatchesNewResources extends ResourceAdapter {

	/**
	 * Match key of every resource of the type on this site, by local key, a resource after the one it is under.
	 *
	 * @return array<int|string, string>|null Null when this adapter matches none. PHP keeps numeric keys as integers.
	 */
	public function new_match_keys(): ?array;

	/**
	 * What else must be equal on both sites for two resources with one match key to be the same one,
	 * asked only for such a pair. It names other resources by UUID and gives none of them one.
	 *
	 * @param string $local_key Local key.
	 * @return string|null Null when the resource is gone, or something it names has no UUID yet: it matches nothing.
	 */
	public function new_match_context( string $local_key ): ?string;

	/**
	 * Fingerprint without what always differs between two resources made apart (their date), or null when the type has
	 * no such part. While a matched pair has no baseline and only that part differs, each site keeps its own and
	 * nothing is planned.
	 *
	 * @param string $local_key Local key.
	 */
	public function new_match_state( string $local_key ): ?string;

	/**
	 * Whether something on this site still waits for the resource of a UUID (a reference a sync could not fill in).
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function waits_for_identity( string $uuid ): bool;

	/**
	 * Every UUID something on this site waits for, as keys. One question for a whole check, never one for each resource.
	 *
	 * @return array<string, true>
	 */
	public function waited_identities(): array;

	/**
	 * Fill in what waits on this site for a resource that is here, and leave the resource itself as it is. Some fields
	 * are written only when the call has ended (Yoast and Rank Math on staging), so ask waited_identities() after it.
	 *
	 * @param string $uuid      Resource UUID.
	 * @param string $local_key Its local key.
	 */
	public function fill_waiting( string $uuid, string $local_key ): void;
}
