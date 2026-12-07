<?php
/**
 * Who may use StageBridge.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The one access rule for every screen and REST route.
 *
 * The post adapters write content with HTML filtering (kses) switched off,
 * so anything that can plan, approve, resolve or run a job requires both
 * manage_options and unfiltered_html for the current user, on every
 * request. Every REST request must also carry a valid StageBridge nonce,
 * whatever the authentication method, so a stolen application password or
 * a forged cross site request cannot run a job.
 */
final class Access {

	/**
	 * Nonce action of every StageBridge request.
	 */
	public const NONCE_ACTION = 'stagebridge_admin';

	/**
	 * Header the browser sends the nonce in.
	 */
	public const NONCE_HEADER = 'X-StageBridge-Nonce';

	/**
	 * Form field the nonce is sent in by the download form, which cannot set headers.
	 */
	public const NONCE_FIELD = 'stagebridge_nonce';

	/**
	 * Whether the current user has both capabilities.
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' );
	}

	/**
	 * Permission callback of every REST route.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public static function rest( \WP_REST_Request $request ) {
		if ( ! self::can_manage() ) {
			return new \WP_Error(
				'stagebridge_forbidden',
				__( 'Only administrators who may publish unfiltered HTML can use StageBridge.', 'stagebridge' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return self::verify( $request->get_header( self::NONCE_HEADER ) );
	}

	/**
	 * Permission callback of the download route, a form POST that cannot set headers.
	 *
	 * The same two capabilities, and the same nonce taken from the header or
	 * from the POST body. Never from the URL, so a download link cannot be
	 * shared or replayed from browser history.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public static function rest_form( \WP_REST_Request $request ) {
		if ( ! self::can_manage() ) {
			return new \WP_Error(
				'stagebridge_forbidden',
				__( 'Only administrators who may publish unfiltered HTML can use StageBridge.', 'stagebridge' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$nonce = $request->get_header( self::NONCE_HEADER );
		if ( ! is_string( $nonce ) || '' === $nonce ) {
			$body  = $request->get_body_params();
			$nonce = isset( $body[ self::NONCE_FIELD ] ) && is_string( $body[ self::NONCE_FIELD ] ) ? $body[ self::NONCE_FIELD ] : null;
		}
		return self::verify( $nonce );
	}

	/**
	 * Check a StageBridge nonce.
	 *
	 * @param mixed $nonce Nonce as received.
	 * @return true|\WP_Error
	 */
	private static function verify( $nonce ) {
		if ( ! is_string( $nonce ) || '' === $nonce || false === wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return new \WP_Error(
				'stagebridge_invalid_nonce',
				__( 'Your session has expired. Reload the page and try again.', 'stagebridge' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Stop a screen for users missing either capability.
	 */
	public static function screen(): void {
		if ( ! self::can_manage() ) {
			wp_die(
				esc_html__( 'Only administrators who may publish unfiltered HTML can use StageBridge.', 'stagebridge' ),
				esc_html__( 'Access denied', 'stagebridge' ),
				array( 'response' => 403 )
			);
		}
	}
}
