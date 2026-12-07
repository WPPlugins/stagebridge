<?php
/**
 * Plugin settings each site keeps whole.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an AdapterModule: whole plugin settings (option names) that
 * belong to each site, for example a setting keyed by local term or post
 * IDs. Plugin setting sync never lists, compares, writes or deletes them on
 * either site, whether or not staging recorded them as a plugin's: each
 * site's value stays exactly as it is. Must be cheap and must not read any
 * setting.
 */
interface KeepsLocalSettings {

	/**
	 * Option names each site keeps.
	 *
	 * @return list<string>
	 */
	public function local_settings(): array;
}
