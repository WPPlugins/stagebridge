<?php
/**
 * Identities of an incoming package for one request.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Kernel\Contracts\IdentityMap;

defined( 'ABSPATH' ) || exit;

/**
 * Nothing is stored: the package is read only and lives for one request.
 */
final class IncomingIdentities implements IdentityMap {

	/**
	 * Keys by UUID.
	 *
	 * @var array<string, array{string, string}>
	 */
	private $keys = array();

	/**
	 * UUID of a local key.
	 *
	 * @param string $type      Type.
	 * @param string $local_key Local key.
	 */
	public function uuid_for( string $type, string $local_key ): ?string {
		foreach ( $this->keys as $uuid => $entry ) {
			if ( array( $type, $local_key ) === $entry ) {
				return (string) $uuid;
			}
		}
		return null;
	}

	/**
	 * Local key of a UUID.
	 *
	 * @param string $uuid UUID.
	 */
	public function local_key_for( string $uuid ): ?string {
		return $this->keys[ $uuid ][1] ?? null;
	}

	/**
	 * Remember a mapping for this request.
	 *
	 * @param string $uuid      UUID.
	 * @param string $type      Type.
	 * @param string $local_key Local key.
	 */
	public function map( string $uuid, string $type, string $local_key ): void {
		$this->keys[ $uuid ] = array( $type, $local_key );
	}

	/**
	 * Forget a mapping.
	 *
	 * @param string $uuid UUID.
	 */
	public function unmap( string $uuid ): void {
		unset( $this->keys[ $uuid ] );
	}
}
