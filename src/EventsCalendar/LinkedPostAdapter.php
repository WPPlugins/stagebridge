<?php
/**
 * Base of venues and organizers.
 *
 * @package StageBridge
 */

namespace StageBridge\EventsCalendar;

use StageBridge\WordPress\Adapters\PluginPostRecords;
use StageBridge\WordPress\EditorText;
use StageBridge\WordPress\Unfiltered;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * A venue or an organizer is a post of a type that is not public in the free plugin: a name, a description, an
 * image and a few details in post meta. Events name them by number (EventFields).
 *
 * Read in The Events Calendar 6.18.7: src/Tribe/Venue.php and src/Tribe/Organizer.php.
 */
abstract class LinkedPostAdapter extends PluginPostRecords {

	/**
	 * Post meta keys by payload field.
	 *
	 * @return array<string, list<string>>
	 */
	abstract public static function keys(): array;

	/**
	 * Main files.
	 *
	 * @return non-empty-list<string>
	 */
	protected static function plugin_files(): array {
		return array( 'the-events-calendar/the-events-calendar.php' );
	}

	/**
	 * Name.
	 */
	protected function plugin_name(): string {
		return 'The Events Calendar';
	}

	/**
	 * Meta keys read() reads.
	 *
	 * @param string $post_type Post type.
	 * @return string[]
	 */
	protected function discovery_meta_keys( string $post_type ): array {
		unset( $post_type );
		return $this->discovery_weight_keys();
	}

	/**
	 * Meta keys read() reads.
	 *
	 * @return string[]
	 */
	protected function discovery_weight_keys(): array {
		return array_merge( array( '_thumbnail_id' ), EditorText::META_KEYS, ...array_values( static::keys() ) );
	}

	/**
	 * A venue's or an organizer's picture is a link (HoldsLinks).
	 *
	 * @return array<string, string>
	 */
	protected function link_fields(): array {
		return array( 'featured_media' => '_thumbnail_id' );
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Post $post, array $pending ): array {
		$payload = array(
			'content'        => EditorText::read( $post, $this->site->blocks(), $pending ),
			'excerpt'        => $post->post_excerpt,
			'featured_media' => $this->site->post_ref( (int) get_post_meta( $post->ID, '_thumbnail_id', true ), $pending, 'featured_media' ),
			'status'         => $post->post_status,
			'title'          => $post->post_title,
		);
		foreach ( static::keys() as $field => $keys ) {
			$payload[ $field ] = $this->read_meta( $post->ID, $keys );
		}
		return $payload;
	}

	/**
	 * Write a venue or an organizer.
	 *
	 * @param \WP_Post|null        $existing     Post to replace.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Collects references not here yet.
	 * @param string               $operation_id Operation ID.
	 */
	protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int {
		$content   = EditorText::columns( $payload['content'] ?? '', $this->site->blocks(), $unresolved, $existing );
		$id        = $this->save_record(
			array(
				'post_content'          => $content['post_content'],
				'post_content_filtered' => $content['post_content_filtered'],
				'post_excerpt'          => (string) ( $payload['excerpt'] ?? '' ),
				'post_status'           => (string) ( $payload['status'] ?? 'draft' ),
				'post_title'            => (string) ( $payload['title'] ?? '' ),
			),
			$existing,
			$operation_id,
			$content['editor_meta']
		);
		$thumbnail = $this->site->import_post_over( (int) get_post_meta( $id, '_thumbnail_id', true ), $payload['featured_media'] ?? null, 'featured_media', $unresolved );
		if ( $thumbnail > 0 ) {
			update_post_meta( $id, '_thumbnail_id', $thumbnail );
		} else {
			delete_post_meta( $id, '_thumbnail_id' );
		}
		Unfiltered::post_meta(
			array_merge( array(), ...array_values( static::keys() ) ),
			$this->post_type(),
			function () use ( $id, $payload ): void {
				foreach ( static::keys() as $field => $keys ) {
					$this->write_meta( $id, $payload[ $field ] ?? array(), $keys );
				}
			}
		);
		return $id;
	}

	/**
	 * Move a venue or an organizer to the trash. The Events Calendar would take it off every event at once, also
	 * off events this push or pull does not touch, and Undo could not give it back to those.
	 *
	 * @param \WP_Post $post Post.
	 */
	protected function deactivate( \WP_Post $post ): void {
		Runtime::without_cleanup(
			function () use ( $post ): void {
				parent::deactivate( $post );
			}
		);
	}

	/**
	 * No warnings.
	 *
	 * @param string $local_key Post ID.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		unset( $local_key );
		return array();
	}

	/**
	 * The Events Calendar reads venues and organizers from the posts: nothing to rebuild.
	 *
	 * @param string[] $local_keys Post IDs written or removed.
	 */
	public function regenerate( array $local_keys ): void {
	}

	/**
	 * Field labels.
	 *
	 * @return array<string, string>
	 */
	public function field_labels(): array {
		return array(
			'title'          => __( 'Name', 'stagebridge' ),
			'content'        => __( 'Description', 'stagebridge' ),
			'excerpt'        => __( 'Excerpt', 'stagebridge' ),
			'featured_media' => __( 'Image', 'stagebridge' ),
			'status'         => __( 'Status', 'stagebridge' ),
		);
	}

	/**
	 * An event names its venue and organizers by their numbers, also while The Events Calendar is off.
	 */
	public function pairs_while_off(): bool {
		return true;
	}

	/**
	 * The featured picture is in the payload.
	 *
	 * @return string[]
	 */
	protected function written_fields(): array {
		return array( '_thumbnail_id' );
	}
}
