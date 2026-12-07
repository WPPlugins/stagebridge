<?php
/**
 * A provisioning or removal problem that stops the job.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown for problems a retry cannot fix, such as a failed preflight or a
 * folder that no longer belongs to the pair. The job is marked failed with
 * the message, which is translated plain text meant for the person running it,
 * and the detail, which names what failed for whoever investigates.
 */
final class StagingFailure extends \RuntimeException implements \StageBridge\Kernel\Contracts\UserFacingFailure {

	/**
	 * Technical detail for administrators only, without row data or credentials.
	 *
	 * @var string
	 */
	private $detail;

	/**
	 * Constructor.
	 *
	 * @param string $message Translated plain text for the person running the job.
	 * @param string $detail  Technical detail without row data or credentials, empty for none.
	 */
	public function __construct( string $message, string $detail = '' ) {
		parent::__construct( $message );
		$this->detail = $detail;
	}

	/**
	 * Technical detail, empty for none.
	 */
	public function detail(): string {
		return $this->detail;
	}
}
