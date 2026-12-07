<?php
/**
 * Parts of a plugin setting that hold local IDs.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an AdapterModule: top-level keys inside a plugin's setting
 * value that hold numeric WordPress IDs (posts, attachments, users), which
 * are local. Plugin setting sync never compares them, keeps the destination's
 * own value on write, and when the destination has none leaves the key
 * absent there: a source ID never arrives. Unlike KeepsLocalSettingKeys,
 * whose keys are written as they come when the destination lacks them.
 * Must be cheap and must not read the setting itself.
 */
interface KeepsLocalIdSettingKeys {

	/**
	 * Keys of an option's array value that hold local IDs.
	 *
	 * @param string $option Option name.
	 * @return list<string>
	 */
	public function local_id_setting_keys( string $option ): array;
}
