<?php
/**
 * One resource in a deployment checkpoint.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Recovery;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Jobs\Resolution;
use StageBridge\Kernel\Resources\BaselineEntry;
use StageBridge\Kernel\TakenAddress;

defined( 'ABSPATH' ) || exit;

/**
 * The previous state of one resource a deployment modified, deleted or
 * created (section 19.1), read from the deployment's committed job item.
 *
 * Three states matter for rollback (section 19.3):
 *
 * - checkpoint: what the destination held before the deployment, null when
 *   the deployment created the resource;
 * - deployed: what the deployment left, null when it deleted the resource;
 * - current: what the destination holds now, read by the caller.
 *
 * Only modified and deleted resources have a recovery copy. A created
 * resource had no previous state, so nothing is stored for it.
 *
 * A conflict the person settled by keeping the destination changed nothing on
 * either site, only the baseline. Its entry reopens the conflict: undo puts the
 * previous baseline back and writes no site content. Only items that recorded
 * this when they committed have such an entry; older jobs have none.
 */
final class CheckpointEntry {

	/**
	 * Actions a Keep choice commits: the baseline adopts the source state or records a tombstone.
	 */
	public const KEEP_ACTIONS = array( Action::ADOPT, Action::TOMBSTONE );

	/**
	 * Resolutions that keep the destination.
	 */
	public const KEEP_RESOLUTIONS = array( Resolution::KEEP_DESTINATION, Resolution::PRESERVE_DESTINATION );

	/**
	 * Result flag of an item the destination already held as reviewed because something else put it there
	 * (an outside updater changed a plugin file to the source version after the check). StageBridge wrote
	 * nothing, so undo never touches it.
	 */
	public const ALREADY_SAME = 'already_same';

	/**
	 * Result key of a created plugin or theme file: how many folders right above it the deployment made
	 * (PackageChanges::plan()). Undo removes no folder that is not counted here.
	 */
	public const MADE_FOLDERS = 'made_folders';

	/** Result and plan key: links the replaced resource had that its copy cannot name, local IDs by field (HoldsLinks::unread_links()). */
	public const UNREAD_LINKS = 'unread_links';

	/** Result key of a removal: how many fields StageBridge does not know its copy holds (KeepsUnknownFields). None recorded: the copy is older than that. */
	public const KEPT_FIELDS = 'kept_fields';

	/** Plan key: it is gone for good, so Undo makes it again. What other plugins keep about it elsewhere stays with the old one. */
	public const MAKES_AGAIN = 'makes_again';

	/** Plan key: Undo would make it again without such fields, and why the copy does not hold them, one of the next two. */
	public const FIELDS_UNKNOWN    = 'fields_unknown';
	public const FIELDS_OLDER_COPY = 'older_copy';
	public const FIELDS_DELETED    = 'deleted';

	/**
	 * Result key of a failed item that changed its resource before it failed. What is there now is not what the
	 * deployment meant to leave, and a person may have saved in between, so Undo offers it and asks first.
	 */
	public const PART_WRITTEN = 'part_written';

	/** Result key of such an item: what was there when it ended, so that Undo says "edited again" only when it was. */
	public const LEFT_FINGERPRINT = 'left_fingerprint';

	/**
	 * Result key of such an item whose request died part way, and that read as changed when the job went on. What the
	 * job left and what a person did since can't be told apart.
	 */
	public const CUT_OFF = 'cut_off';

	/**
	 * Deployment item.
	 *
	 * @var JobItem
	 */
	private $item;

	/**
	 * Rollback action, one of the Rollback constants.
	 *
	 * @var string
	 */
	private $action;

	/**
	 * Constructor.
	 *
	 * @param JobItem $item   Committed deployment item.
	 * @param string  $action Rollback action.
	 */
	private function __construct( JobItem $item, string $action ) {
		$this->item   = $item;
		$this->action = $action;
	}

	/**
	 * Entry of a deployment item, or null when the item changed nothing that can be rolled back.
	 *
	 * Items committed without a recovery copy found the destination already
	 * as planned (an update that matched, a deletion of something already
	 * gone), so they left nothing to restore.
	 *
	 * @param JobItem $item Deployment item.
	 */
	public static function of( JobItem $item ): ?self {
		if ( ! self::changed( $item ) ) {
			return null;
		}
		if ( self::reopens( $item->action, $item->conflict_type, $item->plan, $item->result ) ) {
			return new self( $item, Rollback::REOPEN );
		}
		$copied = isset( $item->result['recovery_ref'] ) && is_string( $item->result['recovery_ref'] );
		if ( ! $copied && ! empty( $item->result[ self::ALREADY_SAME ] ) ) {
			// Put there by something else, not by this deployment: undo leaves it as it is.
			return null;
		}
		if ( ! $copied && Action::DELETE === $item->action && isset( $item->plan['follows_owner'] ) ) {
			// An overlay removed with its owner whose copy was not needed (it was already absent): it comes back with the owner.
			return new self( $item, Rollback::RECREATE );
		}

		if ( self::half_removed( $item ) ) {
			// Still there, without a part of it: put back, not brought back.
			return new self( $item, Rollback::RESTORE );
		}

		$actions = self::actions( $copied );
		return isset( $actions[ $item->action ] ) ? new self( $item, $actions[ $item->action ] ) : null;
	}

	/**
	 * Whether an item ended with a change of its own on the destination: committed, or failed with its resource left
	 * there under a free address (TakenAddress), which Undo takes back like any other, or changed only in part.
	 *
	 * @param JobItem $item Deployment item.
	 */
	public static function changed( JobItem $item ): bool {
		return ItemStatus::COMMITTED === $item->status || ( ItemStatus::FAILED === $item->status && ( isset( $item->result[ TakenAddress::LEFT ] ) || ! empty( $item->result[ self::PART_WRITTEN ] ) ) );
	}

	/**
	 * Whether an item is a removal that failed part way and left the resource there.
	 *
	 * @param JobItem $item Deployment item.
	 */
	private static function half_removed( JobItem $item ): bool {
		return Action::DELETE === $item->action && ItemStatus::FAILED === $item->status && isset( $item->result[ self::LEFT_FINGERPRINT ] );
	}

	/**
	 * Whether a committed item is a Keep choice whose undo reopens its conflict.
	 *
	 * @param string               $action        Deployment action.
	 * @param string               $conflict_type Conflict the review showed.
	 * @param array<string, mixed> $plan          Item plan.
	 * @param array<string, mixed> $result        Item result.
	 */
	public static function reopens( string $action, string $conflict_type, array $plan, array $result ): bool {
		return '' !== $conflict_type && ! empty( $result['reopens'] )
			&& in_array( $action, self::KEEP_ACTIONS, true )
			&& in_array( $plan['resolution'] ?? null, self::KEEP_RESOLUTIONS, true );
	}

	/**
	 * Actions that produce checkpoint entries, also used by bounded summary reads.
	 *
	 * @param bool $copied Whether a recovery copy was saved.
	 * @return array<string, string> Deployment action to rollback action.
	 */
	public static function actions( bool $copied ): array {
		return $copied ? array(
			Action::CREATE => Rollback::RESTORE,
			Action::UPDATE => Rollback::RESTORE,
			Action::MERGE  => Rollback::RESTORE,
			Action::DELETE => Rollback::RECREATE,
		) : array( Action::CREATE => Rollback::REMOVE );
	}

	/**
	 * Resource UUID.
	 */
	public function uuid(): string {
		return $this->item->uuid;
	}

	/**
	 * Resource type.
	 */
	public function type(): string {
		return $this->item->type;
	}

	/**
	 * Owner UUID of an overlay that was removed together with its owner, or null.
	 */
	public function follows_owner(): ?string {
		$owner = $this->item->plan['follows_owner'] ?? null;
		return is_string( $owner ) ? $owner : null;
	}

	/**
	 * Hash of the field recovery material recorded at capture, or null.
	 */
	public function material_hash(): ?string {
		$hash = $this->item->result['material_hash'] ?? null;
		return is_string( $hash ) ? $hash : null;
	}

	/**
	 * Whether the copy was taken after only the resource's group link moved since the review (LinkOnlyChange).
	 */
	public function link_moved(): bool {
		return ! empty( $this->item->result['link_moved'] );
	}

	/**
	 * Members of the resource's group as the deployment left it (LinkOnlyChange::members()), null when none were recorded.
	 *
	 * @return list<string>|null
	 */
	public function deployed_members(): ?array {
		$members = $this->item->result['deployed_members'] ?? null;
		return is_array( $members ) ? array_values( array_map( 'strval', $members ) ) : null;
	}

	/**
	 * How many folders right above a created plugin or theme file the deployment made, 0 when none were recorded.
	 */
	public function made_folders(): int {
		return Rollback::REMOVE === $this->action ? max( 0, (int) ( $this->item->result[ self::MADE_FOLDERS ] ?? 0 ) ) : 0;
	}

	/**
	 * How many fields StageBridge does not know the copy holds, or null when it was made without looking for them.
	 */
	public function kept_fields(): ?int {
		$kept = $this->item->result[ self::KEPT_FIELDS ] ?? null;
		return is_int( $kept ) ? $kept : null;
	}

	/**
	 * Links the copy cannot name, local IDs by field.
	 *
	 * @return array<string, int>
	 */
	public function unread_links(): array {
		$links = $this->item->result[ self::UNREAD_LINKS ] ?? null;
		return is_array( $links ) ? array_map( 'intval', $links ) : array();
	}

	/**
	 * Restore, recreate or remove.
	 */
	public function action(): string {
		return $this->action;
	}

	/**
	 * Deployment item order.
	 */
	public function seq(): int {
		return $this->item->seq;
	}

	/**
	 * Operation ID of the deployment item.
	 */
	public function operation_id(): string {
		return $this->item->operation_id;
	}

	/**
	 * Reference of the recovery copy, null when the deployment created the resource.
	 */
	public function recovery_ref(): ?string {
		$ref = $this->item->result['recovery_ref'] ?? null;
		return is_string( $ref ) ? $ref : null;
	}

	/**
	 * Whether the deployment wrote onto what the destination kept in its trash, whose copy (export_removed())
	 * Undo puts back, content and trash alike (O20-1).
	 */
	public function removed(): bool {
		return ! empty( $this->item->result['removed'] ) && null !== $this->recovery_ref();
	}

	/**
	 * Fingerprint before the deployment, null when it did not exist.
	 */
	public function checkpoint_fingerprint(): ?string {
		if ( Rollback::REOPEN === $this->action ) {
			return null;
		}
		if ( Rollback::REMOVE === $this->action ) {
			return null;
		}
		if ( isset( $this->item->result['checkpoint_fingerprint'] ) ) {
			// The state the copy was taken of: selected fields, or a whole state the review did not read (Executor::write()).
			return (string) $this->item->result['checkpoint_fingerprint'];
		}
		return null !== $this->selected_fields() ? null : $this->item->plan_string( 'destination_fingerprint' );
	}

	/**
	 * Fingerprint the deployment left, null when it deleted the resource.
	 */
	public function deployed_fingerprint(): ?string {
		if ( Rollback::RECREATE === $this->action ) {
			return null;
		}
		if ( Rollback::REOPEN === $this->action ) {
			// The baseline the choice recorded: the source state, or a tombstone of the previous baseline.
			return Action::TOMBSTONE === $this->item->action ? $this->item->plan_string( 'baseline_fingerprint' ) : $this->item->plan_string( 'source_fingerprint' );
		}
		if ( ( Rollback::REMOVE === $this->action || isset( $this->item->result[ TakenAddress::LEFT ] ) ) && isset( $this->item->result['deployed_fingerprint'] ) ) {
			return (string) $this->item->result['deployed_fingerprint'];
		}
		$target = $this->item->result['target_fingerprint'] ?? null;
		if ( Action::MERGE === $this->item->action || null !== $this->selected_fields() ) {
			return is_string( $target ) ? $target : null;
		}
		// A write linked without a member the destination keeps in another group (GroupFollowers::LINKS_WITHOUT).
		return is_string( $target ) ? $target : $this->item->plan_string( 'source_fingerprint' );
	}

	/**
	 * Whether the deployment meant to leave nothing here. A removal that failed part way left something all the same, so
	 * what is there now was not made again since.
	 */
	public function removed_it(): bool {
		return null === $this->deployed_fingerprint() && ! self::half_removed( $this->item );
	}

	/**
	 * Whether the request that wrote it died part way (CUT_OFF).
	 */
	public function cut_off(): bool {
		return ! empty( $this->item->result[ self::CUT_OFF ] );
	}

	/**
	 * Whether the resource still is as an item that failed after its write left it, so nothing was edited since.
	 * Undo asks all the same, because a person may have saved while the item ran.
	 *
	 * @param string|null        $current  Fingerprint now.
	 * @param BaselineEntry|null $baseline Its baseline now. One of a later job owns what is there.
	 */
	public function still_as_left( ?string $current, ?BaselineEntry $baseline ): bool {
		return Rollback::RESTORE === $this->action && null !== $current && ItemStatus::FAILED === $this->item->status
			&& ! empty( $this->item->result[ self::PART_WRITTEN ] ) && ( $this->item->result[ self::LEFT_FINGERPRINT ] ?? null ) === $current
			&& ( null === $baseline || $baseline->job_id() <= $this->item->job_id );
	}

	/**
	 * Destination local key the deployment worked on.
	 */
	public function destination_key(): ?string {
		$key = $this->item->result['local_key'] ?? null;
		return is_string( $key ) ? $key : $this->item->plan_string( 'destination_key' );
	}

	/**
	 * Baseline before the deployment: fingerprint, state, job and field fingerprints, or null when there was none.
	 *
	 * @return array{fingerprint: string, state: string, job_id: int, fields: array<string, string>}|null
	 */
	public function previous_baseline(): ?array {
		$fingerprint = $this->item->plan_string( 'baseline_fingerprint' );
		if ( null === $fingerprint ) {
			return null;
		}
		$fields = $this->item->result['previous_fields'] ?? array();
		return array(
			'fingerprint' => $fingerprint,
			'state'       => (string) ( $this->item->plan_string( 'baseline_state' ) ?? 'active' ),
			'job_id'      => (int) ( $this->item->plan['baseline_job_id'] ?? 0 ),
			'fields'      => is_array( $fields ) ? array_map( 'strval', $fields ) : array(),
		);
	}

	/**
	 * Label the review stored on the item, or its local key.
	 */
	public function label(): string {
		$label = $this->item->plan['label'] ?? null;
		if ( is_string( $label ) && '' !== $label ) {
			return $label;
		}
		return (string) ( $this->item->plan_string( 'source_key' ) ?? $this->item->plan_string( 'destination_key' ) ?? '' );
	}

	/**
	 * Whether the setting label has already been converted to plain text.
	 */
	public function setting_label_plain(): bool {
		return ! empty( $this->item->plan['setting_label_plain'] );
	}

	/**
	 * Approved field mask, or null for an ordinary whole-resource checkpoint.
	 *
	 * @return list<string>|null
	 */
	public function selected_fields(): ?array {
		$fields = $this->item->result['selected_fields'] ?? null;
		return is_array( $fields ) ? array_values( array_map( 'strval', $fields ) ) : null;
	}
}
