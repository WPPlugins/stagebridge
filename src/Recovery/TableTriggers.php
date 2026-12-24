<?php
/**
 * Keeps the database triggers of live through a full restore.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Staging\Database\DbError;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads and moves the triggers of the site's own tables, never from a cache.

/**
 * A trigger belongs to its table, so the swap of a full restore leaves live's triggers on the
 * retired tables, and dropping those would remove them.
 *
 * Before the swap note() writes the triggers of the tables into one row of StageBridge's own snapshots
 * table. The swap leaves that table alone. It is never an option: put_back() runs the noted statements,
 * and whoever may write options must not be able to add one.
 * After it, and before any retired table is dropped, put_back() moves each one to the restored table
 * from that note. A trigger name is unique in its database, so the old one has to go before the new
 * one is made. The note stays until every trigger is back and the restore has finished: a request that
 * dies at any step, or a second restore after a failed one, goes on from it.
 *
 * The restored rows are written before the triggers are there, so none of them runs for a restored row.
 * Each trigger is made from the server's own statement with the SQL mode, character set and collation
 * it had. One the server refuses is never changed to make it fit. It is named in the result.
 */
final class TableTriggers {

	/**
	 * Type of the one row that holds the triggers of a restore that has not finished.
	 */
	public const SNAPSHOT_TYPE = 'restore_triggers';

	/**
	 * Identity of that row.
	 */
	private const ROW = '7b0c4f0e-5d5a-4c7e-9a51-3f2f6f1d8a10';

	/**
	 * Bytes of trigger statements the result of a restore keeps for administrators.
	 */
	private const REPORT_BYTES = 65536;

	/**
	 * Server error: the user may not make a trigger while the server writes a binary log.
	 */
	private const LOG_REFUSES = 1419;

	/**
	 * Server error: unknown column.
	 */
	private const UNKNOWN_COLUMN = 1054;

	/**
	 * Connection.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Site tables.
	 *
	 * @var LocalDatabase
	 */
	private $tables;

	/**
	 * Connection of StageBridge's own tables.
	 *
	 * @var \wpdb
	 */
	private $own;

	/**
	 * StageBridge's snapshots table.
	 *
	 * @var string
	 */
	private $snapshots;

	/**
	 * Constructor. See RestorePoints::triggers().
	 *
	 * @param \wpdb         $db        Connection of the site.
	 * @param LocalDatabase $tables    Site tables.
	 * @param \wpdb         $own       Connection of StageBridge's own tables.
	 * @param string        $snapshots StageBridge's snapshots table.
	 */
	public function __construct( \wpdb $db, LocalDatabase $tables, \wpdb $own, string $snapshots ) {
		$this->db        = $db;
		$this->tables    = $tables;
		$this->own       = $own;
		$this->snapshots = $snapshots;
	}

	/**
	 * Write down the triggers of tables that are about to be replaced. Changes nothing else.
	 *
	 * @param string[] $tables Site tables the restore replaces.
	 * @param string   $probe  An existing table to ask the server about, used only when no trigger is found.
	 * @throws DatabaseFailure When a trigger cannot be read or the note cannot be written.
	 */
	public function note( array $tables, string $probe ): void {
		$found = array();
		$old   = array();
		$noted = $this->noted()['triggers'];
		$all   = $this->all();
		foreach ( $tables as $table ) {
			foreach ( $all[ $this->tables->name_key( $table ) ] ?? array() as $name ) {
				$found[ 't' . $name ] = $this->read( $name, $table );
			}
			// A restore that stopped after its swap left them on the retired table.
			$retired = $this->tables->working_names( $table )[1];
			foreach ( $all[ $this->tables->name_key( $retired ) ] ?? array() as $name ) {
				$old[ 't' . $name ] = $this->read( $name, $table, $retired );
			}
		}
		// What is on a table of the site now wins, then what an earlier restore wrote down and could not finish.
		$found  = array_values( array_merge( $old, array_column( $noted, null, 'key' ), $found ) );
		$unread = array() === $found && ! $this->readable( $probe );
		if ( array() === $found && ! $unread ) {
			$this->forget();
			return;
		}
		$this->save(
			array(
				'triggers' => $found,
				'unread'   => $unread,
			)
		);
	}

	/**
	 * Give the restored tables the noted triggers. Can run again at any time.
	 *
	 * @param callable $check Ends the request when it no longer owns the job.
	 * @phpstan-param callable(): void $check
	 * @throws DatabaseFailure When the note cannot be written.
	 */
	public function put_back( callable $check ): void {
		$note = $this->noted();
		if ( array() === $note['triggers'] ) {
			return;
		}
		$there = array();
		$left  = array();
		foreach ( $note['triggers'] as $trigger ) {
			$table = $trigger['table'];
			if ( ! isset( $there[ $table ] ) ) {
				$there[ $table ] = $this->names( $table );
			}
			if ( in_array( $trigger['name'], $there[ $table ], true ) ) {
				continue;
			}
			$check();
			$error = '';
			if ( in_array( $trigger['name'], $this->names( $this->tables->working_names( $table )[1] ), true ) ) {
				$error = $this->quietly( $this->db->prepare( 'DROP TRIGGER %i', $trigger['name'] ) );
			}
			if ( '' === $error ) {
				$error = $this->create( $trigger );
			}
			if ( '' === $error && ! in_array( $trigger['name'], $this->names( $table ), true ) ) {
				$error = 'The server did not keep it on this table.';
			}
			if ( '' !== $error ) {
				$left[] = array( 'error' => $error ) + $trigger;
			}
		}
		$this->save( array( 'triggers' => $left ) + $note );
	}

	/**
	 * What the result of the restore has to say.
	 *
	 * @return array{lost: list<array{name: string, table: string, error: string, create: string}>, unread: bool} Triggers that could not be put back, and whether the server did not let StageBridge look for any.
	 */
	public function result(): array {
		$note  = $this->noted();
		$lost  = array();
		$bytes = 0;
		foreach ( $note['triggers'] as $trigger ) {
			$create = 1 === preg_match( '//u', $trigger['create'] ) ? $trigger['create'] : '';
			$bytes += strlen( $create );
			$lost[] = array(
				'name'   => $trigger['name'],
				'table'  => $trigger['table'],
				'error'  => (string) ( $trigger['error'] ?? '' ),
				'create' => $bytes <= self::REPORT_BYTES ? $create : '',
			);
		}
		return array(
			'lost'   => $lost,
			'unread' => $note['unread'],
		);
	}

	/**
	 * Delete the note, once the restore has finished and its result is saved.
	 */
	public function forget(): void {
		$this->own->query( $this->own->prepare( 'DELETE FROM %i WHERE snapshot_uuid = %s AND snapshot_type = %s', $this->snapshots, self::ROW, self::SNAPSHOT_TYPE ) );
	}

	/**
	 * Trigger names of the whole database by table, in the order they run. One query, however many tables the site has.
	 *
	 * @return array<string, list<string>>
	 * @throws DatabaseFailure When the server does not answer.
	 */
	private function all(): array {
		$all  = array();
		$rows = (array) $this->db->get_results( 'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY ACTION_TIMING, EVENT_MANIPULATION, ACTION_ORDER, CREATED', ARRAY_N );
		$this->answered( $this->db );
		foreach ( $rows as $row ) {
			$all[ $this->tables->name_key( (string) $row[1] ) ][] = (string) $row[0];
		}
		return $all;
	}

	/**
	 * Trigger names of one table.
	 *
	 * @param string $table Table.
	 * @return list<string>
	 * @throws DatabaseFailure When the server does not answer.
	 */
	private function names( string $table ): array {
		$names = $this->db->get_col( $this->db->prepare( 'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = %s', $table ) );
		$this->answered( $this->db );
		return array_map( 'strval', $names );
	}

	/**
	 * One trigger as the server keeps it: its statement byte for byte and the settings it was made with.
	 *
	 * @param string $name    Trigger.
	 * @param string $table   Site table it belongs to.
	 * @param string $retired Retired copy of that table when it is there now. The server then names that one in the statement.
	 * @return array{key: string, table: string, name: string, create: string, mode: string, charset: string, collation: string}
	 * @throws DatabaseFailure When the server does not show it.
	 */
	private function read( string $name, string $table, string $retired = '' ): array {
		$link     = $this->link();
		$previous = $this->db->get_var( 'SELECT @@SESSION.character_set_results' );
		$this->db->query( 'SET SESSION character_set_results = NULL' );
		try {
			$rows = mysqli_query( $link, $this->db->remove_placeholder_escape( $this->db->prepare( 'SHOW CREATE TRIGGER %i', $name ) ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- wpdb strips bytes that are no letters in its own character set, and the statement must stay as it is.
			$row  = $rows instanceof \mysqli_result ? $rows->fetch_row() : null;
		} catch ( \mysqli_sql_exception $e ) {
			$row = null;
		} finally {
			$this->db->query( null === $previous ? 'SET SESSION character_set_results = NULL' : $this->db->prepare( 'SET SESSION character_set_results = %s', $previous ) );
		}
		if ( ! is_array( $row ) || ! isset( $row[1], $row[2], $row[3], $row[4] ) || '' === $row[2] ) {
			/* translators: %s: name of a database trigger. */
			throw new DatabaseFailure( sprintf( __( 'The database trigger %s could not be read, so the restore stopped.', 'stagebridge' ), $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$create = (string) $row[2];
		$at     = '' === $retired ? false : strpos( $create, $retired );
		return array(
			'key'       => 't' . $name,
			'table'     => $table,
			'name'      => $name,
			'create'    => false === $at ? $create : substr_replace( $create, $table, $at, strlen( $retired ) ),
			'mode'      => (string) $row[1],
			'charset'   => (string) $row[3],
			'collation' => (string) $row[4],
		);
	}

	/**
	 * Make a trigger with the settings it had.
	 *
	 * @param array<string, string> $trigger Noted trigger.
	 * @return string The server's error, empty when it was made.
	 */
	private function create( array $trigger ): string {
		$db       = $this->db;
		$previous = $db->get_row( 'SELECT @@SESSION.sql_mode AS mode, @@SESSION.character_set_client AS charset, @@SESSION.collation_connection AS collation', ARRAY_A );
		if ( ! is_array( $previous ) ) {
			return DbError::of( $db );
		}
		$error = $this->settings( $trigger );
		try {
			return '' === $error ? $this->run( $trigger['create'] ) : $error;
		} finally {
			$this->settings( $previous );
		}
	}

	/**
	 * Set the SQL mode, character set and collation of the connection.
	 *
	 * @param array<string, mixed> $settings Settings: mode, charset and collation.
	 * @return string The server's error, empty when they are set.
	 */
	private function settings( array $settings ): string {
		return $this->quietly( $this->db->prepare( 'SET SESSION character_set_client = %s, SESSION collation_connection = %s, SESSION sql_mode = %s', (string) $settings['charset'], (string) $settings['collation'], (string) $settings['mode'] ) );
	}

	/**
	 * Whether the database user may see triggers. The server shows none, without an error, to one who may not.
	 *
	 * Asked with a trigger that can never be made, because its column does not exist: the server checks
	 * the permission first.
	 *
	 * @param string $table Existing table.
	 */
	private function readable( string $table ): bool {
		$db = $this->db;
		if ( ! self::connection( $db ) instanceof \mysqli ) {
			return false;
		}
		$this->run( $db->remove_placeholder_escape( $db->prepare( 'CREATE TRIGGER %i BEFORE INSERT ON %i FOR EACH ROW SET NEW.stagebridge_no_such_column = 1', $table . '_t', $table ) ) );
		$code = (int) $this->link()->errno;
		if ( self::LOG_REFUSES !== $code ) {
			return self::UNKNOWN_COLUMN === $code;
		}
		// This refusal comes before the permission is looked at, so the grants have to tell.
		$user    = (string) $db->get_var( 'SELECT CURRENT_USER()' );
		$at      = (int) strrpos( $user, '@' );
		$grantee = "'" . substr( $user, 0, $at ) . "'@'" . substr( $user, $at + 1 ) . "'";
		return 0 < (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES WHERE GRANTEE = %s AND PRIVILEGE_TYPE = %s', $grantee, 'TRIGGER' ) )
			|| 0 < (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = %s AND PRIVILEGE_TYPE = %s AND DATABASE() LIKE TABLE_SCHEMA', $grantee, 'TRIGGER' ) );
	}

	/**
	 * Run a statement as it is, without WordPress looking at its characters.
	 *
	 * @param string $sql Statement.
	 * @return string The server's error, empty when it ran.
	 */
	private function run( string $sql ): string {
		$link = $this->link();
		try {
			$done = mysqli_query( $link, $sql ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- wpdb refuses bytes that are no letters in its own character set, and the statement must stay as it is.
		} catch ( \mysqli_sql_exception $e ) {
			$done = false;
		}
		return false === $done ? DbError::format( (int) $link->errno, (string) $link->error ) : '';
	}

	/**
	 * Run a statement through WordPress without printing an error.
	 *
	 * @param string $sql Prepared statement.
	 * @return string The server's error, empty when it ran.
	 */
	private function quietly( string $sql ): string {
		$previous = $this->db->suppress_errors( true );
		try {
			return false === $this->db->query( $sql ) ? DbError::of( $this->db ) : ''; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the callers.
		} finally {
			$this->db->suppress_errors( $previous );
		}
	}

	/**
	 * Stop when the last query failed.
	 *
	 * @param \wpdb $db Connection it ran on.
	 * @throws DatabaseFailure When it did.
	 */
	private function answered( \wpdb $db ): void {
		if ( '' !== (string) $db->last_error ) {
			throw new DatabaseFailure( __( 'The database triggers of the site could not be read, so the restore stopped.', 'stagebridge' ), DbError::of( $db ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}

	/**
	 * The connection itself.
	 *
	 * @throws DatabaseFailure When WordPress talks to the database in another way.
	 */
	private function link(): \mysqli {
		$link = self::connection( $this->db );
		if ( ! $link instanceof \mysqli ) {
			throw new DatabaseFailure( __( 'The database triggers of the site could not be read, so the restore stopped.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return $link;
	}

	/**
	 * What WordPress holds as its connection.
	 *
	 * @param \wpdb $db WordPress database.
	 * @return mixed
	 */
	private static function connection( \wpdb $db ) {
		return \Closure::bind(
			static function ( \wpdb $db ) {
				return $db->dbh;
			},
			null,
			\wpdb::class
		)( $db );
	}

	/**
	 * The note, empty when there is none.
	 *
	 * @return array{triggers: list<array<string, string>>, unread: bool}
	 * @throws DatabaseFailure When the server does not answer. No answer never counts as no triggers.
	 */
	private function noted(): array {
		$json = $this->own->get_var( $this->own->prepare( 'SELECT manifest FROM %i WHERE snapshot_uuid = %s AND snapshot_type = %s', $this->snapshots, self::ROW, self::SNAPSHOT_TYPE ) );
		$this->answered( $this->own );
		$note     = json_decode( (string) $json, true );
		$triggers = array();
		foreach ( is_array( $note ) && is_array( $note['triggers'] ?? null ) ? $note['triggers'] : array() as $trigger ) {
			$plain = array();
			foreach ( is_array( $trigger ) ? $trigger : array() as $key => $value ) {
				$plain[ (string) $key ] = (string) base64_decode( (string) $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Bytes of any character set, see save().
			}
			if ( isset( $plain['key'], $plain['table'], $plain['name'], $plain['create'], $plain['mode'], $plain['charset'], $plain['collation'] ) && $this->tables->owns( $plain['table'] ) ) {
				$triggers[] = $plain;
			}
		}
		return array(
			'triggers' => $triggers,
			'unread'   => ! empty( $note['unread'] ),
		);
	}

	/**
	 * Write the note.
	 *
	 * @param array{triggers: list<array<string, string>>, unread: bool} $note Note.
	 * @throws DatabaseFailure When it cannot be written.
	 */
	private function save( array $note ): void {
		foreach ( $note['triggers'] as $i => $trigger ) {
			// A statement may hold bytes of any character set.
			$note['triggers'][ $i ] = array_map( 'base64_encode', $trigger );
		}
		$json = (string) wp_json_encode( $note );
		$db   = $this->own;
		if ( false === $db->query( $db->prepare( 'INSERT INTO %i (snapshot_uuid, snapshot_type, status, manifest, created_at) VALUES (%s, %s, %s, %s, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE manifest = VALUES(manifest)', $this->snapshots, self::ROW, self::SNAPSHOT_TYPE, 'active', $json ) ) ) {
			throw new DatabaseFailure( __( 'The database triggers of the site could not be written down, so the restore stopped.', 'stagebridge' ), DbError::of( $db ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}
}
