<?php
/**
 * Resources both sites match also while their plugin is switched off on one of them.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Content names such a resource by its number, for example a form in a shortcode, whether its plugin is on or
 * off. Without one identity on both sites every page that names one would read as different on each site. Only
 * the identities are matched then: nothing of the type is compared or copied until the plugin is on on both.
 */
interface PairsWhileOff {

	/**
	 * Whether to match the two sites' resources of the type while the plugin is off on one of them.
	 */
	public function pairs_while_off(): bool;
}
