<?php
/**
 * How a module adapter is used for the staging site of a same host pair.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Staging\StagingScope;
use StageBridge\WordPress\AdapterRuntimeClient;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter built for a staging database scope that cannot run the plugin's
 * own save code. It wraps itself: reads run inside the scope, writes go to
 * the staging site's own WordPress through the shared adapter runtime.
 *
 * PairSites asks only adapters that are registered in the exclusive adapter
 * registry, so this never lets another plugin replace a Community adapter's
 * write path. The returned adapter must keep the same resource type.
 * Staging\RuntimeSelectedAdapter is the shared base for such wrappers.
 */
interface CreatesScopedAdapter {

	/**
	 * Wrap this adapter for the staging scope.
	 *
	 * Must not load plugin PHP or read resources here.
	 *
	 * @param StagingScope         $scope   Staging database scope for reads.
	 * @param AdapterRuntimeClient $runtime Staging runtime, bound to this adapter's type.
	 */
	public function for_scope( StagingScope $scope, AdapterRuntimeClient $runtime ): ResourceAdapter;
}
