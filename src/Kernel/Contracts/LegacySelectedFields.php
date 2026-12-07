<?php
/**
 * Selected field checkpoints recorded in an older export form.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose export form changed, so that the selected field
 * fingerprints older releases recorded for deployments (the checkpoint and
 * the deployed target) can still be matched when they are undone.
 */
interface LegacySelectedFields {

	/**
	 * The resource as older releases exported it.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, mixed>
	 */
	public function legacy_export( string $local_key ): array;

	/**
	 * A payload of an older release in today's export form.
	 *
	 * @param array<string, mixed> $payload Payload, such as an older recovery copy.
	 * @return array<string, mixed>
	 */
	public function current_form( array $payload ): array;
}
