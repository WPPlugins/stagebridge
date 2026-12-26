<?php
/**
 * A read the database did not answer.
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by Answered, whichever connection made the query. Code that takes another failure of a read as "not there"
 * tells the two apart by it.
 */
final class Unanswered extends \RuntimeException {
}
