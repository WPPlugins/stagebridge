<?php
/**
 * A resource found by an adapter.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Resources;

defined( 'ABSPATH' ) || exit;

/**
 * Local key and fingerprint of one resource. Never carries the payload.
 */
final class DiscoveredResource {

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
	 * @throws \InvalidArgumentException When the local key is empty or too long.
	 */
	public function __construct( string $local_key, string $fingerprint ) {
		if ( '' === $local_key || strlen( $local_key ) > 191 ) {
			throw new \InvalidArgumentException( 'Local keys must be 1 to 191 bytes.' );
		}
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
