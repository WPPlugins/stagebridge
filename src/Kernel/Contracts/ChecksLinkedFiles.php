<?php
/**
 * Checks that a destination's pages can load their local files.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A destination that can open one of its own pages, the way a visitor
 * would, and check that the local style, script and font files it links
 * load. Used once after a job for the pages it changed, so a generated file
 * a plugin did not rebuild is found and named.
 */
interface ChecksLinkedFiles {

	/** The page was opened and its files checked. */
	public const CHECKED = 'checked';

	/** The page could not be checked, and the next one may: not a public page, or an error page. */
	public const SKIPPED = 'skipped';

	/** The site cannot reach itself: the check stops for the job. */
	public const UNREACHABLE = 'unreachable';

	/** Key of the home page. */
	public const HOME = 'home';

	/**
	 * Resource types whose local keys are pages.
	 *
	 * @return list<string>
	 */
	public function types(): array;

	/**
	 * Where a page is. The url is empty when it is not a public page.
	 *
	 * @param string $key Local key, or HOME.
	 * @return array{url: string, title: string, post: int}
	 */
	public function page( string $key ): array;

	/**
	 * Local keys of the most recently changed public pages.
	 *
	 * @param int $limit Most pages.
	 * @return list<string>
	 */
	public function recent( int $limit ): array;

	/**
	 * Open a few pages at the same time and keep them for the check() of each. A page that did not open well is not
	 * kept, so its check() opens it alone and decides about it as if this had never been tried.
	 *
	 * @param string[] $urls     Page URLs from page().
	 * @param float    $deadline microtime(true) by which the requests must have ended.
	 * @return bool False when pages should be opened one at a time from now on: the server was slow or answered one
	 *              with an error, or this cannot be done here.
	 */
	public function open( array $urls, float $deadline ): bool;

	/**
	 * Open a page and check its local files.
	 *
	 * @param string              $url   Page URL from page().
	 * @param int                 $limit Most file requests.
	 * @param array<string, true> $seen  Files found present earlier in this job, as present keys.
	 * @param float               $deadline microtime(true) by which every request must have ended. Requests stop
	 *                                      between files and their timeouts are shortened to it; what was not
	 *                                      checked in time makes the result partial, never unreachable.
	 * @return array{status: string, missing: list<array{folder: string, kind: string}>, present: list<string>, requested: int, reason: string, partial: bool}
	 */
	public function check( string $url, int $limit, array $seen, float $deadline ): array;

	/**
	 * Translated note for a file still missing after the retry.
	 *
	 * @param string $title  Page title.
	 * @param string $folder Folder, such as uploads/uag-plugin.
	 * @param string $kind   style, script, font or file.
	 */
	public function missing_note( string $title, string $folder, string $kind ): string;

	/**
	 * Translated note for a check that stopped because the site cannot reach itself.
	 *
	 * @param string $reason Translated reason from check().
	 */
	public function skipped_note( string $reason ): string;
}
