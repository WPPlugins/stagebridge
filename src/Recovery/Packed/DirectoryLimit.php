<?php
/** A retryable host enumeration limit, distinct from ordinary budget progress.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

defined( 'ABSPATH' ) || exit;

/** Keep the build incomplete until the host can admit replay plus new work. */
final class DirectoryLimit extends \RuntimeException {}
