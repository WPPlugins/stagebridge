<?php
/**
 * One consistent, read-only view of an adapter's resources while planning.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose discovery reads complete payloads can keep them for the
 * rest of the plan, so comparing a resource never reads the catalog again.
 *
 * Discovery never creates identities. A payload that referred to a resource
 * still without an identity (one the kernel only maps later in the same
 * discovery) is provisional; settle_discovery() rereads exactly those, in
 * batches, after the kernel has mapped every discovered resource. The
 * settled payloads are final for the plan: comparison, requirements and
 * fingerprints during planning all use them.
 */
interface PlanningSnapshot {

	/** Start keeping discovered payloads. Called before discovery. */
	public function begin_planning(): void;

	/**
	 * Reread provisional resources now that discovery mapped every resource.
	 *
	 * @return array<string, string|null> Final fingerprint by local key, null when gone.
	 */
	public function settle_discovery(): array;

	/** Forget the snapshot; later reads are fresh. Always called, also after errors. */
	public function end_planning(): void;
}
