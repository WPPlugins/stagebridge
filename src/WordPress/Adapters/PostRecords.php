<?php
/**
 * Base for resources stored as posts.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Database\Answered;
use StageBridge\Kernel\Contracts\ExportsWithFingerprint;
use StageBridge\Kernel\Contracts\KeepsRemoved;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\WordPress\EditorText;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\ManagedPosts;
use StageBridge\WordPress\PendingReferences;
use StageBridge\WordPress\Portable;
use StageBridge\WordPress\PostCaches;
use StageBridge\WordPress\RewritesPending;
use StageBridge\WordPress\StagingValues;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Discovery, fingerprints, idempotent apply and removal for post backed resources.
 *
 * Subclasses decide which posts they manage, how a post reads as a portable
 * payload and how a payload is written. The local key is the post ID.
 */
abstract class PostRecords implements ResourceAdapter, \StageBridge\Kernel\Contracts\HoldsVisitorComments, \StageBridge\Kernel\Contracts\KeyedByRowId, \StageBridge\Kernel\Contracts\KeepsPostsPerSite, RewritesPending, ExportsWithFingerprint, \StageBridge\Kernel\Contracts\FindsOwnCreation, \StageBridge\Kernel\Contracts\ProvesCreation, \StageBridge\Kernel\Contracts\PagesDiscovery, \StageBridge\Kernel\Contracts\WeighsDiscoveryKeys, \StageBridge\Kernel\Contracts\KeepsRemoved, \StageBridge\Kernel\Contracts\ComparesRemoved, \StageBridge\Kernel\Contracts\HoldsLinks {

	/**
	 * Columns WordPress resets on an update that does not name them.
	 */
	private const COLUMNS = array( 'post_content', 'post_content_filtered', 'post_excerpt', 'post_date', 'post_date_gmt', 'comment_status', 'ping_status', 'post_password', 'to_ping', 'pinged', 'post_parent', 'menu_order', 'post_mime_type' );

	/**
	 * Posts loaded per page during discovery.
	 */
	protected const PAGE_SIZE = 100;

	/**
	 * Operation that created the post, so a retried create finds it.
	 */
	public const OPERATION_META = '_stagebridge_op';

	/**
	 * Last operation that finished writing the post.
	 */
	public const APPLIED_META = '_stagebridge_applied_op';

	/**
	 * Set on a post StageBridge moved to the trash to undo its own creation: what the trashed post held then
	 * (undone_mark()). Unchanged since, nobody deleted it here by hand (KeepsRemoved::undone(), O20-2).
	 */
	public const UNDONE_META = '_stagebridge_undone';

	/**
	 * Field of export_removed() holding the meta that keeps a post in the trash as it is.
	 */
	public const REMOVED_FIELD = 'removed';

	/**
	 * Meta WordPress keeps on a trashed post (how it was before the trash, and when it went there), with
	 * StageBridge's own Undo marker. A write that brings the post back clears what untrashing clears.
	 */
	private const REMOVED_META = array( '_wp_trash_meta_status', '_wp_trash_meta_time', self::COMMENTS_META, '_wp_desired_post_slug', '_wp_old_slug', self::UNDONE_META );

	/**
	 * Of REMOVED_META, WordPress's record of the statuses a trashed post's comments had, by comment ID.
	 */
	private const COMMENTS_META = '_wp_trash_meta_comments_status';

	/**
	 * Of KeepsRemoved::LOCAL_FIELD, the statuses that record holds of comments added while a pull had brought the
	 * post back, which Undo recorded when it trashed the post again (COMMENTS_SINCE_META) and no fingerprint
	 * compares (Daniel, 2026-12-08).
	 */
	private const COMMENTS_SINCE = 'comments_since';

	/**
	 * Set on a post restore_removed() put back in the trash: the IDs of the comments whose statuses it added to the
	 * record (COMMENTS_SINCE), with the trash time it wrote back, so they are kept aside in that trash only.
	 */
	private const COMMENTS_SINCE_META = '_stagebridge_comments_since';

	/**
	 * What WordPress clears when it untrashes a post, with StageBridge's Undo marker and the comments Undo kept aside.
	 */
	private const UNTRASH_META = array( '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug', self::UNDONE_META, self::COMMENTS_SINCE_META, \StageBridge\WordPress\RemovedPosts::META );

	/**
	 * The site.
	 *
	 * @var LocalSite
	 */
	protected $site;

	/**
	 * Bytes of all meta of the posts the planner last weighed, per meta table, until their page is read.
	 *
	 * @var array<string, array<int, int>>
	 */
	private $whole_weights = array();

	/**
	 * IDs of the discovery page, only while discover_ids() reads the payload of one of its posts: terms are
	 * then read for the posts of the page that have none kept yet, with one query (terms_of()).
	 *
	 * @var int[]
	 */
	private $page = array();

	/**
	 * Constructor.
	 *
	 * @param LocalSite $site The site.
	 */
	public function __construct( LocalSite $site ) {
		$this->site = $site;
		$site->pending()->register( PendingReferences::KIND_POST, $this );
	}

	/**
	 * Whether this adapter manages the post in its current state.
	 *
	 * @param \WP_Post $post Post.
	 */
	abstract protected function owns( \WP_Post $post ): bool;

	/**
	 * Whether posts of this type belong to this adapter in some state, trashed included.
	 *
	 * @param string $post_type Post type.
	 */
	abstract protected function handles_post_type( string $post_type ): bool;

	/**
	 * Statuses a payload may set.
	 *
	 * @return string[]
	 */
	abstract protected function writable_statuses(): array;

	/**
	 * Post IDs to discover, in dependency order.
	 *
	 * @return list<int>
	 */
	abstract protected function discovery_ids(): array;

	/**
	 * Portable payload of a post, before URL tokens.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param array<string, list<string>> $pending Waiting references of the post.
	 * @return array<string, mixed>
	 */
	abstract protected function read( \WP_Post $post, array $pending ): array;

	/**
	 * Write a payload, already holding this site's URLs, and return the post ID.
	 *
	 * @param \WP_Post|null        $existing     Post to replace, or null to create.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Collects references whose target is not here yet.
	 * @param string               $operation_id Operation ID, recorded on created posts.
	 */
	abstract protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int;

	/**
	 * Move a post out of active use: to the trash, as WordPress's own trash moves it, but for the dates of a draft
	 * or pending post whose date floats.
	 *
	 * WordPress gives a draft or pending post without a GMT date (its date floats) the trash time as its date.
	 * StageBridge's trash keeps both dates of such a post, so the post in the trash holds what it held in use
	 * (removed_fingerprint()), and a restore in WordPress brings it back as it was. Any other post goes to the
	 * trash as in WordPress: one stored without a GMT date (imported content) gets it there, so a restore and
	 * Publish keep its date.
	 *
	 * @param \WP_Post $post Post.
	 * @throws \RuntimeException When WordPress refuses.
	 */
	protected function deactivate( \WP_Post $post ): void {
		$id   = (int) $post->ID;
		$keep = null;
		if ( in_array( $post->post_status, array( 'draft', 'pending' ), true ) && '0000-00-00 00:00:00' === $post->post_date_gmt ) {
			$dates = array(
				'post_date'     => $post->post_date,
				'post_date_gmt' => $post->post_date_gmt,
			);
			$keep  = static function ( $data, $postarr ) use ( $id, $dates ) {
				return is_array( $data ) && is_array( $postarr ) && (int) ( $postarr['ID'] ?? 0 ) === $id ? array_merge( $data, $dates ) : $data;
			};
			add_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX, 2 );
		}
		// Before too: a request that dies right after the trash leaves no post there that the clean up deletes.
		\StageBridge\WordPress\RemovedPosts::expect( $id );
		try {
			$trashed = EditorText::keep(
				$post,
				static function () use ( $post, $id ) {
					return defined( 'EMPTY_TRASH_DAYS' ) && ! EMPTY_TRASH_DAYS ? self::trash_kept( $post ) : wp_trash_post( $id );
				}
			);
		} finally {
			if ( null !== $keep ) {
				remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
			}
		}
		if ( ! $trashed instanceof \WP_Post ) {
			delete_post_meta( $id, \StageBridge\WordPress\RemovedPosts::META );
			throw new \RuntimeException( 'WordPress did not move the post to the trash.' );
		}
		// Again, no older than the trash time WordPress recorded (RemovedPosts::still_stagebridge_s()).
		\StageBridge\WordPress\RemovedPosts::mark( $id );
	}

	/**
	 * Move a post to the trash on a site whose trash is switched off (EMPTY_TRASH_DAYS of 0).
	 *
	 * There wp_trash_post() deletes the post for good with its comments and revisions,
	 * which the recovery copy does not hold, so Undo could not bring them back. The post
	 * goes to the trash the way wp_trash_post() does it with the trash on, hooks and
	 * comments included, and Undo restores it whole. WordPress's daily clean up empties
	 * that trash, as it does for media StageBridge removes (AttachmentAdapter::deactivate()).
	 *
	 * @param \WP_Post $post Post.
	 * @return \WP_Post|false|null The post, or what the pre_trash_post filter returned.
	 */
	private static function trash_kept( \WP_Post $post ) {
		$id       = (int) $post->ID;
		$previous = $post->post_status;
		if ( 'trash' === $previous ) {
			return false;
		}
		$check = apply_filters( 'pre_trash_post', null, $post, $previous ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook, fired as wp_trash_post() fires it.
		if ( null !== $check ) {
			return $check;
		}
		do_action( 'wp_trash_post', $id, $previous ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook.
		add_post_meta( $id, '_wp_trash_meta_status', $previous );
		add_post_meta( $id, '_wp_trash_meta_time', time() );
		$updated = wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'trash',
			)
		);
		if ( ! $updated ) {
			delete_post_meta( $id, '_wp_trash_meta_status' );
			delete_post_meta( $id, '_wp_trash_meta_time' );
			return false;
		}
		wp_trash_post_comments( $id );
		do_action( 'trashed_post', $id, $previous ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook.
		return get_post( $id );
	}

	/**
	 * The local key is a post ID.
	 */
	public function id_space(): string {
		return \StageBridge\Kernel\IdSpaces::POSTS;
	}

	/**
	 * A post is a resource of one adapter of posts only.
	 */
	public function owns_rows(): bool {
		return true;
	}

	/**
	 * Posts of this kind go to the trash when they are deleted, and keep their ID there.
	 */
	public function keeps_removed(): bool {
		return true;
	}

	/**
	 * Whether the post is in the trash: deleted, but kept under its ID until a person deletes it for good.
	 *
	 * @param string $local_key Post ID.
	 */
	public function kept_removed( string $local_key ): bool {
		$post = $this->post( $local_key );
		return $this->keeps_removed() && null !== $post && 'trash' === $post->post_status && $this->handles_post_type( $post->post_type ) && ! ManagedPosts::covers( $post );
	}

	/**
	 * Payload of a post in the trash, with the trash details WordPress keeps on it (REMOVED_META), and what
	 * restore_removed() puts back but no fingerprint compares (KeepsRemoved::LOCAL_FIELD): when the post was last
	 * modified (F21-2), and the statuses its trash details record of comments Undo added while a pull had brought
	 * it back (trash_details()), only when there are any.
	 *
	 * @param string $local_key Post ID.
	 * @return array<string, mixed>|null
	 * @throws \RuntimeException When the database did not answer: a copy without the fields would take them away in Undo.
	 */
	public function export_removed( string $local_key ): ?array {
		if ( ! $this->kept_removed( $local_key ) ) {
			return null;
		}
		if ( ! PostCaches::load_meta( 'post', array( (int) $local_key ) ) ) {
			throw new \RuntimeException( 'The database did not answer a question about what is on this site.' );
		}
		$post = $this->post( $local_key );
		if ( null === $post ) {
			return null;
		}
		return $this->removed_payload( $post, self::trash_details( (int) $post->ID ) );
	}

	/**
	 * What export_removed() reads of a trashed post, from its trash details.
	 *
	 * @param \WP_Post                                                   $post    Post.
	 * @param array{0: array<string, list<mixed>>, 1: array<int, mixed>} $details What trash_details() read.
	 * @return array<string, mixed>
	 */
	private function removed_payload( \WP_Post $post, array $details ): array {
		$payload = $this->payload( $post );
		$kept    = array();
		foreach ( $details[0] as $key => $values ) {
			if ( array() !== $values ) {
				$kept[ $key ] = $values;
			}
		}
		$local = array(
			'post_modified'     => $post->post_modified,
			'post_modified_gmt' => $post->post_modified_gmt,
		);
		if ( array() !== $details[1] ) {
			$local[ self::COMMENTS_SINCE ] = $details[1];
		}
		$payload[ self::REMOVED_FIELD ]       = $kept;
		$payload[ KeepsRemoved::LOCAL_FIELD ] = $local;
		return $payload;
	}

	/**
	 * The trash details of a post, each of REMOVED_META with its values as stored, and apart from them the
	 * statuses their record holds of the comments Undo added to it (COMMENTS_SINCE_META), by comment ID, which
	 * the record then leaves out. Undo adds the comments added while a pull had brought the post back when it
	 * trashes the post again (restore_removed()), and leaving them out of what is compared keeps every
	 * fingerprint as it was before 2.1.0, when no record held one. A trash Undo did not put back keeps none aside.
	 *
	 * @param int $id Post ID.
	 * @return array{0: array<string, list<mixed>>, 1: array<int, mixed>}
	 */
	private static function trash_details( int $id ): array {
		$details = array();
		foreach ( self::REMOVED_META as $key ) {
			$values          = get_post_meta( $id, $key, false );
			$details[ $key ] = is_array( $values ) ? array_values( $values ) : array();
		}
		$record = self::comment_record( $details[ self::COMMENTS_META ] );
		$since  = null === $record || array() === $record ? array() : array_intersect_key( $record, array_flip( self::kept_aside( $id, $details['_wp_trash_meta_time'] ) ) );
		if ( null !== $record && array() !== $since ) {
			$record                         = array_diff_key( $record, $since );
			$details[ self::COMMENTS_META ] = array() === $record ? array() : array( $record );
		}
		return array( $details, $since );
	}

	/**
	 * The statuses a record of comment statuses holds, by comment ID: none for no record, null for one WordPress
	 * does not write (several values, or not a list of statuses), which is compared and put back as it is.
	 *
	 * @param array<int, mixed> $values Values of COMMENTS_META, as a list.
	 * @return array<int, mixed>|null
	 */
	private static function comment_record( array $values ): ?array {
		if ( array() === $values ) {
			return array();
		}
		return 1 === count( $values ) && is_array( $values[0] ) ? $values[0] : null;
	}

	/**
	 * IDs of the comments restore_removed() added to a trashed post's record (COMMENTS_SINCE_META), while the post
	 * is still in the trash it put back: none once a person restored it and trashed it again, which writes
	 * another trash time.
	 *
	 * @param int               $id   Post ID.
	 * @param array<int, mixed> $time Values of the post's trash time (_wp_trash_meta_time), as a list.
	 * @return list<int>
	 */
	private static function kept_aside( int $id, array $time ): array {
		$listed = get_post_meta( $id, self::COMMENTS_SINCE_META, true );
		if ( ! is_array( $listed ) || ! is_array( $listed['ids'] ?? null ) || ( $listed['time'] ?? null ) !== $time ) {
			return array();
		}
		return array_values( array_map( 'intval', $listed['ids'] ) );
	}

	/**
	 * Record which comments restore_removed() added to a trashed post's record (kept_aside()), with the trash time
	 * it wrote back.
	 *
	 * @param int   $id  Post ID.
	 * @param int[] $ids Comment IDs.
	 */
	private static function keep_aside( int $id, array $ids ): void {
		delete_post_meta( $id, self::COMMENTS_SINCE_META );
		if ( array() === $ids ) {
			return;
		}
		$time = get_post_meta( $id, '_wp_trash_meta_time', false );
		add_post_meta(
			$id,
			self::COMMENTS_SINCE_META,
			wp_slash(
				array(
					'time' => is_array( $time ) ? array_values( $time ) : array(),
					'ids'  => $ids,
				)
			)
		);
	}

	/**
	 * Fingerprint of a post in the trash as it was before WordPress trashed it: the status it had and
	 * the slug it wanted (wp_trash_post() keeps both in the trash details and adds __trashed to the
	 * slug), without the trash details. Compares with fingerprint() of the same post in use. The slug a
	 * draft or pending post without one wanted is empty. The dates of a draft or pending post whose date
	 * floats are as they were when StageBridge trashed it (deactivate()); WordPress's own trash dates it now.
	 *
	 * @param string $local_key Post ID.
	 */
	public function removed_fingerprint( string $local_key ): ?string {
		$payload = $this->removed_in_use( $local_key );
		return null === $payload ? null : Fingerprint::of( $payload );
	}

	/**
	 * Comments visitors left on this post that people see or moderate (HoldsVisitorComments).
	 *
	 * @param string $local_key Post ID.
	 * @return array{count: int, newest: int}
	 */
	public function visitor_comments( string $local_key ): array {
		global $wpdb;
		$id = (int) $local_key;
		if ( $id <= 0 || (string) $id !== $local_key ) {
			return array(
				'count'  => 0,
				'newest' => 0,
			);
		}
		// Approved ('1') or waiting for approval ('0'). Spam, trash and the comments of a trashed post are
		// nobody's visible words, and a note is an editor's, not a visitor's.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS c, COALESCE(MAX(comment_ID), 0) AS n FROM %i WHERE comment_post_ID = %d AND comment_approved IN ('0', '1') AND comment_type <> 'note'", $wpdb->comments, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read at the moment of planning and applying, never cached.
		if ( ! is_array( $row ) ) {
			Answered::check( $wpdb );
		}
		return array(
			'count'  => is_array( $row ) ? (int) $row['c'] : 0,
			'newest' => is_array( $row ) ? (int) $row['n'] : 0,
		);
	}

	/**
	 * Payload of a post in the trash as it read in use, as removed_fingerprint() reads it.
	 *
	 * @param string $local_key Post ID.
	 * @return array<string, mixed>|null
	 */
	public function removed_in_use( string $local_key ): ?array {
		$payload = $this->export_removed( $local_key );
		if ( null === $payload ) {
			return null;
		}
		$kept = is_array( $payload[ self::REMOVED_FIELD ] ?? null ) ? $payload[ self::REMOVED_FIELD ] : array();
		unset( $payload[ self::REMOVED_FIELD ], $payload[ KeepsRemoved::LOCAL_FIELD ] );
		$status = is_array( $kept['_wp_trash_meta_status'] ?? null ) ? (string) reset( $kept['_wp_trash_meta_status'] ) : '';
		if ( array_key_exists( 'status', $payload ) && '' !== $status ) {
			$payload['status'] = $status;
		}
		$slug = is_array( $kept['_wp_desired_post_slug'] ?? null ) ? (string) reset( $kept['_wp_desired_post_slug'] ) : null;
		if ( array_key_exists( 'slug', $payload ) && null !== $slug ) {
			$payload['slug'] = $slug;
		}
		return $payload;
	}

	/**
	 * Put a trashed post back as export_removed() read it: its content written with the status it had before
	 * the trash, moved to the trash again (its comments with it, as wp_trash_post() does), and its trash
	 * details and the date it was last modified as they were (F21-2). The record of comment statuses also
	 * keeps those of comments added since (comment_record_after()). Idempotent per operation ID: apply()
	 * knows its own write, a post already in the trash is not trashed again, and the trash details and the
	 * date are always written back.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string               $local_key    Post ID.
	 * @param array<string, mixed> $payload      What export_removed() read.
	 * @param string               $operation_id Operation ID.
	 * @throws \RuntimeException When the post is not one of this adapter's here.
	 */
	public function restore_removed( string $uuid, string $local_key, array $payload, string $operation_id ): void {
		$post = $this->post( $local_key );
		if ( null === $post || ! $this->handles_post_type( $post->post_type ) || ManagedPosts::covers( $post ) ) {
			throw new \RuntimeException( sprintf( 'No %1$s with local key %2$s.', $this->get_type(), $local_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$kept  = is_array( $payload[ self::REMOVED_FIELD ] ?? null ) ? $payload[ self::REMOVED_FIELD ] : array();
		$local = is_array( $payload[ KeepsRemoved::LOCAL_FIELD ] ?? null ) ? $payload[ KeepsRemoved::LOCAL_FIELD ] : array();
		unset( $payload[ self::REMOVED_FIELD ], $payload[ KeepsRemoved::LOCAL_FIELD ] );
		$before            = is_array( $kept['_wp_trash_meta_status'] ?? null ) ? (string) reset( $kept['_wp_trash_meta_status'] ) : '';
		$payload['status'] = in_array( $before, $this->writable_statuses(), true ) && 'trash' !== $before ? $before : 'draft';
		$this->apply( $uuid, $local_key, $payload, $operation_id );
		if ( 'trash' !== get_post_status( $post->ID ) ) {
			// Not trashed again by an earlier attempt that stopped before the trash details were written back.
			$this->remove( $local_key, $operation_id );
		}
		// The write and the trash dated it now. Put back before the trash details, which a retry checks: once they are back, so is the date.
		$this->restore_modified( $post->ID, $local );
		// Read before the record the trash just made is replaced: comments added since keep the statuses it holds.
		list( $kept[ self::COMMENTS_META ], $aside ) = self::comment_record_after( (int) $post->ID, $kept, $local );
		// Always written back, so a retry replaces the trash time and comment statuses of a trash it repeated.
		foreach ( self::REMOVED_META as $key ) {
			delete_post_meta( $post->ID, $key );
			foreach ( is_array( $kept[ $key ] ?? null ) ? $kept[ $key ] : array() as $value ) {
				add_post_meta( $post->ID, $key, wp_slash( $value ) );
			}
		}
		self::keep_aside( (int) $post->ID, $aside );
		clean_post_cache( $post->ID );
	}

	/**
	 * The record of comment statuses restore_removed() writes back, and which of its comments the trash details
	 * keep aside (kept_aside()). The record holds the copy's own statuses, those it compares and those it kept
	 * aside of comments the post still has, then those the trash just recorded of comments the copy does not know,
	 * added while the post was back (option (a), Daniel, 2026-12-08). A comment the copy knows keeps the copy's
	 * status. The comments kept aside are those the copy kept aside and those added: its trash details then read
	 * as the copy's (trash_details()). A record WordPress does not write goes back as the copy holds it.
	 *
	 * @param int                 $id    Post ID.
	 * @param array<mixed, mixed> $kept  The copy's trash details (REMOVED_FIELD).
	 * @param array<mixed, mixed> $local What the copy kept aside (KeepsRemoved::LOCAL_FIELD).
	 * @return array{0: list<mixed>, 1: list<int>}
	 */
	private static function comment_record_after( int $id, array $kept, array $local ): array {
		$copied = is_array( $kept[ self::COMMENTS_META ] ?? null ) ? array_values( $kept[ self::COMMENTS_META ] ) : array();
		$record = self::comment_record( $copied );
		if ( null === $record ) {
			return array( $copied, array() );
		}
		$since = is_array( $local[ self::COMMENTS_SINCE ] ?? null ) ? $local[ self::COMMENTS_SINCE ] : array();
		// What the trash recorded of every comment the post has; on a retry, what an earlier attempt wrote back.
		$now   = self::comment_record( array_values( (array) get_post_meta( $id, self::COMMENTS_META, false ) ) );
		$aside = null === $now ? $since : array_intersect_key( $since, $now ) + array_diff_key( $now, $record + $since );
		$all   = $record + $aside;
		return array( array() === $all ? array() : array( $all ), array_map( 'intval', array_keys( $aside ) ) );
	}

	/**
	 * Whether an earlier attempt of restore_removed() with this operation ID stopped part way and left the post
	 * as only it leaves it: written by this operation, holding the content of the copy, published again or
	 * trashed again. A person who changed it since, or another write, makes this false.
	 *
	 * @param string               $local_key    Post ID.
	 * @param array<string, mixed> $payload      What export_removed() read, the copy being put back.
	 * @param string               $operation_id Operation ID of the restore.
	 */
	public function resumes_restore( string $local_key, array $payload, string $operation_id ): bool {
		$post = $this->post( $local_key );
		if ( null === $post || '' === $operation_id || ! $this->handles_post_type( $post->post_type ) || ManagedPosts::covers( $post ) || get_post_meta( $post->ID, self::APPLIED_META, true ) !== $operation_id ) {
			return false;
		}
		if ( 'trash' === $post->post_status ) {
			$now = $this->export_removed( $local_key );
		} else {
			$now = null === $this->load( $local_key ) ? null : $this->payload( $post );
		}
		return null !== $now && $this->restored_content( $now ) === $this->restored_content( $payload );
	}

	/**
	 * Fingerprint of what restore_removed() writes of a payload: its content, without its status, its trash
	 * details and its translation link, which moves with the other members of its group.
	 *
	 * @param array<string, mixed> $payload Payload.
	 */
	private function restored_content( array $payload ): string {
		unset( $payload['status'], $payload[ self::REMOVED_FIELD ], $payload[ KeepsRemoved::LOCAL_FIELD ] );
		if ( $this instanceof \StageBridge\Kernel\Contracts\LinksGroupMembers && '' !== $this->group_field() ) {
			unset( $payload[ $this->group_field() ] );
		}
		return Fingerprint::of( $payload );
	}

	/**
	 * Put back when a post was last modified, as export_removed() read it. WordPress dates every update now and
	 * no API writes these columns, so the row is updated directly. A copy without the dates (from before 2.1.0)
	 * or with anything but MySQL datetimes in them changes nothing.
	 *
	 * @param int                 $id    Post ID.
	 * @param array<mixed, mixed> $local What the copy holds under KeepsRemoved::LOCAL_FIELD.
	 */
	private function restore_modified( int $id, array $local ): void {
		$modified = $local['post_modified'] ?? null;
		$gmt      = $local['post_modified_gmt'] ?? null;
		$format   = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';
		if ( ! is_string( $modified ) || ! is_string( $gmt ) || 1 !== preg_match( $format, $modified ) || 1 !== preg_match( $format, $gmt ) ) {
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET post_modified = %s, post_modified_gmt = %s WHERE ID = %d', $wpdb->posts, $modified, $gmt, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- No API writes these columns. The post cache is cleaned next.
		clean_post_cache( $id );
	}

	/**
	 * Mark a post StageBridge just moved to the trash to undo its own creation, with what it holds now.
	 *
	 * @param string $local_key Post ID.
	 */
	public function mark_undone( string $local_key ): void {
		$mark = $this->undone_mark( $local_key );
		if ( null !== $mark ) {
			update_post_meta( (int) $local_key, self::UNDONE_META, $mark );
		}
	}

	/**
	 * Record again what a post StageBridge trashed to undo its own creation holds, once the same Undo removed
	 * what it created besides (a category taken off the post, featured media). Only while the post is still
	 * in the trash StageBridge put it in: a person who restored it and trashed it again keeps it deleted here.
	 *
	 * @param string $local_key Post ID.
	 */
	public function refresh_undone( string $local_key ): void {
		$mark = get_post_meta( (int) $local_key, self::UNDONE_META, true );
		$now  = $this->undone_mark( $local_key );
		if ( null === $now || ! is_string( $mark ) || '' === $mark || $mark === $now ) {
			return;
		}
		$parts = explode( ' ', $mark );
		if ( 2 === count( $parts ) && explode( ' ', $now )[1] === $parts[1] ) {
			update_post_meta( (int) $local_key, self::UNDONE_META, $now );
		}
	}

	/**
	 * Whether a trashed post is one StageBridge trashed to undo its own creation, unchanged since: its
	 * content, terms, meta and trash details are still what the mark recorded. A person who restores it
	 * and trashes it again, or changes it in the trash, makes it a post deleted on this site.
	 *
	 * @param string $local_key Post ID.
	 */
	public function undone( string $local_key ): bool {
		if ( ! $this->kept_removed( $local_key ) ) {
			return false;
		}
		$mark = get_post_meta( (int) $local_key, self::UNDONE_META, true );
		if ( ! is_string( $mark ) || '' === $mark ) {
			return false;
		}
		$now = $this->undone_mark( $local_key );
		// A mark of rc.21 holds the whole fingerprint only.
		return null !== $now && ( $now === $mark || explode( ' ', $now )[0] === $mark );
	}

	/**
	 * Fingerprint of the trash details WordPress keeps on a trashed post (when it went there and how it was
	 * before), without StageBridge's Undo mark and the comments added since (trash_details()). A person who
	 * restores the post and trashes it again changes it; a write of another resource the post refers to never
	 * does. Null when the post is not in the trash.
	 *
	 * @param string $local_key Post ID.
	 */
	public function removed_state( string $local_key ): ?string {
		if ( ! $this->kept_removed( $local_key ) ) {
			return null;
		}
		return self::state_of( self::trash_details( (int) $local_key )[0] );
	}

	/**
	 * Whether a trashed post still carries an Undo mark that holds: the trash details the mark recorded are
	 * still the post's. A post a person restored and trashed again, in any way, no longer matches. A mark
	 * from before marks recorded the trash details (rc.21) never holds here.
	 *
	 * @param int $id Post ID.
	 */
	public static function undone_mark_holds( int $id ): bool {
		$mark  = get_post_meta( $id, self::UNDONE_META, true );
		$parts = is_string( $mark ) ? explode( ' ', $mark ) : array();
		return 2 === count( $parts ) && 'trash' === get_post_status( $id ) && self::state_of( self::trash_details( $id )[0] ) === $parts[1];
	}

	/**
	 * Fingerprint of trash details as removed_state() reads them.
	 *
	 * @param array<string, list<mixed>> $details Trash details (trash_details()).
	 */
	private static function state_of( array $details ): string {
		unset( $details[ self::UNDONE_META ] );
		return Fingerprint::of( $details );
	}

	/**
	 * The Undo mark of a trashed post: the fingerprint of the post as export_removed() reads it, without the
	 * mark itself and the post's translation link, which moves with the other members of its group, then that
	 * of its trash details alone (removed_state()), which only a trash by StageBridge or a person changes
	 * (refresh_undone()).
	 *
	 * @param string $local_key Post ID.
	 */
	private function undone_mark( string $local_key ): ?string {
		$post = $this->kept_removed( $local_key ) ? $this->post( $local_key ) : null;
		if ( null === $post ) {
			return null;
		}
		$details = self::trash_details( (int) $post->ID );
		$payload = $this->removed_payload( $post, $details );
		unset( $payload[ self::REMOVED_FIELD ][ self::UNDONE_META ], $payload[ KeepsRemoved::LOCAL_FIELD ] );
		if ( $this instanceof \StageBridge\Kernel\Contracts\LinksGroupMembers && '' !== $this->group_field() ) {
			// Its link follows the other members of its group, which the same Undo may trash after it.
			unset( $payload[ $this->group_field() ] );
		}
		return Fingerprint::of( $payload ) . ' ' . self::state_of( $details[0] );
	}

	/**
	 * Every managed post, fingerprinted page by page.
	 *
	 * @return \Generator<int, DiscoveredResource>
	 */
	public function discover(): iterable {
		return $this->discover_ids( $this->discovery_ids() );
	}

	/**
	 * The posts this site's plugins manage by themselves (ManagedPosts), which no adapter of posts touches.
	 *
	 * @return list<string>
	 */
	public function kept_posts(): array {
		return array_map( 'strval', ManagedPosts::ids() );
	}

	/**
	 * Posts page their discovery, unless a subclass discovers otherwise.
	 */
	public function pages_discovery(): bool {
		return true;
	}

	/**
	 * Post IDs discover() reads, in its order: parents first.
	 *
	 * @return list<string>
	 */
	public function discovery_keys(): array {
		// A post a plugin manages by itself stays a resource for identity and references, but is never discovered (ManagedPosts).
		return array_map( 'strval', array_values( array_diff( $this->discovery_ids(), ManagedPosts::ids() ) ) );
	}

	/**
	 * What discover() yields for these post IDs.
	 *
	 * @param string[] $keys Post IDs from discovery_keys().
	 * @return \Generator<int, DiscoveredResource>
	 */
	public function discover_keys( array $keys ): iterable {
		return $this->discover_ids( array_map( 'intval', $keys ) );
	}

	/**
	 * Which of these post IDs this adapter manages, read without payloads.
	 *
	 * @param string[] $keys Post IDs from discovery_keys().
	 * @return list<string>
	 */
	public function discovers( array $keys ): array {
		$found = array();
		foreach ( array_chunk( array_map( 'intval', $keys ), static::PAGE_SIZE ) as $chunk ) {
			// Only each post's type and status are read: none of its meta is loaded.
			_prime_post_caches( $chunk, false, false );
			foreach ( $chunk as $id ) {
				$post = get_post( $id );
				if ( $post instanceof \WP_Post && ! ManagedPosts::covers( $post ) && $this->owns( $post ) ) {
					$found[] = (string) $id;
				}
			}
			PostCaches::forget( $chunk );
		}
		return $found;
	}

	/**
	 * Managed posts among these IDs, fingerprinted page by page.
	 *
	 * @param int[] $ids Post IDs.
	 * @return \Generator<int, DiscoveredResource>
	 */
	private function discover_ids( array $ids ): \Generator {
		foreach ( array_chunk( $ids, static::PAGE_SIZE ) as $chunk ) {
			$read = $this->read_page( $chunk );
			$this->prime_page( $chunk );
			foreach ( $chunk as $id ) {
				$post = get_post( $id );
				if ( $post instanceof \WP_Post && ! ManagedPosts::covers( $post ) && $this->owns( $post ) ) {
					$this->page = $chunk;
					try {
						$fingerprint = Fingerprint::of( null === $read ? $this->payload( $post ) : $this->payload_from_rows( $post, $read ) );
					} finally {
						$this->page = array();
					}
					yield new DiscoveredResource( (string) $id, $fingerprint );
				}
			}
			unset( $read );
			// Meta of the page, Elementor designs among it, is not kept for the rest of the request.
			PostCaches::forget( $chunk );
		}
	}

	/**
	 * Load what the payloads of a page of posts read besides their rows, terms and meta,
	 * before discovery reads them.
	 *
	 * @param int[] $ids Post IDs of the page.
	 */
	protected function prime_page( array $ids ): void {
	}

	/**
	 * Meta keys the payload of a post of this type reads, besides its waiting
	 * references. Null when the adapter does not say: discovery then loads
	 * the whole meta of each post, as WordPress's cache holds it.
	 *
	 * A key the payload reads and this list leaves out is still read
	 * correctly, from WordPress's cache, only at the cost of the whole meta.
	 *
	 * @param string $post_type Post type.
	 * @return string[]|null
	 */
	protected function discovery_meta_keys( string $post_type ): ?array {
		return null;
	}

	/**
	 * Meta keys a page of discovery is weighed by, null for all of a post's meta.
	 *
	 * @return string[]|null
	 */
	protected function discovery_weight_keys(): ?array {
		return null;
	}

	/**
	 * Prime a page of posts for discovery.
	 *
	 * A page whose whole meta is small is primed whole, as WordPress primes
	 * it, and stays cached for what reads the page next (PostCaches). A
	 * larger page, which would be dropped again after it, has only the meta
	 * keys its payloads read loaded, straight from the table and uncached.
	 * So does nothing else when an adapter does not name its keys.
	 *
	 * @param int[] $chunk Post IDs of the page.
	 * @return array{table: string, keys: array<string, true>, rows: array<int, array<string, list<string>>>}|null Rows of the keys, or null when the cache answers.
	 */
	private function read_page( array $chunk ): ?array {
		global $wpdb;
		$keys = $this->page_meta_keys( $chunk );
		if ( null === $keys ) {
			return null;
		}
		$table  = (string) $wpdb->postmeta;
		$whole  = 0;
		$weigh  = array();
		$stored = $this->whole_weights[ $table ] ?? array();
		$cached = true;
		foreach ( $chunk as $id ) {
			$cached = $cached && false !== wp_cache_get( (string) $id, 'post_meta' );
		}
		if ( $cached ) {
			// WordPress's cache already holds the page's meta: it answers, as before.
			return null;
		}
		foreach ( $chunk as $id ) {
			if ( isset( $stored[ $id ] ) ) {
				$whole += $stored[ $id ];
				unset( $this->whole_weights[ $table ][ $id ] );
			} else {
				$weigh[] = $id;
			}
		}
		if ( array() !== $weigh ) {
			foreach ( PostCaches::split_weights( $weigh, array_keys( $keys ) ) as $bytes ) {
				$whole += $bytes[0];
			}
		}
		if ( $whole <= PostCaches::KEEP_BYTES ) {
			PostCaches::load_meta( 'post', $chunk );
			return null;
		}
		return array(
			'table' => $table,
			'keys'  => $keys,
			'rows'  => PostCaches::meta_rows( $chunk, array_map( 'strval', array_keys( $keys ) ) ),
		);
	}

	/**
	 * Meta keys the payloads of a page of posts read, with the posts and
	 * their terms primed. Null, with the page's whole meta primed, when an
	 * adapter does not name them.
	 *
	 * @param int[] $chunk Post IDs of the page.
	 * @return array<string, true>|null
	 */
	private function page_meta_keys( array $chunk ): ?array {
		if ( null === $this->discovery_weight_keys() ) {
			PostCaches::load_posts( $chunk, true );
			return null;
		}
		// Only rows and terms: the meta is read next, whole or a few keys of it.
		_prime_post_caches( $chunk, false, false );
		PostCaches::load_terms( $chunk, array_values( array_unique( array_filter( array_map( 'get_post_type', $chunk ) ) ) ) );
		$keys = array( PendingReferences::META_KEY => true );
		foreach ( $chunk as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$type = $this->discovery_meta_keys( $post->post_type );
			if ( null === $type ) {
				PostCaches::load_meta( 'post', $chunk );
				return null;
			}
			foreach ( $type as $key ) {
				$keys[ (string) $key ] = true;
			}
		}
		return $keys;
	}

	/**
	 * Payload of a post whose meta is answered from a page's rows.
	 *
	 * While the payload is read, and only then, get_post_meta() of a key the
	 * page read, of a post of the page whose meta is not cached, returns what
	 * WordPress would read from the same rows: other plugins' filters first,
	 * then the stored values, then the registered default. Any other read
	 * goes to WordPress's cache as usual. Nothing is cached, so no later
	 * reader, on this site or the other, ever sees part of a post's meta.
	 *
	 * @param \WP_Post                                                                                       $post Post.
	 * @param array{table: string, keys: array<string, true>, rows: array<int, array<string, list<string>>>} $read Rows of the page.
	 * @return array<string, mixed>
	 */
	private function payload_from_rows( \WP_Post $post, array $read ): array {
		$answer = static function ( $value, $object_id, $meta_key, $single ) use ( $read ) {
			global $wpdb;
			$id = (int) $object_id;
			if ( null !== $value || ! is_string( $meta_key ) || ! isset( $read['keys'][ $meta_key ], $read['rows'][ $id ] ) || $read['table'] !== $wpdb->postmeta || wp_cache_get( (string) $id, 'post_meta' ) ) {
				return $value;
			}
			if ( ! isset( $read['rows'][ $id ][ $meta_key ] ) ) {
				return $single ? array( get_metadata_default( 'post', $id, $meta_key, true ) ) : get_metadata_default( 'post', $id, $meta_key, false );
			}
			return array_map( array( StagingValues::class, 'read' ), $read['rows'][ $id ][ $meta_key ] );
		};
		// Before StagingValues::meta(), which would read the rows from the database.
		add_filter( 'get_post_metadata', $answer, PHP_INT_MAX - 1, 4 );
		try {
			return $this->payload( $post );
		} finally {
			remove_filter( 'get_post_metadata', $answer, PHP_INT_MAX - 1 );
		}
	}

	/**
	 * Bytes of meta loading each of these posts takes: the keys discovery reads, or all of it.
	 *
	 * The bytes of all their meta are kept until the page is read, which
	 * primes a page that small whole (read_page()).
	 *
	 * @param string[] $keys Post IDs from discovery_keys().
	 * @return array<int|string, int>
	 */
	public function discovery_weights( array $keys ): array {
		global $wpdb;
		$meta    = $this->discovery_weight_keys();
		$ids     = array_map( 'intval', $keys );
		$weights = array();
		if ( null === $meta ) {
			foreach ( PostCaches::weights( $ids ) as $id => $bytes ) {
				$weights[ (string) $id ] = $bytes;
			}
			return $weights;
		}
		$meta[] = PendingReferences::META_KEY;
		$table  = (string) $wpdb->postmeta;
		// Only the latest page's weights are kept.
		$this->whole_weights = array( $table => array() );
		foreach ( PostCaches::split_weights( $ids, array_values( array_unique( $meta ) ) ) as $id => $bytes ) {
			$this->whole_weights[ $table ][ $id ] = $bytes[0];
			$weights[ (string) $id ]              = $bytes[1];
		}
		return $weights;
	}

	/**
	 * Current fingerprint, or null when the post is gone or no longer managed.
	 *
	 * @param string $local_key Post ID.
	 */
	public function fingerprint( string $local_key ): ?string {
		$post = $this->load( $local_key );
		return null === $post ? null : Fingerprint::of( $this->payload( $post ) );
	}

	/**
	 * Field fingerprints.
	 *
	 * @param string $local_key Post ID.
	 * @return array<string, string>
	 */
	public function field_fingerprints( string $local_key ): array {
		$post = $this->load( $local_key );
		return null === $post ? array() : Fingerprint::fields( $this->payload( $post ) );
	}

	/**
	 * Portable payload.
	 *
	 * @param string $local_key Post ID.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the post is not managed here.
	 */
	public function export( string $local_key ): array {
		$post = $this->load( $local_key );
		if ( null === $post ) {
			throw new \RuntimeException( sprintf( 'No %1$s with local key %2$s.', $this->get_type(), $local_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $this->payload( $post );
	}

	/**
	 * Posts read their payload and fingerprint together.
	 */
	public function exports_with_fingerprint(): bool {
		return true;
	}

	/**
	 * Payload and fingerprint of a post from one read.
	 *
	 * @param string $local_key Post ID.
	 * @return array{payload: array<string, mixed>, fingerprint: string}|null
	 */
	public function export_with_fingerprint( string $local_key ): ?array {
		$post = $this->load( $local_key );
		if ( null === $post ) {
			return null;
		}
		$payload = $this->payload( $post );
		return array(
			'payload'     => $payload,
			'fingerprint' => Fingerprint::of( $payload ),
		);
	}

	/**
	 * Payload fields that name one other post, with the meta key that stores the ID, '' for the post's parent.
	 *
	 * @return array<string, string>
	 */
	protected function link_fields(): array {
		return array();
	}

	/**
	 * Posts and terms a payload's links name that are not here (HoldsLinks).
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function lacking_links( array $payload ): array {
		$fields  = array_keys( $this->link_fields() );
		$lacking = array();
		foreach ( $fields as $field ) {
			$uuid = $payload[ $field ] ?? null;
			if ( is_string( $uuid ) && '' !== $uuid && null === $this->site->references()->local_post( $uuid ) ) {
				$lacking[] = $uuid;
			}
		}
		foreach ( array() !== $fields && is_array( $payload['terms'] ?? null ) ? $payload['terms'] : array() as $uuids ) {
			foreach ( (array) $uuids as $uuid ) {
				if ( is_string( $uuid ) && '' !== $uuid && null === $this->site->references()->local_term( $uuid ) ) {
					$lacking[] = $uuid;
				}
			}
		}
		return array_values( array_unique( $lacking ) );
	}

	/**
	 * Link fields of a post here whose target is there but reads as no link (HoldsLinks).
	 *
	 * @param string $local_key Post ID.
	 * @return list<string>
	 */
	public function lost_links( string $local_key ): array {
		$post = $this->post( $local_key );
		$lost = array();
		foreach ( null === $post ? array() : $this->link_fields() as $field => $meta_key ) {
			if ( $this->site->post_unread( $this->stored_link( $post, $meta_key ) ) ) {
				$lost[] = $field;
			}
		}
		return $lost;
	}

	/**
	 * A payload with the links it would empty for no reason as this post has them (HoldsLinks).
	 *
	 * @param string               $local_key Post ID.
	 * @param array<string, mixed> $payload   Payload to write.
	 * @param string[]             $absent    UUIDs that are not here and do not come.
	 * @param string[]             $lost      Fields the source lost without a person clearing them.
	 * @return array<string, mixed>
	 */
	public function keep_links( string $local_key, array $payload, array $absent, array $lost ): array {
		$post = $this->post( $local_key );
		if ( null === $post ) {
			return $payload;
		}
		foreach ( $this->link_fields() as $field => $meta_key ) {
			$uuid   = $payload[ $field ] ?? null;
			$stored = $this->stored_link( $post, $meta_key );
			if ( $stored > 0 && ( null === $uuid ? in_array( $field, $lost, true ) : in_array( $uuid, $absent, true ) ) ) {
				$payload[ $field ] = $this->site->references()->post_uuid( $stored );
			}
		}
		if ( array() === $absent || ! is_array( $payload['terms'] ?? null ) ) {
			return $payload;
		}
		$here = $this->read_terms( $post, array() );
		foreach ( $payload['terms'] as $taxonomy => $uuids ) {
			// Only when none of the new ones is there: the post would be left without any.
			if ( is_array( $uuids ) && array() !== $uuids && array() === array_diff( $uuids, $absent ) && array() !== ( $here[ $taxonomy ] ?? array() ) ) {
				$payload['terms'][ $taxonomy ] = $here[ $taxonomy ];
			}
		}
		return $payload;
	}

	/**
	 * The post ID a link field holds as stored, 0 for none.
	 *
	 * @param \WP_Post $post     Post.
	 * @param string   $meta_key Meta key, '' for the parent.
	 */
	private function stored_link( \WP_Post $post, string $meta_key ): int {
		return '' === $meta_key ? (int) $post->post_parent : (int) get_post_meta( $post->ID, $meta_key, true );
	}

	/**
	 * Create or replace a post. Idempotent per operation ID.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Existing post ID, or null to create.
	 * @param array<string, mixed> $payload      Portable payload.
	 * @param string               $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the status cannot be written or the local key is another kind of resource.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		$status = (string) ( $payload['status'] ?? '' );
		if ( ! in_array( $status, $this->writable_statuses(), true ) ) {
			throw new \InvalidArgumentException( sprintf( 'Status "%s" cannot be written.', $status ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$existing = null === $local_key ? null : $this->post( $local_key );
		if ( null === $existing ) {
			$existing = $this->created_by( $operation_id );
		}
		if ( null !== $existing && ManagedPosts::covers( $existing ) ) {
			throw new \InvalidArgumentException( sprintf( 'Local key %s is a post its plugin manages on this site.', $existing->ID ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( null !== $existing && ! $this->handles_post_type( $existing->post_type ) ) {
			throw new \InvalidArgumentException( sprintf( 'Local key %1$s is not a %2$s.', $existing->ID, $this->get_type() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		if ( null !== $existing && get_post_meta( $existing->ID, self::APPLIED_META, true ) === $operation_id ) {
			// Written by an earlier attempt that may have stopped before resolving what waited for it.
			$this->map_identity( $uuid, $existing->ID, $operation_id );
			$this->site->pending()->resolve( $uuid );
			return (string) $existing->ID;
		}

		$this->ask_for_links( $payload );
		$unresolved = new Unresolved();
		$payload    = (array) $this->site->tokens()->detokenize( $payload );
		$id         = $this->without_kses(
			function () use ( $existing, $payload, $unresolved, $operation_id ): int {
				return $this->write( $existing, $payload, $unresolved, $operation_id );
			}
		);

		$this->site->pending()->set( PendingReferences::KIND_POST, (string) $id, $unresolved->all() );
		if ( null !== $existing && 'trash' === $existing->post_status && 'trash' !== get_post_status( $id ) ) {
			// Brought back from the trash: its comments come back as wp_untrash_post() brings them back, which
			// clears their recorded statuses, and what untrashing clears goes, so a later trash records it afresh.
			wp_untrash_post_comments( $id );
			foreach ( self::UNTRASH_META as $key ) {
				delete_post_meta( $id, $key );
			}
		}
		update_post_meta( $id, self::APPLIED_META, $operation_id );
		clean_post_cache( $id );

		$this->map_identity( $uuid, $id, $operation_id );
		$this->site->pending()->resolve( $uuid );

		return (string) $id;
	}

	/**
	 * Record the post of a UUID. A post this operation created is new, so an older mapping of its id is stale.
	 *
	 * @param string $uuid         Resource UUID.
	 * @param int    $id           Post ID.
	 * @param string $operation_id Operation ID.
	 */
	private function map_identity( string $uuid, int $id, string $operation_id ): void {
		if ( '' !== $operation_id && get_post_meta( $id, self::OPERATION_META, true ) === $operation_id ) {
			$this->site->references()->map_created( $uuid, $this->get_type(), (string) $id );
			return;
		}
		$this->site->references()->map( $uuid, $this->get_type(), (string) $id );
	}

	/**
	 * Remove the post from active use. A post that is already gone is left alone.
	 *
	 * With a multilingual module the trash or deletion runs as a write does (ContentLanguages::exactly()):
	 * WordPress saves a post it moves to the trash, and Polylang would then copy the post's synchronised
	 * fields, its published date among them, onto every other member of its group (R19-1). Removing one
	 * post never changes another.
	 *
	 * @param string $local_key    Post ID.
	 * @param string $operation_id Operation ID.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		$post = $this->load( $local_key );
		if ( null === $post ) {
			return;
		}
		$languages = $this->site->languages();
		if ( null === $languages ) {
			$this->deactivate( $post );
		} else {
			$languages->exactly(
				function () use ( $post ): int {
					$this->deactivate( $post );
					return (int) $post->ID;
				}
			);
		}
		clean_post_cache( $post->ID );
	}

	/**
	 * Write a waiting post again so references that arrived since are filled in.
	 *
	 * @param string $local_key Post ID.
	 */
	public function rewrite_pending( string $local_key ): bool {
		$post = $this->load( $local_key );
		if ( null === $post ) {
			return false;
		}

		$unresolved = new Unresolved();
		$payload    = $this->read( $post, $this->site->pending()->get( PendingReferences::KIND_POST, $local_key ) );
		$this->without_kses(
			function () use ( $post, $payload, $unresolved ): int {
				return $this->write( $post, $payload, $unresolved, '' );
			}
		);
		$this->site->pending()->set( PendingReferences::KIND_POST, $local_key, $unresolved->all() );
		clean_post_cache( $post->ID );

		return true;
	}

	/**
	 * Payload with URL tokens.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, mixed>
	 */
	protected function payload( \WP_Post $post ): array {
		$pending = $this->site->pending()->get( PendingReferences::KIND_POST, (string) $post->ID );
		return (array) $this->site->tokens()->tokenize( $this->read( $post, $pending ) );
	}

	/**
	 * Managed post by local key.
	 *
	 * @param string $local_key Post ID.
	 */
	protected function load( string $local_key ): ?\WP_Post {
		$post = $this->post( $local_key );
		return null !== $post && ! ManagedPosts::covers( $post ) && $this->owns( $post ) ? $post : null;
	}

	/**
	 * Post by local key, in any state.
	 *
	 * @param string $local_key Post ID.
	 */
	protected function post( string $local_key ): ?\WP_Post {
		if ( '' === $local_key || ! ctype_digit( $local_key ) ) {
			return null;
		}
		$post = Answered::by(
			static function () use ( $local_key ) {
				return get_post( (int) $local_key );
			}
		);
		return $post instanceof \WP_Post ? $post : null;
	}

	/**
	 * The post this create operation inserted, found by the operation marker written with its row.
	 *
	 * @param string $uuid         Resource UUID.
	 * @param string $operation_id Operation ID of the create.
	 */
	public function created_by_operation( string $uuid, string $operation_id ): ?string {
		$post = '' === $operation_id ? null : $this->created_by( $operation_id );
		return null !== $post && $this->handles_post_type( $post->post_type ) ? (string) $post->ID : null;
	}

	/**
	 * Whether the post at an ID was created by an operation: it carries that operation's marker.
	 *
	 * @param string $local_key    Post ID.
	 * @param string $operation_id Operation ID of the create.
	 */
	public function created_in_operation( string $local_key, string $operation_id ): bool {
		if ( '' === $operation_id || (int) $local_key < 1 ) {
			return false;
		}
		$post = get_post( (int) $local_key );
		return $post instanceof \WP_Post && $this->handles_post_type( $post->post_type ) && get_post_meta( $post->ID, self::OPERATION_META, true ) === $operation_id;
	}

	/**
	 * Post an earlier attempt of this operation created, if any.
	 *
	 * Read from the posts and post meta tables, never through WP_Query: a plugin that hides posts
	 * in some requests (pre_get_posts, posts_pre_query) would hide the post from a retry, which then
	 * created a second one. It matches what get_posts() matched: any registered post type and status,
	 * the newest first.
	 *
	 * @param string $operation_id Operation ID.
	 * @throws \RuntimeException When the database does not answer: never a second post in its place.
	 */
	private function created_by( string $operation_id ): ?\WP_Post {
		global $wpdb;
		$types = array_values( array_map( 'strval', get_post_types() ) );
		$stati = array_values( array_map( 'strval', get_post_stati() ) );
		if ( array() === $types || array() === $stati ) {
			return null;
		}
		$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read as stored, past every post query filter; only runs when a create has no local key yet.
			$wpdb->prepare(
				'SELECT p.ID FROM %i AS p INNER JOIN %i AS pm ON pm.post_id = p.ID WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND p.post_status IN (' . implode( ', ', array_fill( 0, count( $stati ), '%s' ) ) . ') ORDER BY p.post_date DESC, p.ID DESC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are generated.
				array_merge( array( $wpdb->posts, $wpdb->postmeta, self::OPERATION_META, $operation_id ), $types, $stati )
			)
		);
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( sprintf( 'Could not look for the post of operation %1$s: %2$s', $operation_id, $wpdb->last_error ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return null === $id ? null : $this->post( (string) $id );
	}

	/**
	 * Insert or update a post row, with the content exactly as given (EditorText::save_as_given()).
	 *
	 * Updates keep the destination author: users are not synchronized. They also keep every column $postarr does
	 * not name, such as the addresses a post already pinged: WordPress would reset those, and no review says so.
	 *
	 * @param array<string, mixed>       $postarr      Post fields.
	 * @param \WP_Post|null              $existing     Post to update.
	 * @param string                     $operation_id Operation ID, recorded on created posts.
	 * @param array<string, string>|null $editor_meta  Meta of a Markdown editor the post gets with its typed text, null to leave it.
	 * @throws \RuntimeException When WordPress refuses the write.
	 */
	protected function save_post( array $postarr, ?\WP_Post $existing, string $operation_id, ?array $editor_meta = null ): int {
		if ( null !== $existing ) {
			$postarr['ID']          = $existing->ID;
			$postarr['post_author'] = $existing->post_author;
			foreach ( self::COLUMNS as $column ) {
				if ( ! array_key_exists( $column, $postarr ) ) {
					$postarr[ $column ] = $existing->$column;
				}
			}
			if ( null !== $editor_meta ) {
				// Before the row: the editor marks the revision WordPress saves with it by the post's own mark.
				EditorText::write_meta( $existing->ID, $editor_meta );
			}
		} else {
			$meta = ( '' === $operation_id ? array() : array( self::OPERATION_META => $operation_id ) ) + (array) $editor_meta;
			if ( array() !== $meta ) {
				$postarr['meta_input'] = $meta;
			}
		}

		$id = EditorText::save_as_given(
			static function () use ( $postarr ) {
				return wp_insert_post( wp_slash( $postarr ), true );
			}
		);
		if ( $id instanceof \WP_Error ) {
			throw new \RuntimeException( $id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return (int) $id;
	}

	/**
	 * Run a write with the HTML filters for untrusted users removed.
	 *
	 * Synchronization writes exactly what the source stored. Who may start a
	 * synchronization is decided by the capability checks in front of the job runner.
	 *
	 * @template T
	 * @param callable(): T $write Write.
	 * @return T
	 */
	protected function without_kses( callable $write ) {
		$filtered = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $filtered ) {
			kses_remove_filters();
		}
		try {
			return $write();
		} finally {
			if ( $filtered ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * Owned meta keys and their values, sorted by key. Keys without values are left out.
	 *
	 * @param int      $id   Post ID.
	 * @param string[] $keys Owned keys.
	 * @return array<string, list<mixed>>
	 */
	protected function read_meta( int $id, array $keys ): array {
		$meta = array();
		foreach ( $keys as $key ) {
			$values = array();
			foreach ( get_post_meta( $id, $key, false ) as $value ) {
				if ( Portable::is_portable( $value ) ) {
					$values[] = $value;
				}
			}
			if ( array() !== $values ) {
				$meta[ $key ] = $values;
			}
		}
		return $meta;
	}

	/**
	 * Replace owned meta keys with the payload values. Other keys are untouched.
	 *
	 * @param int      $id    Post ID.
	 * @param mixed    $meta  Payload meta, key to list of values.
	 * @param string[] $keys  Owned keys.
	 */
	protected function write_meta( int $id, $meta, array $keys ): void {
		$meta = is_array( $meta ) ? $meta : array();
		foreach ( $keys as $key ) {
			$values = isset( $meta[ $key ] ) && is_array( $meta[ $key ] ) ? array_values( $meta[ $key ] ) : array();
			if ( $this->read_meta( $id, array( $key ) ) === ( array() === $values ? array() : array( $key => $values ) ) ) {
				continue;
			}
			delete_post_meta( $id, $key );
			foreach ( $values as $value ) {
				add_post_meta( $id, $key, wp_slash( $value ) );
			}
		}
	}

	/**
	 * Portable term references per taxonomy, sorted, including waiting ones.
	 *
	 * The relationships are read as stored (terms_of()), never through get_the_terms(): its filters and
	 * those of the term query let a plugin hide terms in some requests (an admin screen, a REST request,
	 * WP-Cron), which changed the post's fingerprint on both sites alike (review of rc.15). A type without
	 * portable taxonomies, such as pages, reads none.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, list<string>>
	 */
	protected function read_terms( \WP_Post $post, array $pending ): array {
		$terms      = array();
		$taxonomies = $this->site->policy()->taxonomies_for( $post->post_type );
		if ( array() === $taxonomies ) {
			return $terms;
		}
		$stored = $this->terms_of( (int) $post->ID );
		foreach ( $taxonomies as $taxonomy ) {
			$uuids = $pending[ 'terms:' . $taxonomy ] ?? array();
			foreach ( $stored[ $taxonomy ] ?? array() as $term_id ) {
				$uuid = $this->site->references()->term_uuid( $term_id );
				if ( null !== $uuid ) {
					$uuids[] = $uuid;
				}
			}
			$uuids = array_values( array_unique( $uuids ) );
			sort( $uuids, SORT_STRING );
			$terms[ $taxonomy ] = $uuids;
		}
		return $terms;
	}

	/**
	 * Term IDs of a post by taxonomy as stored, kept for the request with the post rows (PostCaches::keep_terms()).
	 * A post of the page discovery is reading has them read with those of the page's other posts that have none
	 * kept, any other post alone: once per page, not once per post, for what reads the page next (seeding, the
	 * review's names). A change of the post's terms drops what was kept.
	 *
	 * @param int $id Post ID.
	 * @return array<string, list<int>>
	 * @throws DiscoveryUnreadable When the database does not return the relationships. Nothing is kept then.
	 */
	private function terms_of( int $id ): array {
		$kept = PostCaches::kept_terms( $id );
		if ( null !== $kept ) {
			return $kept;
		}
		$ids  = in_array( $id, $this->page, true ) ? array_merge( array( $id ), PostCaches::terms_missing( $this->page ) ) : array( $id );
		$read = $this->stored_terms( $ids );
		PostCaches::keep_terms( $read );
		return $read[ $id ];
	}

	/**
	 * Term IDs related to each of these posts, by taxonomy, read from the term tables with one prepared query.
	 * Every post asked for has an entry, empty when it has no terms.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, array<string, list<int>>>
	 * @throws DiscoveryUnreadable When the database does not return the relationships: never read as no terms.
	 */
	private function stored_terms( array $ids ): array {
		global $wpdb;
		$ids   = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$found = array_fill_keys( $ids, array() );
		if ( array() === $ids ) {
			return $found;
		}
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read as stored, past every term filter; one query per post or discovery page, kept by terms_of().
			$wpdb->prepare(
				'SELECT tr.object_id, tt.taxonomy, tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY tt.term_id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are generated.
				array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy ), $ids )
			),
			ARRAY_N
		);
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			// Never no terms in their place: a write from that payload would take every term off the other site's post.
			throw new DiscoveryUnreadable( 'terms of posts', (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
		}
		foreach ( $rows as $row ) {
			$found[ (int) $row[0] ][ (string) $row[1] ][] = (int) $row[2];
		}
		return $found;
	}

	/**
	 * Look up what a post is filed in and its picture before its row is written, so a database that does not answer
	 * stops the item with nothing written yet.
	 *
	 * @param array<string, mixed> $payload Payload.
	 */
	private function ask_for_links( array $payload ): void {
		$references = $this->site->references();
		foreach ( isset( $payload['terms'] ) && is_array( $payload['terms'] ) ? $payload['terms'] : array() as $uuids ) {
			foreach ( is_array( $uuids ) ? $uuids : array() as $uuid ) {
				if ( is_string( $uuid ) ) {
					$references->local_term( $uuid );
				}
			}
		}
		if ( isset( $payload['featured_media'] ) && is_string( $payload['featured_media'] ) ) {
			$references->local_post( $payload['featured_media'] );
		}
	}

	/**
	 * Set the portable term relationships of a post.
	 *
	 * @param int        $id         Post ID.
	 * @param string     $post_type  Post type.
	 * @param mixed      $terms      Payload terms, taxonomy to list of UUIDs.
	 * @param Unresolved $unresolved Collects terms not here yet.
	 * @throws \RuntimeException When WordPress refuses.
	 */
	protected function write_terms( int $id, string $post_type, $terms, Unresolved $unresolved ): void {
		$terms = is_array( $terms ) ? $terms : array();
		foreach ( $this->site->policy()->taxonomies_for( $post_type ) as $taxonomy ) {
			$ids = array();
			foreach ( isset( $terms[ $taxonomy ] ) && is_array( $terms[ $taxonomy ] ) ? $terms[ $taxonomy ] : array() as $uuid ) {
				$local = $this->site->import_term( $uuid, 'terms:' . $taxonomy, $unresolved );
				if ( $local > 0 ) {
					$ids[] = $local;
				}
			}
			$result = wp_set_object_terms( $id, $ids, $taxonomy );
			if ( $result instanceof \WP_Error ) {
				throw new \RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
		}
	}

	/**
	 * Post IDs of some post types and statuses, ordered by type, then parents before children.
	 *
	 * Read from the posts table, never through WP_Query (R12-1). WordPress runs the parse_query
	 * and pre_get_posts actions and the posts_pre_query filter for every WP_Query, suppress_filters
	 * or not, so a plugin that narrows post queries in some requests (a language, members only
	 * content, a WP-Cron request without a person) narrowed the check's list, on both sites at
	 * once, because the staging scope runs in the same request. A post left out of the list looked
	 * deleted on both sites, while every read by ID (load(), discovers(), the executor) still found
	 * it. The list now holds what load() accepts by type and status, in every request, as the
	 * Elementor design and Yoast overlays already read their posts.
	 *
	 * @param string[] $post_types Post types in dependency order.
	 * @param string[] $statuses   Statuses.
	 * @return list<int>
	 * @throws DiscoveryUnreadable When the database does not return the list.
	 */
	protected function ids_parents_first( array $post_types, array $statuses ): array {
		global $wpdb;
		$statuses = array_values( array_unique( array_map( 'strval', $statuses ) ) );
		$ordered  = array();
		if ( array() === $statuses ) {
			// No status is active: load() accepts no post either.
			return $ordered;
		}
		foreach ( $post_types as $post_type ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Discovery reads current state, one query per post type.
				$wpdb->prepare(
					'SELECT ID, post_parent FROM %i WHERE post_type = %s AND post_status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ') ORDER BY ID ASC', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are generated.
					array_merge( array( $wpdb->posts, (string) $post_type ), $statuses )
				),
				ARRAY_N
			);
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				// Never an empty list in its place: that would plan every baseline post of the type as deleted.
				throw new DiscoveryUnreadable( 'post type ' . (string) $post_type, (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
			}
			$parents = array();
			foreach ( $rows as $row ) {
				$parents[ (int) $row[0] ] = (int) $row[1];
			}
			$ordered = array_merge( $ordered, self::parents_first( $parents ) );
		}
		return $ordered;
	}

	/**
	 * Sort IDs so every parent in the set comes before its children.
	 *
	 * @param array<int|string, int|string|\WP_Post> $parents ID to parent ID.
	 * @return list<int>
	 */
	protected static function parents_first( array $parents ): array {
		$map = array();
		foreach ( $parents as $id => $parent ) {
			$id               = is_string( $id ) && 0 === strpos( $id, 'post_parent:' ) ? substr( $id, 12 ) : $id;
			$map[ (int) $id ] = (int) ( $parent instanceof \WP_Post ? $parent->post_parent : $parent );
		}

		$depth = array();
		foreach ( array_keys( $map ) as $id ) {
			$level   = 0;
			$current = $map[ $id ];
			while ( $current > 0 && isset( $map[ $current ] ) && $level < 100 ) {
				++$level;
				$current = $map[ $current ];
			}
			$depth[ $id ] = $level;
		}

		$ids = array_keys( $map );
		usort(
			$ids,
			static function ( int $a, int $b ) use ( $depth ): int {
				return array( $depth[ $a ], $a ) <=> array( $depth[ $b ], $b );
			}
		);
		return $ids;
	}
}
