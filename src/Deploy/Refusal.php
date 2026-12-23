<?php
/**
 * A request StageBridge refuses, with a message for the person.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

defined( 'ABSPATH' ) || exit;

/**
 * Carries a translated message and the HTTP status the REST routes answer with:
 * 400 for invalid input, 403 when the current user may not do this, 404 for
 * something that does not exist, 409 when the job or pair is not in a state
 * that allows the request and 503 when a brief database problem stopped it
 * and the same request can be tried again.
 */
final class Refusal extends \RuntimeException {

	public const INVALID   = 400;
	public const FORBIDDEN = 403;
	public const NOT_FOUND = 404;
	public const CONFLICT  = 409;
	public const RETRY     = 503;

	/**
	 * HTTP status.
	 *
	 * @var int
	 */
	private $status;

	/**
	 * Constructor.
	 *
	 * @param string $message   Translated message.
	 * @param int    $status    One of the status constants.
	 * @param bool   $unchanged Whether it was refused before anything was changed.
	 */
	public function __construct( string $message, int $status, bool $unchanged = false ) {
		parent::__construct( $message );
		$this->status    = $status;
		$this->unchanged = $unchanged;
	}

	/**
	 * HTTP status.
	 */
	public function status(): int {
		return $this->status;
	}

	/**
	 * Whether the refused request changed nothing (set by the code that refused it).
	 *
	 * @var bool
	 */
	private $unchanged = false;

	/**
	 * Selection version after the refused change, when it ran under change_selection().
	 *
	 * @var int|null
	 */
	private $selection = null;

	/** Whether the refused request changed nothing. */
	public function unchanged(): bool {
		return $this->unchanged;
	}

	/**
	 * The same refusal, carrying the selection version a review page should now show.
	 *
	 * @param int $selection Selection version.
	 */
	public function with_selection( int $selection ): self {
		$refusal            = new self( $this->getMessage(), $this->status, $this->unchanged );
		$refusal->selection = $selection;
		return $refusal;
	}

	/** The selection version after the refused change, or null. */
	public function selection(): ?int {
		return $this->selection;
	}

	/**
	 * Whether the refused review is out of date, so the page should offer Check again.
	 *
	 * @var bool
	 */
	private $check_again = false;

	/**
	 * The same refusal, for a review that is out of date: the page offers Check again at once.
	 */
	public function needing_check(): self {
		$refusal              = new self( $this->getMessage(), $this->status, $this->unchanged );
		$refusal->selection   = $this->selection;
		$refusal->check_again = true;
		return $refusal;
	}

	/** Whether the review needs a new check. */
	public function check_again(): bool {
		return $this->check_again;
	}
}
