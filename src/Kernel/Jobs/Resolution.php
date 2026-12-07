<?php
/**
 * Conflict resolutions.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Resolution options from section 14 of the plan.
 *
 * Automatic adapter merge, edited merged values and re-evaluation need
 * adapter specific merge capsules and arrive with them in later phases.
 */
final class Resolution {

	/**
	 * Write the source version, or delete when the source deleted it.
	 */
	public const KEEP_SOURCE = 'keep_source';

	/**
	 * Keep the destination version and stop the conflict coming back.
	 */
	public const KEEP_DESTINATION = 'keep_destination';

	/**
	 * Delete a modified destination resource, keeping a recovery copy.
	 */
	public const CONFIRM_DELETION = 'confirm_deletion';

	/**
	 * Keep a modified destination resource the source deleted.
	 */
	public const PRESERVE_DESTINATION = 'preserve_destination';

	/**
	 * Leave it for now. The conflict comes back on the next sync.
	 */
	public const SKIP = 'skip';

	/**
	 * All resolutions.
	 */
	public const ALL = array( self::KEEP_SOURCE, self::KEEP_DESTINATION, self::CONFIRM_DELETION, self::PRESERVE_DESTINATION, self::SKIP );

	/**
	 * Constants only.
	 */
	private function __construct() {
	}
}
