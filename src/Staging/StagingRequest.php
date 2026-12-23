<?php
/**
 * What a person asked for when creating a staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * A validated, immutable request for a same host staging site.
 *
 * Builders reject anything unsafe on their own: folder names that could
 * leave the live folder or shadow WordPress, URLs that are not a plain
 * origin, table prefixes with characters SQL would need to quote. Checks
 * that need the live site (prefix collisions, existing folders, database
 * access) belong to the preflight.
 *
 * Secrets (the database password and the HTTP authentication password) are
 * kept apart from to_array(), so they can be stored encrypted.
 *
 * The database is chosen automatically by default: the preflight looks for a
 * separate database it can use with the live site's own credentials and
 * otherwise uses the live database with a table prefix. A separate database
 * can also use the live password without the browser ever sending it, and an
 * empty table prefix lets the preflight choose a free one.
 */
final class StagingRequest {

	public const SUBFOLDER = Topology::SUBFOLDER;
	public const SUBDOMAIN = Topology::SUBDOMAIN;

	public const DATABASE_AUTO = 'auto';

	public const EMAIL_SUPPRESS = 'suppress';
	public const EMAIL_REDIRECT = 'redirect';

	/**
	 * Folder names a subfolder staging site can never use.
	 */
	private const RESERVED_SLUGS = array( 'wp-admin', 'wp-content', 'wp-includes', 'cgi-bin', 'wp-json', 'feed', 'xmlrpc', 'uploads' );

	/**
	 * Subfolder or subdomain.
	 *
	 * @var string
	 */
	private $topology;

	/**
	 * Subfolder name.
	 *
	 * @var string
	 */
	private $slug = '';

	/**
	 * Subdomain URL, without a trailing slash.
	 *
	 * @var string
	 */
	private $url = '';

	/**
	 * Absolute subdomain folder, without a trailing slash.
	 *
	 * @var string
	 */
	private $path = '';

	/**
	 * Separate database or table prefix, empty until chosen.
	 *
	 * @var string
	 */
	private $database = '';

	/**
	 * Database host.
	 *
	 * @var string
	 */
	private $db_host = '';

	/**
	 * Database name.
	 *
	 * @var string
	 */
	private $db_name = '';

	/**
	 * Database user.
	 *
	 * @var string
	 */
	private $db_user = '';

	/**
	 * Database password.
	 *
	 * @var string
	 */
	private $db_password = '';

	/**
	 * Whether a separate database uses the live database password, filled in on the server.
	 *
	 * @var bool
	 */
	private $db_live_password = false;

	/**
	 * Table prefix, empty until chosen.
	 *
	 * @var string
	 */
	private $prefix = '';

	/**
	 * Label.
	 *
	 * @var string
	 */
	private $label = '';

	/**
	 * Email handling on staging.
	 *
	 * @var string
	 */
	private $email = self::EMAIL_SUPPRESS;

	/**
	 * Address redirected email goes to.
	 *
	 * @var string
	 */
	private $email_redirect = '';

	/**
	 * HTTP authentication user, empty for none.
	 *
	 * @var string
	 */
	private $http_auth_user = '';

	/**
	 * HTTP authentication password.
	 *
	 * @var string
	 */
	private $http_auth_password = '';

	/**
	 * Use a builder.
	 *
	 * @param string $topology Subfolder or subdomain.
	 */
	private function __construct( string $topology ) {
		$this->topology = $topology;
	}

	/**
	 * Staging in a folder of the live site, for example example.org/staging.
	 *
	 * @param string $slug Folder name: lowercase letters, digits, hyphens and underscores.
	 * @throws \InvalidArgumentException When the name is unsafe.
	 */
	public static function subfolder( string $slug ): self {
		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,39}$/D', $slug ) || in_array( $slug, self::RESERVED_SLUGS, true ) || 0 === strpos( $slug, 'wp-' ) ) {
			throw new \InvalidArgumentException( 'The staging folder name must be 1 to 40 lowercase letters, digits, hyphens or underscores and must not be a WordPress folder.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$request       = new self( self::SUBFOLDER );
		$request->slug = $slug;
		return $request;
	}

	/**
	 * Staging at its own subdomain, served from a folder the host points it at.
	 *
	 * @param string $url  Origin of the staging site, for example https://staging.example.org.
	 * @param string $path Absolute folder the subdomain serves.
	 * @throws \InvalidArgumentException When the URL or folder is unusable.
	 */
	public static function subdomain( string $url, string $path ): self {
		$request       = new self( self::SUBDOMAIN );
		$request->url  = self::origin( $url );
		$request->path = self::absolute( $path );
		return $request;
	}

	/**
	 * Let the preflight choose: a separate database when one can be used, the live database with a table prefix otherwise.
	 */
	public function with_automatic_database(): self {
		$copy                   = clone $this;
		$copy->database         = self::DATABASE_AUTO;
		$copy->db_host          = '';
		$copy->db_name          = '';
		$copy->db_user          = '';
		$copy->db_password      = '';
		$copy->db_live_password = false;
		$copy->prefix           = '';
		return $copy;
	}

	/**
	 * Use a separate database with the live database password, which the server fills in.
	 *
	 * @param string $host   Database host, optionally with a port or socket.
	 * @param string $name   Database name.
	 * @param string $user   Database user.
	 * @param string $prefix Table prefix inside that database, empty to let the preflight choose.
	 * @throws \InvalidArgumentException When a value is missing or unsafe.
	 */
	public function with_separate_database_live_password( string $host, string $name, string $user, string $prefix ): self {
		$copy                   = $this->with_separate_database( $host, $name, $user, '', $prefix );
		$copy->db_live_password = true;
		return $copy;
	}

	/**
	 * Use a separate database. Preferred.
	 *
	 * @param string $host     Database host, optionally with a port or socket.
	 * @param string $name     Database name.
	 * @param string $user     Database user.
	 * @param string $password Database password.
	 * @param string $prefix   Table prefix inside that database. May equal the live prefix. Empty to let the preflight choose.
	 * @throws \InvalidArgumentException When a value is missing or unsafe.
	 */
	public function with_separate_database( string $host, string $name, string $user, string $password, string $prefix ): self {
		if ( '' === trim( $host ) || '' === trim( $name ) || '' === trim( $user ) ) {
			throw new \InvalidArgumentException( 'A separate database needs a host, a name and a user.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $host . $name . $user ) || strlen( $name ) > 64 ) {
			throw new \InvalidArgumentException( 'The database settings contain characters that are not allowed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$copy                   = clone $this;
		$copy->database         = Topology::DATABASE_SEPARATE;
		$copy->db_host          = $host;
		$copy->db_name          = $name;
		$copy->db_user          = $user;
		$copy->db_password      = $password;
		$copy->db_live_password = false;
		$copy->prefix           = '' === $prefix ? '' : self::prefix( $prefix );
		return $copy;
	}

	/**
	 * Use the live database with a distinct table prefix. The fallback.
	 *
	 * @param string $prefix Table prefix, for example "sbs4k7q_". Empty to let the preflight choose.
	 * @throws \InvalidArgumentException When the prefix is unsafe.
	 */
	public function with_table_prefix( string $prefix ): self {
		$copy                   = clone $this;
		$copy->database         = Topology::DATABASE_PREFIX;
		$copy->db_host          = '';
		$copy->db_name          = '';
		$copy->db_user          = '';
		$copy->db_password      = '';
		$copy->db_live_password = false;
		$copy->prefix           = '' === $prefix ? '' : self::prefix( $prefix );
		return $copy;
	}

	/**
	 * The same request with the table prefix the preflight chose.
	 *
	 * @param string $prefix Table prefix.
	 * @throws \InvalidArgumentException When the prefix is unsafe.
	 */
	public function with_prefix( string $prefix ): self {
		$copy         = clone $this;
		$copy->prefix = self::prefix( $prefix );
		return $copy;
	}

	/**
	 * Label shown in lists.
	 *
	 * @param string $label Label.
	 */
	public function with_label( string $label ): self {
		$copy        = clone $this;
		$copy->label = substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $label ) ), 0, 191 );
		return $copy;
	}

	/**
	 * Email handling on staging: suppress (default) or redirect to one address.
	 *
	 * @param string $mode    One of the EMAIL_* constants.
	 * @param string $address Address for redirected email.
	 * @throws \InvalidArgumentException When the mode or address is invalid.
	 */
	public function with_email( string $mode, string $address = '' ): self {
		if ( self::EMAIL_SUPPRESS !== $mode && self::EMAIL_REDIRECT !== $mode ) {
			throw new \InvalidArgumentException( 'Email is either suppressed or redirected.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( self::EMAIL_REDIRECT === $mode && false === filter_var( $address, FILTER_VALIDATE_EMAIL ) ) {
			throw new \InvalidArgumentException( 'Redirected email needs a valid address.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$copy                 = clone $this;
		$copy->email          = $mode;
		$copy->email_redirect = self::EMAIL_REDIRECT === $mode ? $address : '';
		return $copy;
	}

	/**
	 * Ask for a user name and password before showing the staging site.
	 *
	 * @param string $user     User name, without a colon.
	 * @param string $password Password.
	 * @throws \InvalidArgumentException When either is unusable.
	 */
	public function with_http_auth( string $user, string $password ): self {
		if ( '' === $user || '' === $password || false !== strpos( $user, ':' ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $user . $password ) || strlen( $user ) > 64 ) {
			throw new \InvalidArgumentException( 'HTTP authentication needs a user name without a colon and a password.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$copy                     = clone $this;
		$copy->http_auth_user     = $user;
		$copy->http_auth_password = $password;
		return $copy;
	}

	/**
	 * Rebuild a request from to_array() and secrets(), validating every value again.
	 *
	 * @param array<string, mixed> $values  Public values.
	 * @param array<string, mixed> $secrets Secrets.
	 * @throws \InvalidArgumentException When a value is invalid.
	 */
	public static function from_array( array $values, array $secrets = array() ): self {
		$text = static function ( string $key, array $from ): string {
			return isset( $from[ $key ] ) && is_scalar( $from[ $key ] ) ? (string) $from[ $key ] : '';
		};

		$topology = $text( 'topology', $values );
		if ( self::SUBFOLDER === $topology ) {
			$request = self::subfolder( $text( 'slug', $values ) );
		} elseif ( self::SUBDOMAIN === $topology ) {
			$request = self::subdomain( $text( 'url', $values ), $text( 'path', $values ) );
		} else {
			throw new \InvalidArgumentException( 'Unknown staging topology.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$database = $text( 'database', $values );
		if ( self::DATABASE_AUTO === $database ) {
			$request = $request->with_automatic_database();
			if ( '' !== $text( 'prefix', $values ) ) {
				// The prefix the preflight showed: Create uses it and the preflight checks it again.
				$request = $request->with_prefix( $text( 'prefix', $values ) );
			}
		} elseif ( Topology::DATABASE_SEPARATE === $database && '1' === $text( 'db_live_password', $values ) ) {
			$request = $request->with_separate_database_live_password( $text( 'db_host', $values ), $text( 'db_name', $values ), $text( 'db_user', $values ), $text( 'prefix', $values ) );
		} elseif ( Topology::DATABASE_SEPARATE === $database ) {
			$request = $request->with_separate_database( $text( 'db_host', $values ), $text( 'db_name', $values ), $text( 'db_user', $values ), $text( 'db_password', $secrets ), $text( 'prefix', $values ) );
		} elseif ( Topology::DATABASE_PREFIX === $database ) {
			$request = $request->with_table_prefix( $text( 'prefix', $values ) );
		} elseif ( '' !== $database ) {
			throw new \InvalidArgumentException( 'Unknown database choice.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		if ( '' !== $text( 'label', $values ) ) {
			$request = $request->with_label( $text( 'label', $values ) );
		}
		if ( '' !== $text( 'email', $values ) ) {
			$request = $request->with_email( $text( 'email', $values ), $text( 'email_redirect', $values ) );
		}
		if ( '' !== $text( 'http_auth_user', $values ) ) {
			$request = $request->with_http_auth( $text( 'http_auth_user', $values ), $text( 'http_auth_password', $secrets ) );
		}
		return $request;
	}

	/**
	 * Every value except secrets.
	 *
	 * @return array<string, string>
	 */
	public function to_array(): array {
		return array(
			'topology'         => $this->topology,
			'slug'             => $this->slug,
			'url'              => $this->url,
			'path'             => $this->path,
			'database'         => $this->database,
			'db_host'          => $this->db_host,
			'db_name'          => $this->db_name,
			'db_user'          => $this->db_user,
			'db_live_password' => $this->db_live_password ? '1' : '',
			'prefix'           => $this->prefix,
			'label'            => $this->label,
			'email'            => $this->email,
			'email_redirect'   => $this->email_redirect,
			'http_auth_user'   => $this->http_auth_user,
		);
	}

	/**
	 * Secrets, kept apart from to_array().
	 *
	 * @return array<string, string>
	 */
	public function secrets(): array {
		return array(
			'db_password'        => $this->db_password,
			'http_auth_password' => $this->http_auth_password,
		);
	}

	/**
	 * Subfolder or subdomain.
	 */
	public function topology(): string {
		return $this->topology;
	}

	/**
	 * Code stored on the pair, for example "subfolder-prefix".
	 */
	public function topology_code(): string {
		return Topology::code( $this->topology, $this->database() );
	}

	/**
	 * Subfolder name, empty for subdomains.
	 */
	public function slug(): string {
		return $this->slug;
	}

	/**
	 * Subdomain URL, empty for subfolders.
	 */
	public function url(): string {
		return $this->url;
	}

	/**
	 * Subdomain folder, empty for subfolders.
	 */
	public function path(): string {
		return $this->path;
	}

	/**
	 * Separate database or table prefix.
	 *
	 * @throws \LogicException When no database was chosen.
	 */
	public function database(): string {
		if ( '' === $this->database ) {
			throw new \LogicException( 'Choose a separate database or a table prefix.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $this->database;
	}

	/**
	 * Whether a database choice was made.
	 */
	public function has_database(): bool {
		return '' !== $this->database;
	}

	/**
	 * Whether the preflight chooses the database.
	 */
	public function is_automatic(): bool {
		return self::DATABASE_AUTO === $this->database;
	}

	/**
	 * Whether a separate database uses the live database password.
	 */
	public function uses_live_password(): bool {
		return $this->db_live_password;
	}

	/**
	 * Whether a table prefix was chosen.
	 */
	public function has_prefix(): bool {
		return '' !== $this->prefix;
	}

	/**
	 * Database host of a separate database.
	 */
	public function db_host(): string {
		return $this->db_host;
	}

	/**
	 * Name of a separate database.
	 */
	public function db_name(): string {
		return $this->db_name;
	}

	/**
	 * User of a separate database.
	 */
	public function db_user(): string {
		return $this->db_user;
	}

	/**
	 * Password of a separate database.
	 */
	public function db_password(): string {
		return $this->db_password;
	}

	/**
	 * Table prefix, empty while the preflight still has to choose it.
	 *
	 * @throws \LogicException When no database was chosen.
	 */
	public function table_prefix(): string {
		$this->database();
		return $this->prefix;
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return $this->label;
	}

	/**
	 * Email handling.
	 */
	public function email_mode(): string {
		return $this->email;
	}

	/**
	 * Address redirected email goes to.
	 */
	public function email_redirect(): string {
		return $this->email_redirect;
	}

	/**
	 * HTTP authentication user, empty for none.
	 */
	public function http_auth_user(): string {
		return $this->http_auth_user;
	}

	/**
	 * HTTP authentication password.
	 */
	public function http_auth_password(): string {
		return $this->http_auth_password;
	}

	/**
	 * A plain http or https origin without a trailing slash.
	 *
	 * @param string $url URL.
	 * @throws \InvalidArgumentException When it is anything else.
	 */
	private static function origin( string $url ): string {
		$url = rtrim( $url, '/' );
		if ( 1 !== preg_match( '#^(https?)://([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+)(:[0-9]{1,5})?$#iD', $url ) ) {
			throw new \InvalidArgumentException( 'The staging URL must be an http or https address with a host name and nothing after it.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return strtolower( $url );
	}

	/**
	 * An absolute folder without "." or ".." segments, without a trailing slash.
	 *
	 * @param string $path Folder.
	 * @throws \InvalidArgumentException When it is anything else.
	 */
	private static function absolute( string $path ): string {
		$trimmed = rtrim( $path, '/' );
		if ( '' === $trimmed || '/' !== $path[0] || strlen( $path ) > 4096 || 1 === preg_match( '/[\x00-\x1F\x7F\\\\]/', $path ) ) {
			throw new \InvalidArgumentException( 'The staging folder must be an absolute path.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		foreach ( explode( '/', substr( $trimmed, 1 ) ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				throw new \InvalidArgumentException( 'The staging folder must not contain empty, "." or ".." segments.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
		}
		return $trimmed;
	}

	/**
	 * A table prefix of letters, digits and underscores, starting with a letter.
	 *
	 * @param string $prefix Prefix.
	 * @throws \InvalidArgumentException When it is anything else.
	 */
	private static function prefix( string $prefix ): string {
		if ( 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_]{0,31}$/D', $prefix ) ) {
			throw new \InvalidArgumentException( 'The table prefix must be 1 to 32 letters, digits or underscores and start with a letter.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $prefix;
	}
}
