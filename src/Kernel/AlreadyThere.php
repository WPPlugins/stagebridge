<?php
/**
 * A place that was to be new holds something.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by an adapter before it writes, when what it was to create is there after all, put there by someone else.
 */
final class AlreadyThere extends \RuntimeException {
}
