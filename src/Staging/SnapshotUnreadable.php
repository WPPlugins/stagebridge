<?php
/**
 * A folder StageBridge cannot keep whole.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * A file or folder of a plugin or theme cannot be read, or has a name that would not extract again, so a faithful
 * snapshot cannot be made and the update must not start.
 */
final class SnapshotUnreadable extends \RuntimeException {
}
