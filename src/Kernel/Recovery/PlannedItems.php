<?php
/**
 * Items of an undo being planned, saved in groups.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Recovery;

use StageBridge\Kernel\Contracts\AddsItems;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * Holds planned items for a moment, so many are saved with one statement. Whoever reads the items of the undo while
 * it is planned calls save() first, and so does the planning before it keeps its place: what is read, and what the
 * place counts, is always in the database.
 */
final class PlannedItems {

	/** Items held at most. */
	private const HELD = 100;

	/** Seconds an item is held at most, so a request that dies loses little. */
	private const SECONDS = 2.0;

	/**
	 * Jobs.
	 *
	 * @var JobStore
	 */
	private $jobs;

	/**
	 * Items not saved yet.
	 *
	 * @var JobItem[]
	 */
	private $held = array();

	/**
	 * When the first of them was added.
	 *
	 * @var float
	 */
	private $since = 0.0;

	/**
	 * Constructor.
	 *
	 * @param JobStore $jobs Jobs.
	 */
	public function __construct( JobStore $jobs ) {
		$this->jobs = $jobs;
	}

	/**
	 * Add an item the undo does not have yet.
	 *
	 * @param JobItem $item Item without an ID.
	 * @return string Its status, or that of the stored item with the same operation ID when it was saved at once.
	 */
	public function add( JobItem $item ): string {
		if ( ! $this->jobs instanceof AddsItems ) {
			return $this->jobs->add_item( $item )->status;
		}
		if ( array() === $this->held ) {
			$this->since = microtime( true );
		}
		$this->held[] = $item;
		if ( count( $this->held ) >= self::HELD || microtime( true ) - $this->since >= self::SECONDS ) {
			$this->save();
		}
		return $item->status;
	}

	/**
	 * Save what is held.
	 */
	public function save(): void {
		if ( array() === $this->held || ! $this->jobs instanceof AddsItems ) {
			return;
		}
		$items      = $this->held;
		$this->held = array();
		$this->jobs->add_items( $items );
	}
}
