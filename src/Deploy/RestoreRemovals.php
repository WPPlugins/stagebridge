<?php
/**
 * Removals that a full restore caused.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * Decided for Daniel by Claude at his request, 2026-11-26, after a full backup restore on live
 * made a review offer 15 removals, ticked, on staging: live had lost those items because the
 * restore rolled it back, while staging still had them unchanged.
 *
 * A planned removal on the source site whose baseline was committed before that site's last full
 * restore started exists only because of the restore. It starts unticked with a note. It is never
 * applied automatically. A person can tick it, and then the normal confirmed deletion runs (recovery
 * copy, verification, tombstone).
 */
final class RestoreRemovals {

	/**
	 * Whether a planned item is a removal the source site's restore caused.
	 *
	 * Only a pending removal with no conflict and nothing already leaving it out counts. The
	 * restore must have started after the item's baseline was committed: a baseline committed
	 * later was made by a person's sync after the restore, so a removal since is theirs. A
	 * baseline whose job is unknown (time 0) predates the restore, the safe side.
	 *
	 * @param JobItem                  $item   Planned item.
	 * @param array<string,mixed>|null $marker Source site's last restore marker (RestoreMarker), or null.
	 * @param callable(int): int       $time   Seconds a job started, by ID, 0 when unknown.
	 */
	public static function caused( JobItem $item, ?array $marker, callable $time ): bool {
		$at = null === $marker ? 0 : (int) ( $marker['at'] ?? 0 );
		if ( $at < 1 || Action::DELETE !== $item->action || ItemStatus::PENDING !== $item->status || '' !== $item->conflict_type ) {
			return false;
		}
		if ( ! empty( $item->plan['deferred'] ) || ! empty( $item->plan['internal'] ) || ! empty( $item->plan['baseline_only'] ) || null !== $item->plan_string( 'source_fingerprint' ) ) {
			return false;
		}
		return $time( (int) ( $item->plan['baseline_job_id'] ?? 0 ) ) < $at;
	}

	/**
	 * What the item keeps of the restore, for its note.
	 *
	 * @param string              $site   Live or staging, the restored source.
	 * @param array<string,mixed> $marker Restore marker.
	 * @return array{site: string, at: int, label: string}
	 */
	public static function record( string $site, array $marker ): array {
		return array(
			'site'  => 'live' === $site ? 'live' : 'staging',
			'at'    => (int) ( $marker['at'] ?? 0 ),
			'label' => (string) ( $marker['label'] ?? '' ),
		);
	}

	/**
	 * The note a row shows, or an empty string when the restore did not cause its removal.
	 *
	 * While the row is unticked the note also says how to remove it. Once a person ticked it, only the first
	 * sentence stays: the row says what it is, not what to do.
	 *
	 * @param mixed $record The item's plan['restore_removed'].
	 * @param bool  $ticked Whether the person ticked the row.
	 */
	public static function note( $record, bool $ticked = false ): string {
		if ( ! is_array( $record ) ) {
			return '';
		}
		$live  = 'live' === ( $record['site'] ?? '' );
		$from  = $live ? __( 'live', 'stagebridge' ) : __( 'staging', 'stagebridge' );
		$to    = $live ? __( 'staging', 'stagebridge' ) : __( 'live', 'stagebridge' );
		$at    = (int) ( $record['at'] ?? 0 );
		$when  = $at > 0 ? (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $at ) : '';
		$label = (string) ( $record['label'] ?? '' );
		$what  = '' !== $label
			/* translators: 1: live or staging, 2: name of the backup, 3: date and time of the restore. */
			? sprintf( __( 'Removed on %1$s by the restore of "%2$s" on %3$s.', 'stagebridge' ), $from, $label, $when )
			/* translators: 1: live or staging, 2: date and time of the restore. */
			: sprintf( __( 'Removed on %1$s by a restore from a backup on %2$s.', 'stagebridge' ), $from, $when );
		if ( $ticked ) {
			return $what;
		}
		/* translators: %s: staging or live. */
		return $what . ' ' . sprintf( __( 'Tick to remove it from %s too.', 'stagebridge' ), $to );
	}
}
