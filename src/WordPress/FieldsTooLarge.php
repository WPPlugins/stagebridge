<?php
/**
 * Fields of other plugins that are too large for a recovery copy.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Kernel\Contracts\UserFacingFailure;

defined( 'ABSPATH' ) || exit;

/**
 * Its message is translated and names no field and no value.
 */
final class FieldsTooLarge extends \RuntimeException implements UserFacingFailure {
}
