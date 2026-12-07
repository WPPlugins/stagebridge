<?php
/**
 * Result of a provisioning preflight.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Preflight;

use StageBridge\Staging\Database\DatabaseChoice;

defined( 'ABSPATH' ) || exit;

/**
 * Every check in the order it ran. The preflight passes when nothing failed.
 */
final class PreflightReport {

	/**
	 * Checks by ID.
	 *
	 * @var array<string, Check>
	 */
	private $checks = array();

	/**
	 * The database the staging site will use, when the preflight chose it.
	 *
	 * @var DatabaseChoice|null
	 */
	private $database = null;

	/**
	 * Record which database the staging site will use.
	 *
	 * @param DatabaseChoice $choice Choice.
	 */
	public function set_database( DatabaseChoice $choice ): void {
		$this->database = $choice;
	}

	/**
	 * The database the staging site will use, or null when not recorded.
	 */
	public function database(): ?DatabaseChoice {
		return $this->database;
	}

	/**
	 * Add or replace a check.
	 *
	 * @param string $id      Check ID.
	 * @param string $status  Status.
	 * @param string $message Translated message.
	 */
	public function add( string $id, string $status, string $message ): void {
		$this->checks[ $id ] = new Check( $id, $status, $message );
	}

	/**
	 * Whether no check failed.
	 */
	public function passed(): bool {
		return array() === $this->failures();
	}

	/**
	 * Every check.
	 *
	 * @return list<Check>
	 */
	public function checks(): array {
		return array_values( $this->checks );
	}

	/**
	 * Failed checks.
	 *
	 * @return list<Check>
	 */
	public function failures(): array {
		return array_values(
			array_filter(
				$this->checks,
				static function ( Check $check ): bool {
					return Check::FAIL === $check->status;
				}
			)
		);
	}

	/**
	 * One check, or null when it did not run.
	 *
	 * @param string $id Check ID.
	 */
	public function get( string $id ): ?Check {
		return $this->checks[ $id ] ?? null;
	}

	/**
	 * Array form for the job metrics and REST responses.
	 *
	 * Holds no credentials: the database choice carries a name, a table prefix and a note only.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$data = array(
			'passed' => $this->passed(),
			'checks' => array_map(
				static function ( Check $check ): array {
					return $check->to_array();
				},
				$this->checks()
			),
		);
		if ( null !== $this->database ) {
			$data['database'] = $this->database->to_array();
		}
		return $data;
	}

	/**
	 * Report from its array form.
	 *
	 * @param array<string, mixed> $data Array form.
	 */
	public static function from_array( array $data ): self {
		$report = new self();
		foreach ( (array) ( $data['checks'] ?? array() ) as $check ) {
			if ( is_array( $check ) && isset( $check['id'], $check['status'], $check['message'] ) ) {
				$report->add( (string) $check['id'], (string) $check['status'], (string) $check['message'] );
			}
		}
		return $report;
	}
}
