<?php
/**
 * Live previews of the two sites.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Shows each site's real homepage, small, inside its card.
 *
 * The homepage loads in a sandboxed frame: scripts run so page builders
 * draw the page as visitors see it, but in an opaque origin, so the page
 * cannot read cookies or storage, reach the StageBridge screen, submit
 * forms or navigate the window. It takes no clicks or keyboard focus and
 * screen readers skip it. The frame is only made when the screen shows the
 * card, and a staging site behind password protection gets no frame, so no
 * password prompt appears. The address waits in data-src: admin.js loads it
 * once the screen has loaded and the check Home prepares has settled, so a
 * whole homepage never holds up the screen or competes with the check. Under the frame stays the site name on a soft
 * color, which shows until the page has loaded or when it cannot load.
 *
 * The homepage is asked for with ?stagebridge_preview=1, which only hides
 * the admin bar so the preview looks like what visitors see.
 */
final class SitePreview {

	public const QUERY = 'stagebridge_preview';

	/**
	 * Hide the admin bar on a homepage loaded as a preview. Nothing else changes.
	 */
	public static function register(): void {
		if ( is_admin() || ! isset( $_GET[ self::QUERY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only hides the admin bar on this page view.
			return;
		}
		add_filter( 'show_admin_bar', '__return_false' );
	}

	/**
	 * The preview area of a site card.
	 *
	 * @param string $url  Homepage of the site, or empty for no live preview.
	 * @param string $name Site name shown until the page loads.
	 * @param string $tone live or staging.
	 */
	public static function markup( string $url, string $name, string $tone ): string {
		$html  = '<div class="sb-shot sb-shot-' . esc_attr( 'staging' === $tone ? 'staging' : 'live' ) . '" aria-hidden="true">';
		$html .= '<span class="sb-shot-bar"><i></i><i></i><i></i></span>';
		$html .= '<span class="sb-shot-view"><span class="sb-shot-name">' . esc_html( $name ) . '</span>';
		if ( self::web_address( $url ) ) {
			$html .= '<iframe class="sb-shot-frame" data-src="' . esc_url( add_query_arg( self::QUERY, '1', trailingslashit( $url ) ) ) . '" title="" loading="lazy" sandbox="allow-scripts" referrerpolicy="no-referrer" tabindex="-1" scrolling="no"></iframe>';
		}
		return $html . '</span></div>';
	}

	/**
	 * Whether an address is an http or https page the browser can frame.
	 *
	 * Not wp_http_validate_url(): that checks requests the server makes, and
	 * refuses a staging subdomain the server cannot resolve itself, or one
	 * that resolves to a private address, although the browser can open it.
	 *
	 * @param string $url Address.
	 */
	private static function web_address( string $url ): bool {
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) && '' !== (string) ( $parts['host'] ?? '' );
	}
}
