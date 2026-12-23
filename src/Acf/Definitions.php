<?php
/**
 * What an Advanced Custom Fields field key stands for.
 *
 * @package StageBridge
 */

namespace StageBridge\Acf;

use StageBridge\WordPress\Adapters\DiscoveryUnreadable;

defined( 'ABSPATH' ) || exit;

/**
 * Reads field definitions from the current site's acf-field posts, and from the fields the theme or a plugin
 * registers in code when ACF runs in this request. A definition is only used to know which values hold IDs and
 * which fields belong together: a key nothing defines answers null, and its value then stays where it is.
 *
 * Read in ACF 6.8.13: includes/acf-field-functions.php (acf_get_raw_field(), acf_update_field()) and
 * includes/local-fields.php (acf_get_local_field()).
 */
final class Definitions {

	public const FIELD = 'acf-field';

	/** Types whose value is a post, page or media ID, or a list of them. */
	public const POSTS = array( 'image', 'file', 'gallery', 'post_object', 'relationship', 'page_link' );

	/** Types whose value is a term ID, or a list of them. */
	public const TERMS = array( 'taxonomy' );

	/** Parents followed before a chain counts as broken. */
	private const DEPTH = 20;

	/**
	 * Definitions stored on a site, by table prefix and the site's post generation.
	 *
	 * @var array<string, array<string, array{type: string, name: string, parent: string}>>
	 */
	private $stored = array();

	/**
	 * Definition of a field key, null when nothing on this site defines it.
	 *
	 * @param string $key Field key, also one a clone field made of two ("field_clone_field_original").
	 * @return array{key: string, type: string, name: string, parent: string}|null
	 */
	public function get( string $key ): ?array {
		$last = strrpos( $key, 'field_' );
		$key  = false === $last ? $key : substr( $key, $last );
		$all  = $this->stored();
		if ( isset( $all[ $key ] ) ) {
			return array( 'key' => $key ) + $all[ $key ];
		}
		$local = function_exists( 'acf_get_local_field' ) ? acf_get_local_field( $key ) : null;
		if ( ! is_array( $local ) || ! isset( $local['type'] ) ) {
			return null;
		}
		return array(
			'key'    => $key,
			'type'   => (string) $local['type'],
			'name'   => (string) ( $local['name'] ?? '' ),
			'parent' => (string) ( $local['parent'] ?? '' ),
		);
	}

	/**
	 * The field of a group that holds this one: the repeater of a sub field, or the field itself.
	 *
	 * @param array{key: string, type: string, name: string, parent: string} $field Definition.
	 * @return array{key: string, type: string, name: string, parent: string}
	 */
	public function top( array $field ): array {
		$depth  = 0;
		$parent = $this->parent( $field );
		while ( null !== $parent && $depth < self::DEPTH ) {
			$field  = $parent;
			$parent = $this->parent( $field );
			++$depth;
		}
		return $field;
	}

	/**
	 * Definition of the field one belongs to, null when it is right below its group.
	 *
	 * @param array{key: string, type: string, name: string, parent: string} $field Definition.
	 * @return array{key: string, type: string, name: string, parent: string}|null
	 */
	private function parent( array $field ): ?array {
		return 0 === strpos( $field['parent'], 'field_' ) ? $this->get( $field['parent'] ) : null;
	}

	/**
	 * Every definition in the current site's table.
	 *
	 * @return array<string, array{type: string, name: string, parent: string}>
	 * @throws DiscoveryUnreadable When the database does not return them: every value would look unknown.
	 */
	private function stored(): array {
		global $wpdb;
		// WordPress changes this with every post it saves, so a field written in this request is seen.
		$site = $wpdb->prefix . '|' . wp_cache_get_last_changed( 'posts' );
		if ( ! isset( $this->stored[ $site ] ) ) {
			$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One query, kept above.
				$wpdb->prepare(
					'SELECT p.post_name, p.post_excerpt, p.post_content, o.post_name AS parent FROM %i p LEFT JOIN %i o ON o.ID = p.post_parent WHERE p.post_type = %s AND p.post_status <> %s ORDER BY p.ID DESC',
					$wpdb->posts,
					$wpdb->posts,
					self::FIELD,
					'trash'
				),
				ARRAY_A
			);
			$found = array();
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				throw new DiscoveryUnreadable( 'acf_fields', (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
			}
			foreach ( $rows as $row ) {
				$settings = self::settings( (string) $row['post_content'] );
				if ( isset( $settings['type'] ) && is_string( $settings['type'] ) ) {
					// The oldest of two with one key is written last and wins, as in ACF.
					$found[ (string) $row['post_name'] ] = array(
						'type'   => $settings['type'],
						'name'   => (string) $row['post_excerpt'],
						'parent' => (string) $row['parent'],
					);
				}
			}
			$this->stored = array( $site => $found );
		}
		return $this->stored[ $site ];
	}

	/**
	 * Settings ACF serialized into a post, never as objects.
	 *
	 * @param string $content Post content.
	 * @return array<mixed>
	 */
	public static function settings( string $content ): array {
		$settings = is_serialized( $content ) ? @unserialize( trim( $content ), array( 'allowed_classes' => false ) ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions,WordPress.PHP.NoSilencedErrors -- ACF's own storage; no class is ever built.
		return is_array( $settings ) ? $settings : array();
	}
}
