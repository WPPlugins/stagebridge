<?php
/**
 * Waiting Rank Math fields that could not be finished when their target arrived.
 *
 * @package StageBridge
 */

namespace StageBridge\RankMath;

defined( 'ABSPATH' ) || exit;

/**
 * Yoast's note (page naming, combining, user-facing text) with Rank Math's wording.
 * A separate class, so PendingReferences combines each plugin's pages in its own note.
 */
final class UnfinishedFields extends \StageBridge\Yoast\UnfinishedFields {

	/**
	 * The translated note, with %s for the page or pages.
	 *
	 * @return array{one:string,many:string}
	 */
	protected static function sentences(): array {
		return array(
			/* translators: %s: the page, for example “Spring sale”. */
			'one'  => __( 'The category or image arrived, but the Rank Math SEO fields of %s that wait for it could not be finished. To finish them, change one of that page’s SEO fields on the source; the next copy then finishes the waiting fields too.', 'stagebridge' ),
			/* translators: %s: the pages, for example “Spring sale”, “About” and 2 more pages. */
			'many' => __( 'The category or image arrived, but the Rank Math SEO fields of %s that wait for it could not be finished. To finish them, change one SEO field of each of these pages on the source; the next copy then finishes the waiting fields too.', 'stagebridge' ),
		);
	}
}
