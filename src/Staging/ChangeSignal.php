<?php
/**
 * When something StageBridge copies last changed on a staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Contracts\CarriesContent;
use StageBridge\Modules\ModuleRegistry;
use StageBridge\WordPress\BackgroundRequest;
use StageBridge\WordPress\ContentPolicy;
use StageBridge\WordPress\PluginOwnership;

defined( 'ABSPATH' ) || exit;

/**
 * On a staging site, records the time of the last change to anything a pull
 * copies: portable posts and their metadata, terms, menus, media, portable
 * options, installed plugins and themes, plugin and theme settings a person
 * changed (PersonChanges) that a pull carries, and whatever a module's
 * adapters carry (Contracts\CarriesContent: for example WooCommerce
 * products, variations, global attributes and their terms, SEO and layout
 * fields of portable posts, or Elementor templates and the kit). Live Home
 * reads the value while it is on screen and checks again only when it moved,
 * so it can stay current without comparing the sites over and over.
 *
 * Only a person's change counts: a save by a signed in user (a POST, a REST
 * write or an admin link with a nonce), or WP-CLI. Visitor requests, WP-Cron,
 * page views and REST reads that save nothing, StageBridge's own requests and
 * background work (BackgroundRequest) never move it, and nothing is checked
 * on them beyond that. Plugin settings count only
 * when PersonChanges records them, which needs a person's web save (a POST,
 * or a REST PUT, PATCH or DELETE): settings changed through WP-CLI do not
 * move it. What a plugin changes by itself on a person's request, such as
 * stock an order takes, is left out where the module can tell it apart; a
 * move that turns out to be nothing only costs live one more check.
 *
 * The value is one option, written at most once per request at shutdown.
 * Files changed outside WordPress, such as over FTP, do not move it; the
 * Check again button and the stale check still find those.
 * Live listens the same way into LIVE_OPTION (standing list item 29), once it
 * has a staging site: live's value is read together with staging's, so a
 * person's change on live after a check also marks the pull review out of
 * date and lets the background check plan again.
 */
final class ChangeSignal {

	public const OPTION = 'stagebridge_staging_changed';

	/**
	 * The same value for live's own changes (standing list item 29): a pull check records it with
	 * staging's, so a person's change on live after the check marks the review out of date too.
	 */
	public const LIVE_OPTION = 'stagebridge_live_changed';

	/**
	 * Fields of a picture a pull copies (AttachmentAdapter). WordPress saves them without saving the picture.
	 */
	private const MEDIA_KEYS = array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_image_alt' );

	/**
	 * Option this listener writes: OPTION on a staging site, LIVE_OPTION on live.
	 *
	 * @var string
	 */
	private $option;

	/**
	 * Portable content rules, built on the first change.
	 *
	 * @var ContentPolicy|null
	 */
	private $policy;

	/**
	 * Whether this request changed something.
	 *
	 * @var bool
	 */
	private $changed = false;

	/**
	 * Modules, asked what their adapters carry.
	 *
	 * @var ModuleRegistry|null
	 */
	private $modules;

	/**
	 * Modules that declare what their adapters carry, found on first use.
	 *
	 * @var list<CarriesContent>|null
	 */
	private $carriers;

	/**
	 * Lowercased settings modules keep on each site, read on a person's first setting change.
	 *
	 * @var array<string, true>|null
	 */
	private $local_settings;

	/**
	 * Which settings belong to a plugin or theme, read on a person's first setting change.
	 *
	 * @var PluginOwnership|null
	 */
	private $ownership;

	/**
	 * Post types modules carry, keyed by name, found on first use.
	 *
	 * @var array<string, true>|null
	 */
	private $carried_types;

	/**
	 * Constructor.
	 *
	 * @param ModuleRegistry|null $modules Registered modules.
	 * @param string              $option  Option written: OPTION on staging, LIVE_OPTION on live.
	 */
	public function __construct( ?ModuleRegistry $modules = null, string $option = self::OPTION ) {
		$this->modules = $modules;
		$this->option  = self::LIVE_OPTION === $option ? self::LIVE_OPTION : self::OPTION;
	}

	/**
	 * Listen for changes: a staging site into OPTION, live into LIVE_OPTION.
	 *
	 * @param ModuleRegistry|null $modules Registered modules.
	 */
	public static function register( ?ModuleRegistry $modules = null ): void {
		( new self( $modules, defined( 'STAGEBRIDGE_STAGING' ) ? self::OPTION : self::LIVE_OPTION ) )->listen();
	}

	/**
	 * Hook into the changes this request may make.
	 */
	public function listen(): void {
		BackgroundRequest::listen();
		foreach ( $this->hooks() as $hook => $spec ) {
			add_action( $hook, array( $this, $spec[0] ), 10, $spec[1] );
		}
	}

	/**
	 * Stop listening. For tests.
	 */
	public function stop(): void {
		foreach ( $this->hooks() as $hook => $spec ) {
			remove_action( $hook, array( $this, $spec[0] ), 10 );
		}
		remove_action( 'shutdown', array( $this, 'save' ) );
	}

	/**
	 * Hooks to listen on: method and accepted arguments.
	 *
	 * @return array<string, array{0: string, 1: int}>
	 */
	private function hooks(): array {
		$hooks = array( 'save_post' => array( 'post', 2 ) );
		foreach ( array( 'deleted_post', 'trashed_post', 'untrashed_post' ) as $hook ) {
			$hooks[ $hook ] = array( 'post_id', 1 );
		}
		foreach ( array( 'add_attachment', 'edit_attachment', 'delete_attachment' ) as $hook ) {
			$hooks[ $hook ] = array( 'attachment', 1 );
		}
		foreach ( array( 'wp_update_nav_menu', 'wp_delete_nav_menu', 'customize_save_after', 'upgrader_process_complete', 'activated_plugin', 'deactivated_plugin', 'deleted_plugin', 'switch_theme', 'deleted_theme' ) as $hook ) {
			$hooks[ $hook ] = array( 'mark', 0 );
		}
		foreach ( array( 'created_term', 'edited_term', 'delete_term' ) as $hook ) {
			$hooks[ $hook ] = array( 'term', 3 );
		}
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			$hooks[ $hook ] = array( 'option', 1 );
		}
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			$hooks[ $hook ] = array( 'meta', 3 );
		}
		// Only fired for a term that was not there before, or is gone: a save that keeps the terms counts by its post.
		$hooks['added_term_relationship']    = array( 'terms', 3 );
		$hooks['deleted_term_relationships'] = array( 'terms', 3 );
		// PersonChanges noted a person's change of an option, on a person's save only.
		$hooks['stagebridge_person_changed_option'] = array( 'setting', 1 );
		foreach ( $this->carriers() as $carrier ) {
			// Declarations of other modules: only names count.
			foreach ( array_filter( $carrier->change_actions(), 'is_string' ) as $hook ) {
				if ( '' !== $hook && ! isset( $hooks[ $hook ] ) ) {
					$hooks[ $hook ] = array( 'mark', 0 );
				}
			}
		}
		return $hooks;
	}

	/**
	 * A post was saved. Revisions, autosaves and post types StageBridge leaves alone do not count.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $post    Post, as WordPress passes it.
	 */
	public function post( $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || ! self::by_person() || wp_is_post_revision( (int) $post_id ) || wp_is_post_autosave( (int) $post_id ) ) {
			return;
		}
		if ( $this->carried_post_type( $post->post_type ) && self::may_edit( (int) $post_id ) ) {
			$this->mark();
		}
	}

	/**
	 * A post was deleted, trashed or restored.
	 *
	 * @param int $post_id Post ID.
	 */
	public function post_id( $post_id ): void {
		if ( ! self::by_person() ) {
			return;
		}
		$type = get_post_type( (int) $post_id );
		if ( false === $type || ( $this->carried_post_type( $type ) && self::may_edit( (int) $post_id ) ) ) {
			$this->mark();
		}
	}

	/**
	 * Media was added, changed or deleted (before it is gone). Only by someone who may edit it:
	 * a customer's or subscriber's front end upload is not a change a pull should notice.
	 *
	 * @param int $post_id Attachment ID.
	 */
	public function attachment( $post_id ): void {
		if ( self::by_person() && self::may_edit( (int) $post_id ) ) {
			$this->mark();
		}
	}

	/**
	 * A term was created, edited or deleted.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public function term( $term_id, $tt_id, $taxonomy ): void {
		if ( ! self::by_person() ) {
			return;
		}
		$taxonomy = (string) $taxonomy;
		$hook     = (string) current_action();
		if ( $this->carried_taxonomy( $taxonomy ) && self::may_change_terms( $taxonomy, 'delete_term' === $hook ) ) {
			$this->mark();
		}
	}

	/**
	 * A post got a category or another term, or lost one, also when the post itself was not saved.
	 *
	 * @param int    $post_id  Post ID, or the ID of something else that has terms.
	 * @param mixed  $tt_ids   Term taxonomy ID or IDs.
	 * @param string $taxonomy Taxonomy.
	 */
	public function terms( $post_id, $tt_ids, $taxonomy = '' ): void {
		if ( $this->changed || (int) $post_id < 1 || ! self::by_person() ) {
			return;
		}
		$taxonomy = (string) $taxonomy;
		$type     = get_post_type( (int) $post_id );
		if ( false !== $type && in_array( $taxonomy, get_object_taxonomies( $type ), true ) && $this->carried_post_type( $type ) && $this->carried_taxonomy( $taxonomy ) && self::may_edit( (int) $post_id ) ) {
			$this->mark();
		}
	}

	/**
	 * Whether a pull copies terms of a taxonomy, itself or through a module.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	private function carried_taxonomy( string $taxonomy ): bool {
		if ( $this->policy()->is_portable_taxonomy( $taxonomy ) ) {
			return true;
		}
		foreach ( $this->carriers() as $carrier ) {
			if ( $carrier->carries_taxonomy( $taxonomy ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the person may edit (or delete) terms of a taxonomy. WP-CLI may.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param bool   $delete   Whether the term is being deleted.
	 */
	private static function may_change_terms( string $taxonomy, bool $delete ): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		$object = get_taxonomy( $taxonomy );
		if ( ! $object instanceof \WP_Taxonomy ) {
			return false;
		}
		return current_user_can( $delete ? $object->cap->delete_terms : $object->cap->edit_terms );
	}

	/**
	 * Post metadata was added, changed or removed. Only keys a pull copies,
	 * of posts a pull copies, count: the post adapter's portable keys, the
	 * featured picture, the file and alt text of a picture, and
	 * keys a module carries for portable posts or for its own post types,
	 * and only when the person may edit the post. Every other key, of every
	 * post, stops at the first checks.
	 *
	 * @param mixed  $meta_id   Meta ID, or IDs when removed.
	 * @param int    $object_id Post ID.
	 * @param string $key       Meta key.
	 */
	public function meta( $meta_id, $object_id, $key ): void {
		// Object ID 0 is a removal by key for every post (delete_post_meta_by_key()); get_post_type( 0 ) would read the global post.
		if ( $this->changed || (int) $object_id < 1 || ! self::by_person() ) {
			return;
		}
		$key  = (string) $key;
		$type = get_post_type( (int) $object_id );
		if ( false === $type ) {
			return;
		}
		$portable = $this->policy()->is_portable_post_type( $type );
		$carried  = false;
		foreach ( $this->carriers() as $carrier ) {
			// A module's keys count on portable posts and on posts of the types it carries itself.
			if ( $carrier->carries_post_meta( $key ) && ( $portable || in_array( $type, $carrier->carried_post_types(), true ) ) ) {
				$carried = true;
				break;
			}
		}
		$carried = $carried || ( $portable && ( '_thumbnail_id' === $key || in_array( $key, $this->policy()->post_meta_keys( $type ), true ) ) )
			|| ( 'attachment' === $type && in_array( $key, self::MEDIA_KEYS, true ) );
		// The capability check last: only for a key a pull copies.
		if ( $carried && self::may_edit( (int) $object_id ) ) {
			$this->mark();
		}
	}


	/**
	 * An option was added, changed or deleted. Only options a pull copies count.
	 *
	 * @param string $name Option name.
	 */
	public function option( $name ): void {
		$name = (string) $name;
		if ( self::OPTION !== $name && self::LIVE_OPTION !== $name && self::by_person() && $this->manages( 'manage_options' ) && $this->policy()->is_portable_option( $name ) ) {
			$this->mark();
		}
	}

	/**
	 * A person changed an option (PersonChanges). It counts when it is a
	 * plugin or theme setting a pull carries: owned by a plugin or theme by
	 * staging's ledger or by its name. Ownership is read once per request,
	 * and only on such a save.
	 *
	 * @param string $name Option name.
	 */
	public function setting( $name ): void {
		$name = (string) $name;
		if ( $this->changed || ! self::by_person() || ! $this->manages( 'manage_options' ) || $this->kept_local( $name ) ) {
			return;
		}
		if ( null === $this->ownership ) {
			$this->ownership = new PluginOwnership( get_option( PluginOwnership::LEDGER_OPTION, array() ), PluginOwnership::packages_in( wp_normalize_path( WP_CONTENT_DIR ) ) );
		}
		if ( '' !== $this->ownership->owner_of_option( $name ) ) {
			$this->mark();
		}
	}

	/**
	 * Whether a module keeps a whole setting on each site (Contracts\KeepsLocalSettings),
	 * as PluginSettingAdapter::owner() does: a pull never copies it.
	 *
	 * @param string $name Option name.
	 */
	private function kept_local( string $name ): bool {
		if ( null === $this->modules ) {
			return ModuleRegistry::keeps_local_setting( $name, false );
		}
		if ( null === $this->local_settings ) {
			$this->local_settings = array_fill_keys( array_map( 'strtolower', $this->modules->local_settings() ), true );
		}
		return isset( $this->local_settings[ strtolower( $name ) ] );
	}

	/**
	 * Something a pull copies changed. Written once, when the request ends.
	 */
	public function mark(): void {
		if ( $this->changed || ! self::by_person() || ! $this->manages( 'edit_posts' ) ) {
			return;
		}
		$this->changed = true;
		add_action( 'shutdown', array( $this, 'save' ) );
	}

	/**
	 * On live, whether the person may do what the change is: signed in shop customers, members and
	 * subscribers save their own things on live all day, and none of that is a change to the site.
	 * A staging site has only the people who build it. WP-CLI counts, as on staging.
	 *
	 * @param string $capability Capability the change needs on live.
	 */
	private function manages( string $capability ): bool {
		if ( self::LIVE_OPTION !== $this->option || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}
		return current_user_can( $capability );
	}

	/**
	 * Store the time of the change. Public for the shutdown hook only.
	 */
	public function save(): void {
		// Live stores nothing until it has a staging site that a check could compare with: one read, only on a person's save.
		if ( self::LIVE_OPTION === $this->option && ! self::has_staging_site() ) {
			return;
		}
		update_option( $this->option, (string) self::now(), false );
	}

	/**
	 * Whether this live site has an active staging site.
	 */
	private static function has_staging_site(): bool {
		global $wpdb;
		$table = \StageBridge\Database\Installer::for_wpdb( $wpdb )->schema()->table( 'pairs' );
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE role = %s AND status = %s LIMIT 1', $table, Pair::ROLE_LIVE, Pair::STATUS_ACTIVE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, read once on a person's save.
	}

	/**
	 * Live's own value, read fresh, or 0 when nothing was recorded.
	 */
	public static function read_live(): int {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LIVE_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Written by other requests, read fresh on purpose.
		return null === $value ? 0 : max( 0, (int) $value );
	}

	/**
	 * The recorded value in a staging database, or 0 when nothing was recorded.
	 *
	 * @param \wpdb $db Staging database with the staging prefix set.
	 */
	public static function read( \wpdb $db ): int {
		$value = $db->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Another site's option, read fresh on purpose.
			$db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $db->options, self::OPTION )
		);
		return null === $value ? 0 : max( 0, (int) $value );
	}

	/**
	 * The value this site holds, whichever of the two it writes, read fresh. Two equal answers mean nobody who may
	 * edit the site changed anything it copies in between. Null when the database does not answer.
	 */
	public static function stored(): ?string {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name IN (%s, %s) ORDER BY option_name', $wpdb->options, self::OPTION, self::LIVE_OPTION ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Written by other requests, read fresh on purpose.
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}
		return implode(
			',',
			array_map(
				static function ( array $row ): string {
					return $row[0] . '=' . $row[1];
				},
				$rows
			)
		);
	}

	/**
	 * Milliseconds since 1970.
	 */
	private static function now(): int {
		return (int) floor( microtime( true ) * 1000 );
	}

	/**
	 * Whether this request is a person's save: a signed in user doing something
	 * (a POST, a REST PUT, PATCH or DELETE, or an admin link that carries a
	 * nonce, such as Trash or Activate), or WP-CLI. Never WP-Cron, never a
	 * visitor, never a page view or a REST read that saves nothing, never
	 * StageBridge's own requests, never background work such as the Heartbeat,
	 * Action Scheduler's async runner or a scheduled action while it runs
	 * (BackgroundRequest). A plugin that rewrites a page by itself while a
	 * signed in person only looks at the site is not a change.
	 */
	private static function by_person(): bool {
		// StageBridge's own writes and requests, and what plugins do in reaction to them, are never a person's change.
		if ( ! did_action( 'init' ) || wp_doing_cron() || BackgroundRequest::now() || \StageBridge\WordPress\PersonChanges::paused() ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return ! BackgroundRequest::cli_cron( (array) ( $GLOBALS['argv'] ?? array() ) );
		}
		return is_user_logged_in() && self::acts();
	}

	/**
	 * Whether the signed in person is doing something on this request, rather than looking.
	 */
	private static function acts(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared against a fixed list.
		if ( '' === $method || ! in_array( $method, array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			// No method at all is a script, not a web request: the signed in user counts, as WP-CLI does.
			return true;
		}
		// Only an admin link with a nonce (Trash, Restore, Delete, Activate, Switch theme) saves something on a GET.
		// A plugin that names its nonce differently is not recognised: its GET is treated as a page view.
		foreach ( array( '_wpnonce', '_ajax_nonce' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) && '' !== $_GET[ $key ] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only tells requests apart; the action checks the nonce itself.
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the person may edit the post: a save on a customer's or
	 * subscriber's request, such as a review updating a product's rating, is
	 * the code's, not theirs. WP-CLI may edit anything.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function may_edit( int $post_id ): bool {
		return ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Whether posts of a type travel with a pull: the post adapter's
	 * portable types, or a type a module carries.
	 *
	 * @param string $type Post type.
	 */
	private function carried_post_type( string $type ): bool {
		if ( null === $this->carried_types ) {
			$this->carried_types = array();
			foreach ( $this->carriers() as $carrier ) {
				foreach ( array_filter( $carrier->carried_post_types(), 'is_string' ) as $carried ) {
					$this->carried_types[ $carried ] = true;
				}
			}
		}
		return isset( $this->carried_types[ $type ] ) || $this->policy()->is_portable_post_type( $type );
	}

	/**
	 * Modules that declare what their adapters carry.
	 *
	 * @return list<CarriesContent>
	 */
	private function carriers(): array {
		if ( null === $this->carriers ) {
			$this->carriers = array();
			foreach ( null === $this->modules ? array() : $this->modules->all() as $module ) {
				if ( $module instanceof CarriesContent ) {
					$this->carriers[] = $module;
				}
			}
		}
		return $this->carriers;
	}

	/**
	 * Portable content rules.
	 */
	private function policy(): ContentPolicy {
		if ( null === $this->policy ) {
			$this->policy = new ContentPolicy();
		}
		return $this->policy;
	}
}
