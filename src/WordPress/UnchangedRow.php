<?php
/**
 * Writes over a stored value only while it is the value that was compared.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Kernel\Contracts\KeyedByRowId;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\IdSpaces;

defined( 'ABSPATH' ) || exit;

/**
 * However late StageBridge compares, a person can save between that and the write. So the database itself compares:
 * the value is noted before the last comparison, and the statement that writes over it carries the condition that it
 * is still the same. The row is locked while the database looks at both, so no save fits in between.
 *
 * Covered are the statements WordPress sends for a post row, a field of a post, a term and an option. A save that finds
 * another value is refused with an error, not skipped: WordPress then stops before it calls any plugin.
 *
 * Not covered: a field that was not there before, which category a post is in, tables of plugins, files, and a staging site, whose tables
 * are read through a scope. There the comparison right before the write is all there is.
 */
final class UnchangedRow {

	/**
	 * Columns of a post row a save by a person changes. The time says that someone saved, whatever they changed.
	 */
	private const COLUMNS = array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_parent', 'post_modified_gmt', 'post_modified' );

	/**
	 * Post ID, 0 for none.
	 *
	 * @var int
	 */
	private $post = 0;

	/**
	 * Rows a statement names by their ID, by table: the ID column, the ID, the columns looked at and their hash.
	 *
	 * @var array<string, array{column: string, id: int, columns: string[], hash: string}>
	 */
	private $rows = array();

	/**
	 * Hash of each field of the post by meta ID, with its key.
	 *
	 * @var array<int, array{key: string, hash: string}>
	 */
	private $fields = array();

	/**
	 * Hash of each option by name.
	 *
	 * @var array<string, string>
	 */
	private $options = array();

	/**
	 * Whether the statement that was just sent carried a condition.
	 *
	 * @var bool
	 */
	private $sent = false;

	/**
	 * Whether errors were hidden before that statement.
	 *
	 * @var bool
	 */
	private $hidden = false;

	/**
	 * Whether the database refused one.
	 *
	 * @var bool
	 */
	private $refused = false;

	/**
	 * Whether a value was written over before that.
	 *
	 * @var bool
	 */
	private $written = false;

	/**
	 * Note what is stored now. Call it before the last comparison.
	 *
	 * @param ResourceAdapter $adapter Destination adapter.
	 * @param string          $key     Local key.
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function note( ResourceAdapter $adapter, string $key ): self {
		$noted = new self();
		foreach ( $adapter instanceof ReadsStoredSettings ? $adapter->setting_names( $key ) : array() as $name ) {
			$noted->note_option( $name );
		}
		if ( $adapter instanceof KeyedByRowId && IdSpaces::POSTS === $adapter->id_space() && ctype_digit( $key ) ) {
			$noted->note_post( (int) $key );
		} elseif ( $adapter instanceof KeyedByRowId && IdSpaces::TERMS === $adapter->id_space() && ctype_digit( $key ) ) {
			$noted->note_term( (int) $key );
		}
		return $noted;
	}

	/**
	 * Note an option.
	 *
	 * @param string $name Option name.
	 */
	private function note_option( string $name ): void {
		global $wpdb;
		foreach ( self::rows( $wpdb->prepare( 'SELECT MD5( option_value ) AS hash FROM %i WHERE option_name = %s', $wpdb->options, $name ) ) as $row ) {
			$this->options[ $name ] = (string) $row['hash'];
		}
	}

	/**
	 * Note a post row and its fields, with one question so that all of it is from one moment.
	 *
	 * @param int $id Post ID.
	 */
	private function note_post( int $id ): void {
		global $wpdb;
		$this->post = $id;
		foreach ( self::rows( $wpdb->prepare( "SELECT 1 AS own, ID AS id, '' AS name, " . self::hash_of( self::COLUMNS ) . ' AS hash FROM %i WHERE ID = %d UNION ALL SELECT 0, meta_id, meta_key, MD5( meta_value ) FROM %i WHERE post_id = %d', $wpdb->posts, $id, $wpdb->postmeta, $id ) ) as $found ) { // phpcs:ignore WordPress.DB.PreparedSQL -- Only names of columns are added.
			if ( 1 === (int) $found['own'] ) {
				$this->note_row( $wpdb->posts, 'ID', $id, self::COLUMNS, $found['hash'] );
				continue;
			}
			$this->fields[ (int) $found['id'] ] = array(
				'key'  => (string) $found['name'],
				'hash' => (string) $found['hash'],
			);
		}
	}

	/**
	 * Note a category, tag or menu, with one question so that all of it is from one moment.
	 *
	 * @param int $id Term ID.
	 */
	private function note_term( int $id ): void {
		global $wpdb;
		$names = array( 'name', 'slug' );
		$place = array( 'description', 'parent' );
		foreach ( self::rows( $wpdb->prepare( 'SELECT 1 AS own, term_id AS id, ' . self::hash_of( $names ) . ' AS hash FROM %i WHERE term_id = %d UNION ALL SELECT 0, term_taxonomy_id, ' . self::hash_of( $place ) . ' FROM %i WHERE term_id = %d', $wpdb->terms, $id, $wpdb->term_taxonomy, $id ) ) as $found ) { // phpcs:ignore WordPress.DB.PreparedSQL -- Only names of columns are added.
			if ( 1 === (int) $found['own'] ) {
				$this->note_row( $wpdb->terms, 'term_id', $id, $names, $found['hash'] );
			} else {
				$this->note_row( $wpdb->term_taxonomy, 'term_taxonomy_id', (int) $found['id'], $place, $found['hash'] );
			}
		}
	}

	/**
	 * Note a row a statement names by its ID.
	 *
	 * @param string   $table   Table.
	 * @param string   $column  Its ID column.
	 * @param int      $id      ID.
	 * @param string[] $columns Columns a person's save changes.
	 * @param mixed    $hash    Their hash, as the database made it.
	 */
	private function note_row( string $table, string $column, int $id, array $columns, $hash ): void {
		$this->rows[ $table ] = array(
			'column'  => $column,
			'id'      => $id,
			'columns' => $columns,
			'hash'    => (string) $hash,
		);
	}

	/**
	 * Rows of a query, never "none" because the database did not answer.
	 *
	 * @param string $query Prepared query.
	 * @return list<array<string, mixed>>
	 * @throws \RuntimeException When the database did not answer.
	 */
	private static function rows( string $query ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared by the callers. What is stored now is the question.
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The database did not answer a question about what is on this site.' );
		}
		return array_values( $rows );
	}

	/**
	 * The database's own hash of some columns.
	 *
	 * @param string[] $columns Columns.
	 */
	private static function hash_of( array $columns ): string {
		return 'MD5( CONCAT_WS( 0x1f, `' . implode( '`, `', $columns ) . '` ) )';
	}

	/**
	 * Run a write. Its statements over what was noted are refused when someone saved since.
	 *
	 * @template T
	 * @param callable(): T $write Write.
	 * @return T
	 * @throws SavedMeanwhile When the database refused one. Everything the write was still to do is left out.
	 * @throws \Exception What the write throws for another reason.
	 */
	public function run( callable $write ) {
		if ( array() === $this->rows && array() === $this->fields && array() === $this->options ) {
			return $write();
		}
		add_filter( 'query', array( $this, 'statement' ), PHP_INT_MAX );
		try {
			$result = $write();
			$this->answered();
			if ( $this->refused ) {
				throw new SavedMeanwhile( $this->written ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A yes or no, never rendered.
			}
			return $result;
		} catch ( SavedMeanwhile $e ) {
			throw $e;
		} catch ( \Exception $e ) {
			$this->answered();
			if ( $this->refused ) {
				throw new SavedMeanwhile( $this->written ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A yes or no, never rendered.
			}
			throw $e;
		} finally {
			remove_filter( 'query', array( $this, 'statement' ), PHP_INT_MAX );
			$this->answered();
		}
	}

	/**
	 * Add the condition to a statement that writes over what was noted. Used once for each value.
	 *
	 * @param mixed $query Statement.
	 * @return mixed
	 * @throws SavedMeanwhile When the statement before it was refused.
	 */
	public function statement( $query ) {
		global $wpdb;
		$this->answered();
		if ( $this->refused ) {
			throw new SavedMeanwhile( $this->written ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A yes or no, never rendered.
		}
		if ( ! is_string( $query ) ) {
			return $query;
		}
		$condition = 0 === strncmp( $query, 'UPDATE ', 7 ) ? $this->of_update( $query ) : ( 0 === strncmp( $query, 'DELETE FROM ', 12 ) ? $this->of_delete( $query ) : '' );
		if ( '' === $condition ) {
			return $query;
		}
		$this->sent   = true;
		$this->hidden = (bool) $wpdb->suppress_errors( true );
		return $query . $condition;
	}

	/**
	 * Condition of an UPDATE as wpdb::update() writes it, or '' for one that is about something else.
	 *
	 * @param string $query Statement.
	 */
	private function of_update( string $query ): string {
		global $wpdb;
		$end = substr( $query, -400 );
		foreach ( $this->rows as $table => $row ) {
			if ( 0 === strpos( $query, "UPDATE `$table` SET " ) && self::ends( $end, " WHERE `$row[column]` = $row[id]" ) ) {
				unset( $this->rows[ $table ] );
				return self::condition( self::hash_of( $row['columns'] ), array( $row['hash'] ), $table, $row['column'] );
			}
		}
		if ( array() !== $this->fields && 0 === strpos( $query, "UPDATE `$wpdb->postmeta` SET " ) ) {
			$keys = array();
			foreach ( $this->fields as $id => $field ) {
				$keys[ $field['key'] ][ $id ] = $field['hash'];
			}
			foreach ( $keys as $key => $hashes ) {
				if ( self::ends( $end, $wpdb->prepare( ' `post_id` = %d AND `meta_key` = %s', $this->post, (string) $key ) ) ) {
					$this->fields = array_diff_key( $this->fields, $hashes );
					return self::condition( 'MD5( meta_value )', $hashes, $wpdb->postmeta, 'meta_id' );
				}
			}
			return '';
		}
		if ( array() !== $this->options && 0 === strpos( $query, "UPDATE `$wpdb->options` SET " ) ) {
			foreach ( $this->options as $name => $hash ) {
				if ( self::ends( $end, $wpdb->prepare( ' WHERE `option_name` = %s', (string) $name ) ) ) {
					unset( $this->options[ $name ] );
					return self::condition( 'MD5( option_value )', array( $hash ), $wpdb->options, 'option_id' );
				}
			}
		}
		return '';
	}

	/**
	 * Condition of a DELETE as delete_metadata() writes it, or '' for one that is about something else.
	 *
	 * @param string $query Statement.
	 */
	private function of_delete( string $query ): string {
		global $wpdb;
		if ( array() === $this->fields || 1 !== preg_match( '/^DELETE FROM `?' . preg_quote( $wpdb->postmeta, '/' ) . '`? WHERE meta_id IN\( ([0-9, ]+) \)$/D', trim( $query ), $found ) ) {
			return '';
		}
		$hashes = array_column( array_intersect_key( $this->fields, array_flip( array_map( 'intval', explode( ',', $found[1] ) ) ) ), 'hash' );
		if ( array() === $hashes ) {
			return '';
		}
		foreach ( explode( ',', $found[1] ) as $id ) {
			unset( $this->fields[ (int) $id ] );
		}
		return self::condition( 'MD5( meta_value )', $hashes, $wpdb->postmeta, 'meta_id' );
	}

	/**
	 * Whether a statement ends in this.
	 *
	 * @param string $query Statement.
	 * @param string $end   End.
	 */
	private static function ends( string $query, string $end ): bool {
		global $wpdb;
		// WordPress has put the real percent signs back in the statement by now.
		$end = $wpdb->remove_placeholder_escape( $end );
		return substr( $query, -strlen( $end ) ) === $end;
	}

	/**
	 * A condition that is true for these hashes and an error for any other: a query for one value that gives two.
	 * It names a column of the row, so the database only looks at it for a row that is not the same.
	 *
	 * @param string   $value  Expression.
	 * @param string[] $hashes Hashes the database made.
	 * @param string   $table  Table.
	 * @param string   $id     Its ID column.
	 */
	private static function condition( string $value, array $hashes, string $table, string $id ): string {
		$row = "`$table`.`$id`";
		// A stored NULL has the hash NULL, noted as ''.
		return " AND IF( COALESCE( $value, '' ) IN ( '" . implode( "', '", array_map( 'esc_sql', array_values( $hashes ) ) ) . "' ), 1, ( SELECT $row UNION ALL SELECT $row ) )";
	}

	/**
	 * Look at what became of the statement sent before.
	 */
	private function answered(): void {
		global $wpdb;
		if ( ! $this->sent ) {
			return;
		}
		$this->sent = false;
		if ( ! $this->hidden ) {
			// Hidden before by a plugin around its own query: that plugin has put it back by now.
			$wpdb->suppress_errors( false );
		}
		if ( '' !== (string) $wpdb->last_error ) {
			// 1242: the query for one value gave two. Any other error is for WordPress, as without the condition.
			$link          = $wpdb->dbh;
			$this->refused = ! $link instanceof \mysqli || 1242 === mysqli_errno( $link ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- The number says which error it is, whatever language the server speaks.
			return;
		}
		$this->written = true;
	}
}
