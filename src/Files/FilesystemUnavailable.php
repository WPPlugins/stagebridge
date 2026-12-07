<?php
/**
 * Filesystem that cannot be written directly.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress needs FTP or SSH credentials to write to this directory, so the
 * file engine does not write to it. The site owner has to make the files
 * writable by PHP, the same requirement WordPress has for plugin updates
 * without a credentials form.
 */
final class FilesystemUnavailable extends \RuntimeException {
}
