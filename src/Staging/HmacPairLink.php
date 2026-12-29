<?php
/**
 * Signed requests from staging to live, HMAC SHA-256 with the pair link secret.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Contracts\PairLink;
use StageBridge\Database\Schema;
use StageBridge\Deploy\Refusal;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Uuid;

defined( 'ABSPATH' ) || exit;

/**
 * Signs on staging and verifies on live.
 *
 * Live refuses a bad signature, a timestamp older than five minutes or more
 * than one minute ahead, a nonce it has seen, and a pair that is not an
 * active same host live pair. The nonce is only recorded after the signature
 * is right, so an outsider cannot fill the table, and rows are removed once
 * they could no longer be replayed.
 */
final class HmacPairLink implements PairLink {

	/**
	 * Seconds a signed request stays valid.
	 */
	public const MAX_AGE = 300;

	/**
	 * Seconds a timestamp may be ahead of live's clock.
	 */
	public const MAX_AHEAD = 60;

	/**
	 * Lease key prefix of used nonces.
	 */
	public const NONCE_PREFIX = 'pairlink:';

	/**
	 * Gives the pair UUID and secret of this staging site, or null.
	 *
	 * @var callable(): (array{pair_uuid: string, secret: string}|null)
	 */
	private $credentials;

	/**
	 * Live pairs.
	 *
	 * @var PairStore
	 */
	private $pairs;

	/**
	 * Secrets.
	 *
	 * @var PairLinkSecret
	 */
	private $secrets;

	/**
	 * Leases, which hold the used nonces.
	 *
	 * @var LeaseManager
	 */
	private $leases;

	/**
	 * Live database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Schema.
	 *
	 * @var Schema
	 */
	private $schema;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param callable(): (array{pair_uuid: string, secret: string}|null) $credentials This staging site's pair UUID and secret.
	 * @param PairStore                                                   $pairs       Live pairs.
	 * @param PairLinkSecret                                              $secrets     Secrets.
	 * @param LeaseManager                                                $leases      Leases.
	 * @param \wpdb                                                       $wpdb        Live database.
	 * @param Schema                                                      $schema      Schema.
	 * @param Clock                                                       $clock       Clock.
	 */
	public function __construct( callable $credentials, PairStore $pairs, PairLinkSecret $secrets, LeaseManager $leases, \wpdb $wpdb, Schema $schema, Clock $clock ) {
		$this->credentials = $credentials;
		$this->pairs       = $pairs;
		$this->secrets     = $secrets;
		$this->leases      = $leases;
		$this->wpdb        = $wpdb;
		$this->schema      = $schema;
		$this->clock       = $clock;
	}

	/**
	 * The pair UUID and secret in the option live wrote into this site.
	 *
	 * @return array{pair_uuid: string, secret: string}|null
	 */
	public static function option_credentials(): ?array {
		global $wpdb;
		// Live writes the row directly, also when Reconnect makes a new secret. An object cache of staging can still hold the old one.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, PairLinkSecret::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read past the object cache on purpose.
		$value = is_string( $value ) ? json_decode( $value, true ) : null;
		if ( ! is_array( $value ) || ! is_string( $value['pair_uuid'] ?? null ) || ! is_string( $value['secret'] ?? null ) ) {
			return null;
		}
		return array(
			'pair_uuid' => $value['pair_uuid'],
			'secret'    => $value['secret'],
		);
	}

	/**
	 * Sign a request on staging.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route path.
	 * @param string               $body   Raw request body.
	 * @param array<string, mixed> $query Query arguments.
	 * @return array<string, string> Headers to send.
	 * @throws Refusal When this site has no pair link secret.
	 */
	public function sign( string $method, string $route, string $body, array $query = array() ): array {
		$credentials = ( $this->credentials )();
		if ( null === $credentials || 1 !== preg_match( '/^[0-9a-f]{64}$/', $credentials['secret'] ) ) {
			throw new Refusal( __( 'This site is not linked to a live site.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$timestamp = (string) (int) $this->clock->now();
		$nonce     = rtrim( strtr( base64_encode( random_bytes( 24 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL safe encoding of random bytes.
		return array(
			self::HEADER_PAIR      => $credentials['pair_uuid'],
			self::HEADER_TIMESTAMP => $timestamp,
			self::HEADER_NONCE     => $nonce,
			self::HEADER_SIGNATURE => self::signature( $credentials['secret'], $method, $route, $body, $timestamp, $nonce, $credentials['pair_uuid'], $query ),
		);
	}

	/**
	 * Verify a request on live. Consumes the nonce.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $route   Route path.
	 * @param string                $body    Raw request body.
	 * @param array<string, string> $headers Header values by the header constants.
	 * @param array<string, mixed>  $query   Query arguments.
	 * @return Pair The live pair the request belongs to.
	 * @throws Refusal When anything is wrong.
	 */
	public function verify( string $method, string $route, string $body, array $headers, array $query = array() ): Pair {
		$uuid      = (string) ( $headers[ self::HEADER_PAIR ] ?? '' );
		$timestamp = (string) ( $headers[ self::HEADER_TIMESTAMP ] ?? '' );
		$nonce     = (string) ( $headers[ self::HEADER_NONCE ] ?? '' );
		$given     = (string) ( $headers[ self::HEADER_SIGNATURE ] ?? '' );
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid )
			|| 1 !== preg_match( '/^[0-9]{1,12}$/', $timestamp )
			|| 1 !== preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $nonce )
			|| 1 !== preg_match( '/^[0-9a-f]{64}$/', $given ) ) {
			throw self::refused();
		}

		$now  = (int) $this->clock->now();
		$time = (int) $timestamp;
		if ( $time < $now - self::MAX_AGE || $time > $now + self::MAX_AHEAD ) {
			throw self::refused();
		}

		$pair   = $this->pairs->find_by_uuid( $uuid );
		$secret = null === $pair ? null : $this->secrets->secret_of( $pair );
		if ( null === $pair || null === $secret || ! $pair->same_host || Pair::ROLE_LIVE !== $pair->role || Pair::STATUS_ACTIVE !== $pair->status || ! isset( $pair->security_meta['target'] ) ) {
			throw self::refused();
		}

		$expected = self::signature( $secret, $method, $route, $body, $timestamp, $nonce, $uuid, $query );
		if ( ! hash_equals( $expected, $given ) ) {
			throw self::refused();
		}

		$this->forget_old( $now );
		$key = self::NONCE_PREFIX . substr( hash( 'sha256', $uuid . ':' . $nonce ), 0, 40 );
		if ( ! $this->leases->acquire( $key, Uuid::v4(), self::MAX_AGE + self::MAX_AHEAD + 60 ) ) {
			throw self::refused();
		}
		return $pair;
	}

	/**
	 * The signature of one request.
	 *
	 * @param string               $secret    Secret.
	 * @param string               $method    Method.
	 * @param string               $route     Route path.
	 * @param string               $body      Body.
	 * @param string               $timestamp Timestamp.
	 * @param string               $nonce     Nonce.
	 * @param string               $uuid      Pair UUID.
	 * @param array<string, mixed> $query Query arguments.
	 */
	public static function signature( string $secret, string $method, string $route, string $body, string $timestamp, string $nonce, string $uuid, array $query = array() ): string {
		return hash_hmac(
			'sha256',
			implode( "\n", array( 'stagebridge-pair-link-v1', strtoupper( $method ), $route, hash( 'sha256', $body ), $timestamp, $nonce, $uuid, self::canonical_query( $query ) ) ),
			$secret
		);
	}

	/**
	 * Query arguments sorted by key, each key and value percent encoded.
	 *
	 * @param array<string, mixed> $query Query arguments.
	 */
	public static function canonical_query( array $query ): string {
		ksort( $query );
		$parts = array();
		foreach ( $query as $key => $value ) {
			$parts[] = rawurlencode( (string) $key ) . '=' . rawurlencode( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) );
		}
		return implode( '&', $parts );
	}

	/**
	 * Remove nonces that are too old to be replayed.
	 *
	 * @param int $now Now.
	 */
	private function forget_old( int $now ): void {
		$wpdb  = $this->wpdb;
		$table = $this->schema->table( 'leases' );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Leases are never cached.
			$wpdb->prepare(
				'DELETE FROM %i WHERE lease_key LIKE %s AND expires_at < %s',
				$table,
				$wpdb->esc_like( self::NONCE_PREFIX ) . '%',
				UtcDatetime::format( $now )
			)
		);
	}

	/**
	 * One refusal for every reason, so a caller learns nothing about which check failed. Staging shows it to the person who updates a plugin there.
	 */
	private static function refused(): Refusal {
		return new Refusal( __( 'Live does not recognise this staging site. Open the StageBridge settings on live and press Reconnect staging, then try again.', 'stagebridge' ), 403 );
	}
}
