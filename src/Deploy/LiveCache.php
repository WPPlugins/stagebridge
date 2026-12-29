<?php
/**
 * Clears the page cache of the pages a pull changed on live.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Jobs\Budget;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Jobs\MemoryRelief;
use StageBridge\Kernel\Regeneration;

defined( 'ABSPATH' ) || exit;

/**
 * After a pull into live, or an undo of one, asks the page cache to forget
 * each page, post or Elementor design the job wrote or removed, so visitors
 * and the person who pulled see the new version straight away. Menus,
 * designs, settings, plugins and removed pages show on other pages too, so a
 * job that changed anything also clears the whole page cache once
 * (SiteCache). A cache that can only forget single pages gets each page.
 * Runs once per job, within each request's budget: the job remembers where it
 * stopped and that it was done.
 */
final class LiveCache {

	/**
	 * Resource types whose local key is a post ID with a page of its own.
	 */
	private const POST_TYPES = array( 'post', 'elementor_document', 'elementor_template', \StageBridge\Acf\ValuesAdapter::TYPE );

	/**
	 * Job metric while the pages are being cleared: where reading the job's items stopped, then the posts.
	 */
	private const CURSOR = 'cache_cursor';

	/**
	 * Autoloaded option naming the jobs whose cached pages are still being cleared, oldest first and separated by
	 * commas, so Home and History know without a query whether to step one on (DeploymentService::clearing()).
	 * More than one can wait: another pull may finish while the pages of an earlier one are still to clear.
	 */
	public const CLEARING_OPTION = 'stagebridge_cache_clearing';

	/**
	 * Items read at a time while the posts are gathered.
	 */
	private const PAGE = 500;

	/**
	 * Posts whose rows are read together before their cached pages are cleared.
	 */
	private const TOGETHER = 50;

	/**
	 * Whether a finished job still has cached pages to clear: the job runner steps it until it has none.
	 *
	 * @param Job $job Job.
	 */
	public static function pending( Job $job ): bool {
		return isset( $job->metrics[ self::CURSOR ] ) && ! isset( $job->metrics['cache_cleared'] );
	}

	/**
	 * Clear the cached pages of a finished job, once, within the request's budget.
	 *
	 * The posts the job wrote or removed are gathered first, a page of items at a time, then cleared one by one.
	 * When the budget is spent the place is kept on the job (pending()) and the next request goes on. Every
	 * request does at least one item or post, so it always moves on.
	 *
	 * @param JobStore    $jobs    Job store.
	 * @param Job         $job     Job that may have finished. Saved when anything was done.
	 * @param Budget|null $budget  Limits of this request, null for no limit.
	 * @param float       $started microtime(true) when the request's work began, 0 for now.
	 * @return Job The job, with metrics['cache_cleared'] once done.
	 */
	public static function after( JobStore $jobs, Job $job, ?Budget $budget = null, float $started = 0.0 ): Job {
		if ( ( JobStatus::COMPLETED !== $job->status && JobStatus::PARTIAL !== $job->status ) || isset( $job->metrics['cache_cleared'] ) ) {
			return $job;
		}

		$began   = microtime( true );
		$started = $started > 0.0 ? $started : $began;
		$state   = (array) ( $job->metrics[ self::CURSOR ] ?? array() );
		$done    = 0;

		if ( ! isset( $state['ids'] ) ) {
			// Only the post IDs are kept, as one short string: the items are read a page at a time where the store can.
			$ids   = '' === (string) ( $state['found'] ?? '' ) ? array() : array_fill_keys( explode( ',', (string) $state['found'] ), true );
			$seq   = (int) ( $state['seq'] ?? -1 );
			$id    = (int) ( $state['id'] ?? 0 );
			$wrote = ! empty( $state['wrote'] );
			$items = $jobs instanceof \StageBridge\Kernel\Contracts\IteratesItems ? $jobs->each_from( $job->id, $seq, $id, false, self::PAGE ) : $jobs->items( $job->id, array( ItemStatus::COMMITTED ) );
			foreach ( $items as $item ) {
				if ( 0 === $done % self::PAGE && self::spent( $budget, $started, $done ) ) {
					$job->metrics[ self::CURSOR ] = array(
						'seq'   => $seq,
						'id'    => $id,
						'found' => implode( ',', array_keys( $ids ) ),
						'wrote' => $wrote,
					);
					return self::keep( $jobs, $job, $began );
				}
				++$done;
				$seq   = $item->seq;
				$id    = $item->id;
				$wrote = $wrote || self::wrote( $item );
				$key   = self::post_id( $item );
				if ( null !== $key ) {
					$ids[ $key ] = true;
				}
			}
			// Once for the job, before the single pages, which skip what is cleared whole here.
			$whole = $wrote ? SiteCache::clear() : array();
			$state = array(
				'ids'   => implode( ',', array_keys( $ids ) ),
				'next'  => 0,
				'wrote' => $wrote,
				'whole' => $whole,
				'asked' => $whole,
			);
		}

		$ids   = '' === (string) $state['ids'] ? array() : array_map( 'intval', explode( ',', (string) $state['ids'] ) );
		$next  = max( 0, (int) ( $state['next'] ?? 0 ) );
		$asked = array_fill_keys( (array) ( $state['asked'] ?? array() ), true );
		$whole = array_values( array_map( 'strval', (array) ( $state['whole'] ?? array() ) ) );
		$cache = new self();
		$count = count( $ids );
		$read  = $next;
		for ( ; $next < $count; $next++ ) {
			if ( self::spent( $budget, $started, $done ) ) {
				$job->metrics[ self::CURSOR ] = array(
					'ids'   => $state['ids'],
					'next'  => $next,
					'wrote' => ! empty( $state['wrote'] ),
					'whole' => $whole,
					'asked' => array_keys( $asked ),
				);
				return self::keep( $jobs, $job, $began );
			}
			if ( $next >= $read ) {
				// No more than this request can clear.
				$left  = null === $budget || $budget->max_items() < 1 ? self::TOGETHER : max( 1, $budget->max_items() - $done );
				$group = array_slice( $ids, $next, min( self::TOGETHER, $left ) );
				$read  = $next + count( $group );
				self::read( $group );
			}
			foreach ( $cache->purge( $ids[ $next ], $whole ) as $name ) {
				$asked[ $name ] = true;
			}
			++$done;
		}

		unset( $job->metrics[ self::CURSOR ] );
		$job->metrics['cache_cleared'] = array_keys( $asked );
		if ( ! empty( $state['wrote'] ) && array() === $asked && SiteCache::present() ) {
			$job->metrics['warnings']   = (array) ( $job->metrics['warnings'] ?? array() );
			$job->metrics['warnings'][] = __( 'This site has a page cache that StageBridge does not know. Clear it, or visitors may see the old pages for a while.', 'stagebridge' );
		}
		return self::keep( $jobs, $job, $began );
	}

	/**
	 * Whether a job's item changed this site.
	 *
	 * @param \StageBridge\Kernel\Jobs\JobItem $item Item.
	 */
	private static function wrote( \StageBridge\Kernel\Jobs\JobItem $item ): bool {
		return ItemStatus::COMMITTED === $item->status && ! in_array( $item->action, array( Action::ADOPT, Action::TOMBSTONE, Action::SKIP ), true );
	}

	/**
	 * The post a committed item of a page type wrote or removed on this site, or null.
	 *
	 * @param \StageBridge\Kernel\Jobs\JobItem $item Item.
	 */
	private static function post_id( \StageBridge\Kernel\Jobs\JobItem $item ): ?int {
		if ( ! self::wrote( $item ) || ! in_array( $item->type, self::POST_TYPES, true ) ) {
			return null;
		}
		$key = $item->result['local_key'] ?? null;
		$key = is_string( $key ) ? $key : (string) $item->plan_string( 'destination_key' );
		return ctype_digit( $key ) && (int) $key > 0 ? (int) $key : null;
	}

	/**
	 * Whether this request's budget is spent, once it did something.
	 *
	 * @param Budget|null $budget  Limits of this request, null for no limit.
	 * @param float       $started microtime(true) when the request's work began.
	 * @param int         $done    Items and posts handled in this request.
	 */
	private static function spent( ?Budget $budget, float $started, int $done ): bool {
		return null !== $budget && $done > 0 && $budget->is_exhausted( microtime( true ) - $started, $done );
	}

	/**
	 * Save what this request did and how long it took.
	 *
	 * @param JobStore $jobs  Job store.
	 * @param Job      $job   Job.
	 * @param float    $began When this request began clearing.
	 */
	private static function keep( JobStore $jobs, Job $job, float $began ): Job {
		Regeneration::timed( $job, 'cache', $began );
		$jobs->save( $job );
		if ( function_exists( 'update_option' ) ) {
			$waiting = self::waiting( (string) get_option( self::CLEARING_OPTION, '' ) );
			$others  = array_values( array_diff( $waiting, array( $job->id ) ) );
			if ( self::pending( $job ) ) {
				if ( count( $others ) === count( $waiting ) ) {
					self::wait_for( array_merge( $waiting, array( $job->id ) ) );
				}
			} elseif ( count( $others ) < count( $waiting ) ) {
				self::wait_for( $others );
			}
		}
		return $job;
	}

	/**
	 * The job IDs a stored CLEARING_OPTION value names, oldest first.
	 *
	 * @param string $value Stored value.
	 * @return list<int>
	 */
	public static function waiting( string $value ): array {
		return array_values( array_filter( array_map( 'intval', explode( ',', $value ) ) ) );
	}

	/**
	 * Note the jobs that still have cached pages to clear.
	 *
	 * @param int[] $job_ids Job IDs, oldest first.
	 */
	public static function wait_for( array $job_ids ): void {
		if ( array() === $job_ids ) {
			delete_option( self::CLEARING_OPTION );
			return;
		}
		update_option( self::CLEARING_OPTION, implode( ',', $job_ids ), true );
	}

	/**
	 * Ask every cache layer found on this site to forget these posts.
	 *
	 * @param int[]    $post_ids Post IDs on this site.
	 * @param string[] $done     Cache layers already cleared whole, not asked again for each page.
	 * @return list<string> Cache layers that were asked.
	 */
	public function forget( array $post_ids, array $done = array() ): array {
		$asked = array();
		foreach ( array_chunk( array_map( 'intval', $post_ids ), self::TOGETHER ) as $group ) {
			self::read( $group );
			foreach ( $group as $post_id ) {
				foreach ( $this->purge( $post_id, $done ) as $name ) {
					$asked[ $name ] = true;
				}
			}
		}
		return array_keys( $asked );
	}

	/**
	 * Drop what WordPress's cache holds of these posts and read their rows from the database, all at once.
	 *
	 * @param int[] $post_ids Post IDs on this site.
	 */
	private static function read( array $post_ids ): void {
		$post_ids = array_values(
			array_filter(
				$post_ids,
				static function ( int $post_id ): bool {
					return $post_id > 0;
				}
			)
		);
		MemoryRelief::trim();
		// clean_post_cache() reads a post that is not cached, one by one.
		_prime_post_caches( $post_ids, false, false );
		foreach ( $post_ids as $post_id ) {
			clean_post_cache( $post_id );
		}
		_prime_post_caches( $post_ids, false, false );
	}

	/**
	 * Ask every cache layer found on this site to forget one post, just read by read().
	 *
	 * @param int      $post_id Post ID on this site.
	 * @param string[] $done    Cache layers already cleared whole.
	 * @return list<string> Cache layers that were asked.
	 */
	private function purge( int $post_id, array $done ): array {
		if ( $post_id < 1 ) {
			return array();
		}
		// What a cache plugin reads for each post stays in the object cache: a pull of thousands of posts would keep it all.
		MemoryRelief::trim();
		$url = (string) get_permalink( $post_id );
		try {
			$asked = $this->layers( $post_id, $url, $done );
		} catch ( \Throwable $e ) {
			// A cache plugin failing must never fail the pull: the content itself is written and verified.
			return array();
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
		return $asked;
	}

	/**
	 * Single page purges of the common cache plugins and hosts.
	 *
	 * @param int      $post_id Post ID.
	 * @param string   $url     Its address.
	 * @param string[] $done    Layers left out.
	 * @return list<string> Layers asked.
	 */
	private function layers( int $post_id, string $url, array $done ): array {
		$asked = array();
		$skip  = array_fill_keys( $done, true );
		$front = (int) get_option( 'page_on_front' ) === $post_id;

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Each cache plugin's own hooks.
		if ( ! isset( $skip['litespeed'] ) && false !== has_action( 'litespeed_purge_post' ) ) {
			do_action( 'litespeed_purge_post', $post_id );
			if ( $front ) {
				do_action( 'litespeed_purge_url', home_url( '/' ) );
			}
			$asked[] = 'litespeed';
		}
		if ( ! isset( $skip['wp-fastest-cache'] ) && false !== has_action( 'wpfc_clear_post_cache_by_id' ) ) {
			do_action( 'wpfc_clear_post_cache_by_id', false, $post_id );
			$asked[] = 'wp-fastest-cache';
		}
		if ( ! isset( $skip['hummingbird'] ) && false !== has_action( 'wphb_clear_page_cache' ) ) {
			do_action( 'wphb_clear_page_cache', $post_id );
			$asked[] = 'hummingbird';
		}
		// phpcs:enable
		// Cache plugins' own functions for one page, called only when the plugin is active.
		if ( ! isset( $skip['wp-rocket'] ) && function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $post_id );
			if ( $front && function_exists( 'rocket_clean_home' ) ) {
				rocket_clean_home();
			}
			$asked[] = 'wp-rocket';
		}
		if ( ! isset( $skip['w3-total-cache'] ) && function_exists( 'w3tc_flush_post' ) ) {
			w3tc_flush_post( $post_id );
			$asked[] = 'w3-total-cache';
		}
		if ( ! isset( $skip['wp-super-cache'] ) && function_exists( 'wp_cache_post_change' ) ) {
			wp_cache_post_change( $post_id );
			$asked[] = 'wp-super-cache';
		}
		if ( ! isset( $skip['siteground'] ) && function_exists( 'sg_cachepress_purge_cache' ) && '' !== $url ) {
			sg_cachepress_purge_cache( $url );
			if ( $front ) {
				sg_cachepress_purge_cache( home_url( '/' ) );
			}
			$asked[] = 'siteground';
		}
		return array_values( array_unique( $asked ) );
	}
}
