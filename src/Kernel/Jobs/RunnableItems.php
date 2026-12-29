<?php
/**
 * The runnable items of one job, in run order, for one request.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Jobs;

use StageBridge\Kernel\Contracts\CountsAtEnd;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\PagesRunnableItems;

defined( 'ABSPATH' ) || exit;

/**
 * Hands the runner the next applying or pending item, the one with the
 * lowest run order, as one query per item did before.
 *
 * A store that pages (PagesRunnableItems) is read PAGE items at a time from
 * the position of the last item handed out, and every item is read again
 * just before it is handed out, so an item another request finished, or
 * whose status changed, is skipped and never run twice. Before reporting
 * that nothing is left, it looks once more from the start of the job, so a
 * job is only ever finished when no item before the position is runnable either.
 */
final class RunnableItems {

	/**
	 * Items read per query.
	 */
	public const PAGE = 50;

	/**
	 * Job store.
	 *
	 * @var JobStore
	 */
	private $jobs;

	/**
	 * Job ID.
	 *
	 * @var int
	 */
	private $job_id;

	/**
	 * Items read and not handed out yet.
	 *
	 * @var list<JobItem>
	 */
	private $page = array();

	/**
	 * Run order position of the last item read.
	 *
	 * @var array{0: int, 1: int}
	 */
	private $after = array( 0, 0 );

	/**
	 * The item handed out last. Its run may have given it a later place in the run order.
	 *
	 * @var JobItem|null
	 */
	private $handed = null;

	/**
	 * Constructor.
	 *
	 * @param JobStore $jobs   Job store.
	 * @param int      $job_id Job ID.
	 */
	public function __construct( JobStore $jobs, int $job_id ) {
		$this->jobs   = $jobs;
		$this->job_id = $job_id;
	}

	/**
	 * The next runnable item, or null when the job has none left.
	 */
	public function next(): ?JobItem {
		$jobs = $this->jobs;
		if ( ! $jobs instanceof PagesRunnableItems ) {
			$next = $jobs->items( $this->job_id, ItemStatus::RUNNABLE, 1 );
			return $next[0] ?? null;
		}
		$this->take_moved();
		$restarted = false;
		while ( true ) {
			if ( array() === $this->page ) {
				$this->page = $jobs->runnable_after( $this->job_id, $this->after[0], $this->after[1], self::PAGE );
				if ( array() === $this->page ) {
					if ( $restarted || array( 0, 0 ) === $this->after ) {
						return null;
					}
					// Nothing after the position: look once from the start before saying the job is done.
					$restarted   = true;
					$this->after = array( 0, 0 );
					continue;
				}
			}
			$read        = array_shift( $this->page );
			$this->after = array( $read->seq, $read->id );
			$item        = $jobs->reload_item( $read );
			if ( null !== $item && in_array( $item->status, ItemStatus::RUNNABLE, true ) ) {
				$this->handed = $item;
				return $item;
			}
		}
	}

	/**
	 * Put the item handed out last among the items read, when it now runs later than some of them (SettingTargets::wait(),
	 * TakenAddress::park()). It would only be found after everything else, removals included. Its own place among later
	 * items is found by the next page.
	 */
	private function take_moved(): void {
		$moved        = $this->handed;
		$this->handed = null;
		if ( null === $moved || array() === $this->page || ! in_array( $moved->status, ItemStatus::RUNNABLE, true ) || array( $moved->seq, $moved->id ) <= $this->after ) {
			return;
		}
		foreach ( $this->page as $index => $item ) {
			if ( array( $moved->seq, $moved->id ) < array( $item->seq, $item->id ) ) {
				array_splice( $this->page, $index, 0, array( $moved ) );
				return;
			}
		}
	}

	/**
	 * What a job without a next item ends with, or null when it can't end yet: an item still waits to run, or the
	 * database did not say. The next request then goes on.
	 *
	 * @param JobStore $jobs   Job store.
	 * @param int      $job_id Job ID.
	 * @return array{items: array<string, int>, unapplied: int}|null Items by status, and the changes not applied.
	 * @phpstan-impure
	 */
	public static function at_end( JobStore $jobs, int $job_id ): ?array {
		if ( $jobs instanceof CountsAtEnd ) {
			return $jobs->counts_at_end( $job_id );
		}
		return array(
			'items'     => $jobs->count_items( $job_id ),
			'unapplied' => $jobs->count_unapplied( $job_id ),
		);
	}
}
