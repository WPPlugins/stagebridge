<?php
/**
 * A post or term in a language this site does not have.
 *
 * @package StageBridge
 */

namespace StageBridge\Polylang;

use StageBridge\Kernel\Contracts\UserFacingFailure;

defined( 'ABSPATH' ) || exit;

/**
 * Polylang's languages are its own settings, set up on each site. A post or term in a
 * language the destination lacks is refused before anything of it is written, with a
 * translated message the failed review row and History may show (UserFacingFailure).
 */
final class LanguageMissing extends \RuntimeException implements UserFacingFailure {
}
