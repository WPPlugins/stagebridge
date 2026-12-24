<?php
/**
 * Classic navigation menus.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Database\Answered;
use StageBridge\WordPress\References;
use StageBridge\WordPress\StoredOption;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Menu terms (the nav_menu taxonomy) and the theme locations they are assigned to.
 *
 * Payload fields: name, slug, description and locations. Locations are kept
 * per theme, as WordPress keeps them: a map of theme folder (stylesheet) to the
 * sorted location names this menu holds in that theme's settings, listing only
 * themes where it holds one. They are read from and written to nav_menu_locations
 * in the stored theme_mods_<theme> option of each theme, whichever theme is
 * active, so a pull that also switches the theme (applied after content) brings
 * the new theme's locations, the old theme keeps its own, and one theme's
 * location names never land in another theme's settings. The menu's own ID is
 * written, so a location always names the destination's copy of the menu. The
 * theme's setting (PluginSettingAdapter) keeps nav_menu_locations per site.
 *
 * Reads use no theme_mod or option filter: in admin and WP-Cron requests
 * Polylang adds a virtual location per language (primary___ja) to
 * get_nav_menu_locations(), in REST requests it swaps in the current language's
 * menu, and inside the staging scope it would use live's theme and its own
 * options kept in memory. Polylang stores a location's menu per language in its
 * own option (polylang, key nav_menus), which is Polylang's data and travels
 * with Polylang's settings, so StageBridge never reads or writes language
 * locations here.
 */
final class MenuAdapter extends TermRecords implements \StageBridge\Kernel\Contracts\HasNaturalKey, \StageBridge\WordPress\ReadsStoredSettings {

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return References::TYPE_MENU;
	}

	/**
	 * WordPress keeps menu names and slugs unique, and finds menus by slug (Elementor's menu widget too).
	 *
	 * @return list<string>
	 */
	public function natural_key_fields(): array {
		return array( 'slug', 'name' );
	}

	/**
	 * Fields merge independently.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}

	/**
	 * Whether the term is a menu.
	 *
	 * @param \WP_Term $term Term.
	 */
	protected function owns( \WP_Term $term ): bool {
		return 'nav_menu' === $term->taxonomy;
	}

	/**
	 * Menu IDs.
	 *
	 * @return list<int>
	 */
	protected function discovery_ids(): array {
		return $this->ids_parents_first( array( 'nav_menu' ) );
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Term                    $term    Menu.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Term $term, array $pending ): array {
		$locations = array();
		foreach ( self::themes() as $theme ) {
			$held = self::held( self::locations( self::theme_mods( $theme ) ), $term->term_id );
			if ( array() !== $held ) {
				$locations[ $theme ] = $held;
			}
		}
		ksort( $locations, SORT_STRING );

		return array(
			'name'        => $term->name,
			'slug'        => $term->slug,
			'description' => $term->description,
			'locations'   => $locations,
		);
	}

	/**
	 * Write the menu and its locations.
	 *
	 * @param \WP_Term|null        $existing   Menu to replace.
	 * @param array<string, mixed> $payload    Payload.
	 * @param Unresolved           $unresolved Unused, menus hold no references.
	 */
	protected function write( ?\WP_Term $existing, array $payload, Unresolved $unresolved ): int {
		$name = (string) ( $payload['name'] ?? '' );
		$args = array(
			'slug'        => (string) ( $payload['slug'] ?? '' ),
			'description' => (string) ( $payload['description'] ?? '' ),
		);

		if ( null === $existing ) {
			$result = wp_insert_term( wp_slash( $name ), 'nav_menu', wp_slash( $args ) );
		} else {
			$result = wp_update_term( $existing->term_id, 'nav_menu', wp_slash( array_merge( $args, array( 'name' => $name ) ) ) );
		}
		self::check( $result );
		$id = is_array( $result ) ? (int) $result['term_id'] : 0;

		list( $wanted, $earlier ) = self::wanted( $payload['locations'] ?? array() );
		$themes                   = array_keys( $wanted );
		if ( ! $earlier ) {
			// Themes the source does not list lose this menu's locations, as on the source.
			foreach ( self::themes() as $theme ) {
				if ( array() !== self::held( self::locations( self::theme_mods( $theme ) ), $id ) ) {
					$themes[] = $theme;
				}
			}
		}
		foreach ( array_unique( $themes ) as $theme ) {
			$mods      = self::theme_mods( $theme );
			$locations = self::locations( $mods );
			$before    = $locations;
			foreach ( $locations as $location => $menu_id ) {
				if ( (int) $menu_id === $id && ! in_array( (string) $location, $wanted[ $theme ] ?? array(), true ) ) {
					unset( $locations[ $location ] );
				}
			}
			foreach ( $wanted[ $theme ] ?? array() as $location ) {
				$locations[ $location ] = $id;
			}
			if ( $locations !== $before ) {
				$mods['nav_menu_locations'] = $locations;
				StoredOption::update( 'theme_mods_' . $theme, $mods );
			}
		}

		return $id;
	}

	/**
	 * The settings of every theme, which hold the places of a menu and are written whole (ReadsStoredSettings).
	 *
	 * @param string|null $local_key Local key.
	 * @return list<string>
	 */
	public function setting_names( ?string $local_key ): array {
		unset( $local_key );
		return array_map(
			static function ( string $theme ): string {
				return 'theme_mods_' . $theme;
			},
			self::themes()
		);
	}

	/**
	 * Delete an empty menu.
	 *
	 * Deleting a menu also deletes its items. Items that came from the source
	 * were removed first, so remaining items are destination only and must
	 * be preserved: the menu stays and the item fails for review.
	 *
	 * @param \WP_Term $term Menu.
	 * @throws \RuntimeException When the menu still has items or WordPress refuses.
	 */
	protected function delete( \WP_Term $term ): void {
		global $wpdb;
		// Read directly: WordPress keeps "no links" of a read that was not answered, in a lasting object cache for the next pull too.
		$item = $wpdb->get_var( $wpdb->prepare( 'SELECT object_id FROM %i WHERE term_taxonomy_id = %d LIMIT 1', $wpdb->term_relationships, $term->term_taxonomy_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read right before the removal, never cached.
		Answered::check( $wpdb );
		if ( null !== $item ) {
			throw new \RuntimeException( 'The menu still has items that exist only on this site. It was not deleted.' );
		}

		$result = wp_delete_nav_menu( $term->term_id );
		self::check( $result );
		if ( true !== $result ) {
			throw new \RuntimeException( 'WordPress did not delete the menu.' );
		}
	}

	/**
	 * Location names a menu holds in a set of locations, sorted.
	 *
	 * @param array<int|string, mixed> $locations Locations to menu IDs.
	 * @param int                      $menu      Menu ID.
	 * @return list<string>
	 */
	private static function held( array $locations, int $menu ): array {
		$held = array();
		foreach ( $locations as $location => $menu_id ) {
			if ( is_numeric( $menu_id ) && (int) $menu_id === $menu ) {
				$held[] = (string) $location;
			}
		}
		sort( $held, SORT_STRING );
		return $held;
	}

	/**
	 * Locations a payload asks for, by theme, and whether the payload is of an earlier
	 * release. That one holds one list of location names, which meant the destination's
	 * active theme and said nothing about other themes, so only the active theme changes.
	 *
	 * @param mixed $locations Payload locations.
	 * @return array{0: array<string, list<string>>, 1: bool}
	 */
	private static function wanted( $locations ): array {
		if ( ! is_array( $locations ) ) {
			return array( array(), false );
		}
		$earlier = array() !== $locations && array_keys( $locations ) === range( 0, count( $locations ) - 1 );
		if ( $earlier ) {
			$active    = (string) StoredOption::get( 'stylesheet', '' );
			$locations = '' === $active ? array() : array( $active => $locations );
		}
		$wanted = array();
		foreach ( $locations as $theme => $names ) {
			if ( self::is_theme( (string) $theme ) && is_array( $names ) ) {
				$wanted[ (string) $theme ] = array_values( array_map( 'strval', $names ) );
			}
		}
		return array( $wanted, $earlier );
	}


	/**
	 * Themes with stored settings on this site, by folder name.
	 *
	 * @return list<string>
	 */
	private static function themes(): array {
		global $wpdb;
		$names = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'theme_mods_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lists option names only, values are read through the option cache.
		// Never no themes in their place: the settings of each are read again by this list and written whole.
		Answered::check( $wpdb );
		$themes = array();
		foreach ( $names as $name ) {
			$theme = substr( (string) $name, strlen( 'theme_mods_' ) );
			if ( self::is_theme( $theme ) ) {
				$themes[] = $theme;
			}
		}
		sort( $themes, SORT_STRING );
		return $themes;
	}

	/**
	 * Whether a name can be a theme folder.
	 *
	 * @param string $theme Name.
	 */
	private static function is_theme( string $theme ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,150}$/D', $theme );
	}

	/**
	 * Stored settings of a theme.
	 *
	 * @param string $theme Theme folder (stylesheet).
	 * @return array<mixed>
	 */
	private static function theme_mods( string $theme ): array {
		$mods = StoredOption::get( 'theme_mods_' . $theme, array() );
		return is_array( $mods ) ? $mods : array();
	}

	/**
	 * Menu locations in a theme's stored settings.
	 *
	 * @param array<mixed> $mods Theme settings.
	 * @return array<int|string, mixed>
	 */
	private static function locations( array $mods ): array {
		return isset( $mods['nav_menu_locations'] ) && is_array( $mods['nav_menu_locations'] ) ? $mods['nav_menu_locations'] : array();
	}
}
