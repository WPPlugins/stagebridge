<?php
/**
 * Adapters that can tell rows of the same name apart by what people know them by.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter. When two review rows share a name, the
 * review asks once for an identifier people know, such as a product's SKU,
 * for those rows only, and shows it instead of the local ID.
 */
interface RowIdentifiers {

	/**
	 * Identifiers of these local keys, read together.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return array<string, string> Identifier by local key, only for keys that have one.
	 */
	public function row_identifiers( array $local_keys ): array;
}
