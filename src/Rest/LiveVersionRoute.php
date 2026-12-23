<?php
/**
 * The one Community route live offers to its own staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Rest;

use StageBridge\Admin\Admin;
use StageBridge\Contracts\PairLink;
use StageBridge\Deploy\Refusal;
use StageBridge\Kernel\Uuid;
use StageBridge\Staging\LiveVersion;
use StageBridge\Staging\Pair;

defined( 'ABSPATH' ) || exit;

/**
 * GET /stagebridge/v1/staging-link/page: did live change this page after the two sites last matched?
 *
 * Only a request signed with the pair link secret is answered (PairLink), so there is no signed in user and no
 * nonce of WordPress: the signature names the pair, works once and expires after five minutes. A cookie or
 * nonce never counts and a staging site never serves the route (Daniel, 2026-12-22). It only reads. The one
 * thing written is the used nonce, in StageBridge's own leases table.
 *
 * The answer is a word and the address of StageBridge on live, never anything of the page itself.
 */
final class LiveVersionRoute {

	/**
	 * Route below the namespace.
	 */
	public const ROUTE = '/staging-link/page';

	/**
	 * Builds the pair link.
	 *
	 * @var callable(): PairLink
	 */
	private $link;

	/**
	 * Builds the comparison.
	 *
	 * @var callable(): LiveVersion
	 */
	private $versions;

	/**
	 * Whether this site is a staging site.
	 *
	 * @var bool
	 */
	private $on_staging;

	/**
	 * The live pair the signed request belongs to, set by the permission check.
	 *
	 * @var Pair|null
	 */
	private $pair;

	/**
	 * Constructor. Services are built on first use, so a refused request builds little.
	 *
	 * @param callable(): PairLink    $link       Builds the pair link.
	 * @param callable(): LiveVersion $versions   Builds the comparison.
	 * @param bool                    $on_staging Whether this site is a staging site.
	 */
	public function __construct( callable $link, callable $versions, bool $on_staging ) {
		$this->link       = $link;
		$this->versions   = $versions;
		$this->on_staging = $on_staging;
	}

	/**
	 * Register the route.
	 */
	public function register(): void {
		register_rest_route(
			Controller::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'answer' ),
				'permission_callback' => array( $this, 'permit' ),
			)
		);
	}

	/**
	 * Accept only a request with a valid pair link signature, on live.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function permit( \WP_REST_Request $request ) {
		$this->pair = null;
		if ( $this->on_staging ) {
			return self::refused();
		}
		$headers = array();
		foreach ( array( PairLink::HEADER_PAIR, PairLink::HEADER_TIMESTAMP, PairLink::HEADER_NONCE, PairLink::HEADER_SIGNATURE ) as $name ) {
			$headers[ $name ] = (string) $request->get_header( $name );
		}
		try {
			$this->pair = ( $this->link )()->verify( $request->get_method(), $request->get_route(), (string) $request->get_body(), $headers, $request->get_query_params() );
		} catch ( Refusal $e ) {
			return self::refused();
		}
		return true;
	}

	/**
	 * Say what happened to the page on live.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function answer( \WP_REST_Request $request ) {
		$pair       = $this->pair;
		$this->pair = null;
		if ( null === $pair ) {
			return self::refused();
		}
		// Only the signed query, never get_param(), which would also read a body.
		$uuid = $request->get_query_params()['uuid'] ?? '';
		if ( ! is_string( $uuid ) || ! Uuid::is_valid( $uuid ) ) {
			return new \WP_Error( 'stagebridge_invalid', __( 'This request is not valid.', 'stagebridge' ), array( 'status' => 400 ) );
		}
		$response = new \WP_REST_Response(
			array(
				'state' => ( $this->versions )()->state( $pair, $uuid ),
				'home'  => Admin::url( Admin::PAGE_HOME, array( 'pair' => $pair->id ) ),
			)
		);
		// True only now: no page cache or proxy may keep it.
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		return $response;
	}

	/**
	 * One refusal for every reason.
	 */
	private static function refused(): \WP_Error {
		return new \WP_Error( 'stagebridge_refused', __( 'This request is not signed by a linked staging site.', 'stagebridge' ), array( 'status' => 403 ) );
	}
}
