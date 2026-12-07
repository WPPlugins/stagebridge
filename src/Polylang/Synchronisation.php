<?php
/**
 * Polylang's synchronisation held back while StageBridge fires save events.
 *
 * @package StageBridge
 */

namespace StageBridge\Polylang;

use StageBridge\WordPress\SaveEvents;

defined( 'ABSPATH' ) || exit;

/**
 * After a push, pull or undo, SaveEvents fires WordPress's save events for each post it wrote, so
 * plugins rebuild what they generate. Polylang answers save_post with pll_save_post, and where
 * its Synchronization settings copy post fields, custom fields or terms between translations,
 * it would copy this post's onto every other member of its group (R18-1: with the published
 * date synchronised, a Japanese translation pushed beside its English original took the
 * original's date on live, so the next check read it as edited there and Undo as edited again
 * since). The write itself already runs without that copy (Languages::exactly()); the save
 * events must not do it either: each member that changed has its own item, and one nobody
 * approved is never changed.
 *
 * So while SaveEvents runs:
 * - inside pll_save_post Polylang is told the current user may not synchronise posts, which is
 *   what keeps its post fields copy (PLL_Sync::pll_save_post()) from running. Only inside that
 *   action: elsewhere the same answer would make Polylang copy the other way;
 * - the lists of custom fields and terms Polylang copies are empty.
 *
 * A person's own save is never held: SaveEvents::running() is false then. Polylang Pro's synchronized
 * posts feature, which copies a whole post to the translations a person ticked it for, is not paused.
 */
final class Synchronisation {

	/**
	 * Depth of pll_save_post actions running inside save events.
	 *
	 * @var int
	 */
	private static $inside = 0;

	/**
	 * Whether the hooks are added.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Add the hooks, once. They do nothing unless Polylang fires them during save events.
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		// Before each post's events: a pll_save_post callback that threw for the post before never reached leave().
		add_filter( 'stagebridge_rebuild_on_save', array( self::class, 'reset' ), PHP_INT_MIN, 1 );
		add_action( 'pll_save_post', array( self::class, 'enter' ), PHP_INT_MIN, 0 );
		add_action( 'pll_save_post', array( self::class, 'leave' ), PHP_INT_MAX, 0 );
		add_filter( 'pll_pre_current_user_can_synchronize_post', array( self::class, 'allowed' ), PHP_INT_MAX, 1 );
		foreach ( array( 'pll_copy_post_metas', 'pll_copy_taxonomies', 'pll_copy_term_metas' ) as $filter ) {
			add_filter( $filter, array( self::class, 'copies' ), PHP_INT_MAX, 1 );
		}
	}

	/**
	 * Save events start for one post: nothing is inside pll_save_post yet.
	 *
	 * @param bool $fire Whether the events fire, unchanged.
	 * @return bool
	 */
	public static function reset( $fire ) {
		self::$inside = 0;
		return $fire;
	}

	/**
	 * A pll_save_post action starts.
	 */
	public static function enter(): void {
		self::$inside = SaveEvents::running() ? self::$inside + 1 : 0;
	}

	/**
	 * A pll_save_post action ends.
	 */
	public static function leave(): void {
		self::$inside = max( 0, self::$inside - 1 );
	}

	/**
	 * Whether the current user may synchronise a post: not inside pll_save_post during save events.
	 *
	 * @param bool|null $check Polylang's answer so far.
	 * @return bool|null
	 */
	public static function allowed( $check ) {
		return self::$inside > 0 && SaveEvents::running() ? false : $check;
	}

	/**
	 * Custom fields or terms Polylang copies to a translation: none during save events.
	 *
	 * @param mixed $keys Names Polylang would copy.
	 * @return mixed
	 */
	public static function copies( $keys ) {
		return SaveEvents::running() ? array() : $keys;
	}
}
