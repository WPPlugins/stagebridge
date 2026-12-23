<?php
/**
 * A staging adapter whose resources describe others.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\DescribesOthers;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the DescribesOthers marker of a staging adapter, such as field groups, inside the staging scope.
 */
final class ScopedDescribingAdapter extends ScopedPluginPostAdapter implements DescribesOthers {
}
