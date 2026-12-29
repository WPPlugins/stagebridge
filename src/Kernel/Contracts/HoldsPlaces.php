<?php
/**
 * Resources that hold places only one of them can have at a time.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose payload names places of the site, such as where a theme shows a menu.
 * Giving a place to one resource takes it from another, which then reads as changed though nobody touched it.
 * The kernel uses this contract to tell such a change from a person's (HeldPlaces).
 *
 * A place is any string that names it the same way on both sites.
 */
interface HoldsPlaces extends ResourceAdapter {

	/**
	 * The payload field that holds the places.
	 */
	public function places_field(): string;

	/**
	 * Places a payload asks for on this site.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @return list<string>
	 */
	public function places_in( array $payload ): array;

	/**
	 * Local key of what holds each of these places here now, '' when nothing that still exists does.
	 *
	 * What an operation made itself, in an attempt that stopped before its end, is no holder to that operation.
	 *
	 * @param string[] $places       Places.
	 * @param string   $operation_id Operation that asks because it is about to write, '' for none.
	 * @return array<string, string>
	 */
	public function place_holders( array $places, string $operation_id = '' ): array;

	/**
	 * A payload as export() gives it, holding these places as well.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @param string[]             $places  Places.
	 * @return array<string, mixed>
	 */
	public function with_places( array $payload, array $places ): array;

	/**
	 * A payload without these places.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @param string[]             $places  Places.
	 * @return array<string, mixed>
	 */
	public function without_places( array $payload, array $places ): array;

	/**
	 * Give each place to the resource at its local key. A place that something holds by now stays as it is.
	 *
	 * @param array<string, string> $places Places to local keys.
	 */
	public function give_places( array $places ): void;
}
