<?php
/**
 * What products on this site use: pictures, their files, terms and variations.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\Files\FileAdapter;
use StageBridge\Files\GeneratedFiles;
use StageBridge\Recovery\Packed\DatabaseUnavailable;
use StageBridge\WordPress\NamedPictures;
use StageBridge\WordPress\References;
use StageBridge\WordPress\StagingValues;

defined( 'ABSPATH' ) || exit;

/**
 * Reads what a product or variation shows, straight from this site's database, so Undo can leave it with a
 * product that stays (KeptByUndo). Pictures in a page builder's data or another plugin's fields count too
 * (NamedPictures). Naming too much is harmless: only what the same pull or push created is
 * looked up in the answer.
 */
final class ProductUses {

	/** Products read together. */
	private const PAGE = 200;

	/** Longest field read with the names of the fields. Longer ones, usually page builder data, are read a few at a time. */
	private const SHORT = 2000;

	/** Most bytes of longer fields read together, unless one alone is longer. */
	private const BYTES = 1000000;

	/**
	 * The ones that are here with their variations, and what they use: local keys by resource type, files by portable path.
	 *
	 * Reads the tables directly, so it works with WooCommerce switched off, keeps no texts in memory and never
	 * takes a failed read for a product that uses nothing.
	 *
	 * @param string[] $local_keys Product or variation IDs.
	 * @return array<string, list<string>>
	 * @throws DatabaseUnavailable When this site's catalog or Media Library cannot be read.
	 */
	public static function of( array $local_keys ): array {
		global $wpdb;
		$named      = new NamedPictures();
		$terms      = array();
		$products   = array();
		$variations = array();
		$ids        = array_values( array_filter( array_map( 'intval', $local_keys ) ) );
		foreach ( array_chunk( $ids, self::PAGE ) as $page ) {
			$here = array();
			$rows = self::rows( "SELECT ID AS id, post_type AS type, post_content AS content, post_excerpt AS excerpt FROM %i WHERE ID IN ( [ids] ) AND post_status NOT IN ( 'trash', 'auto-draft' )", array( $wpdb->posts ), $page );
			$stay = array_map( 'intval', array_column( $rows, 'id' ) );
			if ( array() !== $stay ) {
				$rows = array_merge( $rows, self::rows( "SELECT ID AS id, post_type AS type, post_content AS content, post_excerpt AS excerpt FROM %i WHERE post_type = 'product_variation' AND post_status NOT IN ( 'trash', 'auto-draft' ) AND post_parent IN ( [ids] )", array( $wpdb->posts ), $stay ) );
			}
			foreach ( $rows as $row ) {
				$here[ (int) $row['id'] ] = true;
				if ( 'product_variation' === $row['type'] ) {
					$variations[ (int) $row['id'] ] = true;
				} else {
					$products[ (int) $row['id'] ] = true;
				}
				$named->in_text( $row['content'] . "\n" . $row['excerpt'] );
			}
			// A product may have hundreds of variations, so these are read in pages again.
			foreach ( array_chunk( array_keys( $here ), self::PAGE ) as $chunk ) {
				self::fields( $named, $wpdb->postmeta, 'post_id', $chunk );
				foreach ( self::rows( 'SELECT DISTINCT t.term_id AS id FROM %i r INNER JOIN %i t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id IN ( [ids] )', array( $wpdb->term_relationships, $wpdb->term_taxonomy ), $chunk ) as $row ) {
					$terms[ (int) $row['id'] ] = true;
				}
			}
		}
		$terms = self::with_parents( $terms );
		foreach ( array_chunk( array_keys( $terms ), self::PAGE ) as $page ) {
			// A category's own pictures, and those in its description.
			foreach ( self::rows( "SELECT description AS content FROM %i WHERE term_id IN ( [ids] ) AND description <> ''", array( $wpdb->term_taxonomy ), $page ) as $row ) {
				$named->in_text( (string) $row['content'] );
			}
			self::fields( $named, $wpdb->termmeta, 'term_id', $page );
		}
		$images = $named->ids();
		$paths  = $named->paths();
		// A file at the top of the uploads folder stays, but its media item is not looked up: that would read the
		// whole Media Library. A picture there is found by its ID.
		$linked = array();
		foreach ( array_map( 'strval', array_keys( $paths ) ) as $path ) {
			if ( false !== strpos( $path, '/', 8 ) ) {
				$linked[ dirname( $path ) ][] = $path;
			}
		}
		// One folder at a time: each reads the sizes of every picture in it.
		foreach ( $linked as $in_folder ) {
			try {
				$images += array_fill_keys( GeneratedFiles::attachments( $wpdb, $in_folder ), true );
			} catch ( \RuntimeException $e ) {
				throw new DatabaseUnavailable( 'The Media Library could not be read.' );
			}
		}
		foreach ( array_chunk( array_keys( $images ), self::PAGE ) as $page ) {
			$files = array();
			$sizes = array();
			foreach ( self::rows( "SELECT post_id AS id, meta_key AS name, meta_value AS value FROM %i WHERE post_id IN ( [ids] ) AND meta_key IN ( '_wp_attached_file', '_wp_attachment_metadata' )", array( $wpdb->postmeta ), $page ) as $row ) {
				if ( '_wp_attached_file' === $row['name'] ) {
					$files[ (int) $row['id'] ] = (string) $row['value'];
				} else {
					$metadata                  = StagingValues::read( $row['value'] );
					$sizes[ (int) $row['id'] ] = is_array( $metadata ) ? $metadata : array();
				}
			}
			foreach ( array_filter( $files ) as $image => $file ) {
				foreach ( GeneratedFiles::media_paths( $file, $sizes[ $image ] ?? array() ) as $path ) {
					$paths[ 'uploads/' . $path ] = true;
				}
			}
		}
		return array(
			References::TYPE_ATTACHMENT    => array_map( 'strval', array_keys( $images ) ),
			References::TYPE_TERM          => array_map( 'strval', array_keys( $terms ) ),
			ProductAdapter::TYPE           => array_map( 'strval', array_keys( $products ) ),
			ProductAdapter::VARIATION_TYPE => array_map( 'strval', array_keys( $variations ) ),
			FileAdapter::TYPE              => array_map( 'strval', array_keys( $paths ) ),
		);
	}

	/**
	 * Reads every field of these posts or terms that can name a picture, whichever plugin stored it.
	 *
	 * @param NamedPictures $named  Collects what they name.
	 * @param string        $table  Meta table.
	 * @param string        $column Its column with the post or term.
	 * @param int[]         $ids    Posts or terms, at most one page and never none.
	 * @throws DatabaseUnavailable When they cannot be read.
	 */
	private static function fields( NamedPictures $named, string $table, string $column, array $ids ): void {
		$fields = array();
		$rows   = self::rows( 'SELECT meta_id AS id, %i AS owner, meta_key AS name, LENGTH( meta_value ) AS bytes, IF( LENGTH( meta_value ) > ' . self::SHORT . ", NULL, meta_value ) AS value FROM %i WHERE %i IN ( [ids] ) AND meta_value <> '' AND meta_key NOT IN ( " . NamedPictures::NOT_READ . ' )', array( $column, $table, $column ), $ids );
		// Advanced Custom Fields stores the key of a field's definition beside it, under its name with "_" in front.
		$described = array();
		foreach ( $rows as $row ) {
			if ( 0 === strpos( (string) $row['value'], 'field_' ) ) {
				$described[ $row['owner'] . ' ' . $row['name'] ] = true;
			}
		}
		$batch = array();
		$bytes = 0;
		foreach ( $rows as $row ) {
			$fields[ (int) $row['id'] ] = array( (string) $row['name'], isset( $described[ $row['owner'] . ' _' . $row['name'] ] ) );
			if ( null !== $row['value'] ) {
				$named->in_field( $fields[ (int) $row['id'] ][0], $row['value'], $fields[ (int) $row['id'] ][1] );
				continue;
			}
			if ( array() !== $batch && ( $bytes + (int) $row['bytes'] > self::BYTES || count( $batch ) >= self::PAGE ) ) {
				self::long_fields( $named, $table, $batch, $fields );
				$batch = array();
				$bytes = 0;
			}
			$batch[] = (int) $row['id'];
			$bytes  += (int) $row['bytes'];
		}
		if ( array() !== $batch ) {
			self::long_fields( $named, $table, $batch, $fields );
		}
	}

	/**
	 * Reads some longer fields.
	 *
	 * @param NamedPictures                         $named  Collects what they name.
	 * @param string                                $table  Meta table.
	 * @param int[]                                 $batch  Meta IDs, never none.
	 * @param array<int, array{0: string, 1: bool}> $fields Name of each field, and whether a fields plugin describes it.
	 * @throws DatabaseUnavailable When they cannot be read.
	 */
	private static function long_fields( NamedPictures $named, string $table, array $batch, array $fields ): void {
		foreach ( self::rows( 'SELECT meta_id AS id, meta_value AS value FROM %i WHERE meta_id IN ( [ids] )', array( $table ), $batch ) as $row ) {
			$named->in_field( $fields[ (int) $row['id'] ][0], (string) $row['value'], $fields[ (int) $row['id'] ][1] );
		}
	}

	/**
	 * These terms with the parents of each.
	 *
	 * @param array<int, true> $terms Term IDs.
	 * @return array<int, true>
	 * @throws DatabaseUnavailable When they cannot be read.
	 */
	private static function with_parents( array $terms ): array {
		global $wpdb;
		$level = array_keys( $terms );
		while ( array() !== $level ) {
			$above = array();
			foreach ( array_chunk( $level, self::PAGE ) as $page ) {
				foreach ( self::rows( 'SELECT DISTINCT parent AS id FROM %i WHERE term_id IN ( [ids] ) AND parent > 0', array( $wpdb->term_taxonomy ), $page ) as $row ) {
					$above[ (int) $row['id'] ] = true;
				}
			}
			$above  = array_diff_key( $above, $terms );
			$terms += $above;
			$level  = array_keys( $above );
		}
		return $terms;
	}

	/**
	 * Rows of one bounded query.
	 *
	 * @param string   $sql    Query with %i for each table or column and [ids] for the IDs.
	 * @param string[] $tables Tables and columns, in the order of the query.
	 * @param int[]    $ids    IDs, at most one page and never none.
	 * @return list<array<string, string|null>>
	 * @throws DatabaseUnavailable When the read fails.
	 */
	private static function rows( string $sql, array $tables, array $ids ): array {
		global $wpdb;
		$sql  = str_replace( '[ids]', implode( ', ', array_fill( 0, count( $ids ), '%d' ) ), $sql );
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $tables, $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed queries of this class, identifiers and IDs prepared here.
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			throw new DatabaseUnavailable( 'The products could not be read.' );
		}
		return $rows;
	}
}
