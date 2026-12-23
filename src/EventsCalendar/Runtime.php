<?php
/**
 * The Events Calendar's own code, as the running WordPress loaded it.
 *
 * @package StageBridge
 */

namespace StageBridge\EventsCalendar;

use TEC\Events\Custom_Tables\V1\Tables\Events as EventsTable;
use TEC\Events\Custom_Tables\V1\Tables\Occurrences as OccurrencesTable;
use TEC\Events\Custom_Tables\V1\Updates\Events;
use TEC\Events\Custom_Tables\V1\Updates\Meta_Watcher;

defined( 'ABSPATH' ) || exit;

/**
 * Two things The Events Calendar keeps in memory belong to one site, but StageBridge reads and writes staging in
 * the same request as live (Staging\StagingScope):
 *
 * - its settings, which it reads once per request and writes back whole when it records the dates of the first
 *   and the last event. Kept for the other site, they replaced that site's settings.
 * - the numbers of the events whose dates changed, whose table rows it writes when the request ends. By then
 *   live is back, so staging's numbers would be written into live's tables.
 *
 * Both are dropped or put aside whenever the site changes.
 */
final class Runtime {

	/**
	 * Live's events The Events Calendar still has to write rows for, while staging is being worked on.
	 *
	 * @var list<int>
	 */
	private static $waiting = array();

	/**
	 * Whether this WordPress loaded The Events Calendar with its own tables.
	 */
	private static function loaded(): bool {
		return function_exists( 'tribe' ) && class_exists( Events::class ) && class_exists( EventsTable::class ) && class_exists( OccurrencesTable::class );
	}

	/**
	 * Whether the site at hand has The Events Calendar's tables.
	 */
	public static function has_tables(): bool {
		global $wpdb;
		if ( ! self::loaded() ) {
			return false;
		}
		foreach ( array( EventsTable::table_name( true ), OccurrencesTable::table_name( true ) ) as $table ) {
			if ( 0 !== strcasecmp( $table, (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Asked once per event written: the tables of the site at hand may be made at any time.
				return false;
			}
		}
		return true;
	}

	/**
	 * Write the rows of an event of the site at hand again, and the dates of the first and the last event.
	 *
	 * @param int $id Post ID.
	 */
	public static function rebuild( int $id ): bool {
		self::forget_settings();
		$events = tribe( Events::class );
		if ( ! $events->update( $id ) ) {
			return false;
		}
		$events->rebuild_known_range();
		return true;
	}

	/**
	 * Whether the row of an event starts at another time than the event itself.
	 *
	 * @param int $id Post ID.
	 */
	public static function outdated( int $id ): bool {
		global $wpdb;
		$row = $wpdb->get_var( $wpdb->prepare( 'SELECT start_date FROM %i WHERE post_id = %d', EventsTable::table_name( true ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Asked only after The Events Calendar could not write the row.
		return null !== $row && strtotime( (string) $row ) !== strtotime( (string) get_post_meta( $id, '_EventStartDate', true ) );
	}

	/**
	 * Run work while The Events Calendar does not take a trashed venue or organizer off its events.
	 *
	 * @param callable():void $work Work.
	 */
	public static function without_cleanup( callable $work ): void {
		$removed = array();
		if ( class_exists( \Tribe__Events__Main::class, false ) ) {
			$plugin = \Tribe__Events__Main::instance();
			foreach ( array(
				'trash_' . VenueAdapter::POST_TYPE     => 'cleanupPostVenues',
				'trash_' . OrganizerAdapter::POST_TYPE => 'cleanupPostOrganizers',
			) as $hook => $method ) {
				$callback = array( $plugin, $method );
				if ( remove_action( $hook, $callback ) ) {
					$removed[ $hook ] = $callback;
				}
			}
		}
		try {
			$work();
		} finally {
			foreach ( $removed as $hook => $callback ) {
				add_action( $hook, $callback );
			}
		}
	}

	/**
	 * The request now works on the other site.
	 *
	 * @param bool $staging Whether staging was entered. False when live is back.
	 */
	public static function site_switched( bool $staging ): void {
		if ( ! function_exists( 'tribe' ) ) {
			return;
		}
		self::forget_settings();
		if ( ! class_exists( Meta_Watcher::class, false ) ) {
			// No event changed in this request.
			return;
		}
		$watcher = tribe( Meta_Watcher::class );
		$marked  = array_map( 'intval', $watcher->get_marked_ids() );
		if ( array() !== $marked ) {
			$watcher->remove( ...$marked );
		}
		if ( $staging ) {
			self::$waiting = $marked;
			return;
		}
		foreach ( self::$waiting as $id ) {
			$watcher->push( $id );
		}
		self::$waiting = array();
	}

	/**
	 * Have The Events Calendar read its settings again.
	 */
	private static function forget_settings(): void {
		if ( function_exists( 'tribe_unset_var' ) && class_exists( \Tribe__Settings_Manager::class, false ) ) {
			tribe_unset_var( \Tribe__Settings_Manager::OPTION_CACHE_VAR_NAME );
		}
	}
}
