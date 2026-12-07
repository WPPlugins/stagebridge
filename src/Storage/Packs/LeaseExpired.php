<?php
/**
 * The request's attempt lease ended before its work was saved.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

/**
 * A kind of busy: the next request carries on from the last saved cursor. Recovery jobs
 * count these in a row, so a step that never fits one request stops instead of waiting forever.
 */
final class LeaseExpired extends WriterBusy {}
