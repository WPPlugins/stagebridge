<?php
/**
 * Scoped attribute reads with writes in staging's own WooCommerce.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\Kernel\Contracts\CreationData;
use StageBridge\Kernel\Contracts\ReviewLabels;
use StageBridge\Staging\RuntimeSelectedAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * Definitions and their terms are read in the staging database scope and
 * written by staging's own WordPress and WooCommerce through the shared
 * adapter runtime, so WooCommerce's caches and taxonomy registration stay
 * correct there. Removal is refused before any runtime call.
 */
final class ScopedAttributeAdapter extends RuntimeSelectedAdapter implements CreationData, ReviewLabels {
	/** Dormant data in staging's tables. */
	public function has_creation_data(): bool {
		$inner = $this->adapter;
		return $inner instanceof CreationData && $this->scope->run(
			static function () use ( $inner ): bool {
				return $inner->has_creation_data();
			}
		);
	}

	/** Removal is unavailable in this version.
	 *
	 * @param string $local_key Key.
	 * @param string $operation_id Operation.
	 * @throws CatalogFailure Always.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		$this->adapter->remove( $local_key, $operation_id );
	}
}
