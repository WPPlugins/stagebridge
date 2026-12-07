<?php
/**
 * Planned item actions.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Compare;

defined( 'ABSPATH' ) || exit;

/**
 * What the kernel will do with one resource. Stored in job_items.item_action.
 */
final class Action {

	/**
	 * Nothing changed. Never stored.
	 */
	public const NONE = 'none';

	/**
	 * Write a new resource on the destination.
	 */
	public const CREATE = 'create';

	/**
	 * Overwrite the destination with the source.
	 */
	public const UPDATE = 'update';

	/**
	 * Apply the source's changed fields on top of the destination.
	 */
	public const MERGE = 'merge';

	/**
	 * Confirmed deletion of the destination resource.
	 */
	public const DELETE = 'delete';

	/**
	 * Move the baseline to the source state without writing the destination.
	 */
	public const ADOPT = 'adopt';

	/**
	 * Record a tombstone without writing the destination.
	 */
	public const TOMBSTONE = 'tombstone';

	/**
	 * Leave the destination alone. Shown on the review screen with a reason.
	 */
	public const SKIP = 'skip';

	/**
	 * Needs a person to decide.
	 */
	public const CONFLICT = 'conflict';

	/**
	 * Actions that write or remove destination data.
	 */
	public const DESTRUCTIVE = array( self::UPDATE, self::MERGE, self::DELETE );

	/**
	 * Constants only.
	 */
	private function __construct() {
	}
}
