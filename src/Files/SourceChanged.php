<?php
/**
 * Copied bytes did not match.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * The bytes copied for a file do not match the content hash that was
 * reviewed, so the partial copy was discarded and nothing was replaced.
 */
final class SourceChanged extends \RuntimeException {
}
