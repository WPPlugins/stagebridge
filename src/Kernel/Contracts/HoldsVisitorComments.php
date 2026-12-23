<?php
/**
 * Resources that hold comments visitors left on this site.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter of live: the comments visitors left on a resource. They are this site's
 * own and never on the other site, and they go when the resource is deleted for good (when the trash is
 * emptied). So a pull never removes such a resource as a plain removal to tick: it is a choice between
 * both sites, as a resource deleted on staging and edited on live is (Daniel, 2026-12-21). Only live's own
 * adapters implement it. A staging site's adapters are wrapped (ScopedAdapter) and do not pass it on, so a
 * push into staging removes as before.
 */
interface HoldsVisitorComments {

	/**
	 * Comments a visitor left on the resource at this local key that people can see or moderate: approved
	 * or waiting for approval. Spam, trashed comments and editors' notes do not count.
	 *
	 * @param string $local_key Local key.
	 * @return array{count: int, newest: int} How many, and the highest comment ID among them (0 for none), so
	 *                                       a comment that arrives after the review is noticed.
	 */
	public function visitor_comments( string $local_key ): array;
}
