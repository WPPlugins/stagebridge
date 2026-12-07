<?php
/**
 * A translation group that cannot be written without changing another post or term.
 *
 * @package StageBridge
 */

namespace StageBridge\Polylang;

use StageBridge\Kernel\Contracts\UserFacingFailure;

defined( 'ABSPATH' ) || exit;

/**
 * Linking a post or term into its group would take another managed member out of it here (one
 * in the same language, or an older member that would anchor the group instead): StageBridge
 * never changes a post or term nobody approved. The item is refused before anything of it is
 * written, with a translated message the failed review row and History may show.
 */
final class TranslationRefused extends \RuntimeException implements UserFacingFailure {
}
