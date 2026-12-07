<?php
/**
 * A fenced job save found the row changed by another writer.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

/** The request stops without writing and the job is retried from its durable state; recognized by type. */
final class RowChanged extends \RuntimeException {}
