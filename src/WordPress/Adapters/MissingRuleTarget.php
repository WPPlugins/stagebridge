<?php
/**
 * A rule names an item the receiving site does not have.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\Contracts\UserFacingFailure;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown before anything of the rule is written, so the receiving site keeps what it had.
 */
final class MissingRuleTarget extends \RuntimeException implements UserFacingFailure {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct( __( 'Nothing was changed here, because its rules name a page, post or category that is not on this site yet. Copy that page, post or category first, then check again.', 'stagebridge' ) );
	}
}
