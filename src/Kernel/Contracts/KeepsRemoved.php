<?php
/**
 * Resources a site keeps, out of use, after they are deleted.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose deleted resources stay on the site under the same local key until
 * a person deletes them for good: a post in the trash. Such a resource is deleted, not gone. Its identity
 * is kept, so bringing it back (untrashing it, or a write from the other site) is the same resource again,
 * never a second one beside it (R19-3).
 */
interface KeepsRemoved {

	/**
	 * Field of export_removed() for what the site keeps for itself on a resource it keeps removed, which Undo
	 * puts back as the copy read it but no fingerprint compares (KeptRemoved::comparable()): for a post in the
	 * trash, when it was last modified (F21-2), which any write or trash changes, and the recorded statuses of
	 * comments added while a pull had brought it back, which Undo recorded when it trashed it again (Daniel,
	 * 2026-12-08). Copies from before 2.1.0 have none.
	 */
	public const LOCAL_FIELD = '_kept_local';

	/**
	 * Whether this adapter keeps its deleted resources at all. A wrapper answers for the adapter it wraps.
	 */
	public function keeps_removed(): bool;

	/**
	 * Whether the resource at this local key is deleted but kept on this site (in the trash).
	 * False when it is in use, gone for good, or not this adapter's.
	 *
	 * @param string $local_key Local key.
	 */
	public function kept_removed( string $local_key ): bool;

	/**
	 * Payload of the resource at this local key as this site keeps it removed: its content and what keeps it
	 * removed as it is (for a post in the trash, its trash details). Null when it is not kept removed here.
	 * A write onto it keeps this as the recovery copy, so Undo puts it back exactly so (O20-1).
	 *
	 * @param string $local_key Local key.
	 * @return array<string, mixed>|null
	 */
	public function export_removed( string $local_key ): ?array;

	/**
	 * Fingerprint of what keeps the resource at this local key removed (for a post, its trash details), null
	 * when it is not kept removed here. Removing it again changes it; a write of another resource it refers
	 * to does not. A write onto it checks it is still as reviewed (R1-3).
	 *
	 * @param string $local_key Local key.
	 */
	public function removed_state( string $local_key ): ?string;

	/**
	 * Put the resource at this local key back as export_removed() read it: its content, then removed again
	 * with the same details. Idempotent per operation ID.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string               $local_key    Local key.
	 * @param array<string, mixed> $payload      What export_removed() read.
	 * @param string               $operation_id Operation ID.
	 */
	public function restore_removed( string $uuid, string $local_key, array $payload, string $operation_id ): void;

	/**
	 * Whether an earlier attempt of restore_removed() with this operation ID stopped part way and left the
	 * resource as only that attempt leaves it, so a retry finishes it. False when anything else, a person
	 * among them, changed it since.
	 *
	 * @param string               $local_key    Local key.
	 * @param array<string, mixed> $payload      What export_removed() read, the copy being put back.
	 * @param string               $operation_id Operation ID of the restore.
	 */
	public function resumes_restore( string $local_key, array $payload, string $operation_id ): bool;

	/**
	 * Record that StageBridge removed the resource at this local key to undo its own creation, as it is now.
	 *
	 * @param string $local_key Local key.
	 */
	public function mark_undone( string $local_key ): void;

	/**
	 * Record again, as it is now, a resource StageBridge removed to undo its own creation, once the same Undo
	 * removed what else it created: only while nobody removed it again since (R1-2).
	 *
	 * @param string $local_key Local key.
	 */
	public function refresh_undone( string $local_key ): void;

	/**
	 * Whether StageBridge removed the resource at this local key to undo its own creation and nothing changed
	 * it since: nobody deleted it here by hand, so writing it again is a plain create of the same resource (O20-2).
	 *
	 * @param string $local_key Local key.
	 */
	public function undone( string $local_key ): bool;
}
