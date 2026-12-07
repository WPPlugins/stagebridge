<?php
/**
 * Proven checkpoint ownership mismatch.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown only when durable state proves the checkpoint of a job is missing
 * around existing writes or belongs to something else. Any other failure to
 * open or read a checkpoint is transient: the request reports busy and the
 * browser tries again.
 */
final class CheckpointMismatch extends \RuntimeException {
}
