<?php
/**
 * Which plugins are switched on, as resources.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\Contracts\RestoredLast;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\Kernel\Uuid;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/**
 * One resource per active plugin, so a pull switches on what is on at the
 * source and switches off what was switched off there (Daniel, 2026-10-19).
 *
 * The local key is the plugin basename, such as "akismet/akismet.php". An
 * active plugin exists, a plugin that is off does not: switching one on is a
 * creation and switching one off is a confirmed deletion, so the usual three
 * way rules apply, and a plugin someone switched on only on live stays on.
 *
 * On the site WordPress is running, activation goes through WordPress, so
 * the plugin's own activation code runs as it would by hand. A plugin whose
 * activation stopped the request is not tried again: the next request fails
 * the item instead. On a staging site reached through a scope, only the list
 * of active plugins is written, because its code must not run inside live's
 * request. StageBridge itself is never switched on or off.
 */
final class PluginStateAdapter implements RestoredLast, \StageBridge\Kernel\Contracts\HeldWithPackage, \StageBridge\Kernel\Contracts\ReadsCreateTarget, \StageBridge\Kernel\Contracts\NamesFilesInUse, \StageBridge\WordPress\ReadsStoredSettings {

	public const TYPE = 'plugin_state';

	/**
	 * Namespace of plugin state UUIDs.
	 */
	public const UUID_NAMESPACE = '5e2f1c7a-3b4d-4f6a-8c2e-9a1d7b3e5f60';

	/**
	 * Marker of an activation in progress, on the running site.
	 */
	public const ACTIVATING_OPTION = 'stagebridge_activating';

	/**
	 * The site.
	 *
	 * @var LocalSite
	 */
	private $site;

	/**
	 * This site's plugins folder.
	 *
	 * @var string
	 */
	private $plugins_dir;

	/**
	 * Whether this is the site WordPress is running.
	 *
	 * @var bool
	 */
	private $running;

	/**
	 * Constructor.
	 *
	 * @param LocalSite $site        The site.
	 * @param string    $plugins_dir Absolute path of this site's plugins folder.
	 * @param bool      $running     Whether this is the site WordPress is running.
	 */
	public function __construct( LocalSite $site, string $plugins_dir, bool $running ) {
		$this->site        = $site;
		$this->plugins_dir = rtrim( $plugins_dir, '/' );
		$this->running     = $running;
	}

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * On or off, nothing to merge.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_WHOLE;
	}

	/**
	 * UUID of a plugin basename.
	 *
	 * @param string $plugin Plugin basename.
	 */
	public static function uuid( string $plugin ): string {
		return Uuid::derive( self::UUID_NAMESPACE, $plugin );
	}

	/**
	 * Active plugins of this site.
	 *
	 * @return iterable<DiscoveredResource>
	 */
	public function discover(): iterable {
		foreach ( $this->active() as $plugin ) {
			if ( $this->installed( $plugin ) ) {
				$this->site->references()->map_discovered( self::uuid( $plugin ), self::TYPE, $plugin );
				yield new DiscoveredResource( $plugin, Fingerprint::of( self::payload_of( $plugin ) ) );
			}
		}
	}

	/**
	 * Fingerprint of the activation option, even after a package deletion.
	 *
	 * @param string $local_key Plugin basename.
	 */
	public function fingerprint( string $local_key ): ?string {
		return self::valid( $local_key ) && in_array( $local_key, $this->active(), true ) ? Fingerprint::of( self::payload_of( $local_key ) ) : null;
	}

	/**
	 * Field fingerprints.
	 *
	 * @param string $local_key Plugin basename.
	 * @return array<string, string>
	 */
	public function field_fingerprints( string $local_key ): array {
		return null === $this->fingerprint( $local_key ) ? array() : Fingerprint::fields( self::payload_of( $local_key ) );
	}

	/**
	 * Payload.
	 *
	 * @param string $local_key Plugin basename.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the plugin is not active here.
	 */
	public function export( string $local_key ): array {
		if ( null === $this->fingerprint( $local_key ) ) {
			throw new \RuntimeException( sprintf( 'Plugin %s is not active.', $local_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return self::payload_of( $local_key );
	}

	/**
	 * The list of plugins that are on (ReadsStoredSettings).
	 *
	 * @param string|null $local_key Local key.
	 * @return list<string>
	 */
	public function setting_names( ?string $local_key ): array {
		unset( $local_key );
		return array( 'active_plugins' );
	}

	/**
	 * The plugin's switch, when it is on here: switched on since the review, it is not this job's to switch off (D2).
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @return array{key: string, fingerprint: string|null}|null
	 */
	public function create_target( array $payload ): ?array {
		$plugin = (string) ( $payload['plugin'] ?? '' );
		$found  = $this->fingerprint( $plugin );
		return null === $found ? null : array(
			'key'         => $plugin,
			'fingerprint' => $found,
		);
	}

	/**
	 * Switch the plugin on. Idempotent: an active plugin stays as it is.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Plugin basename, or null.
	 * @param array<string, mixed> $payload      Payload.
	 * @param string               $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the plugin is not one StageBridge may switch on.
	 * @throws \RuntimeException When it is not installed here or could not be switched on.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		$plugin = (string) ( $payload['plugin'] ?? '' );
		if ( ! self::valid( $plugin ) || self::uuid( $plugin ) !== $uuid || ( null !== $local_key && $local_key !== $plugin ) ) {
			throw new \InvalidArgumentException( sprintf( 'Plugin "%s" cannot be switched on here.', $plugin ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( ! $this->installed( $plugin ) ) {
			throw new \RuntimeException( sprintf( 'Plugin "%s" is not installed on this site.', $plugin ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$this->site->references()->map( $uuid, self::TYPE, $plugin );
		if ( in_array( $plugin, $this->active(), true ) ) {
			return $plugin;
		}

		if ( ! $this->running ) {
			// Every stored entry stays, StageBridge's own and ones StageBridge does not handle included.
			$stored   = self::stored();
			$stored[] = $plugin;
			update_option( 'active_plugins', $stored );
			return $plugin;
		}

		$tried = get_option( self::ACTIVATING_OPTION, array() );
		$tried = is_array( $tried ) ? $tried : array();
		if ( ( $tried[ $plugin ] ?? '' ) === $operation_id ) {
			unset( $tried[ $plugin ] );
			self::store_tried( $tried );
			throw new \RuntimeException( sprintf( 'Switching on "%s" stopped the request last time, so it was left off.', $plugin ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$tried[ $plugin ] = $operation_id;
		update_option( self::ACTIVATING_OPTION, $tried, false );

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		// The plugin's files may have arrived in this request, after WordPress cached its plugin list.
		wp_clean_plugins_cache( false );
		$result = activate_plugin( $plugin );

		unset( $tried[ $plugin ] );
		self::store_tried( $tried );
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( sprintf( 'Plugin "%1$s" could not be switched on: %2$s', $plugin, $result->get_error_message() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $plugin;
	}

	/**
	 * Switch the plugin off.
	 *
	 * @param string $local_key    Plugin basename.
	 * @param string $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the plugin is not one StageBridge may switch off.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		if ( ! self::valid( $local_key ) ) {
			throw new \InvalidArgumentException( sprintf( 'Plugin "%s" cannot be switched off here.', $local_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( ! in_array( $local_key, $this->active(), true ) ) {
			return;
		}
		if ( $this->running ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			deactivate_plugins( $local_key );
			return;
		}
		// Only this plugin goes. Every other stored entry stays as it was.
		$stored = array();
		foreach ( self::stored() as $entry ) {
			if ( $entry !== $local_key ) {
				$stored[] = $entry;
			}
		}
		update_option( 'active_plugins', $stored );
	}

	/**
	 * The main file of every plugin that is on, as WordPress stores its name.
	 *
	 * @return array<string, string>|null
	 */
	public function files_in_use(): ?array {
		$active = \StageBridge\WordPress\StoredOption::get( 'active_plugins', array() );
		if ( ! is_array( $active ) ) {
			return null;
		}
		$out = array();
		foreach ( $active as $plugin ) {
			if ( is_string( $plugin ) && '' !== $plugin ) {
				$out[ $plugin ] = 'plugins/' . ltrim( $plugin, '/' );
			}
		}
		return $out;
	}

	/**
	 * Store the activations in progress, or delete the marker when there are none.
	 *
	 * @param array<string, mixed> $tried Plugin basename to operation ID.
	 */
	private static function store_tried( array $tried ): void {
		if ( array() === $tried ) {
			delete_option( self::ACTIVATING_OPTION );
			return;
		}
		update_option( self::ACTIVATING_OPTION, $tried, false );
	}

	/**
	 * Package of a plugin basename, for the review: "akismet/akismet.php" is "plugins/akismet".
	 *
	 * @param string $plugin Plugin basename.
	 */
	public static function package( string $plugin ): string {
		return 'plugins/' . explode( '/', $plugin )[0];
	}

	/**
	 * Whether StageBridge may switch a plugin on or off: a plain basename that is not StageBridge.
	 *
	 * @param string $plugin Plugin basename.
	 */
	public static function valid( string $plugin ): bool {
		return 1 === preg_match( '#^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)?\.php$#', $plugin )
			&& false === strpos( $plugin, '..' )
			&& 1 !== preg_match( '#^stagebridge(-pro)?/#', $plugin );
	}

	/**
	 * Payload of an active plugin.
	 *
	 * @param string $plugin Plugin basename.
	 * @return array{plugin: string, active: bool}
	 */
	private static function payload_of( string $plugin ): array {
		return array(
			'plugin' => $plugin,
			'active' => true,
		);
	}

	/**
	 * The stored list of active plugins, unfiltered, as WordPress keeps it.
	 *
	 * @return list<mixed>
	 */
	private static function stored(): array {
		$active = get_option( 'active_plugins', array() );
		return is_array( $active ) ? array_values( $active ) : array();
	}

	/**
	 * Active plugin basenames of this site that StageBridge may handle.
	 *
	 * @return list<string>
	 */
	private function active(): array {
		$active = get_option( 'active_plugins', array() );
		$out    = array();
		foreach ( is_array( $active ) ? $active : array() as $plugin ) {
			if ( is_string( $plugin ) && self::valid( $plugin ) ) {
				$out[] = $plugin;
			}
		}
		return $out;
	}

	/**
	 * Whether the plugin's main file is in this site's plugins folder.
	 *
	 * @param string $plugin Plugin basename.
	 */
	private function installed( string $plugin ): bool {
		$file = $this->plugins_dir . '/' . $plugin;
		return self::valid( $plugin ) && is_file( $file ) && ! is_link( $file );
	}
}
