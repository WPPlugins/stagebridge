<?php
/**
 * Resources whose empty forms compare as one value.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose resources have one empty value in several forms (plugin settings: no option, "" and
 * an empty array, Daniel, 2026-11-02). A resource empty on both sites, in any of those forms, whose
 * baseline is empty too or that has none, is not a change: the planner plans no item for it. Nothing
 * is written to align the forms. Everything else is compared as before, so a change from empty to a
 * value, or from a value to empty, stays a change, a conflict or a deletion.
 */
interface ComparesEmptyAlike extends ResourceAdapter {

	/**
	 * Fingerprints the resource has when its value is empty, in each form. Empty when it has no empty value.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function empty_fingerprints_of( string $local_key ): array;

	/**
	 * Whether the resource does not exist on this site at all. A resource that exists but cannot be
	 * read or carried (not portable, not a plugin's) is not missing.
	 *
	 * @param string $local_key Local key.
	 */
	public function is_missing( string $local_key ): bool;

	/**
	 * Whether the resource exists here and holds only parts each site keeps for itself, so its empty value
	 * comes from leaving those parts out (a theme's settings holding only menu locations a pull wrote for a
	 * theme it had not brought yet), not from a person clearing it.
	 *
	 * @param string $local_key Local key.
	 */
	public function holds_only_kept_parts( string $local_key ): bool;
}
