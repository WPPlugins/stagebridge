<?php
/**
 * Staging safety profile settings.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Configure;

use StageBridge\Staging\StagingTarget;

defined( 'ABSPATH' ) || exit;

/**
 * Where the safety profile must use plugin comes from and the settings it reads.
 */
final class SafetyProfile {

	/**
	 * Option the must use plugin reads.
	 */
	public const OPTION = 'stagebridge_staging_profile';

	/**
	 * File name in the staging site's mu-plugins folder. File sync excludes it.
	 */
	public const FILE = 'stagebridge-staging.php';

	/**
	 * Path of the must use plugin template.
	 */
	public static function template(): string {
		return __DIR__ . '/' . self::FILE;
	}

	/**
	 * Build of the safety plugin shipped with this StageBridge: the SHA-256 of the template.
	 */
	public static function build(): string {
		return (string) hash_file( 'sha256', self::template() );
	}

	/**
	 * The safety plugin as written into staging: the template with its build marker.
	 *
	 * The marker says which StageBridge build wrote the file, so a staging
	 * site made by an earlier version can be recognised and refreshed.
	 */
	public static function contents(): string {
		$template = (string) file_get_contents( self::template() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a file shipped with the plugin.
		if ( '' === $template ) {
			return '';
		}
		return (string) preg_replace( '/^( \* Text Domain: stagebridge)$/m', '$1' . "\n * StageBridge Safety Build: " . hash( 'sha256', $template ), $template, 1 );
	}

	/**
	 * Settings for a staging site.
	 *
	 * @param StagingTarget $target   Staging site.
	 * @param string        $live_url Live URL.
	 * @return array<string, mixed>
	 */
	public static function settings( StagingTarget $target, string $live_url ): array {
		return array(
			'pair_uuid'           => $target->pair_uuid(),
			'live_url'            => $live_url,
			'staging_host'        => strtolower( (string) wp_parse_url( $target->url(), PHP_URL_HOST ) ),
			'email'               => $target->email(),
			'email_redirect'      => $target->email_redirect(),
			'http_auth_user'      => $target->http_auth_user(),
			'http_auth_hash'      => '' === $target->http_auth_password() ? '' : password_hash( $target->http_auth_password(), PASSWORD_DEFAULT ),
			'allowed_hosts'       => self::allowed_hosts(),
			'allowed_live_routes' => self::allowed_live_routes(),
		);
	}

	/**
	 * Hosts the staging site may still send POST requests to, as live's filter lists them now.
	 *
	 * Read when staging is made and again by StagingCompanions, so a staging site follows live.
	 *
	 * @return string[]
	 */
	public static function allowed_hosts(): array {
		/**
		 * Filters hosts the staging site may still send POST requests to, such as a licence server.
		 *
		 * @param string[] $hosts Host names. Subdomains of a listed host are allowed too.
		 */
		$allowed = (array) apply_filters( 'stagebridge_staging_allowed_hosts', array() );
		return array_values( array_unique( array_filter( array_map( 'strval', $allowed ) ) ) );
	}

	/**
	 * Routes of the live site staging may POST to, such as the update bridge of an extension.
	 *
	 * @return string[] REST routes without leading slash, for example "vendor/v1/bridge/". Each is a prefix.
	 */
	public static function allowed_live_routes(): array {
		/**
		 * Filters the REST routes of the live site the staging site may still send POST requests to.
		 *
		 * The staging site stays blocked from every other route of live and from every other host.
		 *
		 * @param string[] $routes Route prefixes, namespace first, for example "vendor/v1/bridge/".
		 */
		$routes = (array) apply_filters( 'stagebridge_staging_allowed_live_routes', array() );
		$clean  = array();
		foreach ( $routes as $route ) {
			$route = ltrim( (string) $route, '/' );
			if ( 1 === preg_match( '#^[A-Za-z0-9_-]+/v[0-9]+/[A-Za-z0-9_/-]*$#D', $route ) ) {
				$clean[] = $route;
			}
		}
		return array_values( array_unique( $clean ) );
	}
}
