<?php
/**
 * Recovery material contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose payload does not hold the data itself, such as a file
 * whose payload is a path and a hash.
 *
 * Before the kernel overwrites or removes such a resource it asks the adapter
 * to keep a copy of the data and stores the returned reference with the
 * recovery copy. If preserve() throws, nothing is changed.
 */
interface PreservesRecoveryMaterial extends ResourceAdapter {

	/**
	 * Keep a verified copy of the current data and return a portable reference to it.
	 *
	 * Must be idempotent per operation ID and must throw when the copy cannot
	 * be made safely. May throw IncompleteWork for large resources.
	 *
	 * @param string $local_key    Local key.
	 * @param string $operation_id Item operation ID.
	 * @return array<string, int|string>
	 */
	public function preserve( string $local_key, string $operation_id ): array;
}
