<?php
/**
 * Refused incoming package.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * An incoming package or one of its chunks was refused. The message is shown to the person.
 */
final class IncomingRefused extends \RuntimeException {

	public const UNKNOWN        = 'unknown';
	public const BUSY           = 'busy';
	public const SEALED         = 'sealed';
	public const NOT_SAME_HOST  = 'not_same_host';
	public const NOT_INSTALLED  = 'not_installed';
	public const NOT_FOLDER     = 'not_folder';
	public const NOT_NEWER      = 'not_newer';
	public const WRONG_VERSION  = 'wrong_version';
	public const CONFLICT       = 'conflict';
	public const OUTSIDE        = 'outside';
	public const OUT_OF_ORDER   = 'out_of_order';
	public const TOO_LARGE      = 'too_large';
	public const TOO_MANY_FILES = 'too_many_files';
	public const INCOMPLETE     = 'incomplete';
	public const NO_MAIN_FILE   = 'no_main_file';
	public const DAMAGED        = 'damaged';

	/**
	 * Reason code.
	 *
	 * @var string
	 */
	private $reason;

	/**
	 * Constructor.
	 *
	 * @param string $reason  Reason code.
	 * @param string $message Message for the person.
	 */
	public function __construct( string $reason, string $message ) {
		parent::__construct( $message );
		$this->reason = $reason;
	}

	/**
	 * Reason code.
	 */
	public function reason(): string {
		return $this->reason;
	}
}
