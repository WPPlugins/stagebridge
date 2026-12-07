<?php
/**
 * One preflight check.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Preflight;

defined( 'ABSPATH' ) || exit;

/**
 * The outcome of one check, with a plain text message for the review screen.
 */
final class Check {

	public const PASS    = 'pass';
	public const WARN    = 'warn';
	public const FAIL    = 'fail';
	public const PENDING = 'pending';

	/**
	 * Check ID, for example "disk_space".
	 *
	 * @var string
	 */
	public $id;

	/**
	 * One of the status constants.
	 *
	 * @var string
	 */
	public $status;

	/**
	 * Translated, plain text message.
	 *
	 * @var string
	 */
	public $message;

	/**
	 * Constructor.
	 *
	 * @param string $id      Check ID.
	 * @param string $status  Status.
	 * @param string $message Translated, plain text message.
	 */
	public function __construct( string $id, string $status, string $message ) {
		$this->id      = $id;
		$this->status  = $status;
		$this->message = wp_strip_all_tags( $message );
	}

	/**
	 * Array form for storage and REST responses.
	 *
	 * @return array{id: string, status: string, message: string}
	 */
	public function to_array(): array {
		return array(
			'id'      => $this->id,
			'status'  => $this->status,
			'message' => $this->message,
		);
	}
}
