<?php
/**
 * Contract: signed requests between a same host staging site and its live site.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

use StageBridge\Deploy\Refusal;
use StageBridge\Staging\Pair;

defined( 'ABSPATH' ) || exit;

/**
 * Staging signs a request with the pair link secret and live verifies it.
 *
 * The signature covers the method, the route path, a hash of the body, a
 * timestamp, a random nonce, the pair UUID and the query arguments (sorted by
 * key and percent encoded). Headers and cookies are not signed.
 *
 * Firm rule: a signature proves only that the caller holds staging's secret,
 * which anyone with admin or database access to staging does. It never proves
 * that a live administrator approved anything. So a route behind it may only
 * read from live, write into same host staging, or add records to StageBridge's
 * own tables on live (a History entry, a backup of staging's folder). It must
 * never change live's posts, options, plugins, themes or files.
 */
interface PairLink {

	/**
	 * Header names carrying the signature.
	 */
	public const HEADER_PAIR      = 'X-StageBridge-Link-Pair';
	public const HEADER_TIMESTAMP = 'X-StageBridge-Link-Timestamp';
	public const HEADER_NONCE     = 'X-StageBridge-Link-Nonce';
	public const HEADER_SIGNATURE = 'X-StageBridge-Link-Signature';

	/**
	 * Sign a request on staging.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route path, for example /stagebridge-pro/v1/staging-bridge/offers.
	 * @param string               $body   Raw request body.
	 * @param array<string, mixed> $query Query arguments of the request, which are signed too.
	 * @return array<string, string> Headers to send.
	 * @throws Refusal When this site has no pair link secret.
	 */
	public function sign( string $method, string $route, string $body, array $query = array() ): array;

	/**
	 * Verify a request on live. Consumes the nonce.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $route   Route path.
	 * @param string                $body    Raw request body.
	 * @param array<string, string> $headers Header values by the names above.
	 * @param array<string, mixed>  $query   Query arguments of the request.
	 * @return Pair The live pair the request belongs to.
	 * @throws Refusal When anything is wrong. The message never says which check failed.
	 */
	public function verify( string $method, string $route, string $body, array $headers, array $query = array() ): Pair;
}
