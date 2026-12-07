<?php
/**
 * Unusable recovery copy.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Recovery;

defined( 'ABSPATH' ) || exit;

/**
 * A recovery copy or snapshot is missing, expired, unreadable or does not
 * match the checksum recorded when it was stored. Nothing is restored from it.
 */
final class CorruptRecoveryCopy extends \RuntimeException {
}
