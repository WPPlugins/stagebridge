<?php
/**
 * Planning that cannot get past one place.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by SyncKernel::plan() when three requests in a row started at the
 * same planning cursor position and none of them finished it: a request
 * died or was stopped (out of memory, the host's time limit, a fatal error)
 * before that step ended, so repeating it would loop forever.
 *
 * It says where: the resource type being planned and the cursor position.
 */
final class PlanningStalled extends \RuntimeException {

	/**
	 * Resource type being planned, '' when unknown.
	 *
	 * @var string
	 */
	private $type;

	/**
	 * Cursor position inside the type, as stored on the job.
	 *
	 * @var array<string, mixed>
	 */
	private $position;

	/**
	 * Constructor.
	 *
	 * @param string               $message  Developer message.
	 * @param string               $type     Resource type that was being planned.
	 * @param array<string, mixed> $position Cursor position inside the type (its page).
	 */
	public function __construct( string $message, string $type = '', array $position = array() ) {
		parent::__construct( $message );
		$this->type     = $type;
		$this->position = $position;
	}

	/**
	 * Resource type being planned, '' when unknown.
	 */
	public function type(): string {
		return $this->type;
	}

	/**
	 * Cursor position inside the type.
	 *
	 * @return array<string, mixed>
	 */
	public function position(): array {
		return $this->position;
	}
}
