<?php
/**
 * A staging adapter whose resources a rollback restores last.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\RestoredLast;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the RestoredLast marker of a staging adapter, such as which
 * plugins are switched on, when it runs inside the staging scope.
 */
final class ScopedRestoredLastAdapter extends ScopedAdapter implements RestoredLast, \StageBridge\Kernel\Contracts\HeldWithPackage {
}
