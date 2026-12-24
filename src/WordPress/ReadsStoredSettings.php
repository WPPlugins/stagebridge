<?php
/**
 * Adapters whose resources are read from settings of the site.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter that names the options its comparison and its write read, so they can be read past WordPress's cache
 * right before a write (PostCaches::read_again()).
 */
interface ReadsStoredSettings {

	/**
	 * Names of the options.
	 *
	 * @param string|null $local_key Local key, null for a resource that is not here yet.
	 * @return list<string>
	 */
	public function setting_names( ?string $local_key ): array;
}
