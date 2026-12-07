<?php
/**
 * Authorship of validated Astra controls after metadata normalization.
 *
 * @package StageBridge
 */

namespace StageBridge\Astra;

use StageBridge\Kernel\Fingerprint;
use StageBridge\WordPress\PersonChanges;

defined( 'ABSPATH' ) || exit;

/** Metadata hooks are installed only for the active, pinned theme. */
final class LayoutChanges {
	/** Shared bounded recorder.
	 *
	 * @var PersonChanges */
	private $recorder;
	/** Explicit REST editor route.
	 *
	 * @var bool */
	private $editor = false;
	/** Page or post whose Elementor save Astra is copying into its layout settings now.
	 *
	 * @var int */
	private $elementor = 0;
	/** Elementor's "hide title" page setting of each page before the Elementor save now running.
	 *
	 * @var array<int,string|null> */
	private $hide_title = array();
	/** Existing layout identities per page, read once per request.
	 *
	 * @var array<int,list<string>> */
	private $identities = array();
	/** Field identities touched in this request.
	 *
	 * @var array<int,array<string,list<string>>> */
	private $owners = array();

	/** Lazy active-theme hooks. */
	public static function register(): void {
		if ( ! Manifest::active() || ! defined( 'ASTRA_THEME_VERSION' ) ) {
			return;
		}
		$changes = new self();
		add_filter( 'rest_pre_dispatch', array( $changes, 'rest' ), 10, 3 );
		// Elementor's page settings before this save, to tell Astra's own resync from the person's choice.
		add_action( 'elementor/document/before_save', array( $changes, 'elementor_before' ) );
		// Astra copies its Elementor page settings into these keys on elementor/document/after_save (priority 10).
		add_action( 'elementor/document/after_save', array( $changes, 'elementor_start' ), 9 );
		add_action( 'elementor/document/after_save', array( $changes, 'elementor_end' ), 11 );
		foreach ( array( 'add', 'update', 'delete' ) as $operation ) {
			add_filter( $operation . '_post_metadata', array( $changes, 'before' ), 10, 5 );
		}
		foreach ( array( 'added', 'updated', 'deleted' ) as $operation ) {
			add_action( $operation . '_post_meta', array( $changes, 'after' ), 10, 4 );
		}
	}
	/** Shared recorder handles request exclusions and shutdown persistence. */
	public function __construct() {
		$this->recorder = new PersonChanges();
	}
	/** Flush after normalization; shutdown also invokes the shared recorder. */
	public function save(): void {
		$this->recorder->save();
	}

	/** Recognize only core page/post editor saves.
	 *
	 * @param mixed $result Earlier result.
	 * @param mixed $server Server.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function rest( $result, $server, $request ) {
		$this->editor = $request instanceof \WP_REST_Request && in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) && 1 === preg_match( '#^/wp/v2/(?:posts|pages)(?:/\d+)?$#D', $request->get_route() );
		return $result;
	}
	/** Remember the page's "hide title" setting before Elementor saves the new page settings.
	 *
	 * @param mixed $document Elementor document.
	 */
	public function elementor_before( $document ): void {
		$id = is_object( $document ) && method_exists( $document, 'get_id' ) ? (int) $document->get_id() : 0;
		if ( $id > 0 ) {
			$settings                = get_post_meta( $id, '_elementor_page_settings', true );
			$this->hide_title[ $id ] = is_array( $settings ) && isset( $settings['hide_title'] ) && is_string( $settings['hide_title'] ) ? $settings['hide_title'] : null;
		}
	}
	/** A person saving a page in Elementor's editor: Astra's own sync that follows is their change.
	 *
	 * @param mixed $document Elementor document.
	 */
	public function elementor_start( $document ): void {
		$id              = is_object( $document ) && method_exists( $document, 'get_id' ) ? (int) $document->get_id() : 0;
		$this->elementor = $id > 0 && wp_doing_ajax() && current_user_can( 'edit_post', $id ) ? $id : 0;
	}
	/** Astra's sync for this save is over; persist what it recorded. */
	public function elementor_end(): void {
		if ( 0 !== $this->elementor ) {
			unset( $this->hide_title[ $this->elementor ] );
			$this->elementor = 0;
			$this->save();
		}
	}
	/** Before metadata mutation, mark only known owner identities.
	 *
	 * @param mixed  $check Earlier short circuit.
	 * @param int    $id Owner.
	 * @param string $field Metadata key.
	 * @param mixed  $value Value.
	 * @param mixed  $extra Unique/previous/delete-all argument.
	 * @return mixed
	 */
	public function before( $check, int $id, string $field, $value, $extra ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress metadata filter signature.
		// First and cheapest: every other metadata write of the request (orders, carts, other plugins) stops here.
		if ( ! Manifest::owns( $field ) ) {
			return $check;
		}
		global $pagenow, $wpdb;
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( ! in_array( $method, array( 'post', 'put', 'patch' ), true ) ) {
			return $check;
		}
		if ( ! in_array( get_post_type( $id ), array( 'page', 'post' ), true ) || ! current_user_can( 'edit_post', $id ) || ! ( $this->editor || $id === $this->elementor || ( is_admin() && in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) ) ) ) {
			return $check;
		}
		if ( $id === $this->elementor && 'site-post-title' === $field && array_key_exists( $id, $this->hide_title ) ) {
			// Astra rewrites this setting from "hide title" on every Elementor save. When the result is
			// just what the page's earlier "hide title" already meant, Astra changed it by itself.
			$after   = 'delete_post_metadata' === current_filter() ? null : $value;
			$implied = 'yes' === $this->hide_title[ $id ] ? 'disabled' : null;
			if ( $after === $implied ) {
				unset( $this->owners[ $id ][ $field ] );
				return $check;
			}
		}
		if ( ! isset( $this->identities[ $id ] ) ) {
			$rows                    = $wpdb->get_col( $wpdb->prepare( 'SELECT resource_uuid FROM %i WHERE resource_type = %s AND local_key = %s', $wpdb->prefix . 'stagebridge_resources', LayoutAdapter::TYPE, (string) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only the saved owner's existing pair identities, once per request.
			$this->identities[ $id ] = array_map( 'strval', $rows );
		}
		$this->owners[ $id ][ $field ] = $this->identities[ $id ];
		foreach ( $this->owners[ $id ][ $field ] as $uuid ) {
			$this->recorder->before_field(
				$uuid,
				$field,
				static function () use ( $id, $field ): string {
					// As the adapter compares it: Astra's empty or default value is no setting.
					$value = LayoutAdapter::stored( $id, $field );
					return null === $value ? PersonChanges::DELETED : Fingerprint::value( $value );
				},
				true
			);
		}
		return $check;
	}
	/** Record normalized state, including absence, after the real write.
	 *
	 * @param mixed  $meta_id Row ID or deleted IDs.
	 * @param int    $id Owner.
	 * @param string $field Metadata key.
	 * @param mixed  $value Value.
	 */
	public function after( $meta_id, int $id, string $field, $value ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress metadata action signature.
		if ( Manifest::owns( $field ) ) {
			// Any later write of a layout field, by anyone, ends an earlier reset.
			LayoutAdapter::end_reset( $id );
		}
		foreach ( $this->owners[ $id ][ $field ] ?? array() as $uuid ) {
			$this->recorder->after_field( $uuid, $field );
		}
	}
}
