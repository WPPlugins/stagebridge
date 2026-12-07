<?php
/**
 * No room left.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Protected storage has no room for what is about to be written: the disk is
 * nearly full or the storage quota from the Recovery settings is reached.
 * Nothing was written.
 */
final class StorageFull extends \RuntimeException {
}
