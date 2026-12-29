<?php
/**
 * Why an action was planned.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Compare;

defined( 'ABSPATH' ) || exit;

/**
 * Reasons shown on the review screen.
 */
final class Reason {

	public const NEW_RESOURCE         = 'new';
	public const RESURRECTED          = 'resurrected';
	public const SOURCE_MODIFIED      = 'source_modified';
	public const MERGED               = 'merged';
	public const CONFIRMED_DELETION   = 'confirmed_deletion';
	public const ALREADY_DELETED      = 'already_deleted';
	public const CONVERGED            = 'converged';
	public const ADOPTED              = 'adopted';
	public const DESTINATION_ONLY     = 'destination_only';
	public const DESTINATION_MODIFIED = 'destination_modified';
	public const DESTINATION_DELETED  = 'destination_deleted';
	public const FOLDER_REPLACED      = 'folder_replaced';
	public const CONFLICT             = 'conflict';
	public const RESOLVED             = 'resolved';
	/**
	 * Nothing to copy of the resource itself, but something on the destination still waits for it: the link is filled in.
	 */
	public const LINK_WAITS = 'link_waits';
	/**
	 * A baseline only item whose sites changed after the review: skipped, baseline kept.
	 */
	public const CHANGED_AFTER_REVIEW = 'changed_after_review';
	/**
	 * A hidden baseline only item whose sites no longer match its plan: skipped silently, baseline kept.
	 */
	public const BASELINE_KEPT = 'baseline_kept';
	/**
	 * An item planned before an exclusion covered its resource: skipped, never reported.
	 */
	public const EXCLUDED = 'excluded';
	/**
	 * A child (a menu item) whose parent was not on the destination when it ran: skipped, never written alone.
	 */
	public const PARENT_MISSING = 'parent_missing';
	/**
	 * A setting whose page was not on the destination when it ran, or a page the destination's settings still name: left as it is (SettingTargets).
	 */
	public const TARGET_MISSING = 'target_missing';

	/**
	 * Constants only.
	 */
	private function __construct() {
	}
}
