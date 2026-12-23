<?php
/**
 * Fields a module adds to the posts of one public post type.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * For a plugin that keeps part of its public posts in post meta, such as the dates of an event. The post
 * adapter reads and writes these keys with the post, as fields of its payload, so they are compared, merged,
 * written, verified and undone with it. Handed over with LocalSite::use_post_fields().
 *
 * The fields are read whether the plugin is on or off, so switching it off never looks like a removal. A
 * payload from before the module, such as an older recovery copy, has none of them: they are then left alone.
 */
interface CarriesPostFields {

	/**
	 * Fields that are read and written as they are stored.
	 *
	 * @return array<string, list<string>> Post meta keys by payload field.
	 */
	public function meta_fields(): array;

	/**
	 * Fields that name other posts by number, one row of post meta for each, in their order.
	 *
	 * @return array<string, string> Post meta key by payload field.
	 */
	public function reference_fields(): array;

	/**
	 * Why this post stays as it is on each site, translated, or null.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function requirement( \WP_Post $post ): ?string;

	/**
	 * The post and its fields were written on this site: rebuild what the plugin works out from them.
	 *
	 * @param int $id Post ID.
	 * @throws \RuntimeException When the plugin cannot use what was written.
	 */
	public function written( int $id ): void;
}
