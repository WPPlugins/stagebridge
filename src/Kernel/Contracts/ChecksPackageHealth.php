<?php
/**
 * Checks that a plugin or theme just installed on a destination runs there.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A destination that can say, in its own WordPress, whether an installed
 * plugin or theme has the expected version and runs without an error.
 */
interface ChecksPackageHealth {

	public const STATE_OK      = 'ok';
	public const STATE_ERROR   = 'error';
	public const STATE_UNKNOWN = 'unknown';

	/**
	 * Check one installed package. Never throws: a destination that cannot answer is unknown, never healthy.
	 *
	 * @param string     $kind             "plugin" or "theme".
	 * @param string     $slug             Folder name.
	 * @param string     $expected_version Header version the install should have left.
	 * @param float|null $until            microtime(true) by which the call should give up waiting.
	 * @return array{state: string, name: string, reason: string} State, the package's name when known, and the reason for an error or unknown state.
	 */
	public function check( string $kind, string $slug, string $expected_version, ?float $until = null ): array;
}
