<?php
/**
 * The active theme, as a resource.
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
 * The active theme follows the source (Daniel, 2026-10-19).
 *
 * One resource per site, with the local key "active": a different active
 * theme on the source is an update of it, so the theme active before is
 * kept as a recovery copy and undo switches back to it. On the running site
 * WordPress switches the theme. On a staging site reached through a scope,
 * only the theme options are written.
 */
final class ThemeStateAdapter implements RestoredLast, \StageBridge\Kernel\Contracts\HeldWithPackage, \StageBridge\Kernel\Contracts\ReadsCreateTarget, \StageBridge\Kernel\Contracts\NamesFilesInUse, \StageBridge\WordPress\ReadsStoredSettings {

	public const TYPE = 'theme_state';

	/**
	 * Namespace of theme state UUIDs.
	 */
	public const UUID_NAMESPACE = '8d3a5f2b-1c6e-4b7d-9e0a-4f2c6b8d1a37';

	/**
	 * Local key of the one resource.
	 */
	public const KEY = 'active';

	/**
	 * The site.
	 *
	 * @var LocalSite
	 */
	private $site;

	/**
	 * This site's themes folder.
	 *
	 * @var string
	 */
	private $themes_dir;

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
	 * @param string    $themes_dir Absolute path of this site's themes folder.
	 * @param bool      $running    Whether this is the site WordPress is running.
	 */
	public function __construct( LocalSite $site, string $themes_dir, bool $running ) {
		$this->site       = $site;
		$this->themes_dir = rtrim( $themes_dir, '/' );
		$this->running    = $running;
	}

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * Active or not, nothing to merge.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_WHOLE;
	}

	/**
	 * UUID of the active theme resource.
	 */
	public static function uuid(): string {
		return Uuid::derive( self::UUID_NAMESPACE, self::KEY );
	}

	/**
	 * The active theme.
	 *
	 * @return iterable<DiscoveredResource>
	 */
	public function discover(): iterable {
		$fingerprint = $this->fingerprint( self::KEY );
		if ( null !== $fingerprint && $this->installed( $this->stylesheet() ) ) {
			$this->site->references()->map_discovered( self::uuid(), self::TYPE, self::KEY );
			yield new DiscoveredResource( self::KEY, $fingerprint );
		}
	}

	/**
	 * Fingerprint of the selected theme, even after its package was removed.
	 *
	 * @param string $local_key Always "active".
	 */
	public function fingerprint( string $local_key ): ?string {
		$payload = $this->payload( $local_key );
		return null === $payload ? null : Fingerprint::of( $payload );
	}

	/**
	 * Field fingerprints.
	 *
	 * @param string $local_key Always "active".
	 * @return array<string, string>
	 */
	public function field_fingerprints( string $local_key ): array {
		$payload = $this->payload( $local_key );
		return null === $payload ? array() : Fingerprint::fields( $payload );
	}

	/**
	 * Payload.
	 *
	 * @param string $local_key Always "active".
	 * @return array<string, mixed>
	 * @throws \RuntimeException When no installed theme is active.
	 */
	public function export( string $local_key ): array {
		$payload = $this->payload( $local_key );
		if ( null === $payload ) {
			throw new \RuntimeException( 'No installed theme is active.' );
		}
		return $payload;
	}

	/**
	 * The two options that name the active theme (ReadsStoredSettings).
	 *
	 * @param string|null $local_key Local key.
	 * @return list<string>
	 */
	public function setting_names( ?string $local_key ): array {
		unset( $local_key );
		return array( 'template', 'stylesheet' );
	}

	/**
	 * The active theme, when an installed one is active here: the review saw none (D2).
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @return array{key: string, fingerprint: string|null}|null
	 */
	public function create_target( array $payload ): ?array {
		// A selected theme whose folder is gone is no active theme, as for discover(): the switch repairs the site.
		$found = $this->installed( $this->stylesheet() ) ? $this->fingerprint( self::KEY ) : null;
		return null === $found ? null : array(
			'key'         => self::KEY,
			'fingerprint' => $found,
		);
	}

	/**
	 * Make the theme the active one. Idempotent.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Theme folder, or null.
	 * @param array<string, mixed> $payload      Payload.
	 * @param string               $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the folder name is not a theme folder.
	 * @throws \RuntimeException When the theme or its parent is not installed here.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		$stylesheet = (string) ( $payload['stylesheet'] ?? '' );
		$template   = (string) ( $payload['template'] ?? $stylesheet );
		if ( ! self::valid( $stylesheet ) || ! self::valid( $template ) || self::uuid() !== $uuid || ( null !== $local_key && self::KEY !== $local_key ) ) {
			throw new \InvalidArgumentException( sprintf( 'Theme "%s" cannot be switched to here.', $stylesheet ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( ! $this->installed( $stylesheet ) || ! $this->installed( $template ) ) {
			throw new \RuntimeException( sprintf( 'Theme "%s" is not installed on this site.', $stylesheet ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$this->site->references()->map( $uuid, self::TYPE, self::KEY );
		if ( $this->stylesheet() === $stylesheet && (string) get_option( 'template', '' ) === $template ) {
			return self::KEY;
		}
		if ( $this->running ) {
			// The theme's files may have arrived in this request, after WordPress cached its theme list.
			wp_clean_themes_cache( false );
			switch_theme( $stylesheet );
			// switch_theme() keeps the old theme's menu locations for the next request, where
			// WordPress maps them onto the new theme by location name and guesses the rest. The
			// menus of this pull, push or undo already carry the new theme's own locations, so
			// drop that note, as WordPress's Customizer does when it maps up front. The rest of
			// the next request's theme switch (widgets, other plugins' hooks) still runs.
			delete_option( 'theme_switch_menu_locations' );
		} else {
			update_option( 'template', $template );
			update_option( 'stylesheet', $stylesheet );
		}
		return self::KEY;
	}

	/**
	 * A site always has an active theme, so there is nothing to remove.
	 *
	 * @param string $local_key    Always "active".
	 * @param string $operation_id Operation ID.
	 * @throws \RuntimeException Always: StageBridge never leaves a site without a theme.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		throw new \RuntimeException( 'A site always keeps an active theme. Choose another theme on the Themes screen.' );
	}

	/**
	 * The stylesheets of the active theme and its parent, as WordPress stores their names.
	 *
	 * @return array<string, string>|null
	 */
	public function files_in_use(): ?array {
		$out = array();
		foreach ( array( 'stylesheet', 'template' ) as $part ) {
			$name = \StageBridge\WordPress\StoredOption::get( $part, '' );
			if ( ! is_string( $name ) || '' === trim( $name, '/' ) ) {
				return null;
			}
			$out[ $part ] = 'themes/' . trim( $name, '/' ) . '/style.css';
		}
		return $out;
	}

	/**
	 * Whether a folder name can be a theme.
	 *
	 * @param string $stylesheet Theme folder.
	 */
	public static function valid( string $stylesheet ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9._-]{1,100}$/', $stylesheet ) && false === strpos( $stylesheet, '..' );
	}

	/**
	 * Payload of the selected theme, independent of package file replacement.
	 *
	 * @param string $local_key Local key.
	 * @return array{stylesheet: string, template: string}|null
	 */
	private function payload( string $local_key ): ?array {
		$stylesheet = $this->stylesheet();
		if ( self::KEY !== $local_key || '' === $stylesheet ) {
			return null;
		}
		$template = (string) get_option( 'template', $stylesheet );
		return array(
			'stylesheet' => $stylesheet,
			'template'   => self::valid( $template ) ? $template : $stylesheet,
		);
	}

	/**
	 * Active theme folder.
	 */
	private function stylesheet(): string {
		$stylesheet = (string) get_option( 'stylesheet', '' );
		return self::valid( $stylesheet ) ? $stylesheet : '';
	}

	/**
	 * Whether a theme folder with a stylesheet is in this site's themes folder.
	 *
	 * @param string $stylesheet Theme folder.
	 */
	private function installed( string $stylesheet ): bool {
		$dir = $this->themes_dir . '/' . $stylesheet;
		return self::valid( $stylesheet ) && is_file( $dir . '/style.css' ) && ! is_link( $dir );
	}
}
