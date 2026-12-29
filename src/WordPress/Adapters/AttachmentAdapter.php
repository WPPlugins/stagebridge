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
use StageBridge\WordPress\UsesOnSite;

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
final class AttachmentAdapter extends PostRecords implements LinksGroupMembers, \StageBridge\Kernel\Contracts\SearchesUses, FillsUnsaidFields, \StageBridge\Kernel\Contracts\KnowsPictureUse, \StageBridge\Kernel\Contracts\MissesAfterUndo, \StageBridge\Kernel\Contracts\KnowsLibraryFiles {

	use LinksTranslations;

	/**
	 * Meta of a record that has another address here than on the other site, because something else keeps that one:
	 * both of them. It counts only while the record has the one WordPress gave it.
	 */
	private const ADDRESS_META = '_stagebridge_other_address';

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return References::TYPE_ATTACHMENT;
	}

	/**
	 * What shows these pictures on this site (NamesUses).
	 *
	 * @param string[] $local_keys IDs.
	 * @return array<int, list<array{as: string, of: string, keys: list<string>, name: string}>>
	 */
	public function uses_of( array $local_keys ): array {
		return UsesOnSite::of_pictures( array_map( 'intval', $local_keys ) );
	}

	/**
	 * The same search in steps (SearchesUses).
	 *
	 * @param string[]                $local_keys IDs, for a new search.
	 * @param array<string, mixed>    $state      State, empty for a new search.
	 * @param (callable(): bool)|null $spent      Whether to stop, asked between steps.
	 * @return array<string, mixed>
	 */
	public function search_uses( array $local_keys, array $state, ?callable $spent ): array {
		return UsesOnSite::search_pictures( array_map( 'intval', $local_keys ), $state, $spent );
	}

	/**
	 * Bring a finished search up to date (SearchesUses).
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>|null
	 */
	public function refresh_uses( array $state ): ?array {
		return UsesOnSite::refresh_pictures( $state );
	}

	/**
	 * What a finished search found (SearchesUses).
	 *
	 * @param array<string, mixed> $state      State.
	 * @param string[]             $local_keys IDs asked about.
	 * @param bool                 $still      Whether to read again what was found.
	 * @return array<int, list<array{as: string, of: string, keys: list<string>, name: string}>>
	 */
	public function found_uses( array $state, array $local_keys, bool $still ): array {
		return UsesOnSite::found_pictures( $state, array_map( 'intval', $local_keys ), $still );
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
		return array_merge( array( '_wp_attachment_metadata', '_wp_attached_file', '_wp_attachment_image_alt', self::ADDRESS_META ), $this->site->policy()->post_meta_keys( 'attachment' ) );
	}

	/**
	 * Fields write() saves with the row, in one query.
	 *
	 * @return list<string>
	 */
	protected function row_fields(): array {
		return array( 'status', 'title', 'content', 'excerpt', 'slug', 'parent', 'menu_order', 'date', 'date_gmt', 'mime_type' );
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
			'content'    => $this->site->blocks()->export( $post->post_content, $pending, 'content' ),
			'excerpt'    => $post->post_excerpt,
			'slug'       => self::own_address( (int) $post->ID, $post->post_name ),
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

		$content = $this->site->blocks()->import( (string) ( $payload['content'] ?? '' ), $unresolved, null === $existing ? '' : $existing->post_content, 'content' );
		$this->note_held_tags( $existing, $unresolved, array( 'content' => $content ) );
		$slug   = (string) ( $payload['slug'] ?? '' );
		$status = (string) ( $payload['status'] ?? 'inherit' );
		$parent = $this->site->import_post_over( null === $existing ? 0 : (int) $existing->post_parent, $payload['parent'] ?? null, 'parent', $unresolved );
		$given  = wp_unique_post_slug( $slug, null === $existing ? 0 : (int) $existing->ID, $status, 'attachment', $parent );
		$note   = '' === $slug || $given === $slug ? null : self::address_note( $slug, $given );
		if ( null !== $note && null !== $existing ) {
			// Before the row: a request that dies after it leaves a record that reads as what was written.
			update_post_meta( $existing->ID, self::ADDRESS_META, wp_slash( $note ) );
		}
		$id = $this->save_post(
			array(
				'post_type'      => 'attachment',
				'post_status'    => $status,
				'post_title'     => (string) ( $payload['title'] ?? '' ),
				'post_content'   => $content,
				'post_excerpt'   => (string) ( $payload['excerpt'] ?? '' ),
				'post_name'      => $slug,
				'post_parent'    => $parent,
				'menu_order'     => (int) ( $payload['menu_order'] ?? 0 ),
				'post_date'      => (string) ( $payload['date'] ?? '' ),
				'post_date_gmt'  => (string) ( $payload['date_gmt'] ?? '' ),
				'post_mime_type' => (string) ( $payload['mime_type'] ?? '' ),
			),
			$existing,
			$operation_id,
			null === $existing && null !== $note ? array( self::ADDRESS_META => $note ) : null
		);
		self::settle_address( $id, $slug, $status, $parent );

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
	 * The address a record has on the other site: its own one here, unless WordPress gave it another because something
	 * else had that one (ADDRESS_META). One a person gave it since is its own.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $slug Address it has here.
	 */
	private static function own_address( int $id, string $slug ): string {
		$note = get_post_meta( $id, self::ADDRESS_META, true );
		return is_array( $note ) && is_string( $note['wanted'] ?? null ) && '' !== $slug && ( $note['given'] ?? null ) === $slug ? $note['wanted'] : $slug;
	}

	/**
	 * What ADDRESS_META holds.
	 *
	 * @param string $wanted Address on the other site.
	 * @param string $given  Address WordPress gave it here.
	 * @return array<string, string>
	 */
	private static function address_note( string $wanted, string $given ): array {
		return array(
			'wanted' => $wanted,
			'given'  => $given,
		);
	}

	/**
	 * Make the note agree with the address a record was saved under.
	 *
	 * @param int    $id        Attachment ID.
	 * @param string $slug      Address it was to get.
	 * @param string $status    Status it was saved with.
	 * @param int    $parent_id What it is attached to here, 0 for nothing.
	 */
	private static function settle_address( int $id, string $slug, string $status, int $parent_id ): void {
		$now = (string) get_post_field( 'post_name', $id, 'raw' );
		if ( '__trashed' === substr( $slug, -9 ) ) {
			// One the trash is given back (restore_removed()): the note is about the address it had in use.
			return;
		}
		if ( '' === $slug || $now === $slug ) {
			delete_post_meta( $id, self::ADDRESS_META );
		} elseif ( self::own_address( $id, $now ) !== $slug && wp_unique_post_slug( $slug, $id, $status, 'attachment', $parent_id ) === $now ) {
			// Taken by something else between the question and the save.
			update_post_meta( $id, self::ADDRESS_META, wp_slash( self::address_note( $slug, $now ) ) );
		}
	}

	/**
	 * Payload of a record in the trash as it read in use, with the address it has on the other site.
	 *
	 * @param string $local_key Attachment ID.
	 * @return array<string, mixed>|null
	 */
	public function removed_in_use( string $local_key ): ?array {
		$payload = parent::removed_in_use( $local_key );
		if ( null !== $payload && is_string( $payload['slug'] ?? null ) ) {
			$payload['slug'] = self::own_address( (int) $local_key, $payload['slug'] );
		}
		return $payload;
	}

	/**
	 * A file's address leads to nothing people see beside the file itself, so where something else keeps it the record
	 * is written with the one WordPress gives it, and still reads as on the other site (ADDRESS_META).
	 */
	protected function fits_beside(): bool {
		return true;
	}

	/**
	 * What a pull or push must not remove here, in steps (KnowsPictureUse).
	 *
	 * @param string[]                $keys  Attachment IDs or portable paths, for a new search.
	 * @param bool                    $files Whether they are paths.
	 * @param array<string, mixed>    $state State, empty for a new search.
	 * @param (callable(): bool)|null $spent Whether to stop, asked between steps.
	 * @return array<string, mixed>
	 */
	public function search_picture_use( array $keys, bool $files, array $state, ?callable $spent ): array {
		return UsesOnSite::search_kept( $keys, $files, $state, $spent );
	}

	/**
	 * Bring such a search up to date (KnowsPictureUse).
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>|null
	 */
	public function refresh_picture_use( array $state ): ?array {
		return UsesOnSite::refresh_pictures( $state );
	}

	/**
	 * Whether such a search found a use that still is one (KnowsPictureUse).
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $key   Attachment ID or portable path.
	 */
	public function picture_in_use( array $state, string $key ): bool {
		return UsesOnSite::is_kept( $state, $key );
	}

	/**
	 * Have the next read of an item come from the database (KnowsPictureUse).
	 *
	 * @param string $local_key Attachment ID.
	 */
	public function forget_picture( string $local_key ): void {
		clean_post_cache( (int) $local_key );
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
	 * Portable path of a record's attached file, '' when it has none in the uploads folder.
	 *
	 * @param string $local_key Attachment ID.
	 */
	public function main_file( string $local_key ): string {
		$file = (string) get_post_meta( (int) $local_key, '_wp_attached_file', true );
		return '' === $file || '/' === $file[0] ? '' : 'uploads/' . $file;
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

	/**
	 * Post type whose addresses these share.
	 *
	 * @param array<string, mixed> $payload Payload.
	 */
	protected function address_type( array $payload ): string {
		unset( $payload );
		return 'attachment';
	}

	/**
	 * The file and its text are in the payload.
	 *
	 * @return string[]
	 */
	protected function written_fields(): array {
		return array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_image_alt' );
	}
}
