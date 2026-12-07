<?php
/**
 * Failures whose message is written for people.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Marker for an exception whose message is translated and names no server
 * path, value, hash or other internal detail, so it may be shown to the
 * person on a failed item or job. The writer records a flag with the failure;
 * any other failure text stays in the database only.
 */
interface UserFacingFailure {
}
