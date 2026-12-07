<?php
/**
 * Identity map contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Maps StageBridge UUIDs to local keys on one site.
 */
interface IdentityMap {

	/**
	 * UUID of a local resource, or null when it has none yet.
	 *
	 * @param string $type      Resource type.
	 * @param string $local_key Local key.
	 */
	public function uuid_for( string $type, string $local_key ): ?string;

	/**
	 * Local key of a UUID, or null when it is not on this site.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function local_key_for( string $uuid ): ?string;

	/**
	 * Record or replace the local key of a UUID.
	 *
	 * Refuses a second UUID for a type and local key that already have one:
	 * one local resource never gets two identities.
	 *
	 * @param string $uuid      Resource UUID.
	 * @param string $type      Resource type.
	 * @param string $local_key Local key.
	 * @throws \RuntimeException When the local resource already has another identity.
	 */
	public function map( string $uuid, string $type, string $local_key ): void;

	/**
	 * Forget the local key of a UUID, for example after a confirmed deletion.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function unmap( string $uuid ): void;
}
