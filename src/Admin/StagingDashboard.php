<?php
/**
 * StageBridge on a staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

use StageBridge\Staging\Configure\CacheTesting;
use StageBridge\Staging\Configure\SafetyProfile;
use StageBridge\Staging\Pair;
use StageBridge\Staging\ScheduledTasks;
use StageBridge\Staging\StagingService;

defined( 'ABSPATH' ) || exit;

/**
 * The only StageBridge page on a staging site.
 *
 * Staging changes go to live as a pull made on live, never from here: the
 * button opens StageBridge on the live site,
 * where the person signs in as usual. Live keeps the safety copy and the undo
 * history, and someone who is only an administrator of staging can never
 * change live. Nothing on this page acts on its own.
 */
final class StagingDashboard {

	/**
	 * Address of the live site, or empty when this staging site does not know it.
	 *
	 * @var string
	 */
	private $live;

	/**
	 * Pair UUID of this staging site, so live opens Home for it, or empty when it is not known.
	 *
	 * @var string
	 */
	private $pair_uuid;

	/**
	 * Constructor.
	 *
	 * @param string $live      Address of the live site.
	 * @param string $pair_uuid Pair UUID of this staging site.
	 */
	public function __construct( string $live, string $pair_uuid = '' ) {
		$this->live      = $live;
		$this->pair_uuid = $pair_uuid;
	}

	/**
	 * The live address recorded on this staging site: its mirror pair points at live.
	 *
	 * @param StagingService $staging Staging service of this staging site.
	 */
	public static function live_url( StagingService $staging ): string {
		foreach ( $staging->pairs() as $pair ) {
			if ( Pair::ROLE_STAGING === $pair->role && '' !== $pair->peer_url ) {
				return $pair->peer_url;
			}
		}
		return '';
	}

	/**
	 * The pair UUID this staging site shares with live: its mirror pair holds it.
	 *
	 * @param StagingService $staging Staging service of this staging site.
	 */
	public static function pair_uuid( StagingService $staging ): string {
		foreach ( $staging->pairs() as $pair ) {
			if ( Pair::ROLE_STAGING === $pair->role && '' !== $pair->peer_url ) {
				return $pair->pair_uuid;
			}
		}
		return '';
	}

	/**
	 * Render the page.
	 */
	public function render(): void {
		$live = $this->live;

		Admin::notice_area();
		echo '<div class="sb-home sb-on-staging">';
		echo '<header class="sb-header"><span class="sb-brand">' . esc_html__( 'StageBridge', 'stagebridge' ) . '</span><span class="sb-badge">' . esc_html__( 'Staging', 'stagebridge' ) . '</span></header>';
		echo '<h1 class="sb-title">' . esc_html__( 'You are on staging.', 'stagebridge' ) . '<span class="sb-title-more">' . esc_html__( 'Edit freely. When you are ready, open StageBridge on live to pull your changes.', 'stagebridge' ) . '</span></h1>';

		echo '<div class="sb-sites">';
		echo wp_kses( '<section class="sb-site sb-site-live" aria-labelledby="sb-live-title">' . SitePreview::markup( $live, (string) get_bloginfo( 'name' ), 'live' ), Markup::allowed() );
		echo '<div class="sb-site-label"><span class="sb-dot sb-dot-live" aria-hidden="true"></span><h2 id="sb-live-title">' . esc_html__( 'Live', 'stagebridge' ) . '</h2><span class="sb-muted">' . esc_html( HomeScreen::host( $live ) ) . '</span></div></section>';

		echo '<div class="sb-bridge"><svg class="sb-arrow sb-arrow-left" width="140" height="20" viewBox="0 0 140 20" aria-hidden="true" focusable="false"><path class="sb-arrow-line" d="M2 10h130"/><path class="sb-arrow-head" d="M128 4l8 6l-8 6"/></svg>';
		if ( '' !== $live ) {
			$target = trailingslashit( $live ) . 'wp-admin/admin.php?page=' . Admin::PAGE_HOME . '&from=staging';
			if ( '' !== $this->pair_uuid ) {
				// Live opens Home for this staging site when it has several.
				$target .= '&staging=' . rawurlencode( $this->pair_uuid );
			}
			echo '<a class="sb-btn sb-btn-primary sb-btn-large" href="' . esc_url( $target ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open StageBridge on live to pull your changes', 'stagebridge' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens your live site in a new tab)', 'stagebridge' ) . '</span></a>';
		}
		echo '</div>';

		echo wp_kses( '<section class="sb-site sb-site-staging sb-site-here" aria-labelledby="sb-staging-title">' . SitePreview::markup( home_url( '/' ), (string) get_bloginfo( 'name' ), 'staging' ), Markup::allowed() );
		echo '<div class="sb-site-label"><span class="sb-dot sb-dot-staging" aria-hidden="true"></span><h2 id="sb-staging-title">' . esc_html__( 'Staging', 'stagebridge' ) . '</h2><span class="sb-muted">' . esc_html__( 'You are here', 'stagebridge' ) . '</span></div></section>';
		echo '</div>';

		echo '<p class="sb-muted sb-small">' . esc_html__( 'The review opens on your live site, where you sign in as usual. Live keeps the safety copy and the undo history.', 'stagebridge' ) . '</p>';
		$this->scheduled_tasks();
		Admin::progress_area();
		echo '</div>';
	}

	/**
	 * Why scheduled tasks and page caching are off here, and a button to run what is due once.
	 */
	private function scheduled_tasks(): void {
		$profile = get_option( SafetyProfile::OPTION );
		$testing = is_array( $profile ) && ! empty( $profile[ CacheTesting::FLAG ] );
		$due     = ScheduledTasks::due( time() );
		echo '<section class="sb-section" aria-labelledby="sb-tasks-title"><h2 id="sb-tasks-title" class="sb-section-label">' . esc_html__( 'Caching and scheduled tasks', 'stagebridge' ) . '</h2>';
		echo '<div class="sb-row"><div class="sb-row-text"><p>' . esc_html(
			$testing
				? __( 'Cache testing is on: page caching and scheduled tasks run on this staging site. Switch it off in StageBridge Settings on live when you are done.', 'stagebridge' )
				: __( 'Page caching and scheduled tasks (WP-Cron) are off here, so you always see your latest edit and no plugin does its live work twice. To try a cache plugin, switch on cache testing in StageBridge Settings on live.', 'stagebridge' )
		) . '</p><p class="sb-muted sb-small">';
		/* translators: %s: number of tasks. */
		echo esc_html( sprintf( _n( '%s scheduled task is due.', '%s scheduled tasks are due.', $due, 'stagebridge' ), number_format_i18n( $due ) ) . ' ' . __( 'Running them runs every plugin\'s due tasks once. Emails stay held and payment calls stay blocked.', 'stagebridge' ) );
		echo '</p></div><button type="button" class="sb-btn sb-btn-secondary" id="stagebridge-run-tasks"' . disabled( $due, 0, false ) . '>' . esc_html__( 'Run due tasks now', 'stagebridge' ) . '</button></div></section>';
	}
}
