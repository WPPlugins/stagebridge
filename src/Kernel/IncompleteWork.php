<?php
/**
 * Work that has to continue in a later request.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by an adapter that stopped a long operation, such as hashing or
 * copying a large file, because the request budget is spent.
 *
 * Nothing is wrong. The adapter has saved how far it got, and repeating the
 * same call in a later request continues from there. The kernel keeps a job
 * in planning, or an item applying, and reports the progress.
 */
final class IncompleteWork extends \RuntimeException {

	/**
	 * How far the work got, for example bytes done and total.
	 *
	 * @var array<string, int|string>
	 */
	private $progress;

	/**
	 * Constructor.
	 *
	 * @param string                    $stage    What was being done, for example "hashing" or "transfer".
	 * @param array<string, int|string> $progress How far it got.
	 */
	public function __construct( string $stage, array $progress = array() ) {
		parent::__construct( 'More work is needed: ' . $stage );
		$this->progress = array( 'stage' => $stage ) + $progress;
	}

	/**
	 * How far the work got.
	 *
	 * @return array<string, int|string>
	 */
	public function progress(): array {
		return $this->progress;
	}
}
