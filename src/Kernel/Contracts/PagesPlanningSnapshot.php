<?php
/**
 * Planning snapshot adapters whose plan can be made a page at a time.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an adapter that keeps a planning snapshot (PlanningSnapshot) and pages its discovery
 * (PagesDiscovery). The planner then plans the type a page at a time (Planner::plan_page()) and keeps the
 * snapshot of one page only: begin_page() before the page is discovered, end_page() once it is compared.
 *
 * A snapshot settles payloads that named a resource of its own type still without an identity
 * (PlanningSnapshot::settle_discovery()). A paged plan gives every resource of the type its identity before
 * the first page is read instead, so no payload of a page names one that later pages would map. So its
 * discovery_keys() (PagesDiscovery) list exactly the resources discover() yields, no other key.
 */
interface PagesPlanningSnapshot {

	/**
	 * Whether the plan of this type may be made in pages. A wrapper answers for the adapter it wraps.
	 */
	public function pages_planning(): bool;

	/**
	 * Start keeping the payloads of one page.
	 *
	 * @param bool $first Whether this is the type's first page of the plan, where a new plan starts.
	 */
	public function begin_page( bool $first ): void;

	/** Forget the page's payloads; later reads are fresh. Always called, also after errors. */
	public function end_page(): void;
}
