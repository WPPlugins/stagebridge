<?php
/**
 * A destination that cannot run its save events at all.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by Contracts\RebuildsOnSave::rebuild() when the destination cannot
 * run save events for any post, for example when the staging site refuses
 * or cannot be reached. The rest of the job's save events are skipped with
 * one note; they never run anywhere else instead.
 */
final class RebuildUnavailable extends \RuntimeException {
}
