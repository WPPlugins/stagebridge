<?php
/**
 * Dates, venue and organizers of The Events Calendar's events.
 *
 * @package StageBridge
 */

namespace StageBridge\EventsCalendar;

use StageBridge\WordPress\CarriesPostFields;

defined( 'ABSPATH' ) || exit;

/**
 * An event is a post of the public type tribe_events whose dates, cost and links are post meta. Its venue and
 * its organizers are posts of their own (VenueAdapter, OrganizerAdapter), named by number, an organizer in one
 * row each and in the order the event shows them.
 *
 * The Events Calendar keeps the dates again in its own tables (tec_events and tec_occurrences), which name the
 * event by its number on that site. They are never copied: they are worked out again on the receiving site.
 *
 * A repeating event of the paid Events Calendar Pro keeps its rules and its series in more places. It stays as
 * it is on each site, and the review says so.
 *
 * Read in The Events Calendar 6.18.7: src/Tribe/API.php (saveEventMeta()), src/Tribe/Event_Status and
 * src/Events/Custom_Tables/V1/Updates/Events.php.
 */
final class EventFields implements CarriesPostFields {

	public const POST_TYPE = 'tribe_events';

	public const VENUES = '_EventVenueID';

	public const ORGANIZERS = '_EventOrganizerID';

	/**
	 * Rules of a repeating event in Events Calendar Pro.
	 */
	private const REPEATS = '_EventRecurrence';

	/**
	 * Dates, cost, links and display.
	 *
	 * @return array<string, list<string>>
	 */
	public function meta_fields(): array {
		return self::keys();
	}

	/**
	 * Post meta keys by payload field. What belongs together is one field, so both sites' parts are never mixed.
	 *
	 * @return array<string, list<string>>
	 */
	public static function keys(): array {
		return array(
			'event_cost'    => array( '_EventCost', '_EventCostDescription', '_EventCurrencyCode', '_EventCurrencyPosition', '_EventCurrencySymbol' ),
			'event_dates'   => array( '_EventAllDay', '_EventDuration', '_EventEndDate', '_EventEndDateUTC', '_EventStartDate', '_EventStartDateUTC', '_EventTimezone', '_EventTimezoneAbbr' ),
			'event_display' => array( '_EventDateTimeSeparator', '_EventHideFromUpcoming', '_EventShowMap', '_EventShowMapLink', '_EventTimeRangeSeparator', '_tribe_featured' ),
			'event_link'    => array( '_EventURL' ),
			'event_status'  => array( '_tribe_events_status', '_tribe_events_status_reason' ),
		);
	}

	/**
	 * Venues and organizers.
	 *
	 * @return array<string, string>
	 */
	public function reference_fields(): array {
		return array(
			'event_organizers' => self::ORGANIZERS,
			'event_venues'     => self::VENUES,
		);
	}

	/**
	 * A repeating event stays as it is on each site.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function requirement( \WP_Post $post ): ?string {
		$rules = get_post_meta( $post->ID, self::REPEATS, true );
		if ( ! is_array( $rules ) || empty( $rules['rules'] ) ) {
			return null;
		}
		return sprintf(
			/* translators: %s: title of the event. */
			__( '%s stays as it is on each site, because StageBridge does not copy repeating events. Change it by hand on the other site.', 'stagebridge' ),
			'' === $post->post_title ? (string) $post->ID : $post->post_title
		);
	}

	/**
	 * Work out the event's rows in The Events Calendar's tables of this site from the dates just written.
	 *
	 * @param int $id Post ID.
	 * @throws \RuntimeException When its rows keep other dates.
	 */
	public function written( int $id ): void {
		if ( ! Runtime::has_tables() ) {
			// Off on this site, or from before it had tables: The Events Calendar builds them itself when it is switched on.
			return;
		}
		if ( '' === (string) get_post_meta( $id, '_EventStartDate', true ) ) {
			return;
		}
		// An event whose dates The Events Calendar never could use, such as an old import without a time zone, has no
		// rows on the other site either. Only rows that still tell other dates than the ones written are an error.
		if ( ! Runtime::rebuild( $id ) && Runtime::outdated( $id ) ) {
			throw new \RuntimeException( sprintf( 'The Events Calendar could not work out the dates of event %d.', $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
	}
}
