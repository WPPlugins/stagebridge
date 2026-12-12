<?php
/**
 * Posts, pages, custom post types, patterns, navigation and templates.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\Contracts\LinksGroupMembers;
use StageBridge\Kernel\Contracts\UserFacingFailure;
use StageBridge\WordPress\ContentLanguages;
use StageBridge\WordPress\References;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Every portable post type in an active status, with its owned metadata,
 * featured image and term relationships.
 *
 * Payload fields: post_type, status, title, content, excerpt, slug, parent,
 * menu_order, comment_status, ping_status, password, date, date_gmt,
 * featured_media, terms and meta, and with a multilingual module (ContentLanguages) the
 * post's language and translations when it has them. References are UUIDs. The author is left
 * out because users are not synchronized; updates keep the destination author.
 *
 * Discovery runs patterns first, then content, then navigation, template
 * parts and templates, each with parents before children, so most references
 * already resolve when they are written.
 */
final class PostAdapter extends PostRecords implements LinksGroupMembers {

	/**
	 * Post types that come before (negative) or after (positive) ordinary content.
	 */
	private const RANK = array(
		'wp_block'         => -1,
		'wp_navigation'    => 1,
		'wp_template_part' => 2,
		'wp_template'      => 3,
	);

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return References::TYPE_POST;
	}

	/**
	 * Fields merge independently.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}

	/**
	 * Whether the post is a portable type in an active status.
	 *
	 * @param \WP_Post $post Post.
	 */
	protected function owns( \WP_Post $post ): bool {
		return References::TYPE_POST === $this->site->references()->post_resource_type( $post );
	}

	/**
	 * Whether the post type is portable.
	 *
	 * @param string $post_type Post type.
	 */
	protected function handles_post_type( string $post_type ): bool {
		return $this->site->policy()->is_portable_post_type( $post_type );
	}

	/**
	 * Active statuses.
	 *
	 * @return string[]
	 */
	protected function writable_statuses(): array {
		return $this->site->policy()->post_statuses();
	}

	/**
	 * Post IDs in dependency order.
	 *
	 * @return list<int>
	 */
	protected function discovery_ids(): array {
		$types = $this->site->policy()->post_types();
		usort(
			$types,
			static function ( string $a, string $b ): int {
				return array( self::RANK[ $a ] ?? 0, $a ) <=> array( self::RANK[ $b ] ?? 0, $b );
			}
		);
		return $this->ids_parents_first( $types, $this->site->policy()->post_statuses() );
	}

	/**
	 * Meta keys read() reads.
	 *
	 * @param string $post_type Post type.
	 * @return string[]
	 */
	protected function discovery_meta_keys( string $post_type ): array {
		return array_merge( array( '_thumbnail_id' ), $this->site->policy()->post_meta_keys( $post_type ) );
	}

	/**
	 * Meta keys read() reads for any discovered type.
	 *
	 * @return string[]
	 */
	protected function discovery_weight_keys(): array {
		$keys = array( '_thumbnail_id' );
		foreach ( $this->site->policy()->post_types() as $post_type ) {
			$keys = array_merge( $keys, $this->site->policy()->post_meta_keys( $post_type ) );
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Post $post, array $pending ): array {
		$payload   = array(
			'post_type'      => $post->post_type,
			'status'         => $post->post_status,
			'title'          => $post->post_title,
			'content'        => $this->site->blocks()->export( $post->post_content ),
			'excerpt'        => $post->post_excerpt,
			'slug'           => $post->post_name,
			'parent'         => $this->site->post_ref( (int) $post->post_parent, $pending, 'parent' ),
			'menu_order'     => (int) $post->menu_order,
			'comment_status' => $post->comment_status,
			'ping_status'    => $post->ping_status,
			'password'       => $post->post_password,
			'date'           => $post->post_date,
			'date_gmt'       => $post->post_date_gmt,
			'featured_media' => $this->site->post_ref( (int) get_post_meta( $post->ID, '_thumbnail_id', true ), $pending, 'featured_media' ),
			'terms'          => $this->read_terms( $post, $pending ),
			'meta'           => $this->read_meta( $post->ID, $this->site->policy()->post_meta_keys( $post->post_type ) ),
		);
		$languages = $this->site->languages();
		return null === $languages ? $payload : array_merge( $payload, $languages->read_post( $post, $pending ) );
	}

	/**
	 * With a multilingual module, the other members of the page's translation groups load
	 * together, not one by one as each anchor is chosen.
	 *
	 * @param int[] $ids Post IDs of the page.
	 */
	protected function prime_page( array $ids ): void {
		$languages = $this->site->languages();
		if ( null !== $languages ) {
			$languages->prime_posts( $ids );
		}
	}

	/**
	 * Write the post, its featured image, terms and owned meta.
	 *
	 * @param \WP_Post|null        $existing     Post to replace.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Collects references not here yet.
	 * @param string               $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the post type is not portable on this site.
	 */
	protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int {
		$post_type = (string) ( $payload['post_type'] ?? '' );
		if ( ! $this->site->policy()->is_portable_post_type( $post_type ) ) {
			throw new \InvalidArgumentException( sprintf( 'Post type "%s" is not portable on this site.', $post_type ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$languages = $this->site->languages();
		if ( null === $languages ) {
			return $this->write_post( $existing, $payload, $unresolved, $operation_id, $post_type, null );
		}
		$languages->check( $payload, false, null === $existing ? 0 : (int) $existing->ID );
		return (int) $languages->exactly(
			function () use ( $existing, $payload, $unresolved, $operation_id, $post_type, $languages ): int {
				return $this->write_post( $existing, $payload, $unresolved, $operation_id, $post_type, $languages );
			}
		);
	}

	/**
	 * Write a post, its language before its terms and its translation group last.
	 *
	 * @param \WP_Post|null         $existing     Post to replace.
	 * @param array<string, mixed>  $payload      Payload.
	 * @param Unresolved            $unresolved   Collects references not here yet.
	 * @param string                $operation_id Operation ID.
	 * @param string                $post_type    Post type.
	 * @param ContentLanguages|null $languages    Languages, null without a multilingual module.
	 */
	private function write_post( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id, string $post_type, ?ContentLanguages $languages ): int {
		if ( null !== $languages ) {
			// The language first, so a multilingual plugin reads the right one as WordPress saves the post.
			if ( null !== $existing && $languages->write_post_language( $existing->ID, $payload ) ) {
				// A new language: the terms move first too, so Polylang's tag check on update finds them already in it.
				$this->write_terms( $existing->ID, $post_type, $payload['terms'] ?? array(), new Unresolved() );
			}
		}

		$id = $this->save_post(
			array(
				'post_type'      => $post_type,
				'post_status'    => (string) ( $payload['status'] ?? 'draft' ),
				'post_title'     => (string) ( $payload['title'] ?? '' ),
				'post_content'   => $this->site->blocks()->import( (string) ( $payload['content'] ?? '' ), $unresolved ),
				'post_excerpt'   => (string) ( $payload['excerpt'] ?? '' ),
				'post_name'      => (string) ( $payload['slug'] ?? '' ),
				'post_parent'    => $this->site->import_post( $payload['parent'] ?? null, 'parent', $unresolved ),
				'menu_order'     => (int) ( $payload['menu_order'] ?? 0 ),
				'comment_status' => (string) ( $payload['comment_status'] ?? 'closed' ),
				'ping_status'    => (string) ( $payload['ping_status'] ?? 'closed' ),
				'post_password'  => (string) ( $payload['password'] ?? '' ),
				'post_date'      => (string) ( $payload['date'] ?? '' ),
				'post_date_gmt'  => (string) ( $payload['date_gmt'] ?? '' ),
			),
			$existing,
			$operation_id
		);

		if ( null !== $languages ) {
			// A new post has Polylang's default language now: its own comes before its terms.
			$languages->write_post_language( $id, $payload );
		}

		$thumbnail = $this->site->import_post( $payload['featured_media'] ?? null, 'featured_media', $unresolved );
		if ( $thumbnail > 0 ) {
			update_post_meta( $id, '_thumbnail_id', $thumbnail );
		} else {
			delete_post_meta( $id, '_thumbnail_id' );
		}

		$this->write_terms( $id, $post_type, $payload['terms'] ?? array(), $unresolved );
		$this->write_meta( $id, $payload['meta'] ?? array(), $this->site->policy()->post_meta_keys( $post_type ) );
		if ( null !== $languages ) {
			$languages->write_post_translations( $id, $payload, $unresolved );
		}

		return $id;
	}

	/**
	 * Translations are linked through their original (ContentLanguages::TRANSLATIONS).
	 */
	public function group_field(): string {
		return null === $this->site->languages() ? '' : ContentLanguages::TRANSLATIONS;
	}

	/**
	 * UUIDs of the other managed members of its translation group here.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function group_members( string $local_key ): array {
		$languages = $this->site->languages();
		$found     = $this->load( $local_key );
		return null === $languages || null === $found ? array() : $languages->group_members( (int) $found->ID, false );
	}

	/**
	 * Local keys of the other members of its translation group here, those in the trash included, also of a
	 * post in the trash itself.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function group_member_keys( string $local_key ): array {
		$languages = $this->site->languages();
		// In the trash too: a retried Undo compares the group of the post it trashed (Rollback::removed_as_reviewed()).
		$found = $this->load( $local_key ) ?? ( $this->kept_removed( $local_key ) ? $this->post( $local_key ) : null );
		return null === $languages || null === $found ? array() : array_map( 'strval', $languages->group_member_ids( (int) $found->ID, false ) );
	}

	/**
	 * Its payload linked as its translation group would be here without some members.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Payload.
	 * @param string[]             $without   UUIDs of the members left out.
	 * @return array<string, mixed>
	 */
	public function link_without( string $local_key, array $payload, array $without ): array {
		$languages = $this->site->languages();
		$found     = $this->load( $local_key );
		return null === $languages || null === $found ? $payload : $languages->link_without( (int) $found->ID, false, $payload, $without );
	}

	/**
	 * Its payload linked through the translation group this site keeps, when writing it as it is would unlink the others.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Payload.
	 * @return array{payload: array<string, mixed>, others: array<string, string>}|null
	 */
	public function link_kept( string $local_key, array $payload ): ?array {
		$languages = $this->site->languages();
		$found     = $this->load( $local_key );
		return null === $languages || null === $found ? null : $languages->link_kept( (int) $found->ID, false, $payload );
	}

	/**
	 * Why its languages would refuse a write here (TranslationRefused, LanguageMissing), or null.
	 *
	 * @param string|null          $local_key Local key, null when it is new here.
	 * @param array<string, mixed> $payload   Payload.
	 * @throws \RuntimeException When the check fails for another reason.
	 */
	public function write_refusal( ?string $local_key, array $payload ): ?string {
		$languages = $this->site->languages();
		if ( null === $languages ) {
			return null;
		}
		$found = null === $local_key ? null : $this->post( $local_key );
		try {
			$languages->check( $payload, false, null === $found ? 0 : (int) $found->ID );
		} catch ( \RuntimeException $e ) {
			if ( ! $e instanceof UserFacingFailure ) {
				throw $e;
			}
			// Its message is escaped for HTML; the review escapes what it shows.
			return wp_specialchars_decode( $e->getMessage(), ENT_QUOTES );
		}
		return null;
	}
}
