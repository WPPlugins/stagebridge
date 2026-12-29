<?php
/**
 * An item stopped by an object that live does not build.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Kernel\Contracts\UserFacingFailure;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress or a plugin worked with the placeholder of an object on staging
 * (StagingValues), and PHP stopped it with an \Error. Thrown instead, so the
 * item fails like any other, the job goes on and its leases are given back.
 * The message names no field, class or path.
 */
final class StoppedOnObject extends \RuntimeException implements UserFacingFailure {
}
