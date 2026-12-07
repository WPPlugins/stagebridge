<?php
/**
 * Adapter for data a plugin owns.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter for another plugin's data, such as Elementor pages (plan section 22.2).
 *
 * Besides the resource contract it declares the plugin it reads and the
 * versions it can write between, its compatibility tier (section 15), what
 * of the plugin it leaves alone, and how derived data such as generated CSS
 * is regenerated after a write.
 *
 * The kernel asks the destination adapter for a requirement before it plans
 * a write. While a requirement is unmet, no resource of the type is written
 * or deleted: the review lists them as blocked with the requirement. The
 * kernel asks again before each write, so a plugin updated between review
 * and apply is noticed.
 *
 * Once a job or rollback has finished, the kernel calls regenerate() once
 * on the destination adapter with the local keys of every resource of the
 * type it wrote or removed.
 */
interface PluginAdapter extends ResourceAdapter {

	/**
	 * StageBridge can safely move or delete the complete resource.
	 */
	public const TIER_PORTABLE = 'portable';

	/**
	 * StageBridge understands the resource's fields, nodes or hierarchy.
	 */
	public const TIER_STRUCTURAL = 'structurally_understood';

	/**
	 * The adapter understands plugin behaviour, relationships and regeneration.
	 */
	public const TIER_SEMANTIC = 'semantically_supported';

	/**
	 * Proven safe for financial or externally consequential data.
	 */
	public const TIER_TRANSACTIONAL = 'transactionally_certified';

	/**
	 * The plugin on this site: at least "plugin" and "version", strings only. An empty version when it is missing.
	 *
	 * @return array<string, string>
	 */
	public function platform(): array;

	/**
	 * What must change before data from a source with that platform may be written here, or null when nothing.
	 *
	 * A translated sentence for the review, naming the versions involved.
	 *
	 * @param array<string, string> $source Platform of the source site's adapter.
	 */
	public function requirement( array $source ): ?string;

	/**
	 * One of the TIER_* constants.
	 */
	public function compatibility_tier(): string;

	/**
	 * Translated sentences naming the plugin data on this site the adapter leaves untouched.
	 *
	 * @return list<string>
	 */
	public function unsupported(): array;

	/**
	 * Translated warnings about one resource for the review, read on the source before approval.
	 *
	 * For data the adapter copies but cannot fully translate, such as IDs
	 * inside another plugin's widgets. Warnings never block the resource.
	 *
	 * @param string $local_key Local key on this site.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array;

	/**
	 * Clear or rebuild derived data after the resources were written or removed.
	 *
	 * Must be safe to repeat and must not fail when the plugin is inactive.
	 *
	 * @param string[] $local_keys Local keys written or removed on this site.
	 */
	public function regenerate( array $local_keys ): void;

	/**
	 * Human readable name of a resource for the review and recovery screens.
	 *
	 * @param string $local_key Local key.
	 */
	public function label( string $local_key ): string;
}
