<?php
/**
 * One site's view of a resource.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Resources;

defined( 'ABSPATH' ) || exit;

/**
 * Where a resource is on one site and what it looks like now.
 */
final class SideState {

	/**
	 * Local key.
	 *
	 * @var string
	 */
	private $local_key;

	/**
	 * Resource fingerprint.
	 *
	 * @var string
	 */
	private $fingerprint;

	/**
	 * Constructor.
	 *
	 * @param string $local_key   Local key.
	 * @param string $fingerprint Resource fingerprint.
	 */
	public function __construct( string $local_key, string $fingerprint ) {
		$this->local_key   = $local_key;
		$this->fingerprint = $fingerprint;
	}

	/**
	 * Local key.
	 */
	public function local_key(): string {
		return $this->local_key;
	}

	/**
	 * Resource fingerprint.
	 */
	public function fingerprint(): string {
		return $this->fingerprint;
	}
}
