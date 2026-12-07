<?php
/**
 * Parts of a plugin setting that hold local IDs, named by pattern.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an AdapterModule, beside KeepsLocalIdSettingKeys: patterns for
 * top-level keys holding local IDs whose names depend on something a request
 * may not know, such as a post type registered by a plugin that arrives with the
 * same push. Plugin setting sync matches them against the keys present in the
 * values it compares or writes (both sites' values on a write) and treats every
 * match exactly like a KeepsLocalIdSettingKeys key. Declarations only; must be
 * cheap and must not read the setting itself.
 */
interface KeepsLocalIdSettingKeyPatterns {

	/**
	 * Anchored PCRE patterns for keys of an option's array value that hold local IDs.
	 *
	 * @param string $option Option name.
	 * @return list<string>
	 */
	public function local_id_setting_key_patterns( string $option ): array;
}
