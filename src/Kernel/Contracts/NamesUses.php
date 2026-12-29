<?php
/**
 * Resources that can say what on this site uses them.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter of live: what on the site uses a resource now, such as the homepage setting, a
 * page below it or a post that shows a picture. Undo removes what a pull created, so it asks first when
 * something that stays on live uses it, as it does for a post visitors commented on. Only live's own adapters
 * implement it. A staging site's adapters are wrapped (ScopedAdapter) and do not pass it on.
 *
 * @phpstan-type SiteUse array{as: string, of: string, keys: list<string>, name: string}
 */
interface NamesUses extends ResourceAdapter {

	/** The use is by a row of the posts table, by its ID. */
	public const BY_POST = 'post';

	/** The use is by a term, by its ID. */
	public const BY_TERM = 'term';

	/** The use is by an option, by its name. */
	public const BY_OPTION = 'option';

	/**
	 * What uses these resources, by local key. One nothing uses is not in it. Each use says how (as: homepage,
	 * posts_page, privacy_page, setting, parent, menu or shows), what kind of thing uses it (of: a BY_ constant),
	 * the local keys that thing may have as a resource, and its name for people.
	 *
	 * @param string[] $local_keys Local keys, best many at once.
	 * @return array<int|string, list<array{as: string, of: string, keys: list<string>, name: string}>>
	 * @throws \RuntimeException When the site cannot be read: never taken for no use.
	 */
	public function uses_of( array $local_keys ): array;
}
