<?php
/**
 * What is stored of a post at one moment.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\Answered;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the database itself, never a cache, and with one question, so all of it is from one moment: the row of the
 * post, its fields and what it is filed in. The database sends hashes, so a large design stays where it is.
 */
final class StoredPost {

	/** Columns of the row that are short. Its text and its filtered text are hashed apart. */
	private const COLUMNS = array( 'post_author', 'post_date', 'post_date_gmt', 'post_title', 'post_excerpt', 'post_status', 'comment_status', 'ping_status', 'post_password', 'post_name', 'to_ping', 'pinged', 'post_modified', 'post_modified_gmt', 'post_parent', 'guid', 'menu_order', 'post_type', 'post_mime_type', 'comment_count' );

	/**
	 * Marks of everything stored of a post, equal only while nobody wrote any of it.
	 *
	 * @param int $id Post ID.
	 * @return list<array<string, string|null>>
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function marks( int $id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- What is stored now is the question.
			$wpdb->prepare(
				"SELECT 'post' AS part, ID AS id, MD5( post_content ) AS a, MD5( post_content_filtered ) AS b, MD5( CONCAT_WS( 0x1f, `" . implode( '`, `', self::COLUMNS ) . "` ) ) AS c FROM %i WHERE ID = %d UNION ALL SELECT 'field', meta_id, MD5( meta_key ), MD5( meta_value ), NULL FROM %i WHERE post_id = %d UNION ALL SELECT 'term', term_taxonomy_id, NULL, NULL, NULL FROM %i WHERE object_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only names of columns are added.
				$wpdb->posts,
				$id,
				$wpdb->postmeta,
				$id,
				$wpdb->term_relationships,
				$id
			),
			ARRAY_A
		);
		Answered::check( $wpdb );
		$rows = array_values( (array) $rows );
		// The database gives them in no order of its own.
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return array( $a['part'], (int) $a['id'] ) <=> array( $b['part'], (int) $b['id'] );
			}
		);
		return $rows;
	}
}
