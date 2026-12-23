<?php
/**
 * Venues of The Events Calendar.
 *
 * @package StageBridge
 */

namespace StageBridge\EventsCalendar;

defined( 'ABSPATH' ) || exit;

/**
 * A venue with its address, contact details and map choices.
 */
final class VenueAdapter extends LinkedPostAdapter {

	public const TYPE = 'event_venue';

	public const POST_TYPE = 'tribe_venue';

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * Post type.
	 */
	protected function post_type(): string {
		return self::POST_TYPE;
	}

	/**
	 * Records.
	 */
	protected function records_name(): string {
		return __( 'Event venues', 'stagebridge' );
	}

	/**
	 * Address, contact details and map.
	 *
	 * @return array<string, list<string>>
	 */
	public static function keys(): array {
		// The Events Calendar keeps a venue's map switches twice, the second time under the names an event uses
		// (Venue::save_meta()). Pages read the first, and both come across.
		return array(
			'address' => array( '_VenueAddress', '_VenueCity', '_VenueCountry', '_VenueGeoAddress', '_VenueLat', '_VenueLng', '_VenueOverwriteCoords', '_VenueProvince', '_VenueState', '_VenueStateProvince', '_VenueZip' ),
			'contact' => array( '_VenuePhone', '_VenueURL' ),
			'map'     => array( '_EventShowMap', '_EventShowMapLink', '_VenueShowMap', '_VenueShowMapLink' ),
		);
	}

	/**
	 * Kind of the rows.
	 */
	public function type_label(): string {
		return __( 'Event venue', 'stagebridge' );
	}

	/**
	 * Field labels.
	 *
	 * @return array<string, string>
	 */
	public function field_labels(): array {
		return array(
			'address' => __( 'Address', 'stagebridge' ),
			'contact' => __( 'Phone and website', 'stagebridge' ),
			'map'     => __( 'Map', 'stagebridge' ),
		) + parent::field_labels();
	}
}
