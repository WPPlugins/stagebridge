<?php
/**
 * A destination changed while an adapter was resuming work.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

defined( 'ABSPATH' ) || exit;

/** Adapters refuse to overwrite newer destination work. */
final class DestinationChanged extends \RuntimeException {}
