<?php
/**
 * An identity map that never records anything.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\IdentityMap;

defined( 'ABSPATH' ) || exit;

/**
 * Lets an adapter read a resource without giving an identity to what it refers to.
 *
 * Reading a page exports its references, and a target without an identity would get one on the way
 * (References::uuid()). Here it is not kept: the reference then differs from every baseline, which
 * is right, because no baseline can hold a target that never had an identity.
 */
final class ReadOnlyIdentities implements IdentityMap {

	/**
	 * Identities to read.
	 *
	 * @var IdentityMap
	 */
	private $identities;

	/**
	 * Constructor.
	 *
	 * @param IdentityMap $identities Identities to read.
	 */
	public function __construct( IdentityMap $identities ) {
		$this->identities = $identities;
	}

	/**
	 * UUID of a local resource, or null when it has none.
	 *
	 * @param string $type      Resource type.
	 * @param string $local_key Local key.
	 */
	public function uuid_for( string $type, string $local_key ): ?string {
		return $this->identities->uuid_for( $type, $local_key );
	}

	/**
	 * Local key of a UUID, or null when it is not on this site.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function local_key_for( string $uuid ): ?string {
		return $this->identities->local_key_for( $uuid );
	}

	/**
	 * Records nothing.
	 *
	 * @param string $uuid      Resource UUID.
	 * @param string $type      Resource type.
	 * @param string $local_key Local key.
	 */
	public function map( string $uuid, string $type, string $local_key ): void {
		unset( $uuid, $type, $local_key );
	}

	/**
	 * Forgets nothing.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function unmap( string $uuid ): void {
		unset( $uuid );
	}
}
