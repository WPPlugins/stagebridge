<?php
/**
 * Resources that say what the values of others mean.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Such as a field group: while another one is in place, the values it describes read differently. An Undo puts an
 * earlier version of one back after everything else, so what it describes is still read as it was deployed.
 */
interface DescribesOthers {
}
