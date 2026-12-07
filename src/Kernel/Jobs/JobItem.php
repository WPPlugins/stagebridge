<?php
/**
 * A planned resource operation.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * One row of the job_items table.
 *
 * The plan array holds what was reviewed: local keys, the baseline, source
 * and destination fingerprints, the reason and any merge fields. The executor
 * refuses to act when live state no longer matches it.
 */
final class JobItem {

	/**
	 * Row ID, 0 until stored.
	 *
	 * @var int
	 */
	public $id = 0;

	/**
	 * Job ID.
	 *
	 * @var int
	 */
	public $job_id;

	/**
	 * Immutable operation ID, derived from the job's operation ID and the resource UUID.
	 *
	 * @var string
	 */
	public $operation_id;

	/**
	 * Resource UUID.
	 *
	 * @var string
	 */
	public $uuid;

	/**
	 * Resource type.
	 *
	 * @var string
	 */
	public $type;

	/**
	 * One of the Action constants.
	 *
	 * @var string
	 */
	public $action;

	/**
	 * One of the ItemStatus constants.
	 *
	 * @var string
	 */
	public $status;

	/**
	 * Execution order.
	 *
	 * @var int
	 */
	public $seq;

	/**
	 * Reviewed plan.
	 *
	 * @var array<string, mixed>
	 */
	public $plan;

	/**
	 * Outcome, for example the destination local key and recovery reference.
	 *
	 * @var array<string, mixed>
	 */
	public $result = array();

	/**
	 * One of the ConflictType constants, or empty.
	 *
	 * @var string
	 */
	public $conflict_type = '';

	/**
	 * Conflict details.
	 *
	 * @var array<string, mixed>
	 */
	public $conflict_data = array();

	/**
	 * Error code when the item failed.
	 *
	 * @var string
	 */
	public $error = '';

	/**
	 * Number of times execution started.
	 *
	 * @var int
	 */
	public $attempts = 0;

	/**
	 * Reference to a staged payload, used by later transports.
	 *
	 * @var string
	 */
	public $payload_ref = '';

	/**
	 * Constructor.
	 *
	 * @param int                  $job_id       Job ID.
	 * @param string               $operation_id Operation ID.
	 * @param string               $uuid         Resource UUID.
	 * @param string               $type         Resource type.
	 * @param string               $action       Action.
	 * @param string               $status       Status.
	 * @param int                  $seq          Order.
	 * @param array<string, mixed> $plan         Reviewed plan.
	 */
	public function __construct( int $job_id, string $operation_id, string $uuid, string $type, string $action, string $status, int $seq, array $plan ) {
		$this->job_id       = $job_id;
		$this->operation_id = $operation_id;
		$this->uuid         = $uuid;
		$this->type         = $type;
		$this->action       = $action;
		$this->status       = $status;
		$this->seq          = $seq;
		$this->plan         = $plan;
	}

	/**
	 * A string value from the plan.
	 *
	 * @param string $key Plan key.
	 */
	public function plan_string( string $key ): ?string {
		$value = $this->plan[ $key ] ?? null;
		return is_string( $value ) ? $value : null;
	}
}
