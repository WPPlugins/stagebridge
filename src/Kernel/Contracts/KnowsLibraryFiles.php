<?php
/**
 * Which records of the media library name a file.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for the adapter of the media library: a file in the uploads folder is never removed while a picture that
 * stays on the site still uses it (PictureFiles).
 */
interface KnowsLibraryFiles {

	/**
	 * Every record that names one of these files: as its attached file, a size, its original or what the picture editor
	 * keeps to restore it. What StageBridge itself put in the trash is left out, what a person put there is not: it can
	 * come back.
	 *
	 * @param string[] $paths Portable paths under uploads/.
	 * @param bool     $trashed Whether a record a person put in the trash counts.
	 * @return array<string, list<string>> Local keys by path, only for paths a record names.
	 * @throws \RuntimeException When the media library cannot be read.
	 */
	public function library_files( array $paths, bool $trashed = true ): array;

	/**
	 * Portable path of a record's attached file, '' when it has none in the uploads folder.
	 *
	 * @param string $local_key Local key.
	 */
	public function main_file( string $local_key ): string;
}
