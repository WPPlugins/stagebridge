<?php
/**
 * A fixed translated explanation of a package preparation failure.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Kernel\Contracts\UserFacingFailure;

defined( 'ABSPATH' ) || exit;

/** Its message names no server paths or other internal details. */
final class PackageFailure extends \RuntimeException implements UserFacingFailure {
}
