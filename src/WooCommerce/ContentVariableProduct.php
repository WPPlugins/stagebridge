<?php
/**
 * WooCommerce's variable-product CRUD with existing inventory left strictly local.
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
final class ContentVariableProduct extends \WC_Product_Variable {
	/** Catalog edits may not manufacture stock changes during save(). */
	public function validate_props(): void {
		if ( ! $this->get_id() ) {
			parent::validate_props();
		}
	}
	/** Parent price synchronization must never persist a calculated stock status. */
	public function discard_inventory_changes(): void {
		unset( $this->changes['stock_status'], $this->changes['stock_quantity'], $this->changes['manage_stock'], $this->changes['backorders'] );
	}
}
