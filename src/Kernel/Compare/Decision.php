<?php
/**
 * Result of comparing one resource.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Compare;

defined( 'ABSPATH' ) || exit;

/**
 * Action, reason and conflict details for one resource.
 */
final class Decision {

	/**
	 * One of the Action constants.
	 *
	 * @var string
	 */
	private $action;

	/**
	 * One of the Reason constants.
	 *
	 * @var string
	 */
	private $reason;

	/**
	 * One of the ConflictType constants, or empty.
	 *
	 * @var string
	 */
	private $conflict_type;

	/**
	 * Fields changed differently on both sites.
	 *
	 * @var list<string>
	 */
	private $conflicting_fields;

	/**
	 * Source fields a merge copies to the destination.
	 *
	 * @var list<string>
	 */
	private $merge_fields;

	/**
	 * Constructor.
	 *
	 * @param string   $action             Action.
	 * @param string   $reason             Reason.
	 * @param string   $conflict_type      Conflict type, or empty.
	 * @param string[] $conflicting_fields Conflicting fields.
	 * @param string[] $merge_fields       Fields to merge.
	 */
	private function __construct( string $action, string $reason, string $conflict_type = '', array $conflicting_fields = array(), array $merge_fields = array() ) {
		$this->action             = $action;
		$this->reason             = $reason;
		$this->conflict_type      = $conflict_type;
		$this->conflicting_fields = array_values( $conflicting_fields );
		$this->merge_fields       = array_values( $merge_fields );
	}

	/**
	 * A non conflicting action.
	 *
	 * @param string $action Action.
	 * @param string $reason Reason.
	 */
	public static function act( string $action, string $reason ): self {
		return new self( $action, $reason );
	}

	/**
	 * A merge of the given source fields.
	 *
	 * @param string[] $fields Fields to merge.
	 */
	public static function merge( array $fields ): self {
		return new self( Action::MERGE, Reason::MERGED, '', array(), $fields );
	}

	/**
	 * A conflict.
	 *
	 * @param string   $type   Conflict type.
	 * @param string[] $fields Conflicting fields.
	 */
	public static function conflict( string $type, array $fields = array() ): self {
		return new self( Action::CONFLICT, Reason::CONFLICT, $type, $fields );
	}

	/**
	 * Action.
	 */
	public function action(): string {
		return $this->action;
	}

	/**
	 * Reason.
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Conflict type, or empty.
	 */
	public function conflict_type(): string {
		return $this->conflict_type;
	}

	/**
	 * Whether a person must decide.
	 */
	public function is_conflict(): bool {
		return Action::CONFLICT === $this->action;
	}

	/**
	 * Fields changed differently on both sites.
	 *
	 * @return list<string>
	 */
	public function conflicting_fields(): array {
		return $this->conflicting_fields;
	}

	/**
	 * Source fields a merge copies to the destination.
	 *
	 * @return list<string>
	 */
	public function merge_fields(): array {
		return $this->merge_fields;
	}
}
