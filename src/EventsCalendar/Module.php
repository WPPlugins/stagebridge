<?php
/**
 * Community module for The Events Calendar.
 *
 * @package StageBridge
 */

namespace StageBridge\EventsCalendar;

use StageBridge\Container;
use StageBridge\Contracts\AdapterModule;
use StageBridge\Contracts\CarriesContent;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\BlockReferences;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the dates, venue and organizers of events (EventFields) with the events, which stay ordinary posts,
 * and the venues and organizers themselves.
 */
final class Module implements AdapterModule, CarriesContent {

	/**
	 * Module ID.
	 */
	public function get_id(): string {
		return 'events-calendar';
	}

	/**
	 * Community contract.
	 */
	public function get_contract_version(): string {
		return '1.4.0';
	}

	/**
	 * Say which blocks name a venue or an organizer, and keep the two sites apart in The Events Calendar's memory.
	 *
	 * @param Container $container Community container.
	 */
	public function register( Container $container ): void {
		add_filter(
			'stagebridge_block_references',
			static function ( $references ) {
				$references                                       = (array) $references;
				$references['tribe/event-venue']['venue']         = BlockReferences::KIND_POST . ':' . VenueAdapter::POST_TYPE;
				$references['tribe/event-organizer']['organizer'] = BlockReferences::KIND_POST . ':' . OrganizerAdapter::POST_TYPE;
				return $references;
			}
		);
		add_action( 'stagebridge_site_switched', array( Runtime::class, 'site_switched' ) );
	}

	/**
	 * Venues and organizers. Events are public posts, which are watched anyway.
	 *
	 * @return list<string>
	 */
	public function carried_post_types(): array {
		return array( VenueAdapter::POST_TYPE, OrganizerAdapter::POST_TYPE );
	}

	/**
	 * None: event categories are ordinary terms.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public function carries_taxonomy( string $taxonomy ): bool {
		unset( $taxonomy );
		return false;
	}

	/**
	 * Fields of events, venues and organizers.
	 *
	 * @param string $key Post meta key.
	 */
	public function carries_post_meta( string $key ): bool {
		$keys = array_merge( array( EventFields::VENUES, EventFields::ORGANIZERS ), ...array_values( EventFields::keys() ), ...array_values( VenueAdapter::keys() ), ...array_values( OrganizerAdapter::keys() ) );
		return in_array( $key, $keys, true );
	}

	/**
	 * None: a save shows in the post and meta hooks.
	 *
	 * @return list<string>
	 */
	public function change_actions(): array {
		return array();
	}

	/**
	 * Register venues and organizers, claim their post types and add the fields of events.
	 *
	 * @param AdapterRegistry $registry     Registry.
	 * @param LocalSite       $site         Site.
	 * @param bool            $running_site Runtime ownership, not needed.
	 */
	public function register_adapters( AdapterRegistry $registry, LocalSite $site, bool $running_site ): void {
		$site->use_post_fields( EventFields::POST_TYPE, new EventFields() );
		$site->references()->claim_post_type( VenueAdapter::POST_TYPE, VenueAdapter::TYPE );
		$site->references()->claim_post_type( OrganizerAdapter::POST_TYPE, OrganizerAdapter::TYPE );
		$registry->register( new VenueAdapter( $site ) );
		$registry->register( new OrganizerAdapter( $site ) );
	}

	/**
	 * The tables of event dates name events by their number on one site: each site works out its own (EventFields).
	 *
	 * @return array<string, string>
	 */
	public function table_classifications(): array {
		return array(
			'tec_events'      => 'derived',
			'tec_occurrences' => 'derived',
		);
	}
}
