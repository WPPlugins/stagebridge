<?php
/**
 * A staging site's resolved location and database.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Staging\Database\StagingDb;

defined( 'ABSPATH' ) || exit;

/**
 * Where a staging site lives: folder, URL, database and table prefix, plus
 * its safety profile settings, resolved from a request and the live site.
 *
 * Stored in the provision job and on the pair with its secrets sealed, so
 * every later request and the removal job work on exactly the same place.
 */
final class StagingTarget {

	/**
	 * Values that are sealed in the stored form.
	 */
	public const SECRETS = array( 'db_password', 'http_auth_password' );

	/**
	 * Connections owned by this PHP request.
	 *
	 * @var array<string, StagingDb>
	 */
	private static $connections = array();

	/**
	 * Release staging connections at request end, including simulated requests.
	 */
	public static function close_connections(): void {
		StagingDb::close_connections();
		self::$connections = array();
	}

	/**
	 * Values.
	 *
	 * @var array<string, mixed>
	 */
	private $values;

	/**
	 * Use a factory.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private function __construct( array $values ) {
		$this->values = $values;
	}

	/**
	 * Resolve a request against the live site.
	 *
	 * Subfolder staging lives in a folder of the live root at the live URL plus
	 * the folder name. A table prefix staging site uses the live database
	 * credentials, through its own connection, and so does a separate
	 * database that uses the live password.
	 *
	 * @param StagingRequest  $request         Request with its database and table prefix chosen.
	 * @param LiveEnvironment $live            Live site.
	 * @param string          $pair_uuid       UUID the new pair will have.
	 * @param bool            $create_database Whether provisioning creates the separate database first.
	 * @throws \LogicException When the database or the table prefix is still to be chosen, or the live password would go to another host.
	 */
	public static function resolve( StagingRequest $request, LiveEnvironment $live, string $pair_uuid, bool $create_database = false ): self {
		if ( $request->is_automatic() || ! $request->has_prefix() ) {
			throw new \LogicException( 'Choose the database and the table prefix before resolving a staging target.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$subfolder = StagingRequest::SUBFOLDER === $request->topology();
		$separate  = Topology::DATABASE_SEPARATE === $request->database();
		$password  = $separate && ! $request->uses_live_password() ? $request->db_password() : $live->db_password();
		if ( $separate && $request->uses_live_password() && $request->db_host() !== $live->db_host() ) {
			throw new \LogicException( 'The live database password is only used with the live database host.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		return new self(
			array(
				'pair_uuid'          => $pair_uuid,
				'topology'           => $request->topology(),
				'database'           => $request->database(),
				'root'               => $subfolder ? $live->root() . '/' . $request->slug() : $request->path(),
				'url'                => $subfolder ? $live->home() . '/' . $request->slug() : $request->url(),
				'db_host'            => $separate ? $request->db_host() : $live->db_host(),
				'db_name'            => $separate ? $request->db_name() : $live->db_name(),
				'db_user'            => $separate ? $request->db_user() : $live->db_user(),
				'db_password'        => $password,
				'db_create'          => $separate && $create_database ? '1' : '',
				'prefix'             => $request->table_prefix(),
				'label'              => $request->label(),
				'email'              => $request->email_mode(),
				'email_redirect'     => $request->email_redirect(),
				'http_auth_user'     => $request->http_auth_user(),
				'http_auth_password' => $request->http_auth_password(),
			)
		);
	}

	/**
	 * Stored form with secrets sealed.
	 *
	 * @param SecretBox $box Box.
	 * @return array<string, mixed>
	 */
	public function to_array( SecretBox $box ): array {
		$values = $this->values;
		foreach ( self::SECRETS as $secret ) {
			$values[ $secret ] = $box->seal( (string) $values[ $secret ] );
		}
		return $values;
	}

	/**
	 * Target from its stored form.
	 *
	 * @param array<string, mixed> $values Stored form.
	 * @param SecretBox            $box    Box.
	 * @throws \RuntimeException When the secrets cannot be opened, for example after the salts changed.
	 */
	public static function from_array( array $values, SecretBox $box ): self {
		foreach ( self::SECRETS as $secret ) {
			$open = $box->open( (string) ( $values[ $secret ] ?? '' ) );
			if ( null === $open ) {
				throw new \RuntimeException( 'The stored staging credentials cannot be read. Were the site keys in wp-config.php changed?' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
			$values[ $secret ] = $open;
		}
		foreach ( array( 'pair_uuid', 'topology', 'database', 'root', 'url', 'db_host', 'db_name', 'db_user', 'db_create', 'prefix', 'label', 'email', 'email_redirect', 'http_auth_user' ) as $key ) {
			$values[ $key ] = isset( $values[ $key ] ) && is_scalar( $values[ $key ] ) ? (string) $values[ $key ] : '';
		}
		return new self( $values );
	}

	/**
	 * UUID of the pair.
	 */
	public function pair_uuid(): string {
		return (string) $this->values['pair_uuid'];
	}

	/**
	 * Subfolder or subdomain.
	 */
	public function topology(): string {
		return (string) $this->values['topology'];
	}

	/**
	 * Separate database or table prefix.
	 */
	public function database(): string {
		return (string) $this->values['database'];
	}

	/**
	 * Code stored on the pair.
	 */
	public function topology_code(): string {
		return Topology::code( $this->topology(), $this->database() );
	}

	/**
	 * Whether the staging tables live in the live database.
	 */
	public function shares_live_database(): bool {
		return Topology::DATABASE_PREFIX === $this->database();
	}

	/**
	 * Staging folder.
	 */
	public function root(): string {
		return (string) $this->values['root'];
	}

	/**
	 * Staging URL without a trailing slash.
	 */
	public function url(): string {
		return (string) $this->values['url'];
	}

	/**
	 * Path part of the staging URL with slashes on both ends, for example "/staging/".
	 */
	public function url_path(): string {
		$path = (string) wp_parse_url( $this->url(), PHP_URL_PATH );
		return '/' . ( '' === trim( $path, '/' ) ? '' : trim( $path, '/' ) . '/' );
	}

	/**
	 * Database host.
	 */
	public function db_host(): string {
		return (string) $this->values['db_host'];
	}

	/**
	 * Database name.
	 */
	public function db_name(): string {
		return (string) $this->values['db_name'];
	}

	/**
	 * Database user.
	 */
	public function db_user(): string {
		return (string) $this->values['db_user'];
	}

	/**
	 * Database password.
	 */
	public function db_password(): string {
		return (string) $this->values['db_password'];
	}

	/**
	 * Whether provisioning creates the separate database before anything else.
	 */
	public function creates_database(): bool {
		return '1' === $this->values['db_create'] && ! $this->shares_live_database();
	}

	/**
	 * Table prefix.
	 */
	public function prefix(): string {
		return (string) $this->values['prefix'];
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return (string) $this->values['label'];
	}

	/**
	 * Email handling.
	 */
	public function email(): string {
		return (string) $this->values['email'];
	}

	/**
	 * Address redirected email goes to.
	 */
	public function email_redirect(): string {
		return (string) $this->values['email_redirect'];
	}

	/**
	 * HTTP authentication user.
	 */
	public function http_auth_user(): string {
		return (string) $this->values['http_auth_user'];
	}

	/**
	 * HTTP authentication password.
	 */
	public function http_auth_password(): string {
		return (string) $this->values['http_auth_password'];
	}

	/**
	 * Key that identifies the staging tables, for spotting two jobs that target the same ones.
	 */
	public function tables_key(): string {
		return strtolower( $this->db_host() . '/' . $this->db_name() . '/' ) . $this->prefix();
	}

	/**
	 * Key of this target's connection in the request pool. Includes the prefix so targets cannot change each
	 * other's table names.
	 */
	private function connection_key(): string {
		$identity = '';
		foreach ( array( $this->pair_uuid(), $this->db_host(), $this->db_name(), $this->db_user(), $this->db_password(), $this->prefix() ) as $value ) {
			$identity .= strlen( $value ) . ':' . $value;
		}
		return hash( 'sha256', $identity );
	}

	/**
	 * Whether this request already holds an open connection to this target, which others may share.
	 */
	public function connected(): bool {
		$key = $this->connection_key();
		return isset( self::$connections[ $key ] ) && self::$connections[ $key ]->ready;
	}

	/**
	 * Close this target's pooled connection and take it out of the pool, so the next connect() opens a new one.
	 * Only for a caller that opened it itself and kept no other reference, such as the background check's
	 * signal read (idle cost review, 2026-12-23, finding 2): a connection someone else got first is never
	 * passed to release().
	 */
	public function release(): void {
		$key = $this->connection_key();
		if ( isset( self::$connections[ $key ] ) ) {
			$db = self::$connections[ $key ];
			unset( self::$connections[ $key ] );
			$db->release();
		}
	}

	/**
	 * Open a connection to the staging database with the staging prefix.
	 *
	 * @param int $timeout Seconds to wait for the server, 0 for PHP's default. Only a check that must not hang sets it.
	 * @throws StagingFailure When the database cannot be reached.
	 */
	public function connect( int $timeout = 0 ): StagingDb {
		$key = $this->connection_key();
		if ( isset( self::$connections[ $key ] ) && self::$connections[ $key ]->ready ) {
			return self::$connections[ $key ];
		}
		if ( $timeout > 0 && ! StagingDb::reachable( $this->db_host(), $this->db_name(), $this->db_user(), $this->db_password(), $timeout ) ) {
			throw new StagingFailure( __( 'The staging database cannot be reached.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$db = StagingDb::connect( $this->db_host(), $this->db_name(), $this->db_user(), $this->db_password() );
		if ( null === $db ) {
			throw new StagingFailure( __( 'The staging database cannot be reached.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$db->set_prefix( $this->prefix() );
		$db->retain_for_request();
		self::$connections[ $key ] = $db;
		return $db;
	}

	/**
	 * Whether a table belongs to this staging site.
	 *
	 * It must carry the staging prefix, and when the staging site shares the
	 * live database it must not also carry the live prefix.
	 *
	 * @param string $table       Table name.
	 * @param string $live_prefix Live table prefix.
	 */
	public function owns_table( string $table, string $live_prefix ): bool {
		if ( '' === $this->prefix() || 0 !== strpos( $table, $this->prefix() ) ) {
			return false;
		}
		if ( $this->shares_live_database() ) {
			// Live tables without a prefix cannot be told apart from staging's in one database.
			if ( '' === $live_prefix ) {
				return false;
			}
			// Without regard to case: on a server with lower_case_table_names, WP_ and wp_ name the same tables.
			return 0 !== stripos( $table, $live_prefix ) && 0 !== stripos( $live_prefix, $this->prefix() );
		}
		return true;
	}
}
