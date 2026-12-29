<?php
/**
 * Staging sites contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * What a live site's staging sites are, for a screen that lists them (contract 1.6).
 *
 * Served from the container as `staging_sites`. Each staging site is its own pair: pairs share
 * nothing but the live site, and a removed pair's ID is never used again. Creating and removing
 * stay on Community's REST routes (POST /staging and POST /staging/{id}/remove), so there is one
 * path for each, with the same capability check, nonce, preflight and job runner. Nothing here
 * plans, approves, resolves or runs a job, and nothing here contacts a staging site.
 *
 * @phpstan-type OpenJob array{id: int, type: string, direction: string, status: string}
 * @phpstan-type Site array{id: int, uuid: string, name: string, label: string, url: string, topology: string, database: string, status: string, created_at: int, removing: bool, open_job: ?OpenJob}
 */
interface StagingSites {

	/**
	 * Most staging sites one live site may have, in free and Pro alike (Daniel, 2026-12-15).
	 */
	public const LIMIT = 5;

	/**
	 * Most characters of a staging site's name.
	 */
	public const NAME_LENGTH = 60;

	/**
	 * Staging sites of this live site, oldest first. Reads live's pairs table and open jobs only.
	 *
	 * @return list<array<string, mixed>> Each one as the Site type above.
	 */
	public function sites(): array;

	/**
	 * The name people see: the label, else the address without its scheme. Also answers for a removed
	 * staging site, from its removal, and with a general name when nothing is known.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function name( int $pair_id ): string;

	/**
	 * Rename one staging site on live. Plain text, at most NAME_LENGTH characters; an empty name goes back
	 * to the address. Checks manage_options and unfiltered_html itself.
	 *
	 * @param int    $pair_id Pair ID.
	 * @param string $label   New name.
	 * @throws \StageBridge\Deploy\Refusal FORBIDDEN without both capabilities, NOT_FOUND for an unknown staging site.
	 */
	public function rename( int $pair_id, string $label ): void;

	/**
	 * The job that makes live busy: one approved or running, or a site wide recovery job, or null.
	 *
	 * @return array<string, mixed>|null array{id: int, type: string, direction: string, status: string, pair_id: int, name: string}
	 */
	public function live_busy(): ?array;

	/**
	 * How many more staging sites may be made: LIMIT minus the staging sites and the ones being made.
	 */
	public function room(): int;

	/**
	 * Community's Remove button for this staging site, escaped, for a page that loads admin.js
	 * (the stagebridge_admin_screens filter). Reads no staging site. After a removal that stopped because
	 * the staging database cannot be reached, "Delete the files of this staging site" follows it.
	 *
	 * @param int    $pair_id    Pair ID.
	 * @param string $return_url Where the person lands after the removal, an address of this site's admin.
	 */
	public function remove_button( int $pair_id, string $return_url ): string;

	/**
	 * StageBridge Home showing this staging site.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function home_url( int $pair_id ): string;

	/**
	 * This staging site's Reconnect form on the Settings screen.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function reconnect_url( int $pair_id ): string;
}
