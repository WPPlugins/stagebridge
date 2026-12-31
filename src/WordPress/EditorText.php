<?php
/**
 * The text a Markdown editor keeps beside the HTML of a post.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * A Markdown editor (Jetpack Markdown, WP Githuber MD) stores the HTML of a post in post_content and the text the
 * person typed in post_content_filtered, and flags the post in its meta. The editor shows the typed text again, and
 * makes new HTML of it with the next save, so the two belong together: in a payload they are one field. That field
 * is the content alone, as it always was, for a post without typed text. With it, it is an array of the HTML, the
 * typed text and the editor's meta, so a merge never puts the HTML of one site beside the typed text of the other.
 */
final class EditorText {

	private const HTML  = 'html';
	private const TYPED = 'typed';
	private const META  = 'editor';

	/**
	 * Of META_KEYS, the marks that say a post holds typed text.
	 */
	private const MARKS = array( '_wpcom_is_markdown', '_is_githuber_markdown' );

	/**
	 * Meta of the editors: which posts hold typed text, and what its HTML needs on the page.
	 */
	public const META_KEYS = array(
		'_wpcom_is_markdown',
		'_is_githuber_markdown',
		'_is_githuber_markdown_enabled',
		'_githuber_prismjs',
		'_githuber_highlightjs',
		'_is_githuber_sequence',
		'_is_githuber_flow_chart',
		'_is_githuber_katex',
		'_is_githuber_mathjax',
		'_is_githuber_mermaid',
	);

	/**
	 * The content field of a post's payload.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param BlockReferences             $blocks  Makes the IDs in it portable.
	 * @param array<string, list<string>> $pending Waiting references of the post.
	 * @return string|array{html: string, typed: string, editor: array<string, string>}
	 */
	public static function read( \WP_Post $post, BlockReferences $blocks, array $pending ) {
		$html = $blocks->export( $post->post_content, $pending, self::HTML );
		if ( '' === $post->post_content_filtered || OlderForm::is_on() ) {
			return $html;
		}
		return array(
			self::HTML  => $html,
			self::TYPED => $blocks->export( $post->post_content_filtered, $pending, self::TYPED ),
			self::META  => self::meta( $post->ID ),
		);
	}

	/**
	 * The columns, and for a post with typed text the meta, a content field stands for on this site.
	 *
	 * A payload of an earlier version (OlderForm) says nothing about typed text. What the post has stays when its
	 * HTML stays; beside other HTML it would be wrong, and the editor would put it back over that HTML.
	 *
	 * @param mixed           $content    Content field.
	 * @param BlockReferences $blocks     Turns references into this site's IDs.
	 * @param Unresolved      $unresolved Collects references not here yet.
	 * @param \WP_Post|null   $existing   Post to replace.
	 * @return array{post_content: string, post_content_filtered: string, editor_meta: array<string, string>|null}
	 */
	public static function columns( $content, BlockReferences $blocks, Unresolved $unresolved, ?\WP_Post $existing ): array {
		$stored = null === $existing ? '' : $existing->post_content;
		if ( is_array( $content ) ) {
			$typed = $blocks->import( self::text( $content[ self::TYPED ] ?? '' ), $unresolved, null === $existing ? '' : $existing->post_content_filtered, self::TYPED );
			$html  = $blocks->import( self::text( $content[ self::HTML ] ?? '' ), $unresolved, $stored, self::HTML );
			$meta  = array();
			foreach ( is_array( $content[ self::META ] ?? null ) ? $content[ self::META ] : array() as $key => $value ) {
				if ( in_array( $key, self::META_KEYS, true ) && is_scalar( $value ) ) {
					$meta[ $key ] = (string) $value;
				}
			}
			return array(
				'post_content'          => $html,
				'post_content_filtered' => $typed,
				'editor_meta'           => $meta,
			);
		}
		$html  = $blocks->import( self::text( $content ), $unresolved, $stored, self::HTML );
		$typed = OlderForm::is_on() && null !== $existing && $existing->post_content === $html ? $existing->post_content_filtered : '';
		return array(
			'post_content'          => $html,
			'post_content_filtered' => $typed,
			// Without typed text the mark goes too: the post is not the editor's any more.
			'editor_meta'           => '' !== $typed || null === $existing ? null : array_diff_key( self::meta( $existing->ID ), array_flip( self::MARKS ) ),
		);
	}

	/**
	 * The text of columns() by the part read() reads it as.
	 *
	 * @param array{post_content: string, post_content_filtered: string, editor_meta: array<string, string>|null} $columns Columns.
	 * @return array<string, string>
	 */
	public static function parts( array $columns ): array {
		return array(
			self::HTML  => $columns['post_content'],
			self::TYPED => $columns['post_content_filtered'],
		);
	}

	/**
	 * The editors' meta of a post.
	 *
	 * @param int $id Post ID.
	 * @return array<string, string>
	 */
	public static function meta( int $id ): array {
		$meta = array();
		foreach ( self::META_KEYS as $key ) {
			$values = get_post_meta( $id, $key, false );
			if ( is_array( $values ) && array() !== $values && is_scalar( reset( $values ) ) ) {
				$meta[ $key ] = (string) reset( $values );
			}
		}
		return $meta;
	}

	/**
	 * What a content field holds of the post's row: its HTML and typed text, without the editor's meta.
	 *
	 * @param mixed $content Content field.
	 * @return array{0: string, 1: string}
	 */
	public static function row_of( $content ): array {
		return is_array( $content ) ? array( self::text( $content[ self::HTML ] ?? '' ), self::text( $content[ self::TYPED ] ?? '' ) ) : array( self::text( $content ), '' );
	}

	/**
	 * Whether each piece of the editor's meta in a content field is as it was before a write or as the write leaves
	 * it. The meta is written piece by piece, before the row (write_meta()).
	 *
	 * @param mixed $now    Content field now. One without typed text says nothing about the meta.
	 * @param mixed $before Before the write.
	 * @param mixed $target As written.
	 */
	public static function meta_on_its_way( $now, $before, $target ): bool {
		if ( ! is_array( $now ) ) {
			return true;
		}
		$metas = array();
		foreach ( array( $now, $before, $target ) as $content ) {
			$metas[] = is_array( $content ) && is_array( $content[ self::META ] ?? null ) ? $content[ self::META ] : array();
		}
		foreach ( self::META_KEYS as $key ) {
			$value = $metas[0][ $key ] ?? null;
			if ( ( $metas[1][ $key ] ?? null ) !== $value && ( $metas[2][ $key ] ?? null ) !== $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Give a post exactly this meta of the editors.
	 *
	 * @param int                   $id   Post ID.
	 * @param array<string, string> $meta Meta.
	 */
	public static function write_meta( int $id, array $meta ): void {
		$now = self::meta( $id );
		foreach ( self::META_KEYS as $key ) {
			if ( ( $now[ $key ] ?? null ) === ( $meta[ $key ] ?? null ) ) {
				continue;
			}
			if ( isset( $meta[ $key ] ) ) {
				update_post_meta( $id, $key, wp_slash( $meta[ $key ] ) );
			} else {
				delete_post_meta( $id, $key );
			}
		}
	}

	/**
	 * Save a post row with nothing changing its content on the way to the database.
	 *
	 * An editor that is on takes the content of every save as typed text: it would make "typed text" of the HTML and
	 * other HTML of that, and flag the post. The filters come back right before the row is written, so
	 * a revision WordPress saves next goes through them as always.
	 *
	 * @template T
	 * @param callable(): T                                               $save  Calls wp_insert_post() once.
	 * @param (callable(array<string, mixed>): array<string, mixed>)|null $write Last change of the row's own columns, such as its times.
	 * @return T
	 */
	public static function save_as_given( callable $save, ?callable $write = null ) {
		global $wp_filter;
		$names = array( 'content_save_pre', 'content_filtered_save_pre', 'wp_insert_post_data', 'wp_insert_attachment_data' );
		$aside = array();
		foreach ( $names as $name ) {
			$aside[ $name ] = $wp_filter[ $name ] ?? null;
			unset( $wp_filter[ $name ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Put back below.
		}
		$back = static function () use ( &$aside ): void {
			global $wp_filter;
			foreach ( $aside as $name => $callbacks ) {
				if ( null === $callbacks ) {
					unset( $wp_filter[ $name ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- As it was.
				} else {
					$wp_filter[ $name ] = $callbacks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- As it was.
				}
			}
			$aside = array();
		};
		$row  = static function ( $data ) use ( $back, $write ) {
			$back();
			$data = self::encoded( $data );
			return null !== $write && is_array( $data ) ? $write( $data ) : $data;
		};
		add_filter( 'wp_insert_post_data', $row );
		add_filter( 'wp_insert_attachment_data', $row );
		try {
			return self::with_restorable_revisions( $save );
		} finally {
			$back();
		}
	}

	/**
	 * Run work that saves a post again, such as moving it to the trash, and keep its content, typed text and
	 * editors' meta as they are.
	 *
	 * @template T
	 * @param \WP_Post      $post Post.
	 * @param callable(): T $work Work.
	 * @return T
	 */
	public static function keep( \WP_Post $post, callable $work ) {
		$id   = (int) $post->ID;
		$meta = self::meta( $id );
		$keep = static function ( $data, $postarr ) use ( $id, $post ) {
			if ( ! is_array( $data ) || ! is_array( $postarr ) || (int) ( $postarr['ID'] ?? 0 ) !== $id ) {
				return $data;
			}
			$data['post_content']          = wp_slash( $post->post_content );
			$data['post_content_filtered'] = wp_slash( $post->post_content_filtered );
			return $data;
		};
		add_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX, 2 );
		add_filter( 'wp_insert_attachment_data', $keep, PHP_INT_MAX, 2 );
		try {
			return self::with_restorable_revisions( $work );
		} finally {
			remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
			remove_filter( 'wp_insert_attachment_data', $keep, PHP_INT_MAX );
			if ( get_post( $id ) instanceof \WP_Post ) {
				self::write_meta( $id, $meta );
			}
		}
	}

	/**
	 * Run a save, and take the mark off a revision WordPress saves with it that has no typed text.
	 *
	 * An editor that is on marks every new revision, also of a post without typed text, because its own saves always
	 * have some. It restores a marked revision from its typed text: from nothing, which empties the post.
	 *
	 * @template T
	 * @param callable(): T $save Save.
	 * @return T
	 */
	private static function with_restorable_revisions( callable $save ) {
		$unmark = static function ( $revision_id ): void {
			$revision = get_post( (int) $revision_id );
			if ( ! $revision instanceof \WP_Post || '' !== $revision->post_content_filtered ) {
				return;
			}
			global $wpdb;
			// Most revisions have no mark, and taking off what is not there costs several questions. The database is asked, not the
			// cache. When it does not answer, the marks are taken off as if they were there.
			$marked = $wpdb->get_var( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE post_id = %d AND meta_key IN (' . implode( ', ', array_fill( 0, count( self::MARKS ), '%s' ) ) . ') LIMIT 1', array_merge( array( $wpdb->postmeta, $revision->ID ), self::MARKS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Only generated placeholders are concatenated.
			if ( null === $marked && '' === (string) $wpdb->last_error ) {
				return;
			}
			foreach ( self::MARKS as $key ) {
				// Not delete_post_meta(), which takes it off the post instead of the revision.
				delete_metadata( 'post', $revision->ID, $key );
			}
		};
		add_action( '_wp_put_post_revision', $unmark, PHP_INT_MAX );
		try {
			return $save();
		} finally {
			remove_action( '_wp_put_post_revision', $unmark, PHP_INT_MAX );
		}
	}

	/**
	 * A row whose typed text fits a table that cannot hold emoji, as WordPress does for the content.
	 *
	 * @param mixed $data Row.
	 * @return mixed
	 */
	private static function encoded( $data ) {
		global $wpdb;
		if ( is_array( $data ) && '' !== ( $data['post_content_filtered'] ?? '' ) && in_array( $wpdb->get_col_charset( $wpdb->posts, 'post_content_filtered' ), array( 'utf8', 'utf8mb3' ), true ) ) {
			$data['post_content_filtered'] = wp_encode_emoji( $data['post_content_filtered'] );
		}
		return $data;
	}

	/**
	 * A value as text.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
