<?php
/**
 * Same host copy of one plugin folder onto a staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Configure;

use StageBridge\Files\Filesystem;
use StageBridge\Files\UnsafePath;

defined( 'ABSPATH' ) || exit;

/**
 * Makes a plugin folder on staging the same as the one on live. Both sites
 * are on this server, so this is same host plugin sync. Files that differ are
 * replaced one at a time in one step each, files the live folder no longer has
 * are removed, symlinks are never followed, and every write is contained in
 * the staging folder by StagingWriter.
 */
final class PluginFolderCopy {

	/**
	 * Copy what differs.
	 *
	 * @param string        $source Plugin folder on live.
	 * @param string        $target Plugin folder on staging.
	 * @param StagingWriter $writer Contained writer for the staging folder.
	 * @param Filesystem    $fs     Filesystem for the staging folder.
	 * @return bool Whether a file changed.
	 * @throws UnsafePath When the folder on staging, or a file in it, is a symlink.
	 */
	public static function mirror( string $source, string $target, StagingWriter $writer, Filesystem $fs ): bool {
		$stat = $fs->stat( $source );
		if ( null === $stat || ! $stat->is_dir() ) {
			return false;
		}
		$existing = $fs->stat( $target );
		if ( null !== $existing && ( $existing->is_link() || ! $existing->is_dir() ) ) {
			throw new UnsafePath( 'A plugin folder on staging is not a plain folder.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$wanted  = self::files( $fs, $source );
		$changed = false;
		foreach ( $wanted as $relative => $size ) {
			$contents = $size > 0 ? $fs->read( $source . '/' . $relative, 0, $size ) : '';
			$file     = $target . '/' . $relative;
			$current  = $fs->stat( $file );
			if ( null !== $current && $current->is_file() && $current->size() === $size && $size <= StagingWriter::MAX_READ && $writer->read( $file ) === $contents ) {
				continue;
			}
			$writer->write( $file, $contents );
			$changed = true;
		}
		if ( null !== $existing ) {
			foreach ( array_keys( self::files( $fs, $target ) ) as $relative ) {
				if ( ! isset( $wanted[ $relative ] ) ) {
					$writer->delete( $target . '/' . $relative, $target );
					$changed = true;
				}
			}
		}
		return $changed;
	}

	/**
	 * Plain files under a folder, with their sizes. Symlinks are skipped and never followed.
	 *
	 * @param Filesystem $fs  Filesystem.
	 * @param string     $dir Absolute folder.
	 * @return array<string, int> Size keyed by path relative to the folder.
	 */
	public static function files( Filesystem $fs, string $dir ): array {
		$files   = array();
		$pending = array( '' );
		while ( array() !== $pending ) {
			$relative = (string) array_pop( $pending );
			foreach ( $fs->list_dir( '' === $relative ? $dir : $dir . '/' . $relative ) as $name ) {
				$path = '' === $relative ? $name : $relative . '/' . $name;
				$stat = $fs->stat( $dir . '/' . $path );
				if ( null === $stat || $stat->is_link() ) {
					continue;
				}
				if ( $stat->is_dir() ) {
					$pending[] = $path;
				} elseif ( $stat->is_file() && 0 !== strpos( $name, '.sb-' ) ) {
					$files[ $path ] = $stat->size();
				}
			}
		}
		ksort( $files );
		return $files;
	}
}
