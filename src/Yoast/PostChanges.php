<?php
/**
 * Attribute manifest metadata writes only on supported editorial save routes,
 * including Yoast's Elementor tab and bulk editor.
 *
 * @package StageBridge
 */

namespace StageBridge\Yoast;

use StageBridge\WordPress\PersonChanges;

defined( 'ABSPATH' ) || exit;

/** Records the field's stored state (Manifest::stored_state()) with Community's bounded concurrent-save recorder. */
final class PostChanges {
	/** Yoast 28.8 AJAX actions that save a person's post SEO input. */
	public const EDITOR_AJAX = array( 'wpseo_elementor_save', 'wpseo_save_title', 'wpseo_save_metadesc', 'wpseo_save_all_titles', 'wpseo_save_all_descriptions' );
	/** Shared recorder.
	 *
	 * @var PersonChanges
	 */
	private $recorder;
	/** Supported REST editor.
	 *
	 * @var bool
	 */
	private $editor_rest = false;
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
	/** No hooks or storage reads for inactive Yoast. */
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
	 * Recognize WordPress post and WooCommerce product editorial REST saves.
	 *
	 * @param mixed $result Previous result.
	 * @param mixed $server Server.
	 * @param mixed $request REST request.
	 * @return mixed
	 */
	public function rest( $result, $server, $request ) {
		$this->recorder->rest( $result, $server, $request );
		$this->editor_rest = $request instanceof \WP_REST_Request && in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) && 1 === preg_match( '#^/(?:wp/v2/[^/]+|wc/v3/products)/\d+$#D', $request->get_route() );
		return $result;
	}
	/**
	 * Yoast's own editor saves outside the post screen and REST: the Elementor
	 * editor tab (src/integrations/third-party/elementor.php) and the bulk editor
	 * (admin/ajax.php). Yoast checks their nonces and edit capabilities itself.
	 */
	private static function editor_ajax(): bool {
		if ( ! wp_doing_ajax() ) {
			return false;
		}
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only tells Yoast's editor saves apart; Yoast verifies the nonce before writing.
		return in_array( $action, self::EDITOR_AJAX, true );
	}
	/**
	 * Before the metadata mutation, including default-value deletions by Yoast.
	 *
	 * @param mixed  $check Existing short circuit.
	 * @param int    $id Owner ID.
	 * @param string $key Meta key.
	 * @return mixed
	 */
	public function before( $check, int $id, string $key ) {
		// First and cheapest, untranslated: every other metadata write of the request
		// (orders, carts, the scores and analysis Yoast computes itself) stops here.
		$field = Manifest::field_of( $key );
		if ( null === $field ) {
			return $check;
		}
		global $pagenow;
		$method   = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$eligible = is_user_logged_in() && in_array( $method, array( 'post', 'put', 'patch' ), true ) && ( $this->editor_rest || self::editor_ajax() || ( is_admin() && in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) ) );
		if ( ! $eligible || wp_doing_cron() || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $id ) ) {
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
		// Any later write of a Yoast field, by anyone, ends an earlier reset.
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
