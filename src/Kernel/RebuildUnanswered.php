<?php
/**
 * A group of save events whose end cannot be read now.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by Contracts\RebuildsInGroups when the destination's record of a
 * group cannot be read, because the database did not answer. Nothing is
 * known about the group then, so it is not sent again: the next request
 * asks for the same record.
 */
final class RebuildUnanswered extends \RuntimeException {
}
