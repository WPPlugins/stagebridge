<?php
/**
 * How the post adapters know their own unfinished write of a post.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\ChangedWhileStopped;
use StageBridge\Kernel\Contracts\KeepsRemoved;
use StageBridge\Staging\ChangeSignal;
use StageBridge\WordPress\EditorText;
use StageBridge\WordPress\RemovedPosts;

defined( 'ABSPATH' ) || exit;

/**
 * For PostRecords (Kernel\Contracts\FinishesOwnWrite). A post is written as one row, then its terms and its
 * metadata one by one. A write that stopped part way is known by all of these together:
 *
 * - the row holds what the write gives it and the modified time the write chose beforehand (or the row was
 *   not written yet and is as it was). Every save of the post by a person moves that time;
 * - every other field holds its old value, its new value, or a state between the two that only a write in
 *   progress leaves, such as the old categories with some of the new ones added;
 * - nobody who may edit the site changed anything on it since the write began (ChangeSignal). That also
 *   covers a save that leaves the row alone, such as a featured image put back as it was.
 *
 * An adapter names the fields its row holds in row_fields(). One that names none never claims a write.
 */
trait OwnPostWrites {

	/**
	 * Mark of the write the next apply() makes, empty for none.
	 *
	 * @var array<string, string>
	 */
	private $own_mark = array();

	/**
	 * Last change of the row the next save makes, null for none.
	 *
	 * @var (callable(array<string, mixed>): array<string, mixed>)|null
	 */
	private $row_change;

	/**
	 * The site's change value as first read in this request, null until then. An older value only means more doubt.
	 *
	 * @var string|null
	 */
	private $own_seen;

	/**
	 * Payload fields that live in the post's row, which one query writes.
	 *
	 * @return list<string>
	 */
	protected function row_fields(): array {
		return array();
	}

	/**
	 * What tells this write again later: its operation, the modified time it gives the row, the row's modified
	 * time and status before it, and the site's change value. For a new post there is only that value.
	 *
	 * @param string $local_key    Post ID, '' for a new post.
	 * @param string $operation_id Operation ID.
	 * @return array<string, string>
	 */
	public function write_mark( string $local_key, string $operation_id ): array {
		if ( array() === $this->row_fields() || '' === $operation_id ) {
			return array();
		}
		$post = '' === $local_key ? null : $this->post( $local_key );
		if ( null === $post && '' !== $local_key ) {
			return array();
		}
		if ( null === $this->own_seen ) {
			$this->own_seen = ChangeSignal::stored();
		}
		if ( null === $this->own_seen ) {
			return array();
		}
		if ( null === $post ) {
			return array(
				'operation' => $operation_id,
				'seen'      => $this->own_seen,
			);
		}
		return array(
			'operation' => $operation_id,
			'modified'  => gmdate( 'Y-m-d H:i:s' ),
			'was'       => $post->post_modified_gmt,
			'status'    => $post->post_status,
			'seen'      => $this->own_seen,
		);
	}

	/**
	 * An address cut to a length the way WordPress cuts it. WordPress 7.2 gave the function a public name and writes
	 * a notice for the old one, which is all that older versions have.
	 *
	 * @param string $slug   Address.
	 * @param int    $length Most bytes to keep.
	 */
	private static function shortened( string $slug, int $length ): string {
		return function_exists( 'wp_truncate_slug' ) ? (string) wp_truncate_slug( $slug, $length ) : (string) _truncate_post_slug( $slug, $length );
	}

	/**
	 * Give a post back the address it had when a removal died on its way to the trash. WordPress changes the address
	 * to "address__trashed" in a query of its own, before the one that moves the post, so a published page was left
	 * under that address. Only for a post StageBridge was removing, that is in use, under exactly the address WordPress
	 * makes of the one it noted. Its other notes for the trash go too: the next try writes them again.
	 *
	 * @param string $local_key Post ID.
	 */
	public function mend_removal( string $local_key ): void {
		global $wpdb;
		$post = $this->post( $local_key );
		if ( null === $post || 'trash' === $post->post_status || ! RemovedPosts::by_stagebridge( (int) $post->ID ) ) {
			return;
		}
		$id    = (int) $post->ID;
		$slugs = array_map( 'strval', (array) get_post_meta( $id, '_wp_desired_post_slug', false ) );
		$slug  = (string) end( $slugs );
		if ( array() !== $slugs && self::shortened( $slug, 191 ) . '__trashed' === $post->post_name ) {
			if ( '' !== $slug && wp_unique_post_slug( $slug, $id, $post->post_status, $post->post_type, (int) $post->post_parent ) !== $slug ) {
				// Something else has the address now. The post stays as it is, and the review asks.
				return;
			}
			$wpdb->update( $wpdb->posts, array( 'post_name' => $slug ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- As WordPress changed it, without the hooks of a save by a person.
		}
		foreach ( array( '_wp_desired_post_slug', '_wp_trash_meta_status', '_wp_trash_meta_time' ) as $note ) {
			delete_post_meta( $id, $note );
		}
		clean_post_cache( $id );
	}

	/**
	 * The next apply() is the write of this mark.
	 *
	 * @param array<string, string> $mark Mark.
	 */
	public function writes_as( array $mark ): void {
		$this->own_mark = $mark;
	}

	/**
	 * Whether the post is as a write of this mark that stopped part way leaves it, and nobody changed it since.
	 *
	 * @param string                $local_key Post ID.
	 * @param array<string, mixed>  $before    Payload before the write.
	 * @param array<string, mixed>  $target    Payload written.
	 * @param array<string, string> $mark      Mark.
	 */
	public function left_by_own_write( string $local_key, array $before, array $target, array $mark ): bool {
		$fields = $this->row_fields();
		if ( array() === $fields || '' === (string) ( $mark['operation'] ?? '' ) || ! isset( $mark['modified'], $mark['was'], $mark['seen'] ) || ChangeSignal::stored() !== $mark['seen'] ) {
			return false;
		}
		// The request that died may have left older values in a persistent object cache.
		clean_post_cache( (int) $local_key );
		$post = $this->load( $local_key );
		if ( null === $post ) {
			return 'trash' === ( $mark['status'] ?? '' ) && $this->still_trashed( $local_key, $before, $mark );
		}
		unset( $before[ self::REMOVED_FIELD ], $before[ KeepsRemoved::LOCAL_FIELD ] );
		$now = $this->payload( $post );
		if ( get_post_meta( $post->ID, self::APPLIED_META, true ) === $mark['operation'] ) {
			// The write came to its end: anything else than its result was changed after it.
			return $this->same_fields( array_keys( $now + $target ), $now, $target );
		}
		if ( in_array( 'content', $fields, true ) ) {
			// Beside the row it holds what a Markdown editor keeps in the post's meta, written before the row.
			if ( ! EditorText::meta_on_its_way( $now['content'] ?? null, $before['content'] ?? null, $target['content'] ?? null ) ) {
				return false;
			}
			$now['content']    = EditorText::row_of( $now['content'] ?? null );
			$before['content'] = EditorText::row_of( $before['content'] ?? null );
			$target['content'] = EditorText::row_of( $target['content'] ?? null );
		}
		$written = $this->row_as( $fields, $now, $target ) && in_array( $post->post_modified_gmt, array( $mark['modified'], $mark['was'] ), true );
		$waiting = $this->same_fields( $fields, $now, $before ) && $post->post_modified_gmt === $mark['was'];
		if ( ! $written && ! $waiting ) {
			return false;
		}
		foreach ( array_diff( array_keys( $now + $before + $target ), $fields ) as $field ) {
			if ( ! $this->between( (string) $field, $post, $now, $before, $target ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a post in the trash is as a write that would bring it back leaves it before it saved the row: as it
	 * was, but for the slug WordPress keeps to give back, which it takes off first.
	 *
	 * @param string                $local_key Post ID.
	 * @param array<string, mixed>  $before    Payload before the write, with its trash details.
	 * @param array<string, string> $mark      Mark.
	 */
	private function still_trashed( string $local_key, array $before, array $mark ): bool {
		$post = $this->post( $local_key );
		$now  = $this->export_removed( $local_key );
		if ( null === $post || null === $now || $post->post_modified_gmt !== $mark['was'] ) {
			return false;
		}
		unset( $now[ KeepsRemoved::LOCAL_FIELD ], $before[ KeepsRemoved::LOCAL_FIELD ] );
		if ( ! isset( $now[ self::REMOVED_FIELD ]['_wp_desired_post_slug'] ) && is_array( $before[ self::REMOVED_FIELD ] ?? null ) ) {
			unset( $before[ self::REMOVED_FIELD ]['_wp_desired_post_slug'] );
		}
		return $this->same_fields( array_keys( $now + $before ), $now, $before );
	}

	/**
	 * Whether some fields read the same in two payloads.
	 *
	 * @param array<int|string>    $fields Fields.
	 * @param array<string, mixed> $a      Payload.
	 * @param array<string, mixed> $b      Payload.
	 */
	private function same_fields( array $fields, array $a, array $b ): bool {
		foreach ( $fields as $field ) {
			if ( array_key_exists( $field, $a ) !== array_key_exists( $field, $b ) || ( $a[ $field ] ?? null ) !== ( $b[ $field ] ?? null ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the row holds what the write gives it. A parent not on this site yet is written as none, and is
	 * recorded as waiting only at the end of the write.
	 *
	 * @param string[]             $fields Fields of the row.
	 * @param array<string, mixed> $now    Payload now.
	 * @param array<string, mixed> $target Payload written.
	 */
	private function row_as( array $fields, array $now, array $target ): bool {
		if ( array_key_exists( 'parent', $now ) && in_array( 'parent', $fields, true ) && $this->not_here( $target['parent'] ?? null ) ) {
			unset( $now['parent'], $target['parent'] );
		}
		return $this->same_fields( $fields, $now, $target );
	}

	/**
	 * Whether a field outside the row holds its old value, its new one, or a state only a write in progress leaves.
	 *
	 * @param string               $field  Payload field.
	 * @param \WP_Post             $post   Post.
	 * @param array<string, mixed> $now    Payload now.
	 * @param array<string, mixed> $before Payload before the write.
	 * @param array<string, mixed> $target Payload written.
	 */
	protected function between( string $field, \WP_Post $post, array $now, array $before, array $target ): bool {
		if ( $this->same_fields( array( $field ), $now, $before ) || $this->same_fields( array( $field ), $now, $target ) ) {
			return true;
		}
		$value = $now[ $field ] ?? null;
		$old   = $before[ $field ] ?? null;
		$new   = $target[ $field ] ?? null;
		if ( 'terms' === $field ) {
			return is_array( $value ) && $this->terms_between( $post, $value, is_array( $old ) ? $old : array(), is_array( $new ) ? $new : array() );
		}
		if ( 'meta' === $field ) {
			return is_array( $value ) && self::meta_between( $value, is_array( $old ) ? $old : array(), is_array( $new ) ? $new : array() );
		}
		// A reference to something not on this site yet is written as none, and is recorded as waiting only at the end.
		return null === $value && $this->not_here( $new );
	}

	/**
	 * Whether a value is the UUID of something this site does not have.
	 *
	 * @param mixed $uuid Value of a payload field.
	 */
	private function not_here( $uuid ): bool {
		return is_string( $uuid ) && '' !== $uuid && null === $this->site->references()->local_post( $uuid ) && null === $this->site->references()->local_term( $uuid );
	}

	/**
	 * Whether the terms of each taxonomy are on their way from the old ones to the new ones. WordPress adds the
	 * new ones first and then takes the others off, and saving the row first files the post under the default
	 * category (or the taxonomy's own default term), so it passes through that one.
	 *
	 * @param \WP_Post             $post   Post.
	 * @param array<string, mixed> $now    Term UUIDs by taxonomy now.
	 * @param array<string, mixed> $before Before the write.
	 * @param array<string, mixed> $target Written.
	 */
	private function terms_between( \WP_Post $post, array $now, array $before, array $target ): bool {
		foreach ( array_keys( $now + $before + $target ) as $taxonomy ) {
			$taxonomy = (string) $taxonomy;
			$has      = (array) ( $now[ $taxonomy ] ?? array() );
			$old      = (array) ( $before[ $taxonomy ] ?? array() );
			$new      = array();
			foreach ( (array) ( $target[ $taxonomy ] ?? array() ) as $uuid ) {
				if ( ! $this->not_here( $uuid ) ) {
					$new[] = $uuid;
				}
			}
			$default = (int) get_option( 'category' === $taxonomy ? 'default_category' : 'default_term_' . $taxonomy );
			$passing = $default > 0 ? $this->site->references()->term_uuid( $default ) : null;
			$passing = null === $passing ? array() : array( $passing );
			$steps   = array( array( $old, $new ), array( $old, $passing ), array( $passing, $new ) );
			$found   = false;
			foreach ( $steps as list( $from, $to ) ) {
				// All of the old ones with some of the new, or all of the new ones with some of the old.
				$inside = array() === array_diff( $has, $from, $to );
				$found  = $found || ( $inside && ( array() === array_diff( $from, $has ) || array() === array_diff( $to, $has ) ) );
			}
			if ( ! $found && ! $this->same_fields( array( $taxonomy ), $now, $before ) && ! $this->same_fields( array( $taxonomy ), $now, $target ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether each metadata key holds its old values or the first of its new ones: write_meta() takes all the old
	 * values off at once and adds the new ones one by one.
	 *
	 * @param array<string, mixed> $now    Values by key now.
	 * @param array<string, mixed> $before Before the write.
	 * @param array<string, mixed> $target Written.
	 */
	private static function meta_between( array $now, array $before, array $target ): bool {
		foreach ( array_keys( $now + $before + $target ) as $key ) {
			$has = array_values( (array) ( $now[ $key ] ?? array() ) );
			if ( array_values( (array) ( $before[ $key ] ?? array() ) ) !== $has && array_slice( array_values( (array) ( $target[ $key ] ?? array() ) ), 0, count( $has ) ) !== $has ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Run a write of a post that gives its row the modified time of its mark, so an unfinished one is known by it.
	 *
	 * @template T
	 * @param \WP_Post|null         $existing Post written over, null for a new one.
	 * @param array<string, string> $mark     Mark, empty for none.
	 * @param callable(): T         $write    Write.
	 * @return T
	 */
	private function as_marked( ?\WP_Post $existing, array $mark, callable $write ) {
		$modified = (string) ( $mark['modified'] ?? '' );
		if ( null !== $existing && '' !== $modified ) {
			$this->row_change = static function ( array $data ) use ( $modified ): array {
				$data['post_modified']     = get_date_from_gmt( $modified );
				$data['post_modified_gmt'] = $modified;
				return $data;
			};
		}
		try {
			return $write();
		} finally {
			$this->row_change = null;
		}
	}

	/**
	 * The change of the row the next save makes, used once.
	 *
	 * @param \WP_Post|null $existing     Post written over, null for a new one.
	 * @param string        $operation_id Operation ID, '' for none.
	 * @return (callable(array<string, mixed>): array<string, mixed>)|null
	 */
	private function take_row_change( ?\WP_Post $existing, string $operation_id ): ?callable {
		$change           = $this->row_change;
		$this->row_change = null;
		if ( null !== $existing || '' === $operation_id ) {
			return $change;
		}
		// WordPress saves a new row before anything that tells whose it is. Until then the row says so itself.
		return static function ( array $data ) use ( $operation_id ): array {
			$data['guid'] = self::UNMARKED . $operation_id;
			return $data;
		};
	}

	/**
	 * Watch for the mark of a new post, and then let the row hold its address as WordPress gives it.
	 *
	 * @template T
	 * @param string        $operation_id Operation ID, '' for none.
	 * @param callable(): T $save         Saves a new post.
	 * @return T
	 */
	private function until_marked( string $operation_id, callable $save ) {
		$marked = function ( $meta_id, $id, $key ) use ( $operation_id ): void {
			if ( self::OPERATION_META === $key && get_post_field( 'guid', (int) $id, 'raw' ) === self::UNMARKED . $operation_id ) {
				$this->clear_guid( (int) $id );
			}
		};
		if ( '' !== $operation_id ) {
			add_action( 'added_post_meta', $marked, 0, 3 );
		}
		try {
			return $save();
		} finally {
			remove_action( 'added_post_meta', $marked, 0 );
		}
	}

	/**
	 * Take the operation off a new row. WordPress fills in the address of a new post that has none.
	 *
	 * @param int    $id   Post ID.
	 * @param string $guid Address, '' for WordPress to fill in.
	 */
	private function clear_guid( int $id, string $guid = '' ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'guid' => $guid ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- wp_insert_post() never changes the guid of a post that has one.
		clean_post_cache( $id );
	}

	/**
	 * The post an attempt of this operation inserted before its request died, too early for its mark. It gets the
	 * mark now, so everything that looks for it later finds it.
	 *
	 * @param string               $operation_id Operation ID.
	 * @param string[]             $types        Registered post types.
	 * @param string[]             $stati        Registered post statuses.
	 * @param array<string, mixed> $payload      Payload it was made from, empty to look at every post: a person may have changed its date.
	 * @throws \RuntimeException When the database does not answer.
	 */
	private function unmarked( string $operation_id, array $types, array $stati, array $payload ): ?\WP_Post {
		global $wpdb;
		$sql    = 'SELECT ID FROM %i WHERE guid = %s';
		$values = array( $wpdb->posts, self::UNMARKED . $operation_id );
		if ( is_string( $payload['date'] ?? null ) && '' !== $payload['date'] ) {
			// These three are an index of the table.
			$sql   .= ' AND post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_status IN (' . implode( ', ', array_fill( 0, count( $stati ), '%s' ) ) . ') AND post_date = %s';
			$values = array_merge( $values, $types, $stati, array( $payload['date'] ) );
		} elseif ( array() !== $payload ) {
			// A menu link has no date of its own.
			$sql     .= ' AND post_type = %s';
			$values[] = 'nav_menu_item';
		}
		$id = $wpdb->get_var( $wpdb->prepare( $sql . ' ORDER BY ID DESC LIMIT 1', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Read as stored, past every post query filter. Only placeholders are generated.
		self::throw_on_lookup_error( $operation_id );
		$post = null === $id ? null : $this->post( (string) $id );
		if ( null === $post || ! $this->handles_post_type( $post->post_type ) ) {
			return null;
		}
		update_post_meta( $post->ID, self::OPERATION_META, $operation_id );
		return $this->post( (string) $post->ID );
	}

	/**
	 * Go on with a post an earlier attempt of this operation made. Its modified time stays the one it was made with,
	 * so a save by a person is still told apart when this attempt dies as well.
	 *
	 * @param \WP_Post              $post    Post.
	 * @param array<string, mixed>  $target  Payload written.
	 * @param array<string, string> $mark    Mark of the create, empty for none.
	 * @throws ChangedWhileStopped When a person may have changed it since.
	 */
	private function go_on_with( \WP_Post $post, array $target, array $mark ): void {
		if ( ! $this->still_ours( $post, $target, $mark ) ) {
			throw ChangedWhileStopped::now();
		}
		if ( '' === $post->guid || 0 === strpos( $post->guid, self::UNMARKED ) ) {
			$this->clear_guid( $post->ID, (string) get_permalink( $post->ID ) );
		}
		$modified         = $post->post_modified;
		$modified_gmt     = $post->post_modified_gmt;
		$this->row_change = static function ( array $data ) use ( $modified, $modified_gmt ): array {
			$data['post_modified']     = $modified;
			$data['post_modified_gmt'] = $modified_gmt;
			return $data;
		};
	}

	/**
	 * Whether nobody changed a post since an earlier attempt of its create stopped. A new post has the same time as
	 * its date and its modified time, the date it was written with. When somebody who may edit the site changed anything since, what is saved
	 * beside the post must also be as a create in progress leaves it: not there yet, or as it is written.
	 *
	 * @param \WP_Post              $post   Post.
	 * @param array<string, mixed>  $target Payload written.
	 * @param array<string, string> $mark   Mark of the create, empty for none.
	 */
	private function still_ours( \WP_Post $post, array $target, array $mark ): bool {
		if ( $post->post_modified !== $post->post_date ) {
			return false;
		}
		$fields = $this->row_fields();
		if ( array() !== $fields && ! in_array( 'date', $fields, true ) ) {
			// A menu link: WordPress gives it a new date with every save, so its times say nothing. Its row was written
			// whole, and every other field is empty until it is written.
			$now = $this->payload( $post );
			return $this->row_as( $fields, $now, $target ) && $this->filling( array_diff( array_map( 'strval', array_keys( $now ) ), $fields ), $post, $now, $target );
		}
		$date = $target['date'] ?? null;
		if ( is_string( $date ) && 0 !== (int) $date && $post->post_date !== $date ) {
			// WordPress gives a draft without a date of its own a new one with every save, so its two times always agree.
			// The date it was made with is gone then. A person's copy of the post has its own date too.
			return false;
		}
		if ( isset( $mark['seen'] ) && ChangeSignal::stored() === $mark['seen'] ) {
			return true;
		}
		return ! isset( $mark['seen'] ) || $this->filling( array( 'featured_media', 'alt', 'terms', 'meta' ), $post, $this->payload( $post ), $target );
	}

	/**
	 * Whether some fields of a new post are still empty, or hold what the write gives them.
	 *
	 * @param string[]             $fields Fields outside the row.
	 * @param \WP_Post             $post   Post.
	 * @param array<string, mixed> $now    Payload now.
	 * @param array<string, mixed> $target Payload written.
	 */
	private function filling( array $fields, \WP_Post $post, array $now, array $target ): bool {
		foreach ( $fields as $field ) {
			$value = $now[ $field ] ?? null;
			$empty = is_array( $value ) ? array() : ( is_string( $value ) ? '' : null );
			if ( null !== $value && $value !== $empty && ! $this->between( $field, $post, $now, array( $field => $empty ), $target ) ) {
				return false;
			}
		}
		return true;
	}
}
