<?php
/**
 * A catalog write refused for a reason a person can act on.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\Kernel\Contracts\UserFacingFailure;

defined( 'ABSPATH' ) || exit;

/**
 * Its message is translated and names no path, ID, value or hash, so the
 * failed review row and History may show it (UserFacingFailure). Any other
 * failure of a WooCommerce item shows only that the item failed.
 */
final class CatalogFailure extends \RuntimeException implements UserFacingFailure {
}
