<?php
/**
 * Resources of a content type nothing registers now.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose resources can belong to a plugin's content type or taxonomy. While that plugin
 * is off, WordPress does not know the type, so the adapter reads its entries as absent although they are all there. They
 * are left alone then: absence of that kind is never a deletion. When the plugin is back they are the same resources.
 */
interface KnowsUnregistered {

	/**
	 * The keys whose row is still in the database, of a type or taxonomy nothing registers now.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return list<string>
	 * @throws \RuntimeException When the database did not answer.
	 */
	public function unregistered( array $local_keys ): array;
}
