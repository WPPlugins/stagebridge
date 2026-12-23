<?php
/**
 * WPForms forms.
 *
 * @package StageBridge
 */

namespace StageBridge\WPForms;

use StageBridge\WordPress\Adapters\IdReferences;
use StageBridge\WordPress\Adapters\PluginPostRecords;
use StageBridge\WordPress\ContentPolicy;
use StageBridge\WordPress\OrderedMap;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * A form is a post of the hidden type wpforms whose content is one JSON object: its fields and its settings,
 * with the form's own number under "id". That number is another one on each site, so it is left out and
 * written again as the number the form has here. The pages a confirmation or the QR code leads to and the
 * QR code's logo travel as references.
 *
 * Entries, payments and the counts WPForms keeps in post meta belong to the visitors of each site and are
 * never read.
 *
 * Read in WPForms Lite 2.0.6: includes/class-form.php (register_cpt(), add(), update()),
 * includes/class-process.php (confirmations) and src/Admin/Builder/Settings/QrCode.php.
 */
final class FormAdapter extends PluginPostRecords {

	public const TYPE = 'wpforms_form';

	public const POST_TYPE = 'wpforms';

	public const TAGS = 'wpforms_form_tag';

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * WPForms' post type.
	 */
	protected function post_type(): string {
		return self::POST_TYPE;
	}

	/**
	 * Main files.
	 *
	 * @return non-empty-list<string>
	 */
	protected static function plugin_files(): array {
		return array( 'wpforms-lite/wpforms.php', 'wpforms/wpforms.php' );
	}

	/**
	 * Name.
	 */
	protected function plugin_name(): string {
		return 'WPForms';
	}

	/**
	 * Records.
	 */
	protected function records_name(): string {
		return __( 'WPForms forms', 'stagebridge' );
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
		$data = json_decode( $post->post_content, true );
		if ( is_array( $data ) ) {
			unset( $data['id'] );
			// WPForms shows fields and choices in the order of the map that holds them.
			$data = OrderedMap::numbered( $this->translate( $data, true ), true );
		} else {
			$data = $post->post_content;
		}
		$tags = wp_get_object_terms( $post->ID, self::TAGS, array( 'fields' => 'names' ) );
		$tags = is_array( $tags ) ? array_values( array_filter( $tags, 'is_string' ) ) : array();
		sort( $tags, SORT_STRING );
		return array(
			'description' => $post->post_excerpt,
			'form'        => $data,
			'status'      => $post->post_status,
			'tags'        => $tags,
			'title'       => $post->post_title,
		);
	}

	/**
	 * Write a form. Its pages are matched first, so nothing is saved when one is not here.
	 *
	 * @param \WP_Post|null        $existing     Form to replace.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Unused: a form never waits for a reference.
	 * @param string               $operation_id Operation ID.
	 * @throws \RuntimeException When WordPress refuses a tag, or the form names a page this site does not have.
	 */
	protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int {
		unset( $unresolved );
		$data   = is_array( $payload['form'] ?? null ) ? $this->translate( OrderedMap::numbered( $payload['form'], false ), false ) : (string) ( $payload['form'] ?? '' );
		$fields = array(
			'post_status'  => (string) ( $payload['status'] ?? 'draft' ),
			'post_title'   => (string) ( $payload['title'] ?? '' ),
			'post_excerpt' => (string) ( $payload['description'] ?? '' ),
		);
		if ( null === $existing ) {
			// Its number is part of its content: a draft first, whole before it is published.
			$existing = get_post( $this->save_record( array( 'post_status' => 'draft' ) + $fields, null, $operation_id ) );
			if ( ! $existing instanceof \WP_Post ) {
				throw new \RuntimeException( 'The new form could not be read back.' );
			}
		}
		if ( is_array( $data ) ) {
			// First, where the form builder puts it.
			$data = array( 'id' => (string) $existing->ID ) + $data;
			$data = (string) wp_json_encode( $data );
		}
		$id     = $this->save_record( array( 'post_content' => $data ) + $fields, $existing, $operation_id );
		$result = wp_set_object_terms( $id, array_map( 'strval', (array) ( $payload['tags'] ?? array() ) ), self::TAGS );
		if ( $result instanceof \WP_Error ) {
			throw new \RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $id;
	}

	/**
	 * A form's data with the pages and the image it names as references, or back.
	 *
	 * @param array<mixed> $data   Data.
	 * @param bool         $export Whether to export this site's IDs. Import markers otherwise.
	 * @return array<mixed>
	 */
	private function translate( array $data, bool $export ): array {
		if ( ! is_array( $data['settings'] ?? null ) ) {
			return $data;
		}
		$settings = $data['settings'];
		foreach ( array( 'confirmation_page', 'qr_code_page_id', 'qr_code_logo_id' ) as $name ) {
			if ( isset( $settings[ $name ] ) ) {
				$settings[ $name ] = $this->item( $settings[ $name ], $export, 'confirmation_page' === $name );
			}
		}
		foreach ( is_array( $settings['confirmations'] ?? null ) ? $settings['confirmations'] : array() as $key => $confirmation ) {
			if ( is_array( $confirmation ) && isset( $confirmation['page'] ) ) {
				$settings['confirmations'][ $key ]['page'] = $this->item( $confirmation['page'], $export, true );
			}
		}
		$data['settings'] = $settings;
		return $data;
	}

	/**
	 * One post ID as a list of references, or back. Anything that is no ID, such as "previous_page", stays.
	 *
	 * @param mixed $value  Stored value or references.
	 * @param bool  $export Direction.
	 * @param bool  $text   Whether WPForms stores the ID as text.
	 * @return mixed
	 */
	private function item( $value, bool $export, bool $text ) {
		if ( $export ) {
			if ( ! IdReferences::is_id( $value ) ) {
				return $value;
			}
			$refs = $this->ids->export( $value, false );
			// One whose page is gone reads as what is written for it: nothing.
			return array() !== $refs ? $refs : ( $text ? '' : 0 );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$id = $this->ids->import( $value )[0] ?? 0;
		return $text ? ( 0 === $id ? '' : (string) $id ) : $id;
	}

	/**
	 * Pages name a form by its number, also while WPForms is off.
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
	 * WPForms reads its forms from the posts: nothing to rebuild.
	 *
	 * @param string[] $local_keys Post IDs written or removed.
	 */
	public function regenerate( array $local_keys ): void {
	}

	/**
	 * Kind of the rows.
	 */
	public function type_label(): string {
		return __( 'WPForms form', 'stagebridge' );
	}

	/**
	 * Field labels.
	 *
	 * @return array<string, string>
	 */
	public function field_labels(): array {
		return array(
			'title'       => __( 'Title', 'stagebridge' ),
			'status'      => __( 'Status', 'stagebridge' ),
			'form'        => __( 'Fields and settings', 'stagebridge' ),
			'description' => __( 'Description', 'stagebridge' ),
			'tags'        => __( 'Tags', 'stagebridge' ),
		);
	}
}
