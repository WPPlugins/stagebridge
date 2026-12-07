<?php
/** Internal separation of consumer interruption from damaged pack bytes.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

defined( 'ABSPATH' ) || exit;

/** Unwrapped at the public reader boundary without marking healthy data damaged. */
final class ReadFailure extends \RuntimeException {
	/** Original consuming request failure.
	 *
	 * @var \RuntimeException
	 */
	private $cause;

	/**
	 * Keep the original control failure separate from integrity validation.
	 *
	 * @param \RuntimeException $cause Consuming request or sink failure.
	 */
	public function __construct( \RuntimeException $cause ) {
		parent::__construct( $cause->getMessage(), 0, $cause );
		$this->cause = $cause;
	}

	/** Restore the caller's original failure and its public handling. */
	public function cause(): \RuntimeException {
		return $this->cause;
	}
}
