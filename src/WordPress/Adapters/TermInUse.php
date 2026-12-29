<?php
/**
 * A category or tag that stays because this site still uses it.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\Contracts\StillUsed;
use StageBridge\Kernel\SettingTargets;

defined( 'ABSPATH' ) || exit;

/**
 * Says what uses the term. Whether it is used was decided before, by TermAdapter::in_use(): what is read here is
 * only for the text, so an answer that does not come leaves the names out and changes nothing.
 */
final class TermInUse extends \RuntimeException implements StillUsed {

	/**
	 * How it is used, one of the SettingTargets states.
	 *
	 * @var string
	 */
	private $state;

	/**
	 * Names of what uses it.
	 *
	 * @var string
	 */
	private $names;

	/**
	 * Build the failure.
	 *
	 * @param string $state   State.
	 * @param string $names   Names, '' when not known.
	 * @param string $message Message for an Undo.
	 */
	private function __construct( string $state, string $names, string $message ) {
		parent::__construct( $message );
		$this->state = $state;
		$this->names = $names;
	}

	/**
	 * How it is used.
	 */
	public function use_state(): string {
		return $this->state;
	}

	/**
	 * What uses it.
	 */
	public function use_names(): string {
		return $this->names;
	}

	/**
	 * WordPress never deletes the term it files everything under that has no other.
	 */
	public static function as_default(): self {
		return new self( SettingTargets::IS_DEFAULT, '', __( 'It stays, because this site uses it for content that has no other.', 'stagebridge' ) );
	}

	/**
	 * What uses a term in_use() found used, looked for in the same order.
	 *
	 * @param \WP_Term $term Term.
	 */
	public static function of( \WP_Term $term ): self {
		global $wpdb;
		$below = self::names( 'SELECT t.name AS name FROM %i x INNER JOIN %i t ON t.term_id = x.term_id WHERE x.taxonomy = %s AND x.parent = %d ORDER BY t.name', array( $wpdb->term_taxonomy, $wpdb->terms, $term->taxonomy, $term->term_id ) );
		if ( '' !== $below ) {
			/* translators: %s: names of categories. */
			return new self( SettingTargets::HAS_BELOW, $below, sprintf( __( 'It stays, because on this site there is something below it: %s.', 'stagebridge' ), $below ) );
		}
		$posts = 'SELECT p.post_title AS name FROM %i r INNER JOIN %i p ON p.ID = r.object_id WHERE r.term_taxonomy_id = %d AND ';
		$from  = array( $wpdb->term_relationships, $wpdb->posts, $term->term_taxonomy_id );
		$used  = self::names( $posts . 'p.post_status NOT IN ( %s, %s ) ORDER BY p.ID', array_merge( $from, array( 'auto-draft', 'trash' ) ) );
		if ( '' !== $used ) {
			/* translators: %s: names of posts. */
			return new self( SettingTargets::USED_BY, $used, sprintf( __( 'It stays, because this site still uses it for: %s.', 'stagebridge' ), $used ) );
		}
		// StageBridge's own trash does not hold a term back, so its posts are not named.
		$used = self::names( $posts . 'p.post_status = %s AND NOT EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key IN ( %s, %s ) ) ORDER BY p.ID', array_merge( $from, array( 'trash', $wpdb->postmeta, \StageBridge\WordPress\RemovedPosts::META, PostRecords::UNDONE_META ) ) );
		if ( '' !== $used ) {
			/* translators: %s: names of posts. */
			return new self( SettingTargets::USED_IN_TRASH, $used, sprintf( __( 'It stays, because something in the trash of this site still uses it: %s.', 'stagebridge' ), $used ) );
		}
		$menus = self::names(
			'SELECT DISTINCT n.name AS name FROM %i i INNER JOIN %i o ON o.post_id = i.post_id AND o.meta_key = %s AND o.meta_value = %s INNER JOIN %i k ON k.post_id = i.post_id AND k.meta_key = %s AND k.meta_value = %s INNER JOIN %i p ON p.ID = i.post_id AND p.post_status = %s INNER JOIN %i r ON r.object_id = p.ID INNER JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id AND x.taxonomy = %s INNER JOIN %i n ON n.term_id = x.term_id WHERE i.meta_key = %s AND i.meta_value = %s ORDER BY n.name',
			array( $wpdb->postmeta, $wpdb->postmeta, '_menu_item_object', $term->taxonomy, $wpdb->postmeta, '_menu_item_type', 'taxonomy', $wpdb->posts, 'publish', $wpdb->term_relationships, $wpdb->term_taxonomy, 'nav_menu', $wpdb->terms, '_menu_item_object_id', (string) $term->term_id )
		);
		if ( '' !== $menus ) {
			/* translators: %s: names of menus. */
			return new self( SettingTargets::IN_MENU, $menus, sprintf( __( 'It stays, because a menu on this site still links to it: %s.', 'stagebridge' ), $menus ) );
		}
		return new self( SettingTargets::IN_USE, '', __( 'It stays, because something on this site still uses it.', 'stagebridge' ) );
	}

	/**
	 * The names a query finds, as one list, '' for none.
	 *
	 * @param string            $sql  Query for prepare(), without LIMIT.
	 * @param array<int, mixed> $args Its values.
	 */
	private static function names( string $sql, array $args ): string {
		global $wpdb;
		$args[] = NameList::MOST + 1;
		return NameList::of( array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( $sql . ' LIMIT %d', $args ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed queries of this class, read once for a message.
	}
}
