<?php
/**
 * Organizers of The Events Calendar.
 *
 * @package StageBridge
 */

namespace StageBridge\EventsCalendar;

defined( 'ABSPATH' ) || exit;

/**
 * An organizer with the contact details visitors see.
 */
final class OrganizerAdapter extends LinkedPostAdapter {

	public const TYPE = 'event_organizer';

	public const POST_TYPE = 'tribe_organizer';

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
		return __( 'Event organizers', 'stagebridge' );
	}

	/**
	 * Contact details.
	 *
	 * @return array<string, list<string>>
	 */
	public static function keys(): array {
		return array(
			'contact' => array( '_OrganizerEmail', '_OrganizerPhone', '_OrganizerWebsite' ),
		);
	}

	/**
	 * Kind of the rows.
	 */
	public function type_label(): string {
		return __( 'Event organizer', 'stagebridge' );
	}

	/**
	 * Field labels.
	 *
	 * @return array<string, string>
	 */
	public function field_labels(): array {
		return array( 'contact' => __( 'Phone, website and email', 'stagebridge' ) ) + parent::field_labels();
	}
}
