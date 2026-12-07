<?php
/**
 * Refused path.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * A path that is malformed, outside the supported locations, excluded, or
 * reached through a symlink. The file engine never reads or writes it.
 */
final class UnsafePath extends \InvalidArgumentException {
}
