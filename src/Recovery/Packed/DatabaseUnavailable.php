<?php
/**
 * A restore index read that failed in the database.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

defined( 'ABSPATH' ) || exit;

/**
 * The database refused or lost a read of the restore index. Nothing about the
 * stored point is known from it, so it is never recorded as damage and the
 * work can be tried again. It is never a CorruptRecoveryCopy.
 */
final class DatabaseUnavailable extends \RuntimeException {}
