<?php
/**
 * References an apply could not resolve yet.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the UUIDs a payload references that are not on this site yet,
 * grouped by the payload field that holds them.
 */
final class Unresolved {

	/**
	 * UUIDs per field.
	 *
	 * @var array<string, list<string>>
	 */
	private $refs = array();

	/**
	 * Record an unresolved UUID.
	 *
	 * @param string $field Payload field, for example "parent" or "terms:category".
	 * @param string $uuid  Referenced UUID.
	 */
	public function add( string $field, string $uuid ): void {
		if ( ! in_array( $uuid, $this->refs[ $field ] ?? array(), true ) ) {
			$this->refs[ $field ][] = $uuid;
		}
	}

	/**
	 * Keep text beside the UUIDs, which export() needs to read the resource as the payload.
	 *
	 * @param string   $field Field, no payload field of its own.
	 * @param string[] $lines Text.
	 */
	public function hold( string $field, array $lines ): void {
		$this->refs[ $field ] = array_values( $lines );
	}

	/**
	 * Everything recorded, sorted by field.
	 *
	 * @return array<string, list<string>>
	 */
	public function all(): array {
		$refs = $this->refs;
		ksort( $refs, SORT_STRING );
		return $refs;
	}
}
