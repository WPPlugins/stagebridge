<?php
/**
 * Attachment records.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\Contracts\FillsUnsaidFields;
use StageBridge\Kernel\Contracts\LinksGroupMembers;
use StageBridge\Kernel\Contracts\UserFacingFailure;
use StageBridge\WordPress\ContentLanguages;
use StageBridge\WordPress\EditorText;
use StageBridge\WordPress\Portable;
use StageBridge\WordPress\References;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * The database record of a media item: title, caption, description, alt
 * text, MIME type, the path of the file relative to the uploads directory
 * and the generated metadata, and with a multilingual module (ContentLanguages) its language
 * and translations when it has them. A site with Polylang's media support keeps one record per
 * language, all sharing one file.
 *
 * The file itself is a file resource of the file engine. Removing a record
 * moves it to the trash and never deletes files.
 */
final class AttachmentAdapter extends PostRecords implements LinksGroupMembers, FillsUnsaidFields, \StageBridge\Kernel\Contracts\MissesAfterUndo, \StageBridge\Kernel\Contracts\KnowsLibraryFiles {

	use LinksTranslations;

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return References::TYPE_ATTACHMENT;
	}

	/**
	 * Fields merge independently.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}

	/**
	 * Whether the post is an attachment that is not in the trash.
	 *
	 * @param \WP_Post $post Post.
	 */
	protected function owns( \WP_Post $post ): bool {
		return References::TYPE_ATTACHMENT === $this->site->references()->post_resource_type( $post );
	}

	/**
	 * Whether the post type is attachment.
	 *
	 * @param string $post_type Post type.
	 */
	protected function handles_post_type( string $post_type ): bool {
		return 'attachment' === $post_type;
	}

	/**
	 * Statuses of present attachment records.
	 *
	 * @return string[]
	 */
	protected function writable_statuses(): array {
		return References::ATTACHMENT_STATUSES;
	}

	/**
	 * Attachment IDs.
	 *
	 * @return list<int>
	 */
	protected function discovery_ids(): array {
		return $this->ids_parents_first( array( 'attachment' ), References::ATTACHMENT_STATUSES );
	}

	/**
	 * Meta keys read() reads.
	 *
	 * @param string $post_type Post type.
	 * @return string[]
	 */
	protected function discovery_meta_keys( string $post_type ): array {
		return $this->discovery_weight_keys();
	}

	/**
	 * Meta keys read() reads.
	 *
	 * @return string[]
	 */
	protected function discovery_weight_keys(): array {
		return array_merge( array( '_wp_attachment_metadata', '_wp_attached_file', '_wp_attachment_image_alt' ), $this->site->policy()->post_meta_keys( 'attachment' ) );
	}

	/**
	 * What a picture is attached to is a link (HoldsLinks).
	 *
	 * @return array<string, string>
	 */
	protected function link_fields(): array {
		return array( 'parent' => '' );
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Post                    $post    Attachment.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Post $post, array $pending ): array {
		$metadata  = get_post_meta( $post->ID, '_wp_attachment_metadata', true );
		$payload   = array(
			'status'     => $post->post_status,
			'title'      => $post->post_title,
			'content'    => $this->site->blocks()->export( $post->post_content ),
			'excerpt'    => $post->post_excerpt,
			'slug'       => $post->post_name,
			'parent'     => $this->site->post_ref( (int) $post->post_parent, $pending, 'parent' ),
			'menu_order' => (int) $post->menu_order,
			'date'       => $post->post_date,
			'date_gmt'   => $post->post_date_gmt,
			'mime_type'  => $post->post_mime_type,
			'file'       => (string) get_post_meta( $post->ID, '_wp_attached_file', true ),
			'metadata'   => is_array( $metadata ) && Portable::is_portable( $metadata ) ? $metadata : null,
			'alt'        => (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
			'terms'      => $this->read_terms( $post, $pending ),
			'meta'       => $this->read_meta( $post->ID, $this->site->policy()->post_meta_keys( 'attachment' ) ),
		);
		$languages = $this->site->languages();
		return null === $languages ? $payload : array_merge( $payload, $languages->read_post( $post, $pending ) );
	}

	/**
	 * A payload that names no language, with the language and the link of the record here, also one in the trash.
	 * A recovery copy from before media carried them says nothing about them, and a file uploaded while
	 * Polylang's media support was off has none on its own site.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Payload.
	 * @return array<string, mixed>
	 */
	public function fill_unsaid( string $local_key, array $payload ): array {
		$languages = $this->site->languages();
		if ( null === $languages || isset( $payload[ ContentLanguages::LANGUAGE ] ) ) {
			return $payload;
		}
		$found = $this->load( $local_key ) ?? ( $this->kept_removed( $local_key ) ? $this->post( $local_key ) : null );
		if ( null === $found ) {
			return $payload;
		}
		$filled = array_merge( $payload, $languages->read_post( $found, array() ) );
		try {
			$languages->check( $filled, false, (int) $found->ID );
		} catch ( UserFacingFailure $e ) {
			// The payload's own date makes it the member its group is linked through: it names none, and stays in the group.
			unset( $filled[ ContentLanguages::TRANSLATIONS ] );
		}
		return $filled;
	}

	/**
	 * Write the record.
	 *
	 * @param \WP_Post|null        $existing     Attachment to replace.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Collects references not here yet.
	 * @param string               $operation_id Operation ID.
	 */
	protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int {
		$languages = $this->site->languages();
		if ( null === $languages ) {
			return $this->write_record( $existing, $payload, $unresolved, $operation_id, null );
		}
		$languages->check( $payload, false, null === $existing ? 0 : (int) $existing->ID );
		return (int) $languages->exactly(
			function () use ( $existing, $payload, $unresolved, $operation_id, $languages ): int {
				return $this->write_record( $existing, $payload, $unresolved, $operation_id, $languages );
			}
		);
	}

	/**
	 * Write the record, its language before its terms and its translation group last.
	 *
	 * @param \WP_Post|null         $existing     Attachment to replace.
	 * @param array<string, mixed>  $payload      Payload.
	 * @param Unresolved            $unresolved   Collects references not here yet.
	 * @param string                $operation_id Operation ID.
	 * @param ContentLanguages|null $languages    Languages, null without a multilingual module.
	 */
	private function write_record( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id, ?ContentLanguages $languages ): int {
		$file     = self::relative_path( (string) ( $payload['file'] ?? '' ) );
		$metadata = isset( $payload['metadata'] ) && is_array( $payload['metadata'] ) ? self::checked_metadata( $payload['metadata'] ) : null;
		if ( null !== $languages && null !== $existing ) {
			$languages->write_post_language( $existing->ID, $payload );
		}

		$id = $this->save_post(
			array(
				'post_type'      => 'attachment',
				'post_status'    => (string) ( $payload['status'] ?? 'inherit' ),
				'post_title'     => (string) ( $payload['title'] ?? '' ),
				'post_content'   => $this->site->blocks()->import( (string) ( $payload['content'] ?? '' ), $unresolved ),
				'post_excerpt'   => (string) ( $payload['excerpt'] ?? '' ),
				'post_name'      => (string) ( $payload['slug'] ?? '' ),
				'post_parent'    => $this->site->import_post_over( null === $existing ? 0 : (int) $existing->post_parent, $payload['parent'] ?? null, 'parent', $unresolved ),
				'menu_order'     => (int) ( $payload['menu_order'] ?? 0 ),
				'post_date'      => (string) ( $payload['date'] ?? '' ),
				'post_date_gmt'  => (string) ( $payload['date_gmt'] ?? '' ),
				'post_mime_type' => (string) ( $payload['mime_type'] ?? '' ),
			),
			$existing,
			$operation_id
		);

		if ( null !== $languages ) {
			// A new record has Polylang's default language now: its own comes before its terms.
			$languages->write_post_language( $id, $payload );
		}

		self::set_meta( $id, '_wp_attached_file', '' === $file ? null : $file );
		self::set_meta( $id, '_wp_attachment_metadata', $metadata );
		$alt = (string) ( $payload['alt'] ?? '' );
		self::set_meta( $id, '_wp_attachment_image_alt', '' === $alt ? null : $alt );

		$this->write_terms( $id, 'attachment', $payload['terms'] ?? array(), $unresolved );
		$this->write_meta( $id, $payload['meta'] ?? array(), $this->site->policy()->post_meta_keys( 'attachment' ) );
		if ( null !== $languages ) {
			$languages->write_post_translations( $id, $payload, $unresolved );
		}

		return $id;
	}

	/**
	 * Move the record to the trash without touching files.
	 *
	 * WordPress deletes attachments, files included, when wp_trash_post() runs
	 * while the trash is disabled, so the status is changed directly.
	 *
	 * @param \WP_Post $post Attachment.
	 * @throws \RuntimeException When WordPress refuses.
	 */
	protected function deactivate( \WP_Post $post ): void {
		// WordPress's daily clean up would delete the files for good while Undo is still offered. Noted before it is
		// in the trash, so a request that dies in between leaves none there that the clean up deletes. Before the
		// trash time too, so it is always the older one: a picture in the trash still holds back the categories it uses.
		\StageBridge\WordPress\RemovedPosts::expect( (int) $post->ID );
		add_post_meta( $post->ID, '_wp_trash_meta_status', $post->post_status );
		add_post_meta( $post->ID, '_wp_trash_meta_time', time() );

		$result = EditorText::keep(
			$post,
			static function () use ( $post ) {
				return wp_update_post(
					array(
						'ID'          => $post->ID,
						'post_status' => 'trash',
					),
					true
				);
			}
		);
		if ( $result instanceof \WP_Error ) {
			delete_post_meta( $post->ID, \StageBridge\WordPress\RemovedPosts::META );
			throw new \RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
	}

	/**
	 * Whether the file of a record Undo made again is gone from this site.
	 *
	 * @param string $local_key Attachment ID.
	 */
	public function missing_after_undo( string $local_key ): ?string {
		$file = (string) get_post_meta( (int) $local_key, '_wp_attached_file', true );
		if ( '' === $file || is_file( wp_get_upload_dir()['basedir'] . '/' . self::relative_path( $file ) ) ) {
			return null;
		}
		return __( 'It is back in the media library, but its file was deleted from this site after the pull or push and no copy was kept. Upload the file again.', 'stagebridge' );
	}

	/**
	 * Every record that names one of these files, without those StageBridge itself put in the trash.
	 *
	 * @param string[] $paths Portable paths under uploads/.
	 * @param bool     $trashed Whether a record a person put in the trash counts.
	 * @return array<string, list<string>>
	 */
	public function library_files( array $paths, bool $trashed = true ): array {
		global $wpdb;
		return array_map(
			static function ( array $ids ): array {
				return array_map( 'strval', $ids );
			},
			\StageBridge\Files\LibraryFiles::owners( $wpdb, $paths, (string) wp_get_upload_dir()['basedir'], $trashed )
		);
	}

	/**
	 * Set or delete one meta value.
	 *
	 * @param int    $id    Post ID.
	 * @param string $key  Meta key.
	 * @param mixed  $value Value, null to delete.
	 */
	private static function set_meta( int $id, string $key, $value ): void {
		if ( null === $value ) {
			delete_post_meta( $id, $key );
		} else {
			update_post_meta( $id, $key, wp_slash( $value ) );
		}
	}

	/**
	 * A path inside the uploads directory, relative to it.
	 *
	 * WordPress builds disk paths from this value, also when it deletes
	 * files, so anything that could leave the uploads directory is refused.
	 *
	 * @param string $path Path from the payload.
	 * @throws \InvalidArgumentException When the path is not a plain relative path.
	 */
	private static function relative_path( string $path ): string {
		if ( '' === $path ) {
			return '';
		}

		$unsafe = false !== strpos( $path, "\0" )
			|| false !== strpos( $path, '\\' )
			|| false !== strpos( $path, '://' )
			|| '/' === $path[0]
			|| 1 === preg_match( '/^[a-zA-Z]:/', $path )
			|| in_array( '..', explode( '/', $path ), true );

		if ( $unsafe ) {
			throw new \InvalidArgumentException( 'Attachment file paths must be relative to the uploads directory.' );
		}
		return $path;
	}

	/**
	 * Attachment metadata whose file names stay inside the uploads directory.
	 *
	 * @param array<mixed> $metadata Metadata from the payload.
	 * @return array<mixed>
	 * @throws \InvalidArgumentException When a size file name has a directory part.
	 */
	private static function checked_metadata( array $metadata ): array {
		if ( isset( $metadata['file'] ) && is_string( $metadata['file'] ) ) {
			self::relative_path( $metadata['file'] );
		}
		foreach ( isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array() as $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) && is_string( $size['file'] ) && wp_basename( $size['file'] ) !== $size['file'] ) {
				throw new \InvalidArgumentException( 'Attachment size file names must not contain directories.' );
			}
		}
		if ( isset( $metadata['original_image'] ) && is_string( $metadata['original_image'] ) && wp_basename( $metadata['original_image'] ) !== $metadata['original_image'] ) {
			throw new \InvalidArgumentException( 'Attachment original image names must not contain directories.' );
		}
		return $metadata;
	}
}
