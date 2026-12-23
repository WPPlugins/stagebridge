<?php
/**
 * Fields a payload may say nothing about.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A resource type with fields its payloads did not always carry, such as the language of media: a
 * recovery copy from before says nothing about them, and a source that does not use them has none. A
 * payload with none reads the same as one of a resource that has no value, so the kernel says when they
 * are filled (Kernel\KeptLinks::prepare()). apply() always writes the payload exactly as it is given.
 */
interface FillsUnsaidFields extends ResourceAdapter {

	/**
	 * A payload with those fields as the resource holds them on this site, also one the site keeps
	 * removed (KeepsRemoved). Unchanged when the payload names them itself or the resource is not here.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Payload.
	 * @return array<string, mixed>
	 */
	public function fill_unsaid( string $local_key, array $payload ): array;
}
