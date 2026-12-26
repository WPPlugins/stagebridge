<?php
/**
 * Which records of the media library name a file.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\WordPress\RemovedPosts;

defined( 'ABSPATH' ) || exit;

/**
 * Asked before a file in the uploads folder is removed, so it is wider than GeneratedFiles::attachments(): every other
 * file a record names counts too, and what the picture editor keeps for "Restore original image". One name too many only
 * keeps a file.
 *
 * It first reads only the names of the attached files, a page at a time, and compares them here. Then it reads the
 * metadata of the few records that can name one of the files, in small groups. So a library of any size takes little
 * memory, and one without month folders is not compared with every file by the database.
 */
final class LibraryFiles {

	/**
	 * Names of attached files read in one query.
	 */
	private const NAMES = 5000;

	/**
	 * Records whose metadata is read in one query.
	 */
	private const RECORDS = 200;

	/**
	 * Every attachment that names each uploads path, without those StageBridge itself put in the trash.
	 *
	 * @param \wpdb    $db      Database of the side the paths are on.
	 * @param string[] $paths   Portable paths under uploads/.
	 * @param string   $base    Uploads folder of that side, for attachments that hold a full path.
	 * @param bool     $trashed Whether an attachment a person put in the trash counts.
	 * @return array<string, list<int>> Attachment IDs per portable path that belongs to one.
	 * @throws \RuntimeException When the media library cannot be read.
	 */
	public static function owners( \wpdb $db, array $paths, string $base, bool $trashed = true ): array {
		$base    = rtrim( $base, '/' ) . '/';
		$wanted  = array();
		$folders = array();
		$stems   = array();
		$top     = array();
		foreach ( $paths as $path ) {
			if ( 0 !== strpos( $path, 'uploads/' ) ) {
				continue;
			}
			$name               = substr( $path, 8 );
			$folder             = dirname( $name );
			$wanted[ $path ]    = true;
			$folders[ $folder ] = true;
			if ( '.' === $folder ) {
				$top[]                                      = strtolower( $name );
				$stems[ strtolower( self::stem( $name ) ) ] = true;
			}
		}
		$found = array();
		if ( array() === $wanted ) {
			return $found;
		}
		sort( $top, SORT_STRING );
		$group = array();
		$after = 0;
		do {
			$rows = self::names( $db, $after, array() === $top ? array_map( 'strval', array_keys( $folders ) ) : array(), $base, $trashed );
			foreach ( $rows as $row ) {
				$after = (int) $row['meta_id'];
				$file  = (string) $row['file'];
				if ( 0 === strpos( $file, $base ) ) {
					$file = substr( $file, strlen( $base ) );
				}
				$folder = dirname( $file );
				if ( ! isset( $folders[ $folder ] ) || ( '.' === $folder && empty( $row['edited'] ) && ! self::alike( strtolower( $file ), $stems, $top ) ) ) {
					continue;
				}
				$id = (int) $row['id'];
				if ( count( $group ) >= self::RECORDS || ( isset( $group[ $id ] ) && $file !== $group[ $id ] ) ) {
					self::look( $db, $group, $wanted, $found );
					$group = array();
				}
				$group[ $id ] = $file;
			}
			$full = count( $rows ) >= self::NAMES;
		} while ( $full );
		if ( array() !== $group ) {
			self::look( $db, $group, $wanted, $found );
		}
		return array_map( 'array_keys', $found );
	}

	/**
	 * The next page of attached files.
	 *
	 * @param \wpdb    $db      Database.
	 * @param int      $after   Meta ID to go on after.
	 * @param string[] $folders Folders to look in, empty for the whole library.
	 * @param string   $base    Uploads folder with a slash at its end.
	 * @param bool     $trashed Whether an attachment a person put in the trash counts.
	 * @return list<array<string, string|null>> Meta ID, ID, file and whether the picture editor changed it.
	 * @throws \RuntimeException When the media library cannot be read.
	 */
	private static function names( \wpdb $db, int $after, array $folders, string $base, bool $trashed ): array {
		$args  = array( $db->postmeta, $db->posts, $db->postmeta, $db->postmeta, RemovedPosts::META, $after );
		$where = '';
		if ( array() !== $folders && count( $folders ) <= 50 ) {
			$where = ' AND ( a.meta_value LIKE %s' . str_repeat( ' OR a.meta_value LIKE %s', count( $folders ) ) . ' )';
			foreach ( array_merge( array( $base ), $folders ) as $folder ) {
				$args[] = $db->esc_like( rtrim( $folder, '/' ) . '/' ) . '%';
			}
		}
		$args[] = $trashed ? 1 : 0;
		$args[] = self::NAMES;
		// STRAIGHT_JOIN: in the order of the meta IDs from an index. Else the database sorts the whole library for each page.
		$sql = "SELECT STRAIGHT_JOIN a.meta_id, p.ID AS id, a.meta_value AS file, b.meta_id AS edited FROM %i a INNER JOIN %i p ON p.ID = a.post_id AND p.post_type = 'attachment' LEFT JOIN %i b ON b.post_id = p.ID AND b.meta_key = '_wp_attachment_backup_sizes' LEFT JOIN %i r ON r.post_id = p.ID AND r.meta_key = %s WHERE a.meta_key = '_wp_attached_file' AND a.meta_id > %d" . $where . " AND ( p.post_status <> 'trash' OR ( r.meta_id IS NULL AND 1 = %d ) ) ORDER BY a.meta_id LIMIT %d";
		return self::read( $db, $sql, $args );
	}

	/**
	 * Whether an attached file at the top of the uploads folder, or one of its sizes, can be one of the files asked about.
	 *
	 * @param string              $file  Attached file in small letters.
	 * @param array<string, bool> $stems What the attached files of the files asked about begin with.
	 * @param string[]            $top   Files asked about there, sorted, in small letters.
	 */
	private static function alike( string $file, array $stems, array $top ): bool {
		for ( $length = strlen( $file ); $length >= 0; --$length ) {
			if ( isset( $stems[ substr( $file, 0, $length ) ] ) ) {
				return true;
			}
		}
		// A size with a name of its own begins like its picture: the first file asked about that is not before it.
		$start = explode( '.', $file, 2 )[0];
		$low   = 0;
		$high  = count( $top );
		while ( $low < $high ) {
			$middle = intdiv( $low + $high, 2 );
			if ( strcmp( $top[ $middle ], $start ) < 0 ) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}
		return isset( $top[ $low ] ) && 0 === strncmp( $top[ $low ], $start, strlen( $start ) );
	}

	/**
	 * Read the metadata of some attachments and note which of the files each one names.
	 *
	 * @param \wpdb                           $db     Database.
	 * @param non-empty-array<int, string>    $group  Attached file by attachment ID.
	 * @param array<string, bool>             $wanted Portable paths asked about.
	 * @param array<string, array<int, bool>> $found  Attachment IDs per portable path, added to.
	 * @throws \RuntimeException When the media library cannot be read.
	 */
	private static function look( \wpdb $db, array $group, array $wanted, array &$found ): void {
		$names = array();
		foreach ( $group as $id => $file ) {
			$names[ $id ] = array( $file );
		}
		$sql  = "SELECT post_id AS id, meta_value AS value FROM %i WHERE meta_key IN ( '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ) AND post_id IN ( " . implode( ', ', array_fill( 0, count( $group ), '%d' ) ) . ' )';
		$rows = self::read( $db, $sql, array_merge( array( $db->postmeta ), array_keys( $group ) ) );
		foreach ( $rows as $row ) {
			$id    = (int) $row['id'];
			$value = is_serialized( $row['value'] ) ? unserialize( (string) $row['value'], array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- WordPress attachment metadata; objects are disabled.
			if ( is_array( $value ) ) {
				$names[ $id ] = array_merge( $names[ $id ], self::names_in( dirname( $group[ $id ] ), $value ) );
			}
		}
		foreach ( $names as $id => $files ) {
			foreach ( $files as $file ) {
				if ( isset( $wanted[ 'uploads/' . $file ] ) ) {
					$found[ 'uploads/' . $file ][ $id ] = true;
				}
			}
		}
	}

	/**
	 * Every text in an attachment's metadata, as a file beside its attached file. Most are no names: they match nothing.
	 *
	 * @param string       $folder Folder of the attached file.
	 * @param array<mixed> $value  Metadata.
	 * @return list<string>
	 */
	private static function names_in( string $folder, array $value ): array {
		$names = array();
		array_walk_recursive(
			$value,
			static function ( $text ) use ( &$names, $folder ): void {
				if ( is_string( $text ) && '' !== $text && strlen( $text ) < 1024 ) {
					$slash   = strrpos( $text, '/' );
					$name    = false === $slash ? $text : substr( $text, $slash + 1 );
					$names[] = '.' === $folder ? $name : $folder . '/' . $name;
				}
			}
		);
		return $names;
	}

	/**
	 * What the attached file and all its sizes begin with: the name without its extension and size.
	 *
	 * @param string $name File name.
	 */
	private static function stem( string $name ): string {
		$name = (string) preg_replace( '/\.[^.]*$/', '', $name );
		return (string) preg_replace( '/-(?:\d+x\d+|scaled|rotated|e\d{6,}|pdf|heic|heif|avif|webp|jpe?g|png|gif)(?:\D.*)?$/i', '', $name );
	}

	/**
	 * Rows of one query.
	 *
	 * @param \wpdb            $db   Database.
	 * @param string           $sql  Statement with placeholders.
	 * @param list<int|string> $args Its values.
	 * @return list<array<string, string|null>>
	 * @throws \RuntimeException When the database did not answer.
	 */
	private static function read( \wpdb $db, string $sql, array $args ): array {
		$rows = $db->get_results( $db->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Bounded lookup, identifiers and values prepared here.
		if ( '' !== (string) $db->last_error || ! is_array( $rows ) ) {
			throw new \RuntimeException( __( 'Could not check the source Media Library.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $rows;
	}
}
