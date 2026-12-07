<?php
/**
 * Another request holds the job's pack writer.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

/** Contention is recognized by type, never by its translated message. */
class WriterBusy extends \RuntimeException {}
