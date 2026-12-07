<?php
/**
 * What a module's adapters carry, for staging's change signal.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a Module whose adapters carry content the core post, term and
 * option adapters leave alone, such as WooCommerce products and global
 * attributes, or SEO and layout fields of portable posts. On a staging site
 * the change signal (Staging\ChangeSignal) asks these declarations, so live
 * Home notices a person's change to that content without a full check.
 *
 * Every method is a declaration: it must be cheap, must not read settings or
 * content beyond the plugin's activation state, and is asked only after a
 * person changed something on staging. A false positive only costs live one
 * more check; a false negative leaves live Home showing an old result until
 * a person presses Check again.
 */
interface CarriesContent {

	/**
	 * Post types whose posts this module's adapters carry. A person saving,
	 * trashing, restoring or deleting one of them moves the signal.
	 *
	 * @return list<string>
	 */
	public function carried_post_types(): array;

	/**
	 * Whether this module's adapters carry terms of a taxonomy. A person
	 * creating, editing or deleting one moves the signal.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public function carries_taxonomy( string $taxonomy ): bool;

	/**
	 * Whether this module's adapters carry a metadata key of portable posts
	 * (posts the post adapter carries) or of posts of this module's own
	 * carried_post_types(). A person adding, changing or removing it moves the
	 * signal. Values a plugin computes by itself should answer false.
	 *
	 * @param string $key Post meta key.
	 */
	public function carries_post_meta( string $key ): bool;

	/**
	 * Actions that mean a person changed something this module carries that
	 * post, term, metadata and option hooks do not show, such as a plugin's
	 * own definitions table or a catalog editor save. Firing one on a
	 * person's request moves the signal.
	 *
	 * @return list<string>
	 */
	public function change_actions(): array;
}
