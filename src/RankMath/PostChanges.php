<?php
/**
 * Attribute manifest metadata writes only on Rank Math's own editor save routes.
 *
 * @package StageBridge
 */

namespace StageBridge\RankMath;

use StageBridge\WordPress\PersonChanges;

defined( 'ABSPATH' ) || exit;

/** Records the field's stored state (Manifest::stored_state()) with Community's bounded concurrent-save recorder. */
final class PostChanges {
	/** Rank Math 1.0.280's admin bar "mark this page as" save (includes/admin/class-admin-bar-menu.php). */
	public const EDITOR_AJAX = array( 'rank_math_mark_page_as' );
	/** Shared recorder.
	 *
	 * @var PersonChanges
	 */
	private $recorder;
	/** Posts a person is saving through Rank Math's REST editor routes in this request.
	 *
	 * @var array<int,true>
	 */
	private $rest_posts = array();
	/** Existing SEO identities per owner, read once per request.
	 *
	 * @var array<int,list<string>>
	 */
	private $identities = array();
	/** Fields of each owner a person's editor save is writing now.
	 *
	 * @var array<int,array<string,true>>
	 */
	private $marked = array();
	/** No hooks or storage reads for inactive Rank Math. */
	public static function register(): void {
		if ( ! Manifest::active() ) {
			return;
		}
		$changes = new self();
		add_filter( 'rest_pre_dispatch', array( $changes, 'rest' ), 10, 3 );
		foreach ( array( 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' ) as $hook ) {
			add_filter( $hook, array( $changes, 'before' ), -100, 3 );
		}
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( $changes, 'after' ), PHP_INT_MAX, 3 );
		}
	}
	/** Recorder is shared with the kernel's pause/resume and uncertainty rules. */
	public function __construct() {
		$this->recorder = new PersonChanges();
	}
	/** Persist normalized evidence for an isolated editor request. */
	public function save(): void {
		$this->recorder->save();
	}
	/**
	 * Recognize Rank Math 1.0.280's post editor saves, which go through its own REST
	 * routes in the block and classic editors alike: `/rankmath/v1/updateMeta` for one
	 * post (includes/rest/class-shared.php) and `/rankmath/v1/updateMetaBulk` for the
	 * Posts list SEO columns, one row per post ID (includes/rest/class-post.php). Term
	 * and user saves are not post saves.
	 *
	 * @param mixed $result Previous result.
	 * @param mixed $server Server.
	 * @param mixed $request REST request.
	 * @return mixed
	 */
	public function rest( $result, $server, $request ) {
		$this->recorder->rest( $result, $server, $request );
		$this->rest_posts = array();
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() ) {
			return $result;
		}
		$ids = array();
		if ( '/rankmath/v1/updateMeta' === $request->get_route() && 'post' === $request->get_param( 'objectType' ) ) {
			$ids = array( $request->get_param( 'objectID' ) );
		} elseif ( '/rankmath/v1/updateMetaBulk' === $request->get_route() && 'term' !== $request->get_param( 'objectType' ) && is_array( $request->get_param( 'rows' ) ) ) {
			$ids = array_keys( $request->get_param( 'rows' ) );
		}
		foreach ( $ids as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$this->rest_posts[ (int) $id ] = true;
			}
		}
		return $result;
	}
	/**
	 * Rank Math's admin bar save of one page's robots. Rank Math checks its nonce and
	 * capabilities itself.
	 *
	 * @param int $id Owner ID.
	 */
	private static function editor_ajax( int $id ): bool {
		if ( ! wp_doing_ajax() ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only tells Rank Math's editor save apart; Rank Math verifies the nonce before writing.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) ) : '';
		$object = isset( $_REQUEST['objectID'] ) ? (int) $_REQUEST['objectID'] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return in_array( $action, self::EDITOR_AJAX, true ) && $object === $id;
	}
	/**
	 * Rank Math's own check for its post saves (Rest_Helper::can_edit_post() and the Posts
	 * list's can_process() in 1.0.280): the person may edit this post, or may edit others'
	 * posts of its type.
	 *
	 * @param int $id Owner ID.
	 */
	private static function can_edit( int $id ): bool {
		$type = get_post_type_object( (string) get_post_type( $id ) );
		if ( ! $type instanceof \WP_Post_Type ) {
			return false;
		}
		return current_user_can( $type->cap->edit_post, $id ) || current_user_can( $type->cap->edit_others_posts );
	}
	/**
	 * Before the metadata mutation, including Rank Math's deletion of an emptied value.
	 *
	 * @param mixed  $check Existing short circuit.
	 * @param int    $id Owner ID.
	 * @param string $key Meta key.
	 * @return mixed
	 */
	public function before( $check, int $id, string $key ) {
		// First and cheapest, untranslated: every other metadata write of the request
		// (orders, carts, the scores, schema and link counts Rank Math computes itself) stops here.
		$field = Manifest::field_of( $key );
		if ( null === $field ) {
			return $check;
		}
		global $pagenow;
		$method   = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$eligible = is_user_logged_in() && 'post' === $method && ( isset( $this->rest_posts[ $id ] ) || self::editor_ajax( $id ) || ( is_admin() && in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) ) );
		if ( ! $eligible || wp_doing_cron() || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! self::can_edit( $id ) ) {
			return $check;
		}
		if ( ! isset( $this->identities[ $id ] ) ) {
			global $wpdb;
			// The existing SEO identities of this owner, one per pair; never matched across sites by ID.
			$rows                    = $wpdb->get_col( $wpdb->prepare( 'SELECT resource_uuid FROM %i WHERE resource_type = %s AND local_key = %s', $wpdb->prefix . 'stagebridge_resources', PostAdapter::TYPE, (string) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only this saved owner's recorded identities, once per request.
			$this->identities[ $id ] = array_values( array_unique( array_map( 'strval', $rows ) ) );
		}
		$this->marked[ $id ][ $field ] = true;
		foreach ( $this->identities[ $id ] as $uuid ) {
			// The field's own stored keys, as authored_fields() reads them: no identities, URLs or translations.
			$this->recorder->before_field(
				$uuid,
				$field,
				static function () use ( $id, $field ): string {
					return Manifest::stored_state( $id, $field );
				},
				true
			);
		}
		return $check;
	}
	/**
	 * Normalized stored state; generated keys never acquire authorship.
	 *
	 * @param mixed  $meta_id Metadata row identity.
	 * @param int    $id Owner ID.
	 * @param string $key Meta key.
	 */
	public function after( $meta_id, int $id, string $key ): void {
		$field = Manifest::field_of( $key );
		if ( null === $field ) {
			return;
		}
		// Any later write of a Rank Math field, by anyone, ends an earlier reset.
		PostAdapter::end_reset( $id );
		if ( ! isset( $this->marked[ $id ][ $field ] ) ) {
			// Not a person's editor save. A field removed by anyone else (never StageBridge's own
			// write) drops its waiting reference, so an old waiting UUID can never come back.
			if ( ! PostAdapter::writing() && PersonChanges::DELETED === Manifest::stored_state( $id, $field ) ) {
				self::stop_waiting( $id, $field );
			}
			return;
		}
		unset( $this->marked[ $id ][ $field ] );
		// A person's editor save of the field cancels its waiting reference and is recorded.
		self::stop_waiting( $id, $field );
		foreach ( $this->identities[ $id ] ?? array() as $uuid ) {
			$this->recorder->after_field( $uuid, $field );
		}
	}
	/**
	 * Drop the waiting reference of one field.
	 *
	 * @param int    $id Owner.
	 * @param string $field Field.
	 */
	private static function stop_waiting( int $id, string $field ): void {
		$pending = get_post_meta( $id, PostAdapter::PENDING_META, true );
		if ( ! is_array( $pending ) || ! isset( $pending[ $field ] ) ) {
			return;
		}
		unset( $pending[ $field ] );
		if ( array() === $pending ) {
			delete_post_meta( $id, PostAdapter::PENDING_META );
		} else {
			update_post_meta( $id, PostAdapter::PENDING_META, $pending );
		}
	}
}
