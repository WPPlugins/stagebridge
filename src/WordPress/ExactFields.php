<?php
/**
 * Writes one field of a post or category without its namesakes.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * The database usually takes "Color" and "color" for the same name, and "cafe" and "café" too. WordPress keeps such
 * fields as two, but when it changes or removes one it asks the database by name, so it writes over or removes the
 * other as well. While a pull, push or Undo writes, WordPress's own questions leave the namesakes out.
 *
 * Only a field that has a namesake is looked up. For every other one nothing changes.
 */
final class ExactFields {

	/** Tables StageBridge writes fields in. */
	private const KINDS = array( 'post', 'term' );

	/**
	 * Questions of WordPress that would reach a namesake, with what is added to them.
	 *
	 * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	private $held = array();

	/**
	 * Run work that writes fields.
	 *
	 * @param callable(): void $work Work.
	 */
	public static function during( callable $work ): void {
		if ( ! function_exists( 'add_filter' ) ) {
			// The kernel also runs without WordPress. Then nothing here is written by it.
			$work();
			return;
		}
		$fields = new self();
		$hooks  = array();
		foreach ( self::KINDS as $kind ) {
			$note = static function ( $check, $id, $key ) use ( $fields, $kind ) {
				if ( null === $check ) {
					$fields->note( $kind, (int) $id, (string) $key );
				}
				return $check;
			};
			foreach ( array( 'update', 'delete' ) as $change ) {
				$hooks[ $change . '_' . $kind . '_metadata' ] = $note;
			}
		}
		foreach ( $hooks as $hook => $note ) {
			add_filter( $hook, $note, PHP_INT_MAX, 3 );
		}
		add_filter( 'query', array( $fields, 'query' ), PHP_INT_MAX );
		try {
			$work();
		} finally {
			remove_filter( 'query', array( $fields, 'query' ), PHP_INT_MAX );
			foreach ( $hooks as $hook => $note ) {
				remove_filter( $hook, $note, PHP_INT_MAX );
			}
		}
	}

	/**
	 * Look for namesakes of a field WordPress is about to change or remove.
	 *
	 * @param string $kind Post or term.
	 * @param int    $id   Its ID.
	 * @param string $key  Field name.
	 * @throws \RuntimeException When the database does not say.
	 */
	private function note( string $kind, int $id, string $key ): void {
		global $wpdb;
		$name = $kind . ' ' . $id . ' ' . $key;
		unset( $this->held[ $name ] );
		$alike = false;
		$names = array_keys( (array) get_metadata_raw( $kind, $id ) );
		if ( array() === $names ) {
			// WordPress takes it that there are no fields when the database refused the question, and remembers that.
			wp_cache_delete( (string) $id, $kind . '_meta' );
			$alike = ! PostCaches::load_meta( $kind, array( $id ) );
			$names = $alike ? array() : array_keys( (array) get_metadata_raw( $kind, $id ) );
		}
		foreach ( $names as $other ) {
			$alike = $alike || self::may_be_alike( (string) $other, $key );
		}
		$table = $alike ? _get_meta_table( $kind ) : false;
		if ( false === $table ) {
			return;
		}
		$column = $kind . '_id';
		$ask    = static function () use ( $wpdb, $table, $column, $id, $key ): array {
			return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, meta_key FROM %i WHERE %i = %d AND meta_key = %s', $table, $column, $id, $key ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery -- Only for a field with a namesake, right before it is written.
		};
		$rows   = $ask();
		if ( '' !== (string) $wpdb->last_error ) {
			// Once more: stopped here, a new post can stay behind without the mark that finds it again.
			$rows = $ask();
		}
		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'The database did not say which fields have the same name.' );
		}
		$others = array();
		foreach ( $rows as $row ) {
			if ( (string) $row[1] !== $key ) {
				$others[] = (int) $row[0];
			}
		}
		if ( array() !== $others ) {
			$this->held[ $name ] = array(
				// As delete_metadata() and update_metadata() ask which rows they change.
				$wpdb->prepare( "SELECT meta_id FROM $table WHERE meta_key = %s AND $column = %d", $key, $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Names of WordPress's own table and column.
				// As wpdb::update() then changes them.
				$wpdb->prepare( " WHERE `$column` = %d AND `meta_key` = %s", $id, $key ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- As above.
				'meta_id NOT IN ( ' . implode( ', ', $others ) . ' )',
				"UPDATE `$table` SET ",
			);
		}
	}

	/**
	 * Leave the namesakes out of WordPress's own statements.
	 *
	 * @param mixed $query Statement.
	 * @return mixed
	 */
	public function query( $query ) {
		if ( array() === $this->held || ! is_string( $query ) ) {
			return $query;
		}
		foreach ( $this->held as list( $question, $change, $others, $update ) ) {
			// Compared as wpdb sends them: a percent sign is no longer hidden here.
			$question = self::plain( $question );
			$change   = self::plain( $change );
			// Another post can have a number that begins with this one: 99 and 990.
			if ( 0 === strpos( $query, $question ) && ! ctype_digit( (string) substr( $query, strlen( $question ), 1 ) ) ) {
				return $question . ' AND ' . $others . substr( $query, strlen( $question ) );
			}
			if ( 0 === strpos( $query, $update ) && substr( $query, -strlen( $change ) ) === $change ) {
				// In front, so whoever reads the end of the statement finds it as WordPress wrote it (UnchangedRow).
				return substr( $query, 0, -strlen( $change ) ) . ' WHERE ' . $others . ' AND' . substr( $change, strlen( ' WHERE' ) );
			}
		}
		return $query;
	}

	/**
	 * A statement as wpdb sends it.
	 *
	 * @param string $sql Prepared text.
	 */
	private static function plain( string $sql ): string {
		global $wpdb;
		return $wpdb->remove_placeholder_escape( $sql );
	}

	/**
	 * Whether the database could take one name for the other. Which letters it takes for the same is its own rule, so
	 * any name with other than plain letters may be.
	 *
	 * @param string $a Name.
	 * @param string $b Other name.
	 */
	private static function may_be_alike( string $a, string $b ): bool {
		return $a !== $b && ( 0 === strcasecmp( rtrim( $a ), rtrim( $b ) ) || 1 === preg_match( '/[^\x20-\x7e]/', $a . $b ) );
	}
}
