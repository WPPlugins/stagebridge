<?php
/**
 * Plugin and theme settings as resources.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Database\SureOption;
use StageBridge\Kernel\Contracts\ComparesEmptyAlike;
use StageBridge\Kernel\Contracts\KeepsSettingsPerSite;
use StageBridge\Kernel\Contracts\TellsPersonChanges;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\Kernel\Uuid;
use StageBridge\WordPress\StoredOption;
use StageBridge\WordPress\ContentPolicy;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\PersonChanges;
use StageBridge\WordPress\PluginOwnership;
use StageBridge\WordPress\Portable;

defined( 'ABSPATH' ) || exit;

/**
 * The options a plugin or theme owns, one resource per option, so the setup
 * done on staging moves with the plugin and is compared three ways like
 * pages: changed only on one site is copied, changed on both is a conflict.
 *
 * Which options belong to which plugin comes from PluginOwnership. Site
 * addresses inside values travel as tokens. Values PHP objects would need
 * to be rebuilt from are left alone.
 */
final class PluginSettingAdapter implements TellsPersonChanges, KeepsSettingsPerSite, ComparesEmptyAlike, \StageBridge\Kernel\Contracts\HeldWithPackage, \StageBridge\Kernel\Contracts\LosesOwners, \StageBridge\Kernel\Contracts\ReadsCreateTarget, \StageBridge\WordPress\ReadsStoredSettings {

	public const TYPE = 'plugin_setting';

	/**
	 * Keys of a theme's settings (theme_mods) that hold this site's own IDs, kept per site:
	 * never compared, never copied, and the destination's own kept when the rest is written.
	 * nav_menu_locations holds menu term IDs: MenuAdapter carries each menu's locations
	 * with its identity. custom_css_post_id names the theme's Additional CSS post, a
	 * post type StageBridge never copies. custom_logo names the logo attachment, which
	 * travels as the site_logo option (WordPress keeps the two in step).
	 * header_image_data holds the header image's attachment ID with its size and
	 * alt text, stored as an object, so the header image stays per site with its
	 * address (header_image): the two always match.
	 */
	private const THEME_ID_KEYS = array( 'nav_menu_locations', 'custom_css_post_id', 'custom_logo', 'header_image', 'header_image_data' );

	/**
	 * Namespace of plugin setting UUIDs.
	 */
	public const UUID_NAMESPACE = '0b6f3d6a-6a8c-4e1e-9d55-2f4b7a1c9e30';

	/**
	 * The site.
	 *
	 * @var LocalSite
	 */
	private $site;

	/**
	 * Ownership of options.
	 *
	 * @var PluginOwnership
	 */
	private $ownership;

	/**
	 * Whether a rollback is working (rollback_mode()).
	 *
	 * @var bool
	 */
	private $rollback = false;

	/**
	 * This site's plugins and themes folders, to tell whether a plugin or theme is installed here.
	 *
	 * @var array{plugins: string, themes: string}
	 */
	private $folders;

	/**
	 * Constructor.
	 *
	 * @param LocalSite       $site        The site.
	 * @param PluginOwnership $ownership   Ownership of options.
	 * @param string          $plugins_dir This site's plugins folder, empty when unknown.
	 * @param string          $themes_dir  This site's themes folder, empty when unknown.
	 */
	public function __construct( LocalSite $site, PluginOwnership $ownership, string $plugins_dir = '', string $themes_dir = '' ) {
		$this->site      = $site;
		$this->ownership = $ownership;
		$this->folders   = array(
			'plugins' => rtrim( $plugins_dir, '/' ),
			'themes'  => rtrim( $themes_dir, '/' ),
		);
	}

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * A setting is one value.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_WHOLE;
	}

	/**
	 * UUID of an option name.
	 *
	 * @param string $name Option name.
	 */
	public static function uuid( string $name ): string {
		return Uuid::derive( self::UUID_NAMESPACE, $name );
	}

	/**
	 * Package owning a setting, for example "plugins/akismet".
	 *
	 * @param string $name Option name.
	 */
	public function owner( string $name ): string {
		// A setting a module keeps on each site (Contracts\KeepsLocalSettings) belongs to no package here,
		// so it is never listed, compared, written or deleted, whatever staging recorded.
		return self::kept_local( $name ) ? '' : $this->ownership->owner_of_option( $name );
	}

	/**
	 * Whether each site keeps this setting as it is (ContentPolicy::is_kept_per_site(): what binds a site to an
	 * outside account, and cached update data, or an option of a plugin that keeps all its settings per site). Never discovered, compared or written by a pull or push.
	 *
	 * @param string $local_key Option name.
	 */
	public function kept_per_site( string $local_key ): bool {
		return ContentPolicy::is_kept_per_site( $local_key ) || $this->ownership->is_kept_per_site( $local_key );
	}

	/**
	 * While an undo works, a setting each site keeps can still be read, put back from its recovery copy and
	 * removed, which only restores this site's own earlier value (a pull made before a release that keeps it
	 * overwrote it). Never on for planning or a forward write.
	 *
	 * @param bool $on Whether a rollback is working.
	 */
	public function rollback_mode( bool $on ): void {
		$this->rollback = $on;
	}

	/**
	 * Whether the option is no plugin's setting any more, and none each site keeps either (LosesOwners).
	 *
	 * @param string $local_key Option name.
	 * @param bool   $was_here  Whether it existed before the push or pull.
	 */
	public function lost_owner( string $local_key, bool $was_here ): bool {
		return '' === $this->owner( $local_key ) && ! $this->kept_per_site( $local_key ) && ( $was_here || $this->exists( $local_key ) );
	}

	/**
	 * Whether this adapter may work on an option now: a plugin's setting, or in rollback mode one each site keeps.
	 *
	 * @param string $name Option name.
	 */
	private function usable( string $name ): bool {
		return '' !== $this->owner( $name ) || ( $this->rollback && $this->kept_per_site( $name ) );
	}

	/**
	 * Whether adapter modules declare a whole setting as each site's own.
	 *
	 * @param string $name Option name.
	 */
	private static function kept_local( string $name ): bool {
		// Cached per request; fails closed (kept local) when no plugin is booted.
		return \StageBridge\Modules\ModuleRegistry::keeps_local_setting( $name );
	}

	/**
	 * Owned options of this site.
	 *
	 * @return iterable<DiscoveredResource>
	 */
	public function discover(): iterable {
		global $wpdb;
		foreach ( array_keys( $this->ownership->options_in( $wpdb ) ) as $name ) {
			$payload = $this->payload( (string) $name );
			if ( null !== $payload ) {
				$this->site->references()->map_discovered( self::uuid( (string) $name ), self::TYPE, (string) $name );
				yield new DiscoveredResource( (string) $name, Fingerprint::of( $payload ) );
			}
		}
	}

	/**
	 * Current fingerprint.
	 *
	 * @param string $local_key Option name.
	 */
	public function fingerprint( string $local_key ): ?string {
		$payload = $this->payload( $local_key );
		return null === $payload ? null : Fingerprint::of( $payload );
	}

	/**
	 * Field fingerprints.
	 *
	 * @param string $local_key Option name.
	 * @return array<string, string>
	 */
	public function field_fingerprints( string $local_key ): array {
		$payload = $this->payload( $local_key );
		return null === $payload ? array() : Fingerprint::fields( $payload );
	}

	/**
	 * Portable payload.
	 *
	 * @param string $local_key Option name.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the option is missing or not a plugin's.
	 */
	public function export( string $local_key ): array {
		$payload = $this->payload( $local_key );
		if ( null === $payload ) {
			throw new \RuntimeException( sprintf( 'No plugin setting %s.', $local_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $payload;
	}

	/**
	 * The option (ReadsStoredSettings).
	 *
	 * @param string|null $local_key Local key.
	 * @return list<string>
	 */
	public function setting_names( ?string $local_key ): array {
		return null === $local_key ? array() : array( $local_key );
	}

	/**
	 * The option a create of this setting would write: apply() writes over one that exists (D2). An option whose
	 * compared value is empty is no setting (is_empty()), and one that holds only parts each site keeps, such as
	 * the menu locations a menu of this job wrote into a theme's settings, keeps those parts (keep_local()).
	 * Both only for a value this adapter reads: one it does not, such as a PHP object or an incomplete class
	 * while its plugin is off here, would compare as empty, yet it is a setting and is never written over.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return array{key: string, fingerprint: string|null}|null
	 */
	public function create_target( array $payload ): ?array {
		$name = (string) ( $payload['name'] ?? '' );
		if ( '' === $name ) {
			return null;
		}
		// A create has no key yet, so nothing read this setting again: one saved while this request runs is not in its cache.
		StoredOption::read_again( $name );
		if ( ! $this->exists( $name ) ) {
			return null;
		}
		$found = $this->fingerprint( $name );
		if ( null !== $found && self::is_empty( $name, get_option( $name ) ) ) {
			return null;
		}
		return array(
			'key'         => $name,
			'fingerprint' => $found,
		);
	}

	/**
	 * Write the setting. Idempotent per operation ID.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Option name, or null when new here.
	 * @param array<string, mixed> $payload      Portable payload.
	 * @param string               $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the option is not a plugin's setting.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		$name = (string) ( $payload['name'] ?? '' );
		if ( ( null !== $local_key && $local_key !== $name ) || self::uuid( $name ) !== $uuid || ! $this->usable( $name ) ) {
			throw new \InvalidArgumentException( sprintf( 'Option "%s" is not a plugin setting on this site.', $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$operations = get_option( OptionAdapter::OPERATIONS_OPTION, array() );
		$operations = is_array( $operations ) ? $operations : array();
		$key        = self::TYPE . ':' . $name;
		if ( ( $operations[ $key ] ?? '' ) !== $operation_id ) {
			$value = $this->site->tokens()->detokenize( $payload['value'] ?? null );
			$value = self::keep_local( $name, $value, $this->exists( $name ) ? get_option( $name ) : null );
			if ( ! $this->exists( $name ) ) {
				StoredOption::sure_missing( $name );
				add_option( $name, $value );
			} elseif ( self::stored( get_option( $name ) ) !== self::stored( $value ) ) {
				update_option( $name, $value );
				SureOption::written( $name, false );
			}
			$operations[ $key ] = $operation_id;
			update_option( OptionAdapter::OPERATIONS_OPTION, $operations, false );
		}
		$this->site->references()->map( $uuid, self::TYPE, $name );
		return $name;
	}

	/**
	 * Whether the option's current state here is one a person left at or
	 * after a time, by this site's record of person changes.
	 *
	 * @param string $local_key Option name.
	 * @param int    $since     Unix time.
	 */
	public function person_changed( string $local_key, int $since ): bool {
		if ( ContentPolicy::is_bookkeeping_name( $local_key ) ) {
			// Never a person's change, not even while a save is in progress (docs/internal-changes.md, rule 7).
			return false;
		}
		if ( PersonChanges::saving_now() ) {
			// A person's save here is not stored yet: never take a change for the plugin's own meanwhile.
			return true;
		}
		return PersonChanges::is_person_change( PersonChanges::load(), $local_key, $this->state_now( $local_key ), $since, self::empty_fingerprints( $local_key ) );
	}

	/**
	 * Whether the option holds exactly what a person last saved here, by this site's record of person changes.
	 * Only the entry itself counts: a record that is not sure about a time never makes this true.
	 *
	 * @param string $local_key Option name.
	 */
	public function left_by_person( string $local_key ): bool {
		return PersonChanges::is_last_saved( PersonChanges::load(), $local_key, $this->state_now( $local_key ), self::empty_fingerprints( $local_key ) );
	}

	/**
	 * State of the option now, as the record of person changes writes it.
	 *
	 * @param string $local_key Option name.
	 */
	private function state_now( string $local_key ): string {
		return $this->exists( $local_key ) ? PersonChanges::state( $local_key, get_option( $local_key ) ) : PersonChanges::DELETED;
	}

	/**
	 * What is compared of an option's value: the value as stored, without
	 * what each site keeps for itself. The payload adds URL tokens on top.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Option value.
	 * @return array{name: string, value: mixed}
	 */
	public static function canonical( string $name, $value ): array {
		return array(
			'name'  => $name,
			'value' => self::stored( self::without_local( $name, $value ) ),
		);
	}

	/**
	 * Whether a value is the empty setting: "" or an empty array, as compared
	 * (canonical()). Saving a settings screen can rewrite "" as an empty
	 * array; WooCommerce, Settings, General does so for its country lists.
	 * Both mean nothing set, and so does no option at all: for comparison and
	 * authorship the three are one value (Daniel, 2026-11-02).
	 *
	 * Kept narrow on purpose. false and null already compare as "" because
	 * WordPress stores them as "" (stored()). "0", 0, "no" and the like are
	 * real values a plugin can read differently from nothing, so they stay
	 * values. Only the top level counts: inside an array a missing key and
	 * an empty one can mean different things to a plugin.
	 *
	 * The payload keeps the value as it is, so a plugin new to the
	 * destination still gets an empty array where it stored one.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Option value.
	 */
	public static function is_empty( string $name, $value ): bool {
		$stored = self::canonical( $name, $value )['value'];
		return '' === $stored || array() === $stored;
	}

	/**
	 * Fingerprints a setting has when its value is empty (is_empty()), in either form.
	 *
	 * @param string $name Option name.
	 * @return list<string>
	 */
	public static function empty_fingerprints( string $name ): array {
		return array(
			Fingerprint::of(
				array(
					'name'  => $name,
					'value' => '',
				)
			),
			Fingerprint::of(
				array(
					'name'  => $name,
					'value' => array(),
				)
			),
		);
	}

	/**
	 * Fingerprints of the setting's empty value in either form (empty_fingerprints()). A setting each
	 * site keeps has none: it is never compared.
	 *
	 * @param string $local_key Option name.
	 * @return list<string>
	 */
	public function empty_fingerprints_of( string $local_key ): array {
		return '' === $this->owner( $local_key ) ? array() : self::empty_fingerprints( $local_key );
	}

	/**
	 * Whether the option exists and holds only parts each site keeps (local_keys()), so its compared value
	 * is empty because those parts are left out, never because a person cleared it.
	 *
	 * @param string $local_key Option name.
	 */
	public function holds_only_kept_parts( string $local_key ): bool {
		if ( ! $this->exists( $local_key ) ) {
			return false;
		}
		$value = get_option( $local_key );
		return is_array( $value ) && array() !== $value && array() === self::without_local( $local_key, $value );
	}

	/**
	 * Whether this site has no such option while its plugin or theme is installed here, so no option
	 * means the setting is not set. Where the plugin or theme is not installed (new to this site), a
	 * missing option is just missing: the plugin brings every setting it has (docs/internal-changes.md,
	 * rule 5). An option that exists but is not portable is not missing either.
	 *
	 * @param string $local_key Option name.
	 */
	public function is_missing( string $local_key ): bool {
		return ! $this->exists( $local_key ) && $this->installed( $this->owner( $local_key ) );
	}

	/**
	 * Whether a plugin or theme package is installed on this site. Unknown folders count as not installed.
	 *
	 * @param string $package Package, such as "plugins/akismet" or "themes/twentytwentyfive".
	 */
	private function installed( string $package ): bool {
		$parts = explode( '/', $package, 2 );
		$root  = 2 === count( $parts ) ? ( $this->folders[ $parts[0] ] ?? '' ) : '';
		if ( '' === $root || '' === $parts[1] || false !== strpos( $parts[1], '..' ) || false !== strpos( $parts[1], '/' ) ) {
			return false;
		}
		$path = $root . '/' . $parts[1];
		return is_dir( $path ) || ( 'plugins' === $parts[0] && is_file( $path ) );
	}

	/**
	 * Delete the setting.
	 *
	 * @param string $local_key    Option name.
	 * @param string $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the option is not a plugin's setting.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		if ( ! $this->usable( $local_key ) ) {
			throw new \InvalidArgumentException( sprintf( 'Option "%s" is not a plugin setting on this site.', $local_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$current = $this->exists( $local_key ) ? get_option( $local_key ) : null;
		$kept    = is_array( $current ) ? array_intersect_key( $current, array_flip( self::local_keys( $local_key, $current ) ) ) : array();
		if ( array() !== $kept ) {
			// The parts this site keeps for itself (menu locations, logo, Additional CSS, widget placement,
			// IDs adapter modules declare) never go with the setting: only what was compared is removed.
			// Deleting the whole option would also make WordPress delete site_logo for an active theme.
			update_option( $local_key, $kept );
			SureOption::written( $local_key, false );
			return;
		}
		delete_option( $local_key );
		SureOption::written( $local_key, true );
	}

	/**
	 * Payload with URL tokens, or null when the option is missing, not owned or not portable.
	 *
	 * @param string $name Option name.
	 * Whether the option loads on every request is left to each site: WordPress changes it on its own.
	 *
	 * @return array{name: string, value: mixed}|null
	 */
	private function payload( string $name ): ?array {
		if ( ! $this->usable( $name ) || ! $this->exists( $name ) ) {
			return null;
		}
		$value = get_option( $name );
		// Parts each site keeps, such as a theme's header image data (an object), never stop the rest.
		if ( ! Portable::is_portable( self::without_local( $name, $value ) ) ) {
			return null;
		}
		return array(
			'name'  => $name,
			'value' => $this->site->tokens()->tokenize( self::stored( self::without_local( $name, $value ) ) ),
		);
	}

	/**
	 * Top-level keys of a setting's value that each site keeps for itself:
	 * WordPress's widget placement inside theme_mods, and keys adapter modules
	 * declare, such as a plugin's record of its own installed version.
	 *
	 * @param string $name Option name.
	 * @param mixed  $value Value whose keys declared patterns are matched against.
	 * @return list<string>
	 */
	private static function local_keys( string $name, $value ): array {
		return array_values( array_unique( array_merge( self::kept_keys( $name ), self::id_keys( $name, $value ) ) ) );
	}

	/**
	 * Local keys written as they come when the destination has none: WordPress's widget
	 * placement inside theme_mods, and keys adapter modules declare (Contracts\KeepsLocalSettingKeys).
	 *
	 * @param string $name Option name.
	 * @return list<string>
	 */
	private static function kept_keys( string $name ): array {
		$keys = 0 === strpos( $name, 'theme_mods_' ) ? array( 'sidebars_widgets' ) : array();
		// Declared by adapter modules, never by a public filter.
		$plugin = \StageBridge\Plugin::instance();
		if ( null !== $plugin ) {
			$keys = array_merge( $keys, $plugin->modules()->local_setting_keys( $name ) );
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Local keys that hold local IDs (Contracts\KeepsLocalIdSettingKeys): never written from the source.
	 * Keys of the given values that match a declared pattern (Contracts\KeepsLocalIdSettingKeyPatterns)
	 * count too, so a key named after something this request does not know is still kept.
	 *
	 * @param string $name      Option name.
	 * @param mixed  ...$values Values whose keys are matched against the patterns.
	 * @return list<string>
	 */
	private static function id_keys( string $name, ...$values ): array {
		$keys   = 0 === strpos( strtolower( $name ), 'theme_mods_' ) ? self::THEME_ID_KEYS : array();
		$plugin = \StageBridge\Plugin::instance();
		if ( null === $plugin ) {
			return $keys;
		}
		$keys     = array_merge( $keys, $plugin->modules()->local_id_setting_keys( $name ) );
		$patterns = $plugin->modules()->local_id_setting_key_patterns( $name );
		if ( array() !== $patterns ) {
			foreach ( $values as $value ) {
				foreach ( is_array( $value ) ? array_keys( $value ) : array() as $key ) {
					foreach ( $patterns as $pattern ) {
						if ( is_string( $key ) && 1 === preg_match( $pattern, $key ) ) {
							$keys[] = $key;
							break;
						}
					}
				}
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * A value without the parts that belong to one site only.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	private static function without_local( string $name, $value ) {
		if ( is_array( $value ) ) {
			foreach ( self::local_keys( $name, $value ) as $key ) {
				unset( $value[ $key ] );
			}
		}
		return $value;
	}

	/**
	 * A value to write, with this site's own parts of the value it replaces kept.
	 *
	 * @param string $name    Option name.
	 * @param mixed  $value   Value to write.
	 * @param mixed  $current Value here now, or null.
	 * @return mixed
	 */
	private static function keep_local( string $name, $value, $current ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		// The destination's own part wins; when it has none, the incoming value is written as it was before.
		foreach ( self::kept_keys( $name ) as $key ) {
			if ( is_array( $current ) && array_key_exists( $key, $current ) ) {
				$value[ $key ] = $current[ $key ];
			}
		}
		// A local ID never comes from the source: the destination's own, or none.
		foreach ( self::id_keys( $name, $value, $current ) as $key ) {
			unset( $value[ $key ] );
			if ( is_array( $current ) && array_key_exists( $key, $current ) ) {
				$value[ $key ] = $current[ $key ];
			}
		}
		return $value;
	}

	/**
	 * Whether an option row exists.
	 *
	 * @param string $name Option name.
	 */
	private function exists( string $name ): bool {
		return StoredOption::answered(
			$name,
			static function () use ( $name ): bool {
				$missing = new \stdClass();
				return get_option( $name, $missing ) !== $missing;
			}
		);
	}

	/**
	 * A value as WordPress stores it: scalars as strings, arrays as they are.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function stored( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}
		if ( null === $value ) {
			return '';
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		return is_array( $value ) ? $value : '';
	}
}
