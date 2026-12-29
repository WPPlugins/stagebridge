<?php
/**
 * Hands one approved adapter call to the staging site's own WordPress.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Admin\Access;
use StageBridge\Kernel\DestinationChanged;
use StageBridge\Staging\StagingTarget;

defined( 'ABSPATH' ) || exit;

/**
 * Client of AdapterRuntimeController for one adapter type of a same host pair.
 *
 * Like StagingLogin it delegates the current administrator with a random,
 * short-lived, single-use nonce that the destination stores only as a hash.
 * The HTTP body carries only the nonce; the type, method and approved
 * arguments are written straight into the destination's options table by
 * this authenticated request. The ticket is removed after the call, also on
 * timeouts and refusals. Expired tickets of crashed callers are swept here,
 * a bounded number at a time and at most once per TTL across requests.
 */
final class AdapterRuntimeClient {

	/** Seconds a call waits for the destination unless the caller gives less. */
	public const TIMEOUT = 20.0;

	/** Fewest seconds a call waits, whatever the caller gives. */
	public const MIN_TIMEOUT = 3.0;

	/**
	 * Destination connection.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Validated same host target.
	 *
	 * @var StagingTarget
	 */
	private $target;

	/**
	 * Destination pair ID.
	 *
	 * @var int
	 */
	private $pair_id;

	/**
	 * Adapter type every ticket names.
	 *
	 * @var string
	 */
	private $type;

	/**
	 * The coordinator site's "home" and "siteurl", for PairUrls on the destination.
	 *
	 * @var array<string,string>
	 */
	private $partner_urls;

	/**
	 * Constructor.
	 *
	 * @param \wpdb                $db           Destination database.
	 * @param StagingTarget        $target       Validated same host target.
	 * @param int                  $pair_id      Destination pair ID.
	 * @param string               $type         Registered module adapter type. Required.
	 * @param array<string,string> $partner_urls The coordinator site's "home" and "siteurl".
	 * @throws \InvalidArgumentException When the type is empty or malformed.
	 */
	public function __construct( \wpdb $db, StagingTarget $target, int $pair_id, string $type, array $partner_urls = array() ) {
		if ( 1 !== preg_match( '/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/D', $type ) || strlen( $type ) > 64 ) {
			throw new \InvalidArgumentException( 'The adapter runtime needs the adapter type.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$this->db           = $db;
		$this->target       = $target;
		$this->pair_id      = $pair_id;
		$this->type         = $type;
		$this->partner_urls = $partner_urls;
	}

	/**
	 * HTTP status of the last call: 0 when no response came back, -1 when no ticket could be written.
	 *
	 * @var int
	 */
	private $last_status = 0;

	/**
	 * Whether the last call ended because the destination did not answer in time.
	 *
	 * @var bool
	 */
	private $last_timed_out = false;

	/**
	 * Whether the last call was a write the destination also checked.
	 *
	 * @var bool
	 */
	private $last_checked = false;

	/**
	 * Whether the last call was a write the destination also checked, at the end of the same request. False says nothing about the write.
	 */
	public function last_checked(): bool {
		return $this->last_checked;
	}

	/**
	 * HTTP status of the last call: 0 when no response came back, -1 when no ticket could be written.
	 */
	public function last_status(): int {
		return $this->last_status;
	}

	/**
	 * Whether the last call ended because the destination did not answer in time.
	 */
	public function last_timed_out(): bool {
		return $this->last_timed_out;
	}

	/**
	 * The record both sites keep of one group of save events.
	 *
	 * @param string $run ID of the group.
	 */
	public function save_events_run( string $run ): SaveEventsRun {
		return new SaveEventsRun( $this->db, $this->db->prefix . 'options', $run );
	}

	/**
	 * Adapter type this client calls.
	 */
	public function type(): string {
		return $this->type;
	}

	/**
	 * Invoke one allowed method after the kernel's checks.
	 *
	 * @param string              $method One of AdapterRuntimeController::METHODS.
	 * @param array<string,mixed> $args   Approved arguments.
	 * @param float|null          $timeout Seconds to wait for the destination, between MIN_TIMEOUT and TIMEOUT; null for TIMEOUT.
	 * @return mixed Destination result.
	 * @throws \InvalidArgumentException When the method is not allowed.
	 * @throws \RuntimeException When authorization or the destination runtime fails.
	 * @throws DestinationChanged When the destination changed since the coordinator read it.
	 */
	public function call( string $method, array $args = array(), ?float $timeout = null ) {
		if ( ! in_array( $method, AdapterRuntimeController::METHODS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown adapter runtime method.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( ! Access::can_manage() ) {
			throw new \RuntimeException( esc_html__( 'Plugin data work requires manage_options and unfiltered_html on both sites.', 'stagebridge' ) );
		}
		$this->last_status    = -1;
		$this->last_timed_out = false;
		$this->last_checked   = false;
		$db                   = $this->db;
		AdapterRuntimeController::sweep( $db );

		$user   = wp_get_current_user();
		$nonce  = bin2hex( random_bytes( 32 ) );
		$name   = AdapterRuntimeController::ticket_name( $nonce );
		$table  = $db->prefix . 'options';
		$record = array(
			'user_id'    => $user->ID,
			'user_login' => $user->user_login,
			'pair_id'    => $this->pair_id,
			'pair_uuid'  => $this->target->pair_uuid(),
			'expires'    => time() + AdapterRuntimeController::TTL,
			'type'       => $this->type,
			'method'     => $method,
			'args'       => $args,
			'partner'    => $this->partner_urls,
		);
		$saved  = $db->query( $db->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $table, $name, AdapterRuntimeController::ticket_value( $record ), 'no' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A short-lived destination ticket for approved work, not a new queue or engine.
		if ( 1 !== $saved ) {
			throw new \RuntimeException( esc_html__( 'The destination could not authorize plugin data work.', 'stagebridge' ) );
		}

		$headers = array();
		if ( '' !== $this->target->http_auth_user() ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( $this->target->http_auth_user() . ':' . $this->target->http_auth_password() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Same host staging HTTP authentication; never included in jobs or logs.
		}
		try {
			$response = wp_remote_post(
				untrailingslashit( $this->target->url() ) . '/?rest_route=/stagebridge/v1' . AdapterRuntimeController::ROUTE,
				array(
					'body'        => array( 'nonce' => $nonce ),
					'headers'     => $headers,
					'timeout'     => null === $timeout ? self::TIMEOUT : min( self::TIMEOUT, max( self::MIN_TIMEOUT, $timeout ) ),
					'redirection' => 0,
					'sslverify'   => true,
				)
			);
		} finally {
			// Also after timeouts and refusals: unused bearer tickets never accumulate.
			$db->query( $db->prepare( 'DELETE FROM %i WHERE option_name = %s', $table, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Remove only this call's ticket.
		}

		$this->last_status    = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$this->last_timed_out = is_wp_error( $response ) && 1 === preg_match( '/timed out|cURL error 28/i', $response->get_error_message() );
		if ( ! is_wp_error( $response ) && 409 === wp_remote_retrieve_response_code( $response ) ) {
			$error = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $error ) && is_string( $error['message'] ?? null ) ) {
				if ( AdapterRuntimeController::ERROR_CHANGED === ( $error['code'] ?? '' ) ) {
					throw new DestinationChanged( esc_html( $error['message'] ) );
				}
				throw new \RuntimeException( esc_html( $error['message'] ) );
			}
		}
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			throw new \RuntimeException( esc_html__( 'The staging site refused the plugin data request. Check that StageBridge and the plugin are active there and that your matching staging administrator has manage_options and unfiltered_html.', 'stagebridge' ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! array_key_exists( 'result', $data ) ) {
			throw new \RuntimeException( esc_html__( 'The staging site did not return a verifiable result for the plugin data request.', 'stagebridge' ) );
		}
		if ( true === ( $args['check'] ?? null ) ) {
			// Taken away in the same step: staging's word counts once. No row, or no answer from the database, means not checked.
			$this->last_checked = 1 === $db->query( $db->prepare( 'DELETE FROM %i WHERE option_name = %s', $table, AdapterRuntimeController::checked_name( $nonce ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only this call's row.
		}
		return $data['result'];
	}
}
