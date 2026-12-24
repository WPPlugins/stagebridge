<?php
/**
 * Posts, pages, custom post types, patterns, navigation and templates.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\Contracts\ItemGuard;
use StageBridge\Kernel\Contracts\LinksGroupMembers;
use StageBridge\WordPress\CarriesPostFields;
use StageBridge\WordPress\ContentLanguages;
use StageBridge\WordPress\EditorText;
use StageBridge\WordPress\OlderForm;
use StageBridge\WordPress\References;
use StageBridge\WordPress\Unfiltered;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Every portable post type in an active status, with its owned metadata,
 * featured image and term relationships.
 *
 * Payload fields: post_type, status, title, content, excerpt, slug, parent,
 * menu_order, comment_status, ping_status, password, date, date_gmt,
 * featured_media, terms and meta, and with a multilingual module (ContentLanguages) the
 * post's language and translations when it has them, and the fields a plugin's module adds to posts
 * of its type (CarriesPostFields). References are UUIDs. The author is left
 * out because users are not synchronized; updates keep the destination author.
 *
 * Discovery runs patterns first, then content, then navigation, template
 * parts and templates, each with parents before children, so most references
 * already resolve when they are written.
 */
final class PostAdapter extends PostRecords implements LinksGroupMembers, ItemGuard {

	use LinksTranslations;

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
		return array_merge( array( '_thumbnail_id' ), EditorText::META_KEYS, $this->site->policy()->post_meta_keys( $post_type ), $this->added_meta_keys( $post_type ) );
	}

	/**
	 * Meta keys read() reads for any discovered type.
	 *
	 * @return string[]
	 */
	protected function discovery_weight_keys(): array {
		$keys = array_merge( array( '_thumbnail_id' ), EditorText::META_KEYS );
		foreach ( $this->site->policy()->post_types() as $post_type ) {
			$keys = array_merge( $keys, $this->site->policy()->post_meta_keys( $post_type ), $this->added_meta_keys( $post_type ) );
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Meta keys of the fields a module adds to posts of a type (CarriesPostFields).
	 *
	 * @param string $post_type Post type.
	 * @return list<string>
	 */
	private function added_meta_keys( string $post_type ): array {
		$fields = $this->site->post_fields( $post_type );
		return null === $fields ? array() : array_merge( array(), ...array_values( $fields->meta_fields() ), ...array( array_values( $fields->reference_fields() ) ) );
	}

	/**
	 * A post's parent and its featured picture are links (HoldsLinks).
	 *
	 * @return array<string, string>
	 */
	protected function link_fields(): array {
		return array(
			'parent'         => '',
			'featured_media' => '_thumbnail_id',
		);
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
			'content'        => EditorText::read( $post, $this->site->blocks() ),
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
		$fields    = OlderForm::is_on() ? null : $this->site->post_fields( $post->post_type );
		$payload   = null === $fields ? $payload : array_merge( $payload, $this->read_added( $post->ID, $fields, $pending ) );
		$languages = $this->site->languages();
		return null === $languages ? $payload : array_merge( $payload, $languages->read_post( $post, $pending ) );
	}

	/**
	 * The fields a module adds to a post.
	 *
	 * @param int                         $id      Post ID.
	 * @param CarriesPostFields           $fields  Fields.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	private function read_added( int $id, CarriesPostFields $fields, array $pending ): array {
		$payload = array();
		foreach ( $fields->meta_fields() as $field => $keys ) {
			$payload[ $field ] = $this->read_meta( $id, $keys );
		}
		foreach ( $fields->reference_fields() as $field => $key ) {
			$uuids = array();
			foreach ( get_post_meta( $id, $key, false ) as $value ) {
				$uuid = is_numeric( $value ) && (int) $value > 0 ? $this->named_uuid( (int) $value ) : null;
				if ( null !== $uuid ) {
					$uuids[] = $uuid;
				}
			}
			// While one of them is not here yet, the whole list waits, in its order (write_added()).
			$payload[ $field ] = $pending[ $field ] ?? array_values( array_unique( $uuids ) );
		}
		return $payload;
	}

	/**
	 * UUID of a post a field names. One in the trash keeps its identity, so the field reads the same as before.
	 *
	 * @param int $id Post ID.
	 */
	private function named_uuid( int $id ): ?string {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		return $this->site->references()->post_uuid( $id ) ?? $this->site->references()->known_post( $post );
	}

	/**
	 * Write the fields a module adds to a post, those the payload has.
	 *
	 * @param int                  $id         Post ID.
	 * @param CarriesPostFields    $fields     Fields.
	 * @param array<string, mixed> $payload    Payload.
	 * @param Unresolved           $unresolved Collects references not here yet.
	 */
	private function write_added( int $id, CarriesPostFields $fields, array $payload, Unresolved $unresolved ): void {
		foreach ( $fields->meta_fields() as $field => $keys ) {
			if ( array_key_exists( $field, $payload ) ) {
				$this->write_meta( $id, $payload[ $field ], $keys );
			}
		}
		foreach ( $fields->reference_fields() as $field => $key ) {
			if ( ! array_key_exists( $field, $payload ) ) {
				continue;
			}
			$uuids = array_values( array_filter( is_array( $payload[ $field ] ) ? $payload[ $field ] : array(), 'is_string' ) );
			$ids   = array();
			foreach ( $uuids as $uuid ) {
				$local = $this->named_post( $uuid );
				if ( null !== $local ) {
					$ids[] = $local;
				}
			}
			if ( count( $ids ) < count( $uuids ) ) {
				foreach ( $uuids as $uuid ) {
					$unresolved->add( $field, $uuid );
				}
			}
			$stored = array_values( array_filter( array_map( 'intval', get_post_meta( $id, $key, false ) ) ) );
			if ( $stored !== $ids ) {
				delete_post_meta( $id, $key );
				foreach ( $ids as $local ) {
					add_post_meta( $id, $key, (string) $local );
				}
			}
		}
	}

	/**
	 * This site's ID of a post a field names, in use or in the trash.
	 *
	 * @param string $uuid UUID.
	 */
	private function named_post( string $uuid ): ?int {
		$id = $this->site->references()->local_post( $uuid );
		if ( null !== $id ) {
			return $id;
		}
		$key = $this->site->references()->key_of( $uuid );
		return null !== $key && get_post( (int) $key ) instanceof \WP_Post ? (int) $key : null;
	}

	/**
	 * Why a post stays as it is on each site, by the module that adds fields to its type.
	 *
	 * @param string $local_key Post ID.
	 */
	public function item_requirement( string $local_key ): ?string {
		$post   = $this->load( $local_key );
		$fields = null === $post ? null : $this->site->post_fields( $post->post_type );
		return null === $post || null === $fields ? null : $fields->requirement( $post );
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

		$content = EditorText::columns( $payload['content'] ?? '', $this->site->blocks(), $unresolved, $existing );
		$id      = $this->save_post(
			array(
				'post_type'             => $post_type,
				'post_status'           => (string) ( $payload['status'] ?? 'draft' ),
				'post_title'            => (string) ( $payload['title'] ?? '' ),
				'post_content'          => $content['post_content'],
				'post_content_filtered' => $content['post_content_filtered'],
				'post_excerpt'          => (string) ( $payload['excerpt'] ?? '' ),
				'post_name'             => (string) ( $payload['slug'] ?? '' ),
				'post_parent'           => $this->site->import_post_over( null === $existing ? 0 : (int) $existing->post_parent, $payload['parent'] ?? null, 'parent', $unresolved ),
				'menu_order'            => (int) ( $payload['menu_order'] ?? 0 ),
				'comment_status'        => (string) ( $payload['comment_status'] ?? 'closed' ),
				'ping_status'           => (string) ( $payload['ping_status'] ?? 'closed' ),
				'post_password'         => (string) ( $payload['password'] ?? '' ),
				'post_date'             => (string) ( $payload['date'] ?? '' ),
				'post_date_gmt'         => (string) ( $payload['date_gmt'] ?? '' ),
			),
			$existing,
			$operation_id,
			$content['editor_meta']
		);

		if ( null !== $languages ) {
			// A new post has Polylang's default language now: its own comes before its terms.
			$languages->write_post_language( $id, $payload );
		}

		$thumbnail = $this->site->import_post_over( (int) get_post_meta( $id, '_thumbnail_id', true ), $payload['featured_media'] ?? null, 'featured_media', $unresolved );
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
		$fields = OlderForm::is_on() ? null : $this->site->post_fields( $post_type );
		if ( null !== $fields ) {
			// The plugin's own filters would store another value than the one reviewed, such as 1 for "yes".
			Unfiltered::post_meta(
				$this->added_meta_keys( $post_type ),
				$post_type,
				function () use ( $id, $fields, $payload, $unresolved ): void {
					$this->write_added( $id, $fields, $payload, $unresolved );
				}
			);
			$fields->written( $id );
		}

		return $id;
	}
}
