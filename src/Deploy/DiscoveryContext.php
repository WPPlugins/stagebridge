<?php
/**
 * What post discovery ran with in the requests of a check, kept on the job for diagnosis.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\WordPress\ContentPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * Read only and cheap. A cron request and a browser request can find different posts (post types
 * registered late, a language filter), and testers have no database access. So the first planning
 * request of a check notes the request, Polylang, the user and the post types and statuses
 * discovery is given (capture()), and every request that loads a type's discovery keys notes its
 * request kind and the number of keys each site listed (add_step()), from the keys the planner
 * loaded anyway: no discovery runs for it. Numbers and names only: no post titles, content or
 * meta values.
 */
final class DiscoveryContext {

	/**
	 * Steps kept on a job: the first FIRST_STEPS, then the latest ones.
	 */
	public const MAX_STEPS = 20;

	/**
	 * Steps at the start of a check that are always kept.
	 */
	private const FIRST_STEPS = 10;

	/**
	 * What kind of request runs now, and as whom.
	 *
	 * @return array{request: array{doing_cron: bool, rest: bool, admin: bool, wp_cli: bool}, user_id: int, polylang_current_language: ?string}
	 */
	public static function request(): array {
		$language = function_exists( 'pll_current_language' ) ? pll_current_language() : null;
		return array(
			'request'                   => array(
				'doing_cron' => function_exists( 'wp_doing_cron' ) && wp_doing_cron(),
				'rest'       => defined( 'REST_REQUEST' ) && REST_REQUEST,
				'admin'      => is_admin(),
				'wp_cli'     => defined( 'WP_CLI' ) && WP_CLI,
			),
			'user_id'                   => get_current_user_id(),
			'polylang_current_language' => is_string( $language ) && '' !== $language ? $language : null,
		);
	}

	/**
	 * The record of the request that starts planning.
	 *
	 * @param array<string, mixed> $request What request() returns.
	 * @return array<string, mixed>
	 */
	public static function capture( array $request ): array {
		$policy = new ContentPolicy();
		return array(
			'request'                   => $request['request'] ?? null,
			'polylang_version_defined'  => defined( 'POLYLANG_VERSION' ),
			'polylang_version'          => defined( 'POLYLANG_VERSION' ) ? (string) constant( 'POLYLANG_VERSION' ) : null,
			'pll_languages_list_exists' => function_exists( 'pll_languages_list' ),
			'polylang_current_language' => $request['polylang_current_language'] ?? null,
			'user_id'                   => $request['user_id'] ?? null,
			'post_types'                => $policy->post_types(),
			'post_statuses'             => $policy->post_statuses(),
		);
	}

	/**
	 * Note one step that loaded a type's discovery keys. Keeps the first steps of the check and
	 * the latest ones, at most MAX_STEPS, and how many were noted in all.
	 *
	 * @param array<string, mixed> $steps What the job holds, array() for none.
	 * @param array<string, mixed> $entry The step.
	 * @return array{noted: int, entries: list<array<string, mixed>>}
	 */
	public static function add_step( array $steps, array $entry ): array {
		$entries   = array_values( (array) ( $steps['entries'] ?? array() ) );
		$entries[] = $entry;
		if ( count( $entries ) > self::MAX_STEPS ) {
			$entries = array_merge( array_slice( $entries, 0, self::FIRST_STEPS ), array_slice( $entries, -( self::MAX_STEPS - self::FIRST_STEPS ) ) );
		}
		return array(
			'noted'   => (int) ( $steps['noted'] ?? 0 ) + 1,
			'entries' => $entries,
		);
	}
}
