<?php
/**
 * A pack file that can't be read right now.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

/**
 * The private folder or a file in it can't be read, for example because its disk is not there or its rights are wrong.
 * That says nothing about what the file holds, so it is never recorded as damage and the work can be tried again. A
 * file that is not in a folder that does hold other packs, one that is too short and one with other bytes are damage.
 */
final class FilesUnavailable extends \RuntimeException {}
