<?php
/**
 * A removal that was refused because the site still uses the resource.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by remove() of an adapter, before it changed anything: a category with posts only this site has, a menu
 * with a link of its own. That is no fault, so a pull or push leaves the item and says what uses it, as for a
 * picture. An Undo shows the message, as for any UserFacingFailure.
 */
interface StillUsed extends UserFacingFailure {

	/**
	 * How it is used, one of the SettingTargets states.
	 */
	public function use_state(): string;

	/**
	 * What uses it, as names for people, '' when that is not known.
	 */
	public function use_names(): string;
}
