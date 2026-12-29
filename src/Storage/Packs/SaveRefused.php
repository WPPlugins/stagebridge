<?php
/**
 * The database did not take the save of a job.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

/**
 * What the job saved last still stands whole, so the next request can go on from there.
 */
final class SaveRefused extends \RuntimeException {}
