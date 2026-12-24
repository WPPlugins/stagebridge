<?php
/**
 * Column types whose values do not survive being read as text and written back as bytes.
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Knows, for the columns of one table, how a copied value must be read and written.
 *
 * Shared by the three writers of copied rows: a full restore, the staging copy
 * and the copy of a plugin's own tables. Most types need nothing special.
 *
 * - BIT reads as a decimal number. Written back as text, the server stores the
 *   bytes of the digits instead ("0" becomes 48, or 1 in a BIT(1)).
 * - FLOAT reads rounded to six digits.
 * - YEAR 0000 can read as "0", which the server stores as 2000.
 * - ENUM, SET, JSON, UUID and INET values are text to the server although they
 *   are not character columns, so raw bytes are refused or stored empty.
 * - A generated column is computed by the server and cannot be written.
 * - A 0 in an AUTO_INCREMENT column gets the next number when it is written.
 * - TIMESTAMP reads as the server's own time. In the hour that the clock
 *   repeats in autumn that text stands for two moments, and the server takes
 *   one of them when it is written. A row with a date it would not take is
 *   read as "@" and the seconds since 1970, and written in UTC.
 */
final class ColumnKinds {

	public const BIT   = 'bit';
	public const FLOAT = 'float';
	public const YEAR  = 'year';
	public const TEXT  = 'text';
	public const TIME  = 'time';

	/** An exact time, as rows hold it: seconds since 1970, with a fraction when the column has one. */
	private const MOMENT = '/^@(\d{1,11})(\.\d{1,6})?$/D';

	/** Most bytes the written form of a value of these kinds adds to its plain form. */
	private const EXTRA_BYTES = 48;

	/**
	 * Kind of each column that needs care.
	 *
	 * @var array<string, string>
	 */
	private $kinds = array();

	/**
	 * Width in bits of each BIT column.
	 *
	 * @var array<string, int>
	 */
	private $widths = array();

	/**
	 * Generated columns.
	 *
	 * @var array<string, true>
	 */
	private $computed = array();

	/**
	 * AUTO_INCREMENT column, or empty.
	 *
	 * @var string
	 */
	private $auto = '';

	/**
	 * Whether every date is read as its exact time, because the rows are read in the order of one.
	 *
	 * @var bool
	 */
	private $exact = false;

	/**
	 * Note one column.
	 *
	 * @param string $name  Column.
	 * @param string $type  Full type, as SHOW COLUMNS or COLUMN_TYPE gives it.
	 * @param string $extra Extra, as SHOW COLUMNS or EXTRA gives it.
	 */
	public function add( string $name, string $type, string $extra ): void {
		if ( 1 === preg_match( '/^bit(?:\((\d+)\))?/i', $type, $match ) ) {
			$this->kinds[ $name ]  = self::BIT;
			$this->widths[ $name ] = (int) ( $match[1] ?? 1 );
		} elseif ( 1 === preg_match( '/^float\b/i', $type ) ) {
			$this->kinds[ $name ] = self::FLOAT;
		} elseif ( 1 === preg_match( '/^year\b/i', $type ) ) {
			$this->kinds[ $name ] = self::YEAR;
		} elseif ( 1 === preg_match( '/^(?:enum|set|json|uuid|inet4|inet6)\b/i', $type ) ) {
			$this->kinds[ $name ] = self::TEXT;
		} elseif ( 1 === preg_match( '/^timestamp\b/i', $type ) ) {
			$this->kinds[ $name ] = self::TIME;
		}
		if ( self::generated( $extra ) ) {
			$this->computed[ $name ] = true;
		}
		if ( false !== stripos( $extra, 'auto_increment' ) ) {
			$this->auto = $name;
		}
	}

	/**
	 * Whether the server computes a column itself.
	 *
	 * MySQL 8 says DEFAULT_GENERATED for a plain column whose default is an
	 * expression such as CURRENT_TIMESTAMP. Its values are data like any other.
	 *
	 * @param string $extra Extra of the column.
	 */
	public static function generated( string $extra ): bool {
		return 1 === preg_match( '/(?<!DEFAULT_)GENERATED|VIRTUAL|PERSISTENT/i', $extra );
	}

	/**
	 * Kind of a column, or empty when it needs no care.
	 *
	 * @param string $column Column.
	 */
	public function kind( string $column ): string {
		return $this->kinds[ $column ] ?? '';
	}

	/**
	 * Width in bits of each BIT column.
	 *
	 * @return array<string, int>
	 */
	public function bits(): array {
		return $this->widths;
	}

	/**
	 * Whether a column cannot be written.
	 *
	 * @param string $column Column.
	 */
	public function is_computed( string $column ): bool {
		return isset( $this->computed[ $column ] );
	}

	/**
	 * Bytes to add to the estimated size of one written row.
	 */
	public function extra_bytes(): int {
		return self::EXTRA_BYTES * count( $this->kinds );
	}

	/**
	 * A select list that reads every column under its own name, exactly.
	 *
	 * @param string[]         $columns Columns.
	 * @param list<int|string> $args    Receives placeholder arguments.
	 */
	public function select( array $columns, array &$args ): string {
		$select = array();
		foreach ( $columns as $column ) {
			$args[] = $column;
			if ( self::FLOAT === $this->kind( $column ) ) {
				$args[]   = $column;
				$select[] = '%i + 0e0 AS %i';
			} elseif ( self::TIME === $this->kind( $column ) ) {
				array_pop( $args );
				$moved    = $this->exact ? array( $column ) : array_keys( $this->kinds, self::TIME, true );
				$args     = array_merge( $args, $this->exact ? $moved : self::twice( $moved ), array( $column, $column, $column ) );
				$select[] = 'CASE WHEN ' . $this->moved( count( $moved ) ) . " THEN CONCAT('@', UNIX_TIMESTAMP(%i)) ELSE %i END AS %i";
			} else {
				$select[] = '%i';
			}
		}
		return implode( ', ', $select );
	}

	/**
	 * An ORDER BY list. A date has the name of the table before it, because its plain name is the value as select() reads it.
	 *
	 * @param string           $table     Table read.
	 * @param string[]         $columns   Columns.
	 * @param list<int|string> $args      Receives placeholder arguments.
	 * @param bool             $backwards Whether the last row comes first.
	 */
	public function order( string $table, array $columns, array &$args, bool $backwards = false ): string {
		$order = array();
		foreach ( $columns as $column ) {
			$time = self::TIME === $this->kind( $column );
			if ( $time ) {
				$args[] = $table;
			}
			$args[]  = $column;
			$order[] = ( $time ? '%i.%i' : '%i' ) . ( $backwards ? ' DESC' : '' );
		}
		return implode( ', ', $order );
	}

	/**
	 * SQL that tells whether a row holds a date that would be written back as another moment.
	 *
	 * Null when the table has no TIMESTAMP column. The whole row is told apart,
	 * not one value, because a row is written in one time zone.
	 *
	 * @param \wpdb $db Connection that reads.
	 */
	public function moved_sql( \wpdb $db ): ?string {
		$times = array_keys( $this->kinds, self::TIME, true );
		return array() === $times ? null : (string) $db->prepare( $this->moved( count( $times ) ), self::twice( $times ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders only.
	}

	/**
	 * The condition of moved_sql() with placeholders, or that a date is not the zero date when every date is read exactly.
	 *
	 * @param int $times Number of TIMESTAMP columns.
	 */
	private function moved( int $times ): string {
		// The server turns the text of its own time into a moment here in the same way as when it writes it.
		return '(' . implode( ' OR ', array_fill( 0, $times, $this->exact ? 'UNIX_TIMESTAMP(%i) <> 0' : 'UNIX_TIMESTAMP(CAST(%i AS DATETIME(6))) <> UNIX_TIMESTAMP(%i)' ) ) . ')';
	}

	/**
	 * Every name twice, in order.
	 *
	 * @param string[] $names Names.
	 * @return list<string>
	 */
	private static function twice( array $names ): array {
		$out = array();
		foreach ( $names as $name ) {
			$out[] = $name;
			$out[] = $name;
		}
		return $out;
	}

	/**
	 * Say which columns the rows are read in the order of.
	 *
	 * A date among them must be read and compared as its exact time: in the hour
	 * that comes twice, "after this date" in the server's own time leaves rows out.
	 *
	 * @param string[] $keys Columns.
	 */
	public function page_by( array $keys ): void {
		foreach ( $keys as $key ) {
			$this->exact = $this->exact || self::TIME === $this->kind( $key );
		}
	}

	/**
	 * Whether a stored position holds a date in the server's own time, where the exact time is needed.
	 *
	 * @param string[]        $keys Columns the rows are read in the order of.
	 * @param string[]|null[] $last Their values.
	 */
	public function vague( array $keys, array $last ): bool {
		foreach ( $keys as $index => $key ) {
			$value = (string) ( $last[ $index ] ?? '' );
			if ( $this->exact && self::TIME === $this->kind( $key ) && 0 !== strpos( $value, '0000' ) && 1 !== preg_match( self::MOMENT, $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Read rows, in UTC when they are read in the order of a date.
	 *
	 * @param \wpdb    $db   Connection that reads.
	 * @param callable $read Reads them.
	 * @phpstan-template T
	 * @phpstan-param callable(): T $read
	 * @phpstan-return T
	 */
	public function read( \wpdb $db, callable $read ) {
		return $this->exact ? self::in_utc( $db, $read ) : $read();
	}

	/**
	 * Whether a row holds an exact time, so it must be written apart from rows that hold the server's own time.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public function is_exact( array $row ): bool {
		foreach ( array_keys( $this->kinds, self::TIME, true ) as $column ) {
			$value = $row[ $column ] ?? null;
			if ( 1 === preg_match( self::MOMENT, is_array( $value ) ? '@' . (string) ( $value['t'] ?? '' ) : (string) $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Placeholder of a value that cannot be written like the others, or null when it can.
	 *
	 * @param string           $column Column.
	 * @param string           $value  Value as read.
	 * @param list<int|string> $args   Receives placeholder arguments.
	 */
	public function cell( string $column, string $value, array &$args ): ?string {
		$kind = $this->kind( $column );
		if ( self::BIT === $kind && 1 === preg_match( '/^[0-9]{1,20}$/D', $value ) ) {
			$args[] = $value;
			return 'CAST(%s AS UNSIGNED)';
		}
		if ( self::YEAR === $kind && '0' === $value ) {
			$args[] = '0000';
			return '%s';
		}
		if ( self::TIME === $kind && 1 === preg_match( self::MOMENT, $value, $match ) ) {
			$args[] = gmdate( 'Y-m-d H:i:s', (int) $match[1] ) . ( $match[2] ?? '' );
			// The session is in UTC here. If the connection was lost and opened again, the time is still right outside that one hour.
			return "CONVERT_TZ(%s, '+00:00', @@SESSION.time_zone)";
		}
		return null;
	}

	/**
	 * Write rows, keeping a 0 in an AUTO_INCREMENT column and exact times.
	 *
	 * Without NO_AUTO_VALUE_ON_ZERO the server gives such a row the next number,
	 * which another row may need. The setting is changed on this connection only,
	 * only when a row needs it, and put back. So is the time zone.
	 *
	 * @param \wpdb                      $db    Connection that writes.
	 * @param list<array<string, mixed>> $rows  Rows about to be written.
	 * @param callable                   $write Writes them.
	 * @phpstan-param callable(): void $write
	 * @throws \LogicException When rows that need different time zones are written together.
	 */
	public function write( \wpdb $db, array $rows, callable $write ): void {
		$exact = count( array_filter( $rows, array( $this, 'is_exact' ) ) );
		if ( 0 < $exact ) {
			if ( count( $rows ) !== $exact ) {
				throw new \LogicException( 'Rows with exact times must be written apart.' );
			}
			$inner = $write;
			$write = static function () use ( $db, $inner ): void {
				self::in_utc( $db, $inner );
			};
		}
		if ( '' === $this->auto || ! in_array( '0', array_map( 'strval', array_filter( array_column( $rows, $this->auto ), 'is_scalar' ) ), true ) ) {
			$write();
			return;
		}
		$mode = (string) $db->get_var( 'SELECT @@SESSION.sql_mode' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Session setting.
		$db->query( $db->prepare( 'SET SESSION sql_mode = %s', ltrim( $mode . ',NO_AUTO_VALUE_ON_ZERO', ',' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Session setting, put back below.
		try {
			$write();
		} finally {
			$db->query( $db->prepare( 'SET SESSION sql_mode = %s', $mode ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Puts the session setting back.
		}
	}

	/**
	 * Do something with the time zone of a connection set to UTC, and put it back.
	 *
	 * @param \wpdb    $db   Connection.
	 * @param callable $work Work.
	 * @phpstan-template T
	 * @phpstan-param callable(): T $work
	 * @phpstan-return T
	 */
	private static function in_utc( \wpdb $db, callable $work ) {
		$zone = (string) $db->get_var( 'SELECT @@SESSION.time_zone' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Session setting.
		self::set_zone( $db, '+00:00' );
		try {
			return $work();
		} finally {
			self::set_zone( $db, '' === $zone ? 'SYSTEM' : $zone );
		}
	}

	/**
	 * Set the time zone of a connection, or stop: in the wrong one, dates would change without a word.
	 *
	 * @param \wpdb  $db   Connection.
	 * @param string $zone Time zone.
	 * @throws \RuntimeException When the server refuses it.
	 */
	private static function set_zone( \wpdb $db, string $zone ): void {
		if ( false === $db->query( $db->prepare( 'SET SESSION time_zone = %s', $zone ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Session setting.
			throw new \RuntimeException( 'The time zone of the database connection could not be set.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
	}
}
