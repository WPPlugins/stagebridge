<?php
/**
 * Adapters that can answer several looks at one page with one read of it.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose every call opens its site anew, as those of staging do. What is kept on one
 * page, such as its design, layout and SEO fields, is then looked at with one opening and one read of that page.
 */
interface LooksOnce {

	/**
	 * Run a look at what is kept on one post, its reads shared.
	 *
	 * What is stored of the post is noted before and after. Where it is not the same, someone saved while this looked,
	 * so an answer that found no change counts for nothing.
	 *
	 * @param string           $key  Local key of the post.
	 * @param callable(): bool $look Tells whether something changed. It only reads.
	 * @return bool|null Its answer, or null when someone saved meanwhile: look again, without sharing.
	 * @throws \RuntimeException When the database did not answer.
	 */
	public function look_once( string $key, callable $look ): ?bool;
}
