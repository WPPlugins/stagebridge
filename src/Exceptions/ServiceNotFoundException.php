<?php
/**
 * Thrown when a container service is missing.
 *
 * @package StageBridge
 */

namespace StageBridge\Exceptions;

defined( 'ABSPATH' ) || exit;

/**
 * Unknown service ID.
 */
final class ServiceNotFoundException extends \RuntimeException {
}
