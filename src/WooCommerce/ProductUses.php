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
use StageBridge\WordPress\References;
use StageBridge\WordPress\StagingValues;

defined( 'ABSPATH' ) || exit;

/**
 * Reads what a product or variation shows, straight from this site's database, so Undo can leave it with a
 * product that stays (KeptByUndo). Naming too much is harmless: only what the same pull or push created is
 * looked up in the answer.
 */
final class ProductUses {

	/** Products read together. */
	private const PAGE = 200;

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
		$images     = array();
		$terms      = array();
		$paths      = array();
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
				$text    = $row['content'] . "\n" . $row['excerpt'];
				$images += self::in_text( $text );
				$paths  += self::paths_in_text( $text );
			}
			// A product may have hundreds of variations, so these are read in pages again.
			foreach ( array_chunk( array_keys( $here ), self::PAGE ) as $chunk ) {
				foreach ( self::rows( "SELECT meta_key AS name, meta_value AS value FROM %i WHERE post_id IN ( [ids] ) AND meta_key IN ( '_thumbnail_id', '_product_image_gallery', '_variation_description' )", array( $wpdb->postmeta ), $chunk ) as $row ) {
					if ( '_variation_description' === $row['name'] ) {
						$images += self::in_text( (string) $row['value'] );
						$paths  += self::paths_in_text( (string) $row['value'] );
					} else {
						$images += self::listed( $row['value'] );
					}
				}
				foreach ( self::rows( 'SELECT DISTINCT t.term_id AS id FROM %i r INNER JOIN %i t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id IN ( [ids] )', array( $wpdb->term_relationships, $wpdb->term_taxonomy ), $chunk ) as $row ) {
					$terms[ (int) $row['id'] ] = true;
				}
			}
		}
		$terms = self::with_parents( $terms );
		foreach ( array_chunk( array_keys( $terms ), self::PAGE ) as $page ) {
			// A category's own picture.
			foreach ( self::rows( "SELECT meta_value AS value FROM %i WHERE term_id IN ( [ids] ) AND meta_key = 'thumbnail_id'", array( $wpdb->termmeta ), $page ) as $row ) {
				$images += self::listed( $row['value'] );
			}
		}
		// A file at the top of the uploads folder stays, but its media item is not looked up: that would read the
		// whole Media Library. A picture there is found by its ID.
		$linked = array_values(
			array_filter(
				array_map( 'strval', array_keys( $paths ) ),
				static function ( string $path ): bool {
					return false !== strpos( $path, '/', 8 );
				}
			)
		);
		if ( array() !== $linked ) {
			try {
				$images += array_fill_keys( GeneratedFiles::attachments( $wpdb, $linked ), true );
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
	 * @param string   $sql    Query with %i for each table and [ids] for the IDs.
	 * @param string[] $tables Tables.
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

	/**
	 * IDs in a comma separated value.
	 *
	 * @param mixed $value Stored value.
	 * @return array<int, true>
	 */
	private static function listed( $value ): array {
		return is_scalar( $value ) ? array_fill_keys( array_filter( array_map( 'intval', explode( ',', (string) $value ) ) ), true ) : array();
	}

	/**
	 * Pictures a description names by ID: the editor's image class, blocks and the gallery shortcode.
	 *
	 * @param string $text Description.
	 * @return array<int, true>
	 */
	private static function in_text( string $text ): array {
		$ids = array();
		if ( preg_match_all( '/wp-image-([0-9]+)|"(?:id|mediaId)":([0-9]+)|\bids=["\']([0-9, ]+)["\']/', $text, $found, PREG_SET_ORDER ) ) {
			foreach ( $found as $match ) {
				$ids += self::listed( end( $match ) );
			}
		}
		return $ids;
	}

	/**
	 * Uploads a description links, by portable path.
	 *
	 * @param string $text Description.
	 * @return array<string, true>
	 */
	private static function paths_in_text( string $text ): array {
		$paths = array();
		if ( preg_match_all( '#/uploads/([^\s"\'<>()?\#\\\\,]+)#', $text, $found ) ) {
			foreach ( $found[1] as $path ) {
				$path = rawurldecode( $path );
				if ( 1 === preg_match( '//u', $path ) ) {
					$paths[ 'uploads/' . $path ] = true;
				}
			}
		}
		return $paths;
	}
}
