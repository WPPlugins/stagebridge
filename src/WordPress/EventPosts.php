<?php
/**
 * Posts of event plugins, which stay as they are on each site.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * The post types of event plugins (Daniel, 2026-12-14). An event keeps its dates and its
 * links in the plugin's own meta and tables, which StageBridge does not copy, so a pulled event would arrive
 * broken or with wrong dates. Until a module carries them, as one does for The Events Calendar, ContentPolicy
 * never lists these post types as portable: such a post is not discovered, compared, copied or deleted on either site, and the review says
 * so (note()). Deleting one on a site therefore never deletes it on the other.
 *
 * This file is the only place that names them. Events Manager's "event" and "location" are common names that
 * sites register for their own content, so they are left out only while Events Manager is active on live or on
 * staging (Daniel, 2026-12-14), and move as plain posts otherwise. One site having it is enough, so neither
 * direction moves them half done.
 */
final class EventPosts {

	/**
	 * Modern Events Calendar's events. The Events Calendar's are carried by its module (EventsCalendar\Module).
	 */
	public const TYPES = array( 'mec-events' );

	/**
	 * Events Manager's post types, left out only while that plugin is active on a site of the pair.
	 */
	public const EVENTS_MANAGER_TYPES = array( 'event', 'location' );

	/**
	 * Events Manager's main file, as listed in active_plugins.
	 */
	public const EVENTS_MANAGER = 'events-manager/events-manager.php';

	/**
	 * Whether Events Manager is on the list of active plugins of the running site.
	 */
	public static function events_manager_active(): bool {
		return in_array( self::EVENTS_MANAGER, (array) get_option( 'active_plugins', array() ), true );
	}

	/**
	 * Whether Events Manager is active on the site whose options table this is, read with one query.
	 *
	 * @param \wpdb  $db    Connection of that site.
	 * @param string $table Its options table.
	 */
	public static function events_manager_active_in( \wpdb $db, string $table ): bool {
		$value = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $table, 'active_plugins' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One indexed read of the plugin list, only while planning.
		$list  = null === $value ? array() : StagingValues::plain( (string) $value );
		return is_array( $list ) && in_array( self::EVENTS_MANAGER, $list, true );
	}

	/**
	 * Post types left out of pulls and pushes.
	 *
	 * @param bool $pair_has_events_manager Whether Events Manager is active on the other site of the pair.
	 * @return list<string>
	 */
	public static function left_out( bool $pair_has_events_manager = false ): array {
		if ( $pair_has_events_manager || self::events_manager_active() ) {
			return array_merge( self::TYPES, self::EVENTS_MANAGER_TYPES );
		}
		return self::TYPES;
	}

	/**
	 * Whether the current site holds a post of a type that is left out (not in the trash). Asked once when a review is prepared.
	 *
	 * @param bool $pair_has_events_manager Whether Events Manager is active on the other site of the pair.
	 */
	public static function exist( bool $pair_has_events_manager = false ): bool {
		return array() !== get_posts(
			array(
				'post_type'      => self::left_out( $pair_has_events_manager ),
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);
	}

	/**
	 * The note the review shows when a site holds such posts.
	 *
	 * @param bool $events_manager Whether Events Manager is active on a site of the pair.
	 */
	public static function note( bool $events_manager = false ): string {
		if ( $events_manager ) {
			return __( 'Events from Events Manager and Modern Events Calendar (with their locations) are left as they are on each site. Their dates and links are kept in the plugin\'s own tables, which StageBridge does not copy yet.', 'stagebridge' );
		}
		return __( 'Events from Modern Events Calendar are left as they are on each site. Their dates and links are kept in the plugin\'s own tables, which StageBridge does not copy yet.', 'stagebridge' );
	}
}
