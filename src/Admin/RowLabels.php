<?php
/**
 * Plain names for settings.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

use StageBridge\WordPress\ContentPolicy;

defined( 'ABSPATH' ) || exit;

/** Shared by review rows and kept checkpoint labels. */
final class RowLabels {

	/**
	 * Clean a plugin setting label and check a separate, repeatedly decoded copy.
	 *
	 * @param string $label Untrusted label, possibly with markup or nested entities.
	 * @param bool   $plain Whether this label was already saved as plain text.
	 * @return string|null Plain text, or null for unsafe or oversized labels.
	 */
	public static function safe_label( string $label, bool $plain = false ): ?string {
		if ( '' === $label ) {
			return '';
		}
		$text = $plain ? $label : self::display_text( $label );
		// The cap is for a plugin's own metadata. A label StageBridge saved adds the plugin name, so it may be longer.
		if ( ! $plain && 1 !== preg_match( '/^.{0,200}$/us', $text ) ) {
			return null;
		}
		// Display cleaning can complete a credential, such as a nonbreaking space becoming a space.
		if ( self::unsafe_text( $text ) ) {
			return null;
		}
		$decoded = $label;
		for ( $pass = 0; $pass <= 5; ++$pass ) {
			// Check markup too: a credential may be in an attribute.
			// Serialized data is never a display label. Do not instantiate its objects.
			if ( self::unsafe_text( $decoded ) ) {
				return null;
			}
			$stripped = false !== strpos( $decoded, '<' ) ? wp_strip_all_tags( $decoded ) : $decoded;
			if ( self::unsafe_text( $stripped ) ) {
				return null;
			}
			if ( 5 === $pass ) {
				// Still encoded after the budget: use the humanized setting name.
				return 1 === preg_match( '/&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]+);/i', $stripped ) ? null : $text;
			}
			$next = html_entity_decode( $stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( $next === $decoded ) {
				return $text;
			}
			$decoded = $next;
		}
		return null;
	}

	/**
	 * Reject credentials and serialized-looking PHP, including custom objects and references.
	 *
	 * @param string $text Credential-check copy, never unserialized.
	 */
	private static function unsafe_text( string $text ): bool {
		return ContentPolicy::is_credential_string( $text ) || 1 === preg_match( '/^(?:[aOsCE]:\d+:|[bidRr]:[^;]*;|N;)/', trim( $text ) );
	}

	/**
	 * Strip actual markup before decoding literal text, exactly once.
	 *
	 * @param string $label Raw display label.
	 */
	private static function display_text( string $label ): string {
		return self::normalized_text( false !== strpos( $label, '<' ) ? wp_strip_all_tags( $label ) : $label );
	}

	/**
	 * Normalize entities and spacing without treating literal angles as markup.
	 *
	 * @param string $label Plain display text.
	 */
	private static function normalized_text( string $label ): string {
		$text = html_entity_decode( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/[\s\p{Z}]+/u', ' ', $text ) );
	}

	/**
	 * WordPress setting label.
	 *
	 * @param string $key Exact option name.
	 */
	public static function option( string $key ): string {
		$labels = array(
			'blogname'                      => __( 'Site Title', 'stagebridge' ),
			'blogdescription'               => __( 'Tagline', 'stagebridge' ),
			'date_format'                   => __( 'Date Format', 'stagebridge' ),
			'time_format'                   => __( 'Time Format', 'stagebridge' ),
			'start_of_week'                 => __( 'Week Starts On', 'stagebridge' ),
			'timezone_string'               => __( 'Timezone', 'stagebridge' ),
			'gmt_offset'                    => __( 'Timezone', 'stagebridge' ),
			'posts_per_page'                => __( 'Blog pages show at most', 'stagebridge' ),
			'posts_per_rss'                 => __( 'Syndication feeds show the most recent', 'stagebridge' ),
			'rss_use_excerpt'               => __( 'For each post in a feed, include', 'stagebridge' ),
			'show_on_front'                 => __( 'Your homepage displays', 'stagebridge' ),
			'page_on_front'                 => __( 'Homepage', 'stagebridge' ),
			'page_for_posts'                => __( 'Posts page', 'stagebridge' ),
			'wp_page_for_privacy_policy'    => __( 'Privacy Policy page', 'stagebridge' ),
			'sticky_posts'                  => __( 'Sticky posts', 'stagebridge' ),
			'default_category'              => __( 'Default Post Category', 'stagebridge' ),
			'default_post_format'           => __( 'Default Post Format', 'stagebridge' ),
			'site_icon'                     => __( 'Site Icon', 'stagebridge' ),
			'site_logo'                     => __( 'Logo', 'stagebridge' ),
			'permalink_structure'           => __( 'Permalink structure', 'stagebridge' ),
			'category_base'                 => __( 'Category base', 'stagebridge' ),
			'tag_base'                      => __( 'Tag base', 'stagebridge' ),
			'thumbnail_size_w'              => __( 'Thumbnail size: Width', 'stagebridge' ),
			'thumbnail_size_h'              => __( 'Thumbnail size: Height', 'stagebridge' ),
			'thumbnail_crop'                => __( 'Crop thumbnail to exact dimensions', 'stagebridge' ),
			'medium_size_w'                 => __( 'Medium size: Max Width', 'stagebridge' ),
			'medium_size_h'                 => __( 'Medium size: Max Height', 'stagebridge' ),
			'medium_large_size_w'           => __( 'Medium large size: Max Width', 'stagebridge' ),
			'medium_large_size_h'           => __( 'Medium large size: Max Height', 'stagebridge' ),
			'large_size_w'                  => __( 'Large size: Max Width', 'stagebridge' ),
			'large_size_h'                  => __( 'Large size: Max Height', 'stagebridge' ),
			'image_default_align'           => __( 'Default image alignment', 'stagebridge' ),
			'image_default_link_type'       => __( 'Default image link', 'stagebridge' ),
			'image_default_size'            => __( 'Default image size', 'stagebridge' ),
			'uploads_use_yearmonth_folders' => __( 'Organize my uploads into month- and year-based folders', 'stagebridge' ),
			'default_comment_status'        => __( 'Allow people to submit comments on new posts', 'stagebridge' ),
			'default_ping_status'           => __( 'Allow link notifications from other blogs (pingbacks and trackbacks) on new posts', 'stagebridge' ),
			'default_pingback_flag'         => __( 'Attempt to notify any blogs linked to from the post', 'stagebridge' ),
			'require_name_email'            => __( 'Comment author must fill out name and email', 'stagebridge' ),
			'comment_registration'          => __( 'Users must be registered and logged in to comment', 'stagebridge' ),
			'close_comments_for_old_posts'  => __( 'Automatically close comments on old posts', 'stagebridge' ),
			'close_comments_days_old'       => __( 'Close comments after this many days', 'stagebridge' ),
			'thread_comments'               => __( 'Enable threaded (nested) comments', 'stagebridge' ),
			'thread_comments_depth'         => __( 'Threaded comment levels', 'stagebridge' ),
			'page_comments'                 => __( 'Break comments into pages', 'stagebridge' ),
			'comments_per_page'             => __( 'Top level comments per page', 'stagebridge' ),
			'default_comments_page'         => __( 'Comment page displayed by default', 'stagebridge' ),
			'comment_order'                 => __( 'Comment order', 'stagebridge' ),
			'comment_moderation'            => __( 'Comment must be manually approved', 'stagebridge' ),
			'comment_previously_approved'   => __( 'Comment author must have a previously approved comment', 'stagebridge' ),
			'comment_max_links'             => __( 'Comment Moderation: number of links', 'stagebridge' ),
			'show_avatars'                  => __( 'Show Avatars', 'stagebridge' ),
			'avatar_rating'                 => __( 'Maximum Rating', 'stagebridge' ),
			'avatar_default'                => __( 'Default Avatar', 'stagebridge' ),
		);
		return $labels[ $key ] ?? str_replace( '_', ' ', $key );
	}

	/**
	 * Name the owner before its readable setting.
	 *
	 * @param string $key     Exact option name.
	 * @param string $name    Plugin or theme header name.
	 * @param string $package Package path, used only to recognize a repeated prefix.
	 * @param string $saved   Previously resolved label, when available.
	 * @param bool   $plain   Whether the saved label is already plain text.
	 */
	public static function setting( string $key, string $name, string $package, string $saved = '', bool $plain = false ): string {
		$saved = self::safe_label( $saved, $plain ) ?? '';
		// A request without the registry (such as REST) must keep the name History resolved.
		if ( '' !== $saved && $saved !== $key ) {
			$fallback = self::setting_label( self::humanized_setting_name( $key, $name, $package ), $name );
			if ( self::normalized_text( $saved ) !== self::normalized_text( $fallback ) ) {
				return $saved;
			}
		}
		return self::setting_label( self::setting_name( $key, $name, $package ), $name );
	}

	/**
	 * Name an owner and its setting consistently for saved and current labels.
	 *
	 * @param string $readable Readable setting name.
	 * @param string $name     Plugin or theme header name.
	 */
	private static function setting_label( string $readable, string $name ): string {
		if ( '' === $name ) {
			return $readable;
		}
		/* translators: 1: plugin or theme name, 2: setting name. */
		return sprintf( __( '%1$s setting: %2$s', 'stagebridge' ), $name, $readable );
	}

	/**
	 * A setting's registered label, or a readable option name without its owner prefix.
	 *
	 * Only inspect the registry already loaded by WordPress. Never visit a settings
	 * page, invoke a plugin callback or read an option value to find its name.
	 *
	 * @param string $key     Exact option name.
	 * @param string $name    Plugin or theme header name.
	 * @param string $package Package path or plugin basename.
	 */
	public static function setting_name( string $key, string $name, string $package ): string {
		$registered = function_exists( 'get_registered_settings' ) ? get_registered_settings() : array();
		$metadata   = array();
		foreach ( array( 'label', 'description' ) as $field ) {
			$value = $registered[ $key ][ $field ] ?? null;
			if ( is_string( $value ) ) {
				$text = self::safe_label( $value );
				if ( null === $text ) {
					return self::humanized_setting_name( $key, $name, $package );
				}
				if ( '' !== $text ) {
					$metadata[] = $text;
				}
			}
		}
		return $metadata[0] ?? self::humanized_setting_name( $key, $name, $package );
	}

	/**
	 * Readable option name without its owner prefix; no request registry needed.
	 *
	 * @param string $key     Exact option name.
	 * @param string $name    Plugin or theme header name.
	 * @param string $package Package path or plugin basename.
	 */
	private static function humanized_setting_name( string $key, string $name, string $package ): string {
		$readable = str_replace( array( '_', '-' ), ' ', $key );
		$prefixes = array( $name, basename( $package, '.php' ) );
		if ( '.php' === substr( $package, -4 ) ) {
			$prefixes[] = basename( dirname( $package ) );
		}
		foreach ( $prefixes as $prefix ) {
			$prefix = str_replace( array( '_', '-' ), ' ', $prefix );
			if ( '' !== $prefix && 0 === stripos( $readable, $prefix . ' ' ) ) {
				$readable = substr( $readable, strlen( $prefix ) + 1 );
				break;
			}
		}
		return ucfirst( trim( (string) preg_replace( '/\s+/', ' ', $readable ) ) );
	}

	/**
	 * Labels for one plugin's setting list, with colliding names distinguished.
	 *
	 * @param string[]              $keys    Exact option names.
	 * @param string                $name    Plugin or theme name.
	 * @param string                $package Package path.
	 * @param array<string, string> $saved Previously resolved full labels by option name.
	 * @param bool                  $plain Whether the saved labels are already plain text.
	 * @return array<string, string>
	 */
	public static function settings( array $keys, string $name, string $package, array $saved = array(), bool $plain = false ): array {
		$labels   = array();
		$prefixes = array_unique( array( self::setting_label( '', $name ), self::setting_label( '', self::display_text( $name ) ) ) );
		foreach ( $keys as $key ) {
			$label = self::setting( $key, $name, $package, $saved[ $key ] ?? '', $plain );
			// Saved labels may have decoded the owner already. Normalize that prefix
			// without decoding or stripping the setting text a second time.
			foreach ( $prefixes as $candidate ) {
				if ( '' !== $candidate && 0 === strpos( $label, $candidate ) ) {
					$label = substr( $label, strlen( $candidate ) );
					break;
				}
			}
			$labels[ $key ] = $label;
		}
		$counts = array_count_values( array_map( 'strtolower', $labels ) );
		foreach ( $labels as $key => $label ) {
			if ( $counts[ strtolower( $label ) ] > 1 ) {
				/* translators: 1: readable setting name, 2: exact option name, to distinguish identical labels. */
				$labels[ $key ] = sprintf( __( '%1$s (%2$s)', 'stagebridge' ), $label, $key );
			}
		}
		return $labels;
	}
}
