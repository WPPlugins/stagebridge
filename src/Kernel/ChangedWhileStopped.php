<?php
/**
 * A half made item that a person changed before its create went on.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\UserFacingFailure;

defined( 'ABSPATH' ) || exit;

/**
 * Nothing was written over the person's change.
 */
final class ChangedWhileStopped extends \RuntimeException implements UserFacingFailure {

	/**
	 * The failure.
	 */
	public static function now(): self {
		return new self( __( 'The connection stopped while StageBridge was making this, and someone changed it before StageBridge went on. It was left as it is now, so parts of it may be missing. Check it on this site.', 'stagebridge' ) );
	}
}
