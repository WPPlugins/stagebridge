<?php
/**
 * What happened to each row of a finished pull or push.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Jobs\Resolution;
use StageBridge\Kernel\Recovery\CheckpointEntry;

defined( 'ABSPATH' ) || exit;

/**
 * Collects a job's items into the rows its review showed (a plugin with its files, an image with its size
 * files, a folder of generated files) and says for each row how it ended. Every row ends in exactly one list,
 * so the numbers add up to what the person saw (cwaj.org, 2026-12: 64 ticked, "42 pulled, 13 left, 22 failed").
 *
 * It keeps only a few short values for each row, never an item's content.
 */
final class ResultRows {

	/**
	 * Copied to the destination, removed from it or brought back.
	 */
	public const COPIED = 'copied';

	/**
	 * Tried and failed.
	 */
	public const FAILED = 'failed';

	/**
	 * Ticked, but left as it was when the job came to it.
	 */
	public const LEFT = 'left';

	/**
	 * Not ticked in the review.
	 */
	public const UNTICKED = 'unticked';

	/**
	 * Changed on both sites and still without a choice.
	 */
	public const WAITING = 'waiting';

	/**
	 * A choice that keeps the destination as it is.
	 */
	public const KEPT = 'kept';

	/**
	 * Ticked, but the destination already held it and nothing was written: not a change.
	 */
	public const SAME = 'same';

	/**
	 * Every outcome, in the order the screen lists them.
	 */
	public const OUTCOMES = array( self::FAILED, self::LEFT, self::WAITING, self::UNTICKED, self::KEPT, self::SAME, self::COPIED );

	/**
	 * Rows by key.
	 *
	 * @var array<string, array{names: array<string, string>, error: string, done: bool, wrote: bool, late: bool, deferred: bool, conflict: string, resolution: string, own: bool}>
	 */
	private $rows = array();

	/**
	 * Failures of items that have no row of their own, by the key of the row they belong to.
	 *
	 * @var array<string, string>
	 */
	private $parts = array();

	/**
	 * Rows with an item of another row's kind that was left because something changed after the review.
	 *
	 * @var array<string, true>
	 */
	private $late_parts = array();

	/**
	 * Rows that are one item with another row when that one is listed: owner key by row key.
	 *
	 * @var array<string, string>
	 */
	private $followers = array();

	/**
	 * Add an item to its row.
	 *
	 * @param string                $key   Row key.
	 * @param JobItem               $item  Item.
	 * @param array<string, string> $names What the screen needs to name the row, used from the first item only.
	 */
	public function add( string $key, JobItem $item, array $names ): void {
		$deferred = ! empty( $item->plan['deferred'] );
		if ( ! isset( $this->rows[ $key ] ) ) {
			$this->rows[ $key ] = array(
				'names'      => $names,
				'error'      => '',
				'done'       => false,
				'wrote'      => false,
				'late'       => false,
				'deferred'   => true,
				'conflict'   => $item->conflict_type,
				'resolution' => (string) $item->plan_string( 'resolution' ),
				'own'        => ! empty( $item->plan['self_changed'] ),
			);
		}
		$row             = &$this->rows[ $key ];
		$row['error']    = '' !== $row['error'] ? $row['error'] : self::error( $item );
		$row['done']     = $row['done'] || ItemStatus::COMMITTED === $item->status;
		$row['wrote']    = $row['wrote'] || ( ItemStatus::COMMITTED === $item->status && ! self::already_same( $item ) );
		$row['late']     = $row['late'] || self::late( $item );
		$row['deferred'] = $row['deferred'] && $deferred;
	}

	/**
	 * Note an item listed on another row, such as a size file of an image: only what went wrong with it matters.
	 *
	 * @param string  $key  Key of the row it belongs to.
	 * @param JobItem $item Item.
	 */
	public function part( string $key, JobItem $item ): void {
		$error = self::error( $item );
		if ( '' !== $error && ! isset( $this->parts[ $key ] ) ) {
			$this->parts[ $key ] = $error;
		}
		if ( self::late( $item ) ) {
			$this->late_parts[ $key ] = true;
		}
	}

	/**
	 * Say that a row goes with another one: it is listed only when that one is not, or when it failed.
	 *
	 * @param string $key   Row key.
	 * @param string $owner Key of the row it goes with.
	 */
	public function follow( string $key, string $owner ): void {
		$this->followers[ $key ] = $owner;
	}

	/**
	 * The rows by outcome: how many there are and the first ones by name.
	 *
	 * @param int $approved How many changes the person approved, or a negative number when the job did not record it.
	 * @param int $limit    Most names in one list.
	 * @return array<string, array{count: int, rows: list<array<string, string>>}>
	 */
	public function lists( int $approved, int $limit ): array {
		$lists = array_fill_keys(
			self::OUTCOMES,
			array(
				'count' => 0,
				'rows'  => array(),
			)
		);
		foreach ( $this->rows as $key => $row ) {
			if ( isset( $this->parts[ $key ] ) && '' === $row['error'] ) {
				$row['error'] = $this->parts[ $key ];
			}
			$row['late'] = $row['late'] || isset( $this->late_parts[ $key ] );
			if ( isset( $this->followers[ $key ], $this->rows[ $this->followers[ $key ] ] ) && '' === $row['error'] ) {
				continue;
			}
			$outcome = self::outcome( $row );
			if ( '' === $outcome ) {
				continue;
			}
			++$lists[ $outcome ]['count'];
			if ( count( $lists[ $outcome ]['rows'] ) < $limit ) {
				$lists[ $outcome ]['rows'][] = $row['names'] + array(
					'error' => $row['error'],
					// Whether something changed after the review: all of the row was left, or only a part of it.
					'late'  => $row['late'] ? ( $row['done'] ? 'part' : 'all' ) : '',
				);
			}
		}
		if ( $approved >= 0 ) {
			// An approved change the run then left alone, such as a deletion found only on the destination, has no row
			// any more: it still counts as left as it was, so the result accounts for every approved change.
			$missing                       = $approved - $lists[ self::COPIED ]['count'] - $lists[ self::FAILED ]['count'] - $lists[ self::LEFT ]['count'] - $lists[ self::SAME ]['count'];
			$lists[ self::LEFT ]['count'] += max( 0, $missing );
		}
		return $lists;
	}

	/**
	 * How a row ended, or empty when it is not one a person decides about.
	 *
	 * @param array{names: array<string, string>, error: string, done: bool, wrote: bool, late: bool, deferred: bool, conflict: string, resolution: string, own: bool} $row Row.
	 */
	private static function outcome( array $row ): string {
		if ( '' !== $row['error'] ) {
			return self::FAILED;
		}
		$takes = in_array( $row['resolution'], array( Resolution::KEEP_SOURCE, Resolution::CONFIRM_DELETION ), true );
		if ( $row['late'] && ( $takes || '' === $row['resolution'] ) ) {
			// A row that was copied only in part is not done: it needs another check.
			return self::LEFT;
		}
		if ( '' !== $row['conflict'] ) {
			if ( $row['done'] ) {
				return $takes ? ( $row['wrote'] ? self::COPIED : self::SAME ) : self::KEPT;
			}
			if ( in_array( $row['resolution'], array( Resolution::KEEP_DESTINATION, Resolution::PRESERVE_DESTINATION ), true ) ) {
				// Decided, also when there was nothing to record, as with two snippets of one name.
				return self::KEPT;
			}
			return $takes ? self::LEFT : self::WAITING;
		}
		if ( $row['deferred'] ) {
			// What a plugin changed by itself and nobody ticked is not a change a person left (docs/internal-changes.md).
			return $row['own'] ? '' : self::UNTICKED;
		}
		if ( ! $row['done'] ) {
			return self::LEFT;
		}
		return $row['wrote'] ? self::COPIED : self::SAME;
	}

	/**
	 * Whether the destination already held the item as reviewed, so StageBridge wrote nothing (CheckpointEntry::of()).
	 *
	 * @param JobItem $item Item.
	 */
	private static function already_same( JobItem $item ): bool {
		return ! empty( $item->result[ CheckpointEntry::ALREADY_SAME ] ) && ! is_string( $item->result['recovery_ref'] ?? null );
	}

	/**
	 * Whether the run left an item because something changed after the review (Executor, PackageChanges).
	 *
	 * @param JobItem $item Item.
	 */
	public static function late( JobItem $item ): bool {
		return ! empty( $item->conflict_data['late'] ) || ! empty( $item->plan['late'] );
	}

	/**
	 * Error code of a failed item, or empty.
	 *
	 * @param JobItem $item Item.
	 */
	private static function error( JobItem $item ): string {
		if ( '' !== $item->error ) {
			return $item->error;
		}
		return ItemStatus::FAILED === $item->status ? 'unexpected_error' : '';
	}
}
