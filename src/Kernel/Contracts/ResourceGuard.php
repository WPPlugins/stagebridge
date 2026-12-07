<?php
/**
 * Resource-specific safety requirements, checked again before writes.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/** An unsupported record must not become a partial write or deletion evidence. */
interface ResourceGuard {
	/**
	 * A translated refusal, or null. Reads only this site's resource.
	 * Removal checks also run on the source after it disappeared; the key
	 * may be empty when only the baseline identity remains.
	 *
	 * @param string $local_key Local key.
	 * @param bool   $deleting Whether this resource would be removed.
	 */
	public function resource_requirement( string $local_key, bool $deleting ): ?string;
}
