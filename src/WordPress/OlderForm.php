<?php
/**
 * Reading content the way earlier versions did.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Up to 2.2, a payload held the number of a form, a venue or an organizer as the page has it, and an event came
 * without its dates. Baselines and recovery copies made then have fingerprints of that form. To tell whether a
 * page is still as it was then, and to put such a copy back, it is read and written in that form again.
 *
 * Today's form stays in use everywhere else: nothing new is ever recorded in the older one.
 */
final class OlderForm {

	/** Blocks whose references earlier versions left as they were. */
	public const BLOCKS = array(
		'contact-form-7/contact-form-selector',
		'wpforms/form-selector',
		'tribe/event-organizer',
		'tribe/event-venue',
	);

	/** Elementor widgets whose text earlier versions left as it was. */
	public const WIDGETS = array( 'shortcode', 'wpforms' );

	/**
	 * Whether content is read and written in the older form now.
	 *
	 * @var bool
	 */
	private static $on = false;

	/**
	 * Whether content is read and written in the older form now.
	 */
	public static function is_on(): bool {
		return self::$on;
	}

	/**
	 * Run work in the older form.
	 *
	 * @template T
	 * @param callable(): T $work Work.
	 * @return T
	 */
	public static function run( callable $work ) {
		$before   = self::$on;
		self::$on = true;
		try {
			return $work();
		} finally {
			self::$on = $before;
		}
	}
}
