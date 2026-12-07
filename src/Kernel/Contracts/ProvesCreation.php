<?php
/**
 * An adapter that can prove an object was created by one operation.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Only an object that carries the creation marker of this very operation may retire an older identity
 * mapping of its local key. A key that is merely mapped, or merely holds an object, proves nothing: after
 * a full restore a person's own page can sit on an id an old mapping still claims.
 */
interface ProvesCreation {

	/**
	 * Whether the object at a local key was created by an operation, by the marker written when it was made.
	 *
	 * @param string $local_key    Local key.
	 * @param string $operation_id Operation ID of the create.
	 */
	public function created_in_operation( string $local_key, string $operation_id ): bool;
}
