<?php
/**
 * The mark a full restore leaves on the site it restores.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Kernel\Jobs\Job;
use StageBridge\WordPress\StoredOption;

defined( 'ABSPATH' ) || exit;

/**
 * StageBridge's own tables are not part of a restore point, so after a full restore the
 * baselines of every pair of the site describe it as it was after the backup (Daniel,
 * 2026-11-17). The restore records this mark before it changes anything on the site. It is
 * a StageBridge option, so the restore keeps it through the database swap, and it is
 * never exported into a backup. Planning reads it and sets older baselines aside.
 */
final class RestoreMarker {

	/**
	 * Option holding the last restore's ID, time, backup name and parts, and the restores before it.
	 */
	public const OPTION = 'stagebridge_restored';

	/**
	 * Restores kept in the marker, the last one included, so a pair that checks only after
	 * several restores still sees the parts of each (Daniel, 2026-11-30).
	 */
	public const KEEP = 10;

	/**
	 * Record that this restore is about to change the site. Idempotent per restore.
	 *
	 * The marker keeps the restores before this one under "earlier", oldest first. A marker
	 * from before 2026-11-30 has no parts and no earlier restores.
	 *
	 * @param Job $job Full restore job.
	 */
	public static function record( Job $job ): void {
		// An older copy of the record, or "no record", would forget an earlier restore, and what that one took away would be
		// offered as a removal on the other site.
		StoredOption::read_again( self::OPTION );
		$marker = get_option( self::OPTION );
		if ( is_array( $marker ) && ( $marker['id'] ?? '' ) === $job->operation_id ) {
			return;
		}
		$earlier = is_array( $marker ) && isset( $marker['id'] ) ? self::restores( $marker ) : array();
		$earlier = array_slice( $earlier, -( self::KEEP - 1 ) );
		update_option(
			self::OPTION,
			array(
				'id'      => $job->operation_id,
				'at'      => time(),
				'label'   => (string) ( $job->scope['label'] ?? '' ),
				'parts'   => RestoredParts::of_job( $job ) ?? RestorePoints::PARTS,
				'earlier' => $earlier,
			),
			false
		);
	}

	/**
	 * Every restore a marker holds, oldest first, the last one at the end.
	 *
	 * Parts are null for a restore recorded before 2026-11-30: its job tells them.
	 *
	 * @param array<string,mixed> $marker Marker.
	 * @return list<array{id: string, at: int, label: string, parts: list<string>|null}>
	 */
	public static function restores( array $marker ): array {
		$restores = array();
		foreach ( array_merge( array_values( (array) ( $marker['earlier'] ?? array() ) ), array( $marker ) ) as $restore ) {
			if ( ! is_array( $restore ) || ! isset( $restore['id'] ) ) {
				continue;
			}
			$restores[] = array(
				'id'    => (string) $restore['id'],
				'at'    => (int) ( $restore['at'] ?? 0 ),
				'label' => (string) ( $restore['label'] ?? '' ),
				'parts' => RestoredParts::valid( $restore['parts'] ?? null ),
			);
		}
		return $restores;
	}
}
