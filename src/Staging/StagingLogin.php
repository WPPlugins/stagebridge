<?php
/**
 * One time sign in tokens for opening staging from live.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Deploy\Refusal;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Staging\Configure\SafetyProfile;
use StageBridge\Staging\Database\SchemaGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Signs the current administrator into a same host staging site.
 *
 * Staging has its own salts, so the live login cookie does not work there.
 * Live makes a random token, writes only its SHA-256 into the staging
 * options table (with the user ID, the user login, the pair UUID and an
 * expiry two minutes away) and hands the token to the browser, which posts
 * it to staging's wp-login.php. The staging safety plugin redeems it once.
 *
 * The token never goes in a URL, a log, a job or the live database. A user
 * gets at most MAX_PER_WINDOW tokens per window, a new token replaces the user's
 * previous one, and only a user with manage_options and unfiltered_html on
 * live, who is the same user (ID and login) on staging, gets one.
 */
final class StagingLogin {

	/**
	 * Seconds a token stays valid.
	 */
	public const TTL = 120;

	/**
	 * Most tokens one user may get per window.
	 *
	 * Enough for an administrator switching between the sites all day, about
	 * three opens a minute for ten minutes. It bounds how often one signed in
	 * user can make live write to the staging database, nothing more: every
	 * token is 256 random bits, redeemed once, and replaces the user's last.
	 * Five were allowed before, which a person testing hit within the hour.
	 */
	public const MAX_PER_WINDOW = 30;

	/**
	 * Rate limit window in seconds.
	 */
	public const WINDOW = 600;

	/**
	 * Option name prefix on staging, followed by the first 32 hex digits of the token hash.
	 */
	public const OPTION_PREFIX = 'stagebridge_open_';

	/**
	 * Login action on staging.
	 */
	public const ACTION = 'stagebridge_open';

	/**
	 * POST field carrying the token.
	 */
	public const FIELD = 'stagebridge_token';

	/**
	 * Transient prefix of the per user rate limit, followed by the user ID.
	 */
	public const RATE_TRANSIENT = 'stagebridge_open_rate_';

	/**
	 * Staging service.
	 *
	 * @var StagingService
	 */
	private $service;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param StagingService $service Staging service.
	 * @param Clock          $clock   Clock.
	 */
	public function __construct( StagingService $service, Clock $clock ) {
		$this->service = $service;
		$this->clock   = $clock;
	}

	/**
	 * Make a token for a user and a pair, and write its hash into staging.
	 *
	 * @param int      $pair_id Live pair ID.
	 * @param \WP_User $user    User to sign in, the current user.
	 * @return array{url: string, field: string, token: string, expires_in: int}
	 * @throws Refusal When the user may not, the pair is not ready, the user differs on staging or too many tokens were asked for.
	 */
	public function issue( int $pair_id, \WP_User $user ): array {
		if ( ! user_can( $user, 'manage_options' ) || ! user_can( $user, 'unfiltered_html' ) ) {
			throw new Refusal( __( 'Only administrators who may publish unfiltered HTML can open staging.', 'stagebridge' ), 403 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		$pair = $this->service->pair( $pair_id );
		if ( null === $pair || ! $pair->same_host || Pair::ROLE_LIVE !== $pair->role || Pair::STATUS_ACTIVE !== $pair->status || ! isset( $pair->security_meta['target'] ) ) {
			throw new Refusal( __( 'This staging site does not exist or is not ready yet.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		$now    = (int) $this->clock->now();
		$recent = $this->recent( $user->ID, $now );
		if ( count( $recent ) >= self::MAX_PER_WINDOW ) {
			$minutes = max( 1, (int) ceil( ( min( $recent ) + self::WINDOW - $now ) / 60 ) );
			$message = sprintf(
				/* translators: 1: number of times staging was opened, 2: number of minutes to wait. */
				_n( 'Staging was opened %1$d times in the last 10 minutes. Try again in %2$d minute.', 'Staging was opened %1$d times in the last 10 minutes. Try again in %2$d minutes.', $minutes, 'stagebridge' ),
				count( $recent ),
				$minutes
			);
			throw new Refusal( $message, 429 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		$target = $this->service->target_of( $pair );
		if ( self::linked_part( $target->root() ) ) {
			throw new Refusal( __( 'The staging folder uses a symbolic link that StageBridge does not follow, so StageBridge cannot sign you in. Log in on staging instead.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$plugin = self::safety_path( $target->root() );
		if ( null === $plugin || false === strpos( (string) file_get_contents( $plugin ), 'function redeem_token' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the staging safety plugin StageBridge wrote.
			throw new Refusal( __( 'This staging site was created by an earlier version of StageBridge and cannot sign you in. Log in on staging, or remove it and create it again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$token  = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL safe encoding of random bytes.
		$hash   = hash( 'sha256', $token );
		$record = array(
			'hash'       => $hash,
			'user_id'    => $user->ID,
			'user_login' => $user->user_login,
			'pair_uuid'  => $pair->pair_uuid,
			'expires'    => $now + self::TTL,
		);

		try {
			$db = $target->connect();
			SchemaGuard::check_connection( $target, $db, $this->service->live_db() );
		} catch ( StagingFailure $e ) {
			if ( isset( $db ) ) {
				$db->close();
			}
			throw new Refusal( $e->getMessage(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		try {
			$prefix = $target->prefix();
			$live   = $this->service->live_table_prefix();
			foreach ( array( 'options', 'users' ) as $table ) {
				if ( ! $target->owns_table( $prefix . $table, $live ) ) {
					throw new Refusal( __( 'StageBridge refused to write a table without the staging prefix.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
			}

			$login = $db->get_var( $db->prepare( 'SELECT user_login FROM %i WHERE ID = %d', $prefix . 'users', $user->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging users table.
			if ( ! is_string( $login ) || ! hash_equals( $user->user_login, $login ) ) {
				throw new Refusal( __( 'Your user does not exist on staging with the same ID and name, so StageBridge cannot sign you in there. Log in on staging with a staging user instead.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}

			$this->forget_old( $db, $prefix . 'options', $user->ID, $now );
			$saved = $db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table, read past any cache by the safety plugin.
				$db->prepare(
					'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)',
					$prefix . 'options',
					self::OPTION_PREFIX . substr( $hash, 0, 32 ),
					(string) wp_json_encode( $record ),
					'no'
				)
			);
		} finally {
			$db->close();
		}
		if ( false === $saved ) {
			throw new Refusal( __( 'StageBridge could not prepare the staging sign in. Try again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		$recent[] = $now;
		set_transient( self::RATE_TRANSIENT . $user->ID, $recent, self::WINDOW );

		return array(
			'url'        => trailingslashit( $target->url() ) . '?' . self::ACTION . '=1',
			'field'      => self::FIELD,
			'token'      => $token,
			'expires_in' => self::TTL,
		);
	}

	/**
	 * Resolve the fixed safety file without following links below staging.
	 *
	 * @param string $root Staging root (host-managed root links are allowed).
	 * @return string|null Contained regular file, or null.
	 */
	private static function safety_path( string $root ): ?string {
		$root = realpath( $root );
		if ( false === $root ) {
			return null;
		}
		if ( self::linked_part( $root ) ) {
			return null;
		}
		$path = $root . '/wp-content/mu-plugins/' . SafetyProfile::FILE;
		$real = realpath( $path );
		return false !== $real && 0 === strpos( $real, rtrim( $root, '/' ) . '/' ) && is_file( $real ) ? $real : null;
	}

	/**
	 * Whether wp-content, mu-plugins or the safety file below the staging root is a symbolic link.
	 *
	 * @param string $root Staging root (host-managed root links are allowed).
	 */
	private static function linked_part( string $root ): bool {
		$path = realpath( $root );
		if ( false === $path ) {
			return false;
		}
		foreach ( array( 'wp-content', 'mu-plugins', SafetyProfile::FILE ) as $part ) {
			$path .= '/' . $part;
			clearstatcache( true, $path );
			if ( is_link( $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Times this user got a token within the window.
	 *
	 * @param int $user_id User ID.
	 * @param int $now     Now.
	 * @return list<int>
	 */
	private function recent( int $user_id, int $now ): array {
		$times = get_transient( self::RATE_TRANSIENT . $user_id );
		$times = is_array( $times ) ? $times : array();
		return array_values(
			array_filter(
				array_map( 'intval', $times ),
				static function ( int $time ) use ( $now ): bool {
					return $time > $now - self::WINDOW;
				}
			)
		);
	}

	/**
	 * Delete expired tokens and the user's previous token on staging.
	 *
	 * @param \wpdb  $db      Staging database.
	 * @param string $table   Staging options table.
	 * @param int    $user_id User ID.
	 * @param int    $now     Now.
	 */
	private function forget_old( \wpdb $db, string $table, int $user_id, int $now ): void {
		$rows = $db->get_results( $db->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s', $table, $db->esc_like( self::OPTION_PREFIX ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$record = json_decode( (string) $row['option_value'], true );
			if ( ! is_array( $record ) || (int) ( $record['expires'] ?? 0 ) < $now || (int) ( $record['user_id'] ?? 0 ) === $user_id ) {
				$db->query( $db->prepare( 'DELETE FROM %i WHERE option_name = %s', $table, (string) $row['option_name'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
			}
		}
	}
}
