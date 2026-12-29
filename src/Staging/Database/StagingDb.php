<?php
/**
 * Database connection of a staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Database;

defined( 'ABSPATH' ) || exit;

/**
 * A wpdb connection that reports failure instead of stopping the request.
 *
 * Staging always gets its own connection, even when it shares the live
 * database: its prefix is set on the connection, so code that runs against
 * it can never address live tables by accident, and its DDL never touches
 * the live connection's transaction state.
 */
final class StagingDb extends \wpdb {

	/**
	 * Open connections, including independent probes.
	 *
	 * @var array<int, self>
	 */
	private static $open = array();

	/**
	 * Whether PHP shutdown cleanup is registered.
	 *
	 * @var bool
	 */
	private static $cleanup_registered = false;

	/** Close every staging socket even when scopes or callbacks retain wpdb. */
	public static function close_connections(): void {
		foreach ( self::$open as $db ) {
			$db->request_owned = false;
			$db->close();
		}
	}

	/**
	 * Whether the request pool owns this connection's lifetime.
	 *
	 * @var bool
	 */
	private $request_owned = false;

	/**
	 * Told of every statement before it goes out, null when nobody listens.
	 *
	 * @var (callable(string): void)|null
	 */
	private $listener = null;

	/**
	 * Tell somebody of every statement before it goes out (CacheNotes), or nobody any more.
	 *
	 * @param (callable(string): void)|null $listener Listener. What it asks this connection itself is not told.
	 */
	public function listen( ?callable $listener ): void {
		$this->listener = $listener;
	}

	/**
	 * Whether this stands for a database nobody asks anything (closed_to()).
	 *
	 * @var bool
	 */
	private $closed = false;

	/**
	 * A database nobody asks anything: it never connects, and a statement is a fault in the code, never "no rows".
	 *
	 * @param string $prefix Table prefix of the site.
	 */
	public static function closed_to( string $prefix ): self {
		$db = new self( '', '', '', '' );
		$db->use_live_charset();
		$db->set_prefix( $prefix );
		$db->closed = true;
		return $db;
	}

	/**
	 * Run a statement.
	 *
	 * @param string $query Statement.
	 * @return int|bool
	 * @throws \LogicException When this database is closed.
	 */
	public function query( $query ) {
		if ( $this->closed ) {
			throw new \LogicException( 'An undo on live asks the staging database nothing.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$listener = $this->listener;
		if ( null !== $listener ) {
			$this->listener = null;
			try {
				$listener( (string) $query );
			} finally {
				$this->listener = $listener;
			}
		}
		return parent::query( $query );
	}

	/**
	 * Keep shared connections open until the request ends.
	 */
	public function retain_for_request(): void {
		$this->request_owned = true;
	}

	/**
	 * Close this connection now, also when the request pool kept it. Only for the one that opened it and knows
	 * nobody else holds it (StagingTarget::release()).
	 *
	 * @return bool Whether the connection was closed.
	 */
	public function release(): bool {
		$this->request_owned = false;
		return $this->close();
	}

	/**
	 * Close independent connections; shared ones belong to the request pool.
	 *
	 * @return bool Whether the connection was closed.
	 */
	public function close() {
		if ( $this->request_owned ) {
			return false;
		}
		$id = spl_object_id( $this );
		unset( self::$open[ $id ] );
		return parent::close();
	}

	/**
	 * Set up without connecting. Use connect().
	 *
	 * @param string $dbuser     Database user.
	 * @param string $dbpassword Database password.
	 * @param string $dbname     Database name.
	 * @param string $dbhost     Database host.
	 */
	public function __construct( $dbuser, $dbpassword, $dbname, $dbhost ) { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- Does not call the parent, which would stop the request on failure.
		$this->dbuser     = (string) $dbuser;
		$this->dbpassword = (string) $dbpassword;
		$this->dbname     = (string) $dbname;
		$this->dbhost     = (string) $dbhost;
		$this->hide_errors();
		$this->suppress_errors( true );
		// WordPress tells only live's connection which columns are numbers. Without it a number is written in quotes
		// here, and whoever knows a statement by its text (ExactFields) does not find it.
		global $wpdb;
		if ( $wpdb instanceof \wpdb ) {
			$this->field_types = $wpdb->field_types;
		}
	}

	/**
	 * Fallback for connections constructed outside connect().
	 */
	public function __destruct() {
		parent::close();
	}

	/**
	 * Whether the server answers within a few seconds, tried with a connection that gives up.
	 *
	 * Used by checks that run on every screen, so a dead or filtered server cannot hold a page for a minute.
	 *
	 * @param string $host     Database host, optionally with a port or socket.
	 * @param string $name     Database name.
	 * @param string $user     Database user.
	 * @param string $password Database password.
	 * @param int    $seconds  Seconds to wait.
	 */
	public static function reachable( string $host, string $name, string $user, string $password, int $seconds ): bool {
		$probe  = new self( $user, $password, $name, $host );
		$parsed = $probe->parse_db_host( $host );
		if ( false === $parsed ) {
			return false;
		}
		list( $address, $port, $socket ) = $parsed;
		// wpdb offers no connection timeout, so this one probe talks to mysqli itself: it reads nothing and writes nothing.
		$link = mysqli_init(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- A connection that gives up after a few seconds, which wpdb cannot make.
		if ( false === $link || ! mysqli_options( $link, MYSQLI_OPT_CONNECT_TIMEOUT, $seconds ) ) { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_options -- The connect timeout.
			return false;
		}
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Connection warnings are a result here.
			static function (): bool {
				return true;
			},
			E_WARNING
		);
		try {
			$connected = mysqli_real_connect( $link, $address, $user, $password, $name, null === $port ? 0 : (int) $port, $socket ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_real_connect -- The probe itself; its warnings are turned into a result by the handler above.
		} catch ( \Throwable $e ) {
			$connected = false;
		} finally {
			restore_error_handler();
		}
		if ( $connected ) {
			mysqli_close( $link ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_close -- Closes the probe.
		}
		return (bool) $connected;
	}

	/**
	 * Connect, or null when the server, credentials or database are wrong.
	 *
	 * @param string $host     Database host.
	 * @param string $name     Database name.
	 * @param string $user     Database user.
	 * @param string $password Database password.
	 */
	public static function connect( string $host, string $name, string $user, string $password ): ?self {
		$db = new self( $user, $password, $name, $host );
		$db->use_live_charset();

		// wpdb only silences connection warnings when WP_DEBUG is off. A wrong password is a result here, not an error.
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Turns connection warnings into a null result.
			static function (): bool {
				return true;
			},
			E_WARNING
		);
		try {
			$connected = $db->db_connect( false );
		} finally {
			restore_error_handler();
		}

		if ( ! $connected || ! $db->ready ) {
			$db->close();
			return null;
		}
		self::$open[ spl_object_id( $db ) ] = $db;
		if ( ! self::$cleanup_registered ) {
			register_shutdown_function( array( self::class, 'close_connections' ) );
			self::$cleanup_registered = true;
		}
		return $db;
	}

	/**
	 * Talk to the server in the live connection's character set and collation.
	 *
	 * The wpdb constructor sets these, but this class does not call it, so
	 * without this the connection used the server default (often latin1 or
	 * another utf8mb4 collation on shared hosts). Tables StageBridge creates
	 * on staging also take their charset clause from here.
	 */
	private function use_live_charset(): void {
		global $wpdb;
		if ( $wpdb instanceof \wpdb && ! $wpdb instanceof self && '' !== (string) $wpdb->charset ) {
			$this->charset = (string) $wpdb->charset;
			$this->collate = (string) $wpdb->collate;
			return;
		}
		$this->init_charset();
	}

	/**
	 * Server and database a connection uses, to tell whether two connections share a database.
	 *
	 * @param \wpdb $db Connection.
	 * @return string Empty when it cannot be read, for example when no database is selected.
	 */
	public static function identity_of( \wpdb $db ): string {
		$row = $db->get_row( 'SELECT @@hostname AS host, @@port AS port, DATABASE() AS db', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Server variables, read every time.
		if ( ! is_array( $row ) ) {
			return '';
		}
		$host     = isset( $row['host'] ) ? (string) $row['host'] : '';
		$database = isset( $row['db'] ) ? (string) $row['db'] : '';
		if ( '' === $host || '' === $database ) {
			return '';
		}
		return strtolower( $host . ':' . ( isset( $row['port'] ) ? (string) $row['port'] : '' ) . '/' . $database );
	}
}
