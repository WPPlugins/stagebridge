<?php
/**
 * Staging's editor says when live has a newer version of the page.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

use StageBridge\Contracts\PairLink;
use StageBridge\Kernel\Contracts\IdentityMap;
use StageBridge\Rest\Controller;
use StageBridge\Rest\LiveVersionRoute;
use StageBridge\Staging\LiveVersion;
use StageBridge\Staging\PairLinkSecret;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on staging only. Opening a page in the block editor or the classic editor loads a small script, which asks
 * this site once the editor is there, and this site asks live with a signed request (LiveVersionRoute). So the
 * editor never waits for live, nothing is asked until someone opens a page, and no answer is stored (Daniel, 2026-12-22).
 * Each question makes live work a little, so one person's questions are counted for a minute and stop at a limit.
 *
 * Any failure stays silent: the notice is a help, and the review still finds every page changed on both sites.
 */
final class LiveVersionNotice {

	/**
	 * Route the editor asks, below the namespace.
	 */
	public const ROUTE = '/live-version';

	/**
	 * Nonce action, followed by the post ID.
	 */
	public const NONCE_ACTION = 'stagebridge_live_version_';

	/**
	 * Option of the staging safety profile, which holds live's address.
	 */
	private const PROFILE = 'stagebridge_staging_profile';

	/**
	 * Transient on staging with how often a person asked in the current minute, followed by the user ID.
	 */
	public const RATE_TRANSIENT = 'stagebridge_live_asked_';

	/**
	 * Questions a person may cause in a minute. Opening pages by hand stays far below it.
	 */
	public const LIMIT = 20;

	/**
	 * Seconds to wait for live.
	 */
	private const TIMEOUT = 8;

	/**
	 * Builds the pair link.
	 *
	 * @var callable(): PairLink
	 */
	private $link;

	/**
	 * Gives this staging site's identities, or null when it has no pair.
	 *
	 * @var callable(): (IdentityMap|null)
	 */
	private $identities;

	/**
	 * Constructor.
	 *
	 * @param callable(): PairLink           $link       Builds the pair link.
	 * @param callable(): (IdentityMap|null) $identities Gives this staging site's identities.
	 */
	public function __construct( callable $link, callable $identities ) {
		$this->link       = $link;
		$this->identities = $identities;
	}

	/**
	 * Hook the editor script and the route.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	/**
	 * Load the script where an existing page is edited.
	 *
	 * @param string $hook Admin page.
	 */
	public function enqueue( $hook ): void {
		$post = 'post.php' === $hook ? get_post() : null;
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) || ! is_string( get_option( PairLinkSecret::OPTION ) ) ) {
			return;
		}
		$root = dirname( STAGEBRIDGE_FILE );
		wp_enqueue_script(
			'stagebridge-live-version',
			plugins_url( 'assets/js/live-version.js', STAGEBRIDGE_FILE ),
			array(),
			(string) filemtime( $root . '/assets/js/live-version.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'stagebridge-live-version',
			'stagebridgeLiveVersion',
			array(
				'url'       => add_query_arg( 'post', $post->ID, rest_url( Controller::NAMESPACE . self::ROUTE ) ),
				'nonce'     => wp_create_nonce( self::NONCE_ACTION . $post->ID ),
				'restNonce' => wp_create_nonce( 'wp_rest' ),
				'header'    => Access::NONCE_HEADER,
				'open'      => __( 'Open StageBridge on live', 'stagebridge' ),
			)
		);
	}

	/**
	 * Register the route the editor asks.
	 */
	public function register_route(): void {
		register_rest_route(
			Controller::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'answer' ),
				'permission_callback' => array( $this, 'permit' ),
				'args'                => array(
					'post' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
				),
			)
		);
	}

	/**
	 * Only someone who may edit this page, from its own editor. It can plan, approve or run nothing.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function permit( \WP_REST_Request $request ) {
		$post  = (int) $request->get_param( 'post' );
		$nonce = (string) $request->get_header( Access::NONCE_HEADER );
		if ( ! current_user_can( 'edit_post', $post ) || false === wp_verify_nonce( $nonce, self::NONCE_ACTION . $post ) ) {
			return new \WP_Error( 'stagebridge_forbidden', __( 'You may not ask this.', 'stagebridge' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	/**
	 * What to show, an empty text for nothing.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function answer( \WP_REST_Request $request ): \WP_REST_Response {
		$found = $this->ask( (int) $request->get_param( 'post' ) );
		$texts = array(
			LiveVersion::CHANGED => __( 'Live has changes to this page that staging does not have. If you edit it here too, you will have to choose one of the two versions later. To bring live\'s version here first, push it to staging from StageBridge on live.', 'stagebridge' ),
			LiveVersion::DELETED => __( 'This page was deleted on live after the two sites last matched. If you edit it here, you will have to choose later whether it comes back.', 'stagebridge' ),
		);
		return new \WP_REST_Response(
			array(
				'text' => $texts[ $found['state'] ] ?? '',
				'home' => $found['home'],
			)
		);
	}

	/**
	 * Ask live about a page.
	 *
	 * @param int $post_id Post ID on staging.
	 * @return array{state: string, home: string}
	 */
	private function ask( int $post_id ): array {
		$nothing = array(
			'state' => LiveVersion::SAME,
			'home'  => '',
		);
		$profile = get_option( self::PROFILE );
		$live    = is_array( $profile ) && is_string( $profile['live_url'] ?? null ) ? $profile['live_url'] : '';
		$uuid    = $this->uuid_of( $post_id );
		if ( null === $uuid || ! in_array( wp_parse_url( $live, PHP_URL_SCHEME ), array( 'http', 'https' ), true ) ) {
			return $nothing;
		}
		if ( ! self::may_ask() ) {
			return $nothing;
		}

		$route = '/' . Controller::NAMESPACE . LiveVersionRoute::ROUTE;
		// The rest_route form works with any permalink setting. Every argument is signed, and the random one keeps caches out.
		$query = array(
			'rest_route' => $route,
			'uuid'       => $uuid,
			'once'       => bin2hex( random_bytes( 8 ) ),
		);
		try {
			$headers = ( $this->link )()->sign( 'GET', $route, '', $query );
		} catch ( \Throwable $e ) {
			return $nothing;
		}
		$response = wp_remote_get(
			add_query_arg( $query, trailingslashit( $live ) . 'index.php' ),
			array(
				'headers'     => $headers,
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
			)
		);
		$data     = 200 === (int) wp_remote_retrieve_response_code( $response ) ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;
		if ( ! is_array( $data ) || ! in_array( $data['state'] ?? '', array( LiveVersion::CHANGED, LiveVersion::DELETED ), true ) ) {
			return $nothing;
		}
		$home = is_string( $data['home'] ?? null ) ? esc_url_raw( $data['home'], array( 'http', 'https' ) ) : '';
		return array(
			'state' => (string) $data['state'],
			'home'  => $home,
		);
	}

	/**
	 * Count a question of the current user, and say whether it may still reach live. Two at the same moment may count as one.
	 */
	private static function may_ask(): bool {
		$name  = self::RATE_TRANSIENT . get_current_user_id();
		$asked = get_transient( $name );
		$now   = time();
		if ( ! is_array( $asked ) || (int) ( $asked['since'] ?? 0 ) <= $now - MINUTE_IN_SECONDS || (int) $asked['since'] > $now ) {
			$asked = array(
				'since' => $now,
				'count' => 0,
			);
		}
		if ( (int) $asked['count'] >= self::LIMIT ) {
			return false;
		}
		++$asked['count'];
		set_transient( $name, $asked, MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * The UUID both sites know the page by, or null when it has none, such as a page that is new on staging.
	 *
	 * @param int $post_id Post ID.
	 */
	private function uuid_of( int $post_id ): ?string {
		$identities = ( $this->identities )();
		if ( null === $identities ) {
			return null;
		}
		foreach ( LiveVersion::TYPES as $type ) {
			$uuid = $identities->uuid_for( $type, (string) $post_id );
			if ( null !== $uuid ) {
				return $uuid;
			}
		}
		return null;
	}
}
