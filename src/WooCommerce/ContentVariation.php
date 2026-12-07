<?php
/**
 * WooCommerce's variation CRUD with existing inventory left strictly local.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded only after ProductAdapter admits the destination runtime.
 *
 * In pinned 11.2.1, validate_props() exclusively normalizes stock quantity,
 * status, backorders and low-stock thresholds. Calling it on a catalog-only
 * patch would create unapproved inventory writes, including resets of dormant
 * unmanaged stock. The inherited setters, data store, save hooks and lookup
 * lifecycle remain WooCommerce's. New products still validate their explicit
 * zero-stock defaults. This is not a stock replacement or checkout lock.
 */
final class ContentVariation extends \WC_Product_Variation {
	/** Catalog edits may not manufacture stock changes during save(). */
	public function validate_props(): void {
		if ( ! $this->get_id() ) {
			parent::validate_props();
		}
	}
	/** ProductAdapter synchronizes the affected parent before verification. */
	protected function maybe_defer_product_sync(): void {
	}
}
