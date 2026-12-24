<?php
/**
 * A staging adapter whose resources a rollback restores last.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\RestoredLast;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the RestoredLast marker of a staging adapter, such as which
 * plugins are switched on, when it runs inside the staging scope.
 */
final class ScopedRestoredLastAdapter extends ScopedAdapter implements RestoredLast, \StageBridge\Kernel\Contracts\HeldWithPackage, \StageBridge\Kernel\Contracts\NamesFilesInUse {

	/**
	 * What staging runs its theme or plugins from, read inside the scope.
	 *
	 * @return array<string, string>|null
	 */
	public function files_in_use(): ?array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\NamesFilesInUse ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner ): ?array {
				return $inner->files_in_use();
			}
		);
	}
}
