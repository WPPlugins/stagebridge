<?php
/**
 * Fields of posts and terms that StageBridge does not know.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\Answered;
use StageBridge\Storage\RecoveryCopies;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the stored rows for KeepsUnknownFields. Straight from and to the table: get_post_meta() would
 * unserialize the values, and the hooks of a write would hand them to other plugins.
 */
final class UnknownFields {

	/**
	 * Fields of a post that WordPress keeps only for a while or only in the trash, or that Elementor makes again itself.
	 * Exact names, never the start of one: other plugins begin their own fields the same way (_menu_item_visibility).
	 */
	private const PASSING = array(
		'_edit_lock',
		'_wp_desired_post_slug',
		'_wp_trash_meta_status',
		'_wp_trash_meta_time',
		'_wp_trash_meta_comments_status',
		'_elementor_css',
		'_elementor_element_cache',
		'_elementor_page_assets',
		'_elementor_inline_svg',
	);

	/**
	 * Start of StageBridge's own fields.
	 */
	private const OWN_PREFIX = '_stagebridge';

	/**
	 * Most bytes and rows of one INSERT.
	 */
	private const BATCH_BYTES = 262144;
	private const BATCH_ROWS  = 100;

	/**
	 * The fields of a post or term.
	 *
	 * @param string   $type    Meta type, post or term.
	 * @param int      $id      Post or term ID.
	 * @param string[] $written Fields the adapter always sets itself on this kind of item, because they hold the number of
	 *                          something its payload names, or a file's place. Undo never puts the old ones back.
	 * @return list<array{0: string, 1: string|null}>
	 * @throws FieldsTooLarge When they are too large for a copy.
	 */
	public static function read( string $type, int $id, array $written ): array {
		global $wpdb;
		list( $table, $column ) = self::table( $type );
		$bytes                  = $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(LENGTH(meta_value)) FROM %i WHERE %i = %d', $table, $column, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Asked before the values are loaded.
		Answered::check( $wpdb );
		// Base64 in the copy is a third larger, and the copy holds the payload too.
		if ( (int) $bytes > intdiv( RecoveryCopies::json_limit(), 2 ) ) {
			throw new FieldsTooLarge( __( 'Its custom fields are too large to keep a copy of, so it was not removed. Remove it yourself on this site if you do not need them.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
		}
		$rows = array();
		foreach ( self::stored( $type, $id ) as $row ) {
			if ( 0 === strpos( $row['key'], self::OWN_PREFIX ) || in_array( $row['key'], $written, true ) || ( 'post' === $type && in_array( $row['key'], self::PASSING, true ) ) ) {
				continue;
			}
			$rows[] = array( base64_encode( $row['key'] ), null === $row['value'] ? null : base64_encode( $row['value'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Bytes that need not be UTF-8, in a JSON copy.
		}
		return $rows;
	}

	/**
	 * Remove what other plugins put in these fields while the post or term was made (KeepsUnknownFields::clear_unknown_fields()).
	 *
	 * @param string                                 $type      Meta type.
	 * @param int                                    $id        Post or term ID.
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 * @param string[]                               $own       Fields the adapter wrote itself.
	 * @param bool                                   $just_made Whether this very request made it.
	 */
	public static function clear( string $type, int $id, array $rows, array $own, bool $just_made ): bool {
		global $wpdb;
		$kept  = array_diff_key( self::by_key( $rows ), array_fill_keys( $own, true ) );
		$found = array();
		$ids   = array();
		foreach ( self::stored( $type, $id ) as $row ) {
			if ( isset( $kept[ $row['key'] ] ) ) {
				$found[ $row['key'] ][] = $row['value'];
				$ids[ $row['key'] ][]   = $row['id'];
			}
		}
		$drop = array();
		foreach ( $found as $key => $values ) {
			if ( array_slice( $kept[ $key ], 0, count( $values ) ) !== $values ) {
				array_push( $drop, ...$ids[ $key ] );
			}
		}
		if ( array() === $drop ) {
			return true;
		}
		if ( ! $just_made ) {
			return false;
		}
		list( $table ) = self::table( $type );
		foreach ( $drop as $meta_id ) {
			$wpdb->delete( $table, array( 'meta_id' => $meta_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See the class comment.
			Answered::check( $wpdb );
		}
		self::forget( $type, $id );
		return true;
	}

	/**
	 * Add the fields the post or term does not have. A field with several values that a stopped request began gets the rest.
	 *
	 * @param string                                 $type Meta type.
	 * @param int                                    $id   Post or term ID.
	 * @param list<array{0: string, 1: string|null}> $rows Fields of the copy.
	 * @throws \RuntimeException When the database did not take them.
	 */
	public static function write( string $type, int $id, array $rows ): void {
		$kept = self::by_key( $rows );
		$add  = self::missing( $type, $id, $kept );
		if ( array() === $add ) {
			return;
		}
		try {
			$batch = array();
			$bytes = 0;
			foreach ( $add as $row ) {
				$size = strlen( $row[0] ) + strlen( (string) $row[1] );
				if ( array() !== $batch && ( count( $batch ) >= self::BATCH_ROWS || $bytes + $size > self::BATCH_BYTES ) ) {
					self::insert( $type, $id, $batch );
					$batch = array();
					$bytes = 0;
				}
				$batch[] = $row;
				$bytes  += $size;
			}
			self::insert( $type, $id, $batch );
		} finally {
			self::forget( $type, $id );
		}
		if ( array() !== self::missing( $type, $id, $kept ) ) {
			throw new \RuntimeException( 'The database did not keep every field.' );
		}
	}

	/**
	 * Values that are not there yet. A field that holds something else is left alone: it was written after the copy.
	 *
	 * @param string                                         $type Meta type.
	 * @param int                                            $id   Post or term ID.
	 * @param array<int|string, non-empty-list<string|null>> $kept Values of the copy by field.
	 * @return list<array{0: string, 1: string|null}>
	 */
	private static function missing( string $type, int $id, array $kept ): array {
		$found = array();
		foreach ( self::stored( $type, $id ) as $row ) {
			$found[ $row['key'] ][] = $row['value'];
		}
		$add = array();
		foreach ( $kept as $key => $values ) {
			$has = $found[ $key ] ?? array();
			if ( array_slice( $values, 0, count( $has ) ) === $has ) {
				foreach ( array_slice( $values, count( $has ) ) as $value ) {
					$add[] = array( (string) $key, $value );
				}
			}
		}
		return $add;
	}

	/**
	 * Add rows with one query.
	 *
	 * @param string                                 $type Meta type.
	 * @param int                                    $id   Post or term ID.
	 * @param list<array{0: string, 1: string|null}> $rows Names and values as stored.
	 * @throws \RuntimeException When the database did not take them.
	 */
	private static function insert( string $type, int $id, array $rows ): void {
		global $wpdb;
		$args   = self::table( $type );
		$values = array();
		foreach ( $rows as list( $key, $value ) ) {
			$values[] = null === $value ? '(%d, %s, NULL)' : '(%d, %s, %s)';
			array_push( $args, $id, $key );
			if ( null !== $value ) {
				$args[] = $value;
			}
		}
		// A refused query goes into the server's error log with everything in it, and these values can be passwords.
		$hidden = $wpdb->suppress_errors( true );
		try {
			$done = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (%i, meta_key, meta_value) VALUES ' . implode( ', ', $values ), $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only generated placeholders are concatenated.
		} finally {
			$wpdb->suppress_errors( $hidden );
		}
		if ( count( $rows ) !== $done ) {
			throw new \RuntimeException( 'The database did not take the fields.' );
		}
	}

	/**
	 * The rows of a post or term.
	 *
	 * @param string $type Meta type.
	 * @param int    $id   Post or term ID.
	 * @return \Generator<int, array{id: int, key: string, value: string|null}>
	 */
	private static function stored( string $type, int $id ): \Generator {
		global $wpdb;
		list( $table, $column ) = self::table( $type );
		$rows                   = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, meta_key, meta_value FROM %i WHERE %i = %d ORDER BY meta_id', $table, $column, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See the class comment.
		Answered::check( $wpdb );
		foreach ( (array) $rows as $row ) {
			yield array(
				'id'    => (int) $row['meta_id'],
				'key'   => (string) $row['meta_key'],
				'value' => null === $row['meta_value'] ? null : (string) $row['meta_value'],
			);
		}
	}

	/**
	 * Values of a copy by field, decoded.
	 *
	 * @param list<array{0: string, 1: string|null}> $rows Fields of the copy.
	 * @return array<int|string, non-empty-list<string|null>>
	 * @throws \UnexpectedValueException When the copy is not as unknown_fields() makes it.
	 */
	private static function by_key( array $rows ): array {
		$values = array();
		foreach ( $rows as $row ) {
			$key   = base64_decode( (string) $row[0], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- See read().
			$value = null === $row[1] ? null : base64_decode( (string) $row[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- See read().
			if ( false === $key || false === $value ) {
				throw new \UnexpectedValueException( 'The kept fields are unreadable.' );
			}
			$values[ $key ][] = $value;
		}
		return $values;
	}

	/**
	 * Have WordPress read the post or term again.
	 *
	 * @param string $type Meta type.
	 * @param int    $id   Post or term ID.
	 */
	private static function forget( string $type, int $id ): void {
		wp_cache_delete( (string) $id, $type . '_meta' );
		// Lists of posts or terms found by a field.
		'term' === $type ? wp_cache_set_terms_last_changed() : wp_cache_set_posts_last_changed();
	}

	/**
	 * Table and column of the owner.
	 *
	 * @param string $type Meta type.
	 * @return array{0: string, 1: string}
	 */
	private static function table( string $type ): array {
		global $wpdb;
		return 'term' === $type ? array( $wpdb->termmeta, 'term_id' ) : array( $wpdb->postmeta, 'post_id' );
	}
}
