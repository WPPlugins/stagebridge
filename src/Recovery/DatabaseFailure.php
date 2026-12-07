<?php
/**
 * A restore step on the site's tables that failed.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Kernel\Contracts\UserFacingFailure;

defined( 'ABSPATH' ) || exit;

/**
 * Its message is a fixed translated sentence that may be shown to the
 * person (UserFacingFailure). The server's error, which can name the
 * database, stays in detail(), kept in detail_admin for administrators.
 */
final class DatabaseFailure extends \RuntimeException implements UserFacingFailure {

	/**
	 * Technical detail.
	 *
	 * @var string
	 */
	private $detail;

	/**
	 * Whether a smaller statement may pass.
	 *
	 * @var bool
	 */
	private $size_error = false;

	/**
	 * Constructor.
	 *
	 * @param string $message Translated sentence for the person.
	 * @param string $detail  The server's error, cleaned of row values, or empty.
	 * @param int    $server_code The server's error number, or 0.
	 * @param bool   $size_error  Whether the server refused the statement for its size.
	 */
	public function __construct( string $message, string $detail = '', int $server_code = 0, bool $size_error = false ) {
		parent::__construct( $message, $server_code );
		$this->size_error = $size_error;
		$this->detail     = $detail;
	}

	/**
	 * The server's error, or an empty string.
	 */
	public function detail(): string {
		return $this->detail;
	}

	/**
	 * Whether the server refused the statement for its size.
	 */
	public function size_error(): bool {
		return $this->size_error;
	}

	/**
	 * Whether the server refused a row for repeating a key (MySQL 1062).
	 */
	public function duplicate(): bool {
		return 1062 === $this->getCode();
	}

	/**
	 * The same failure with another technical detail.
	 *
	 * @param string $detail New detail.
	 */
	public function with_detail( string $detail ): self {
		return new self( $this->getMessage(), $detail, (int) $this->getCode(), $this->size_error );
	}
}
