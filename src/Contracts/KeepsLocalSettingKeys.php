<?php
/**
 * Parts of a plugin setting each site keeps.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an AdapterModule: top-level keys inside a plugin's setting
 * value that belong to each site, such as the plugin's record of its own
 * installed version. Plugin setting sync never copies, compares or
 * overwrites them; the destination keeps its own. Must be cheap and must not
 * read the setting itself.
 */
interface KeepsLocalSettingKeys {

	/**
	 * Keys of an option's array value each site keeps.
	 *
	 * @param string $option Option name.
	 * @return list<string>
	 */
	public function local_setting_keys( string $option ): array;
}
