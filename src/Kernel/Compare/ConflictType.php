<?php
/**
 * Conflict types.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Compare;

defined( 'ABSPATH' ) || exit;

/**
 * Conflict types from section 14 of the plan. Stored in job_items.conflict_type.
 *
 * Incompatible ordered moves and transactional status conflicts need
 * structural adapters and arrive with them in later phases.
 */
final class ConflictType {

	public const SAME_FIELD_CHANGED               = 'same_field_changed';
	public const BOTH_MODIFIED                    = 'both_modified';
	public const DELETE_VS_MODIFY                 = 'delete_vs_modify';
	public const MODIFY_VS_DELETE                 = 'modify_vs_delete';
	public const UNKNOWN_CHANGED_ON_BOTH          = 'unknown_changed_on_both';
	public const RESURRECTION_COLLISION           = 'resurrection_collision';
	public const DESTINATION_CHANGED_AFTER_REVIEW = 'destination_changed_after_review';
	public const SOURCE_CHANGED_AFTER_REVIEW      = 'source_changed_after_review';

	/**
	 * Another resource of the same group (for example the same plugin) is a
	 * conflict, so this change waits for a decision too.
	 */
	public const GROUP_HELD = 'group_held';

	/**
	 * Rollback: the resource changed after the deployment that is rolled back,
	 * so restoring the checkpoint would overwrite newer work (section 19.3).
	 */
	public const CHANGED_AFTER_DEPLOYMENT = 'changed_after_deployment';

	/**
	 * Rollback: the deployment deleted the resource and its path or identity
	 * has been recreated since (section 19.4).
	 */
	public const RESURRECTION = 'resurrection';

	/**
	 * Constants only.
	 */
	private function __construct() {
	}
}
