<?php
/**
 * A person saved what StageBridge was about to write over.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Stops a write whose first change the database refused (UnchangedRow). What the person saved is still there.
 */
final class SavedMeanwhile extends \RuntimeException {

	/**
	 * Whether a part of the write was done before that.
	 *
	 * @var bool
	 */
	private $part;

	/**
	 * Constructor.
	 *
	 * @param bool $part Whether a part of the write was done before that.
	 */
	public function __construct( bool $part ) {
		parent::__construct( 'Someone saved this while StageBridge was about to write it.' );
		$this->part = $part;
	}

	/**
	 * Whether a part of the write was done before that.
	 */
	public function part_written(): bool {
		return $this->part;
	}
}
