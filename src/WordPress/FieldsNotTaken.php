<?php
/**
 * The database refused fields that can say who may see a post.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Its message is for the person: the post stays closed to visitors.
 */
final class FieldsNotTaken extends \RuntimeException {
}
