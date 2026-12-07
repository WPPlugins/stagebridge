<?php
/**
 * A request that is gone left a database statement running.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

/**
 * The job is busy for a moment: the next request takes it over once the server has ended that statement.
 */
final class OrphanStatement extends WriterBusy {}
