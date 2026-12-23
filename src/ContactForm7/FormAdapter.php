<?php
/**
 * Contact Form 7 forms.
 *
 * @package StageBridge
 */

namespace StageBridge\ContactForm7;

use StageBridge\WordPress\Adapters\PluginPostRecords;
use StageBridge\WordPress\ContentPolicy;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * A form is a post of the hidden type wpcf7_contact_form with its parts in post meta: the template, its
 * two emails, its messages and its additional settings. The post content is only a copy of all their text
 * for WordPress's search, so it is made here as Contact Form 7 makes it and never compared.
 *
 * The code a page shows a form with names it by its hash, so the hash travels with the form. Older pages
 * and the block name it by its number too, which the page's own content translates (BlockReferences).
 *
 * Read in Contact Form 7 6.2.6: includes/contact-form.php (register_post_type(), save(), hash()),
 * includes/contact-form-functions.php (wpcf7_contact_form_tag_func()) and
 * modules/sendinblue and modules/constant-contact (contact-form-properties.php).
 */
final class FormAdapter extends PluginPostRecords {

	public const TYPE = 'contact_form_7_form';

	public const POST_TYPE = 'wpcf7_contact_form';

	/** Main file. */
	public const PLUGIN = 'contact-form-7/wp-contact-form-7.php';

	private const HASH = '_hash';

	/** Parts of a form, payload field to meta key, in the order Contact Form 7 writes their text. */
	private const PARTS = array(
		'form'                => '_form',
		'mail'                => '_mail',
		'mail_2'              => '_mail_2',
		'messages'            => '_messages',
		'additional_settings' => '_additional_settings',
		'sendinblue'          => '_sendinblue',
		'constant_contact'    => '_constant_contact',
	);

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * Contact Form 7's post type.
	 */
	protected function post_type(): string {
		return self::POST_TYPE;
	}

	/**
	 * Main file.
	 *
	 * @return non-empty-list<string>
	 */
	protected static function plugin_files(): array {
		return array( self::PLUGIN );
	}

	/**
	 * Name.
	 */
	protected function plugin_name(): string {
		return 'Contact Form 7';
	}

	/**
	 * Records.
	 */
	protected function records_name(): string {
		return __( 'Contact Form 7 forms', 'stagebridge' );
	}

	/**
	 * Meta keys a form is made of.
	 *
	 * @return list<string>
	 */
	public static function meta_keys(): array {
		return array_merge( array_values( self::PARTS ), array( '_locale', self::HASH ) );
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param array<string, list<string>> $pending Waiting references, none for forms.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Post $post, array $pending ): array {
		unset( $pending );
		$payload = array(
			'hash'   => $this->read_meta( $post->ID, array( self::HASH ) )[ self::HASH ] ?? array(),
			'locale' => $this->read_meta( $post->ID, array( '_locale' ) )['_locale'] ?? array(),
			'status' => $post->post_status,
			'title'  => $post->post_title,
		);
		$parts   = $this->read_meta( $post->ID, array_values( self::PARTS ) );
		foreach ( self::PARTS as $field => $key ) {
			$payload[ $field ] = $parts[ $key ] ?? array();
		}
		return $payload;
	}

	/**
	 * Write a form.
	 *
	 * @param \WP_Post|null        $existing     Form to replace.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Unused: a form never waits for a reference.
	 * @param string               $operation_id Operation ID.
	 */
	protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int {
		unset( $unresolved );
		$meta = array(
			self::HASH => $payload['hash'] ?? array(),
			'_locale'  => $payload['locale'] ?? array(),
		);
		$text = array();
		foreach ( self::PARTS as $field => $key ) {
			$meta[ $key ] = is_array( $payload[ $field ] ?? null ) ? $payload[ $field ] : array();
			$text[]       = self::text( $meta[ $key ] );
		}
		$id = $this->save_record(
			array(
				'post_status'  => (string) ( $payload['status'] ?? 'publish' ),
				'post_title'   => (string) ( $payload['title'] ?? '' ),
				'post_content' => trim( implode( "\n", $text ) ),
			),
			$existing,
			$operation_id
		);
		$this->write_meta( $id, $meta, array_keys( $meta ) );
		return $id;
	}

	/**
	 * The text of a part, as wpcf7_array_flatten() lists it.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( $value ): string {
		if ( ! is_array( $value ) ) {
			return is_scalar( $value ) ? (string) $value : '';
		}
		return implode( "\n", array_map( array( self::class, 'text' ), $value ) );
	}

	/**
	 * A form without a hash is one Contact Form 7 has not finished updating: copied, pages could not find it.
	 *
	 * @param string $local_key Post ID.
	 * @param bool   $deleting  Whether it would be removed.
	 */
	public function resource_requirement( string $local_key, bool $deleting ): ?string {
		if ( ! $deleting && null !== $this->load( $local_key ) && '' === (string) get_post_meta( (int) $local_key, self::HASH, true ) ) {
			return sprintf(
				/* translators: %s: title of the form. */
				__( '%s is not copied yet, because Contact Form 7 has not finished its own update on one of the sites. Open the dashboard there once, then check again.', 'stagebridge' ),
				$this->label( $local_key )
			);
		}
		return parent::resource_requirement( $local_key, $deleting );
	}

	/**
	 * Pages name a form by its number, also while Contact Form 7 is off.
	 */
	public function pairs_while_off(): bool {
		return true;
	}

	/**
	 * Whether the form holds what looks like a key or password.
	 *
	 * @param string $local_key Post ID.
	 */
	public function looks_secret( string $local_key ): bool {
		$post = $this->load( $local_key );
		return null !== $post && ContentPolicy::carries_credential( $this->read( $post, array() ) );
	}

	/**
	 * Nothing to add.
	 *
	 * @param string $local_key Post ID.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		return array();
	}

	/**
	 * Contact Form 7 reads its forms from the posts: nothing to rebuild.
	 *
	 * @param string[] $local_keys Post IDs written or removed.
	 */
	public function regenerate( array $local_keys ): void {
	}

	/**
	 * Kind of the rows.
	 */
	public function type_label(): string {
		return __( 'Contact Form 7 form', 'stagebridge' );
	}

	/**
	 * Field labels.
	 *
	 * @return array<string, string>
	 */
	public function field_labels(): array {
		return array(
			'title'               => __( 'Title', 'stagebridge' ),
			'status'              => __( 'Status', 'stagebridge' ),
			'form'                => __( 'Form', 'stagebridge' ),
			'mail'                => __( 'Email', 'stagebridge' ),
			'mail_2'              => __( 'Second email', 'stagebridge' ),
			'messages'            => __( 'Messages', 'stagebridge' ),
			'additional_settings' => __( 'Additional settings', 'stagebridge' ),
			'sendinblue'          => __( 'Brevo settings', 'stagebridge' ),
			'constant_contact'    => __( 'Constant Contact settings', 'stagebridge' ),
			'locale'              => __( 'Language', 'stagebridge' ),
			'hash'                => __( 'Shortcode ID', 'stagebridge' ),
		);
	}
}
