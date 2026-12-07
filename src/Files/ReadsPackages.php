<?php
/**
 * What the review reads about plugin and theme folders.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by the file adapter of a site and by the read only view of an incoming package.
 */
interface ReadsPackages {

	/**
	 * Ownership manifest of a plugin or theme: files, name and version.
	 *
	 * @param string $package Package, for example "plugins/akismet".
	 * @return array{package: string, kind: string, name: string, version: string, files: array<string, string>}
	 */
	public function package_manifest( string $package ): array;

	/**
	 * Name and version of a plugin or theme, read from its header.
	 *
	 * @param string $package Package.
	 * @return array{name: string, version: string}
	 */
	public function package_header( string $package ): array;

	/**
	 * Whether the package is on the site.
	 *
	 * @param string $package Package.
	 */
	public function has_package( string $package ): bool;

	/**
	 * Excluded paths found by the last scan, keyed by reason.
	 *
	 * @return array<string, list<string>>
	 */
	public function excluded(): array;
}
