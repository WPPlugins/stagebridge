<?php
/**
 * Resources a pair that predates their type can still match on both sites.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose resources the kernel may adopt for a pair created before the type existed
 * (SyncContext::adopts_type()), instead of blocking the type until staging is made again
 * (Daniel, 2026-12-07).
 *
 * Staging is a database copy of live, so a resource that existed when staging was made has the
 * same local key on both sites, which is how PairSeeder matches every resource when a pair is
 * created. The adapter gives each resource a match key that holds its local key and what a copy
 * keeps (for a template, its ID and template type). Two resources are the same when their match
 * keys are equal. Two made separately after the copy with the same next number and kind are then
 * compared as one: alike, one resource, different, a conflict a person chooses. That is safer than
 * telling them apart by something a site can change (a date, or an address staging rewrites), which
 * could add a second copy beside one.
 *
 * The rule, while the pair holds no baseline of the type (Planner::adopt()):
 * - Matched resources get one StageBridge UUID on both sites. Then the kernel compares them as
 *   resources with no baseline: identical on both sites, the check records that shared state as
 *   their baseline and plans no item (the converged baseline, Daniel, 2026-11-30); different, they
 *   are a conflict a person chooses, never resolved to one side alone and never deleted.
 * - A resource on one site only keeps its own identity: offered as new when it is on the source,
 *   preserved when it is on the destination only. Without a baseline nothing is ever deleted.
 * - When both sites already give a matched resource different UUIDs, a check a person starts keeps
 *   the one other content uses (identity_in_use(), or a baseline entry) and forgets the other
 *   (Daniel, 2026-12-07). The lower UUID only breaks a tie. The background check never changes one.
 * - Adoption writes identities only, never a baseline of its own. Once the type has a baseline,
 *   it is planned like any other, and deletions start from that baseline.
 *
 * Adoption changes nothing on either site. Adapters that do not implement this keep the old rule:
 * the type is blocked with the note that staging must be made again. Both sites' adapters must
 * implement it.
 */
interface AdoptsExistingResources extends ResourceAdapter {

	/**
	 * Match key of every resource of the type on this site, by local key.
	 *
	 * Every resource discover() lists, and those this site keeps removed (KeepsRemoved), which keep
	 * their identity. The key must hold the local key, unless the resource has something of its own that
	 * names it on both sites and a second copy would do harm (PluginPostRecords: the post slug). A list the site cannot read throws, never comes
	 * back empty: adoption would match nothing, and the resources would be planned as new on one site.
	 *
	 * @return array<int|string, string> By local key (PHP keeps numeric keys as integers).
	 */
	public function adoption_keys(): array;

	/**
	 * Whether content on this site already uses a UUID: a reference that waits for the resource of
	 * that UUID (a sync wrote content referring to it before this site had it under that UUID).
	 * Asked only when both sites already give one resource different UUIDs: of the two, the one in
	 * use is kept (Daniel, 2026-12-07).
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function identity_in_use( string $uuid ): bool;
}
