<?php
/**
 * Clears the page cache of the pages a pull changed on live.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Regeneration;

defined( 'ABSPATH' ) || exit;

/**
 * After a pull into live, or an undo of one, asks the page cache to forget
 * each page, post or Elementor design the job wrote or removed, so visitors
 * and the person who pulled see the new version straight away.
 *
 * Only those pages are cleared, one by one, through the cache plugin's own
 * function for a single post. The whole cache is never cleared. Runs once
 * per job: the job remembers it was done.
 */
final class LiveCache {

	/**
	 * Resource types whose local key is a post ID with a page of its own.
	 */
	private const POST_TYPES = array( 'post', 'elementor_document', 'elementor_template' );

	/**
	 * Clear the cached pages of a finished job, once.
	 *
	 * @param JobStore $jobs Job store.
	 * @param Job      $job  Job that may have finished. Saved when the cache was cleared.
	 * @return Job The job, with metrics['cache_cleared'] once done.
	 */
	public static function after( JobStore $jobs, Job $job ): Job {
		if ( ( JobStatus::COMPLETED !== $job->status && JobStatus::PARTIAL !== $job->status ) || isset( $job->metrics['cache_cleared'] ) ) {
			return $job;
		}

		$ids = array();
		foreach ( $jobs->items( $job->id, array( ItemStatus::COMMITTED ) ) as $item ) {
			if ( ! in_array( $item->type, self::POST_TYPES, true ) || in_array( $item->action, array( Action::ADOPT, Action::TOMBSTONE, Action::SKIP ), true ) ) {
				continue;
			}
			$key = $item->result['local_key'] ?? null;
			$key = is_string( $key ) ? $key : (string) $item->plan_string( 'destination_key' );
			if ( ctype_digit( $key ) ) {
				$ids[ (int) $key ] = true;
			}
		}

		$began                         = microtime( true );
		$job->metrics['cache_cleared'] = ( new self() )->forget( array_keys( $ids ) );
		Regeneration::timed( $job, 'cache', $began );
		$jobs->save( $job );
		return $job;
	}

	/**
	 * Ask every cache layer found on this site to forget these posts.
	 *
	 * @param int[] $post_ids Post IDs on this site.
	 * @return list<string> Cache layers that were asked.
	 */
	public function forget( array $post_ids ): array {
		$asked = array();
		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id < 1 ) {
				continue;
			}
			clean_post_cache( $post_id );
			$url = (string) get_permalink( $post_id );
			try {
				foreach ( $this->layers( $post_id, $url ) as $name ) {
					$asked[ $name ] = true;
				}
			} catch ( \Throwable $e ) {
				// A cache plugin failing must never fail the pull: the content itself is written and verified.
				continue;
			}

			/**
			 * Fires after StageBridge wrote or removed a post on this site, for cache layers that can forget one page.
			 *
			 * Forget only this page, never the whole cache.
			 *
			 * @param int    $post_id Post ID.
			 * @param string $url     Its address, or empty.
			 */
			do_action( 'stagebridge_purge_post', $post_id, $url );
		}
		return array_keys( $asked );
	}

	/**
	 * Single page purges of the common cache plugins and hosts.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     Its address.
	 * @return list<string> Layers asked.
	 */
	private function layers( int $post_id, string $url ): array {
		$asked = array();
		$front = (int) get_option( 'page_on_front' ) === $post_id;

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Each cache plugin's own hooks.
		if ( false !== has_action( 'litespeed_purge_post' ) ) {
			do_action( 'litespeed_purge_post', $post_id );
			if ( $front ) {
				do_action( 'litespeed_purge_url', home_url( '/' ) );
			}
			$asked[] = 'litespeed';
		}
		if ( false !== has_action( 'wpfc_clear_post_cache_by_id' ) ) {
			do_action( 'wpfc_clear_post_cache_by_id', false, $post_id );
			$asked[] = 'wp-fastest-cache';
		}
		if ( false !== has_action( 'wphb_clear_page_cache' ) ) {
			do_action( 'wphb_clear_page_cache', $post_id );
			$asked[] = 'hummingbird';
		}
		// phpcs:enable
		// Cache plugins' own functions for one page, called only when the plugin is active.
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $post_id );
			if ( $front && function_exists( 'rocket_clean_home' ) ) {
				rocket_clean_home();
			}
			$asked[] = 'wp-rocket';
		}
		if ( function_exists( 'w3tc_flush_post' ) ) {
			w3tc_flush_post( $post_id );
			$asked[] = 'w3-total-cache';
		}
		if ( function_exists( 'wp_cache_post_change' ) ) {
			wp_cache_post_change( $post_id );
			$asked[] = 'wp-super-cache';
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) && '' !== $url ) {
			sg_cachepress_purge_cache( $url );
			if ( $front ) {
				sg_cachepress_purge_cache( home_url( '/' ) );
			}
			$asked[] = 'siteground';
		}
		return array_values( array_unique( $asked ) );
	}
}
