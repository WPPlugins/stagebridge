<?php
/**
 * What a staging site has installed.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Answers, for incoming packages, whether a pair is same host and which
 * version of a plugin or theme its staging site has installed.
 */
interface InstalledPackages {

	/**
	 * Whether the pair is the live row of an active same host pair.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function same_host( int $pair_id ): bool;

	/**
	 * The installed plugin or theme on the pair's staging site, or null when it is not installed.
	 *
	 * The main_file is relative to the plugins or themes folder: "<slug>/<file>.php"
	 * for a folder plugin, "<slug>.php" for a single file plugin and
	 * "<slug>/style.css" for a theme.
	 *
	 * @param int    $pair_id Pair ID.
	 * @param string $kind    plugin or theme.
	 * @param string $slug    Folder name.
	 * @return array{main_file: string, version: string}|null
	 */
	public function installed( int $pair_id, string $kind, string $slug ): ?array;
}
