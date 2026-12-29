<?php
/**
 * A request found that another one works on its job now.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown just before a write by a request that hung and lost its job. Never stored or shown.
 */
final class LostJob extends \RuntimeException {}
