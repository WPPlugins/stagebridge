<?php
/**
 * Module contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

use StageBridge\Container;

defined( 'ABSPATH' ) || exit;

/**
 * A module adds capabilities to StageBridge without changing the kernel.
 *
 * Community and Pro modules both use this contract. Register modules on the
 * `stagebridge_register_modules` action.
 */
interface Module {

	/**
	 * Unique module ID: lowercase letters, digits, single hyphens or underscores.
	 */
	public function get_id(): string;

	/**
	 * Module contract version this module was written against, for example "1.0".
	 */
	public function get_contract_version(): string;

	/**
	 * Register the module's services. Called once after registration closes.
	 *
	 * Keep this cheap: add factories to the container, do not do work here.
	 *
	 * @param Container $container Shared container.
	 */
	public function register( Container $container ): void;
}
