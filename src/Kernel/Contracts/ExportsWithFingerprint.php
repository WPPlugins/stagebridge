<?php
/**
 * Adapters that read a resource's payload and fingerprint in one read.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose fingerprint is the fingerprint of its
 * exported payload. The executor's check before a write then uses the very
 * payload it copies or keeps as the recovery copy, instead of building the
 * same payload twice. The check after the write still reads fingerprint().
 */
interface ExportsWithFingerprint {

	/**
	 * Whether export_with_fingerprint() can be used, for adapters that wrap another.
	 */
	public function exports_with_fingerprint(): bool;

	/**
	 * The payload export() returns and the fingerprint fingerprint() returns,
	 * from one read, or null when the resource is not here.
	 *
	 * @param string $local_key Local key.
	 * @return array{payload: array<string, mixed>, fingerprint: string}|null
	 */
	public function export_with_fingerprint( string $local_key ): ?array;
}
