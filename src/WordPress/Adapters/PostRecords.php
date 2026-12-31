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
use StageBridge\WordPress\AddressHolder;
use StageBridge\WordPress\ContentLanguages;
use StageBridge\WordPress\EditorText;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\ManagedPosts;
use StageBridge\WordPress\HeldTags;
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
abstract class PostRecords implements \StageBridge\Kernel\Contracts\KnowsUnregistered, ResourceAdapter, \StageBridge\Kernel\Contracts\HoldsVisitorComments, \StageBridge\Kernel\Contracts\KeyedByRowId, \StageBridge\Kernel\Contracts\KeepsPostsPerSite, RewritesPending, ExportsWithFingerprint, \StageBridge\Kernel\Contracts\FindsOwnCreation, \StageBridge\Kernel\Contracts\KnowsFirstAttempt, \StageBridge\Kernel\Contracts\ProvesCreation, \StageBridge\Kernel\Contracts\PagesDiscovery, \StageBridge\Kernel\Contracts\WeighsDiscoveryKeys, \StageBridge\Kernel\Contracts\KeepsRemoved, \StageBridge\Kernel\Contracts\ComparesRemoved, \StageBridge\Kernel\Contracts\HoldsLinks, \StageBridge\Kernel\Contracts\ChecksAddress, \StageBridge\Kernel\Contracts\FinishesOwnWrite, \StageBridge\Kernel\Contracts\MendsStoppedWrite, \StageBridge\Kernel\Contracts\ReadsTogether, \StageBridge\Kernel\Contracts\RefreshesUndoneTogether, \StageBridge\Kernel\Contracts\KeepsUnknownFields, \StageBridge\Kernel\Contracts\OpensWithFields {

	use OwnPostWrites;
	use WarmsPages;

	/**
	 * Columns WordPress resets on an update that does not name them.
	 */
	private const COLUMNS = array( 'post_content', 'post_content_filtered', 'post_excerpt', 'post_date', 'post_date_gmt', 'comment_status', 'ping_status', 'post_password', 'to_ping', 'pinged', 'post_parent', 'menu_order', 'post_mime_type' );

	/**
	 * Posts loaded per page during discovery.
	 */
	protected const PAGE_SIZE = 100;

	/**
	 * Most bytes of texts and of meta warm() loads for one page. The posts past it are read one by one.
	 */
	protected const WARM_BYTES = 1048576;

	/**
	 * Operation that created the post, so a retried create finds it.
	 */
	public const OPERATION_META = '_stagebridge_op';

	/**
	 * What a new row holds as its guid, before the operation, until it has OPERATION_META (OwnPostWrites).
	 */
	private const UNMARKED = 'urn:stagebridge:operation:';

	/**
	 * Operation whose next apply() is its first attempt (KnowsFirstAttempt), '' for none.
	 *
	 * @var string
	 */
	private $first_attempt = '';

	/**
	 * Fields of other plugins for the post the next apply() makes again (OpensWithFields).
	 *
	 * @var list<array{0: string, 1: string|null}>
	 */
	private $opens_with = array();

	/**
	 * Whether no earlier attempt of that apply() wrote anything.
	 *
	 * @var bool
	 */
	private $opens_first_try = false;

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
			// Not trashed again by an earlier attempt that stopped before the trash details were written back. One that
			// stopped before the comments were back would have the trash record them as hidden.
			$this->finish_untrash( (int) $post->ID );
			$this->remove( $local_key, $operation_id );
		}
		$slug = (string) ( $payload['slug'] ?? '' );
		if ( '' !== $slug && get_post_field( 'post_name', $post->ID, 'raw' ) !== $slug ) {
			// Another post in the trash has the same address there: WordPress gave this one a number. An address in the
			// trash leads nowhere, and WordPress writes it to the row itself (wp_add_trashed_suffix_to_post_name_for_post()).
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_name' => $slug ), array( 'ID' => $post->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- No API keeps a taken address. The post cache is cleaned next.
			clean_post_cache( $post->ID );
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
	 * in the trash StageBridge put it in, and nobody saved it there since: a person who restored it and trashed
	 * it again, or pressed Save in an editor that was still open, keeps it deleted here.
	 *
	 * @param string $local_key Post ID.
	 * @throws DiscoveryUnreadable When the database does not give its fields or terms.
	 * @throws \RuntimeException When the mark cannot be saved.
	 */
	public function refresh_undone( string $local_key ): void {
		// A wrong "no fields" in a cache that lasts is no reason to leave the mark as it is.
		PostCaches::forget_fields( self::row_ids( array( $local_key ) ) );
		$this->refresh_mark( $local_key );
	}

	/**
	 * Record the mark of one post again (refresh_undone()), with what this request read of it.
	 *
	 * @param string $local_key Post ID.
	 * @throws DiscoveryUnreadable When the database does not give its fields or terms.
	 * @throws \RuntimeException When the mark cannot be saved.
	 */
	private function refresh_mark( string $local_key ): void {
		global $wpdb;
		$id = (int) $local_key;
		if ( ! PostCaches::load_meta( 'post', array( $id ) ) ) {
			// Never "no mark": the next request asks again.
			throw new DiscoveryUnreadable( 'fields of a post', (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
		}
		$mark = get_post_meta( $id, self::UNDONE_META, true );
		$now  = $this->undone_mark( $local_key );
		if ( null === $now || ! is_string( $mark ) || '' === $mark || $mark === $now ) {
			return;
		}
		$parts = explode( ' ', $mark );
		$held  = explode( ' ', $now );
		if ( count( $parts ) < 2 || $held[1] !== $parts[1] ) {
			return;
		}
		if ( isset( $parts[2] ) && $held[2] !== $parts[2] ) {
			// Saved by a person since the Undo trashed it, in an editor that was still open: theirs. Removing a
			// category or a picture never writes the post's own row.
			return;
		}
		// Only over the mark that was read, which may be a group ago: a person who restored the post since took it away.
		$written = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery -- update_post_meta() would add the mark again when it is gone. The post's cached fields are dropped below.
			$wpdb->postmeta,
			array( 'meta_value' => $now ), // phpcs:ignore WordPress.DB.SlowDBQuery -- One post's own row.
			array(
				'post_id'    => $id,
				'meta_key'   => self::UNDONE_META, // phpcs:ignore WordPress.DB.SlowDBQuery -- One post's own row.
				'meta_value' => $mark, // phpcs:ignore WordPress.DB.SlowDBQuery -- One post's own row.
			)
		);
		wp_cache_delete( (string) $id, 'post_meta' );
		if ( false === $written ) {
			throw new \RuntimeException( 'The Undo mark of a post could not be saved.' );
		}
	}

	/**
	 * Record the marks of many posts again, their records read together a group at a time.
	 *
	 * @param string[]         $keys  Post IDs.
	 * @param callable(): bool $go_on Asked before each one.
	 * @return int How many are done.
	 */
	public function refresh_undone_together( array $keys, callable $go_on ): int {
		// Dropped once for the group, so that the group is still read together.
		PostCaches::forget_fields( self::row_ids( $keys ) );
		$this->warm( $keys );
		$done = 0;
		foreach ( $keys as $key ) {
			if ( ! $go_on() ) {
				break;
			}
			$this->refresh_mark( (string) $key );
			++$done;
			// What was loaded for the group may go: the reads after it then ask on their own.
			\StageBridge\Kernel\Jobs\MemoryRelief::trim();
		}
		return $done;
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
		if ( null === $now ) {
			return false;
		}
		// The fingerprint of its own row is for refresh_undone() only. A mark of rc.21 holds the first one only.
		$parts = array_slice( explode( ' ', $mark ), 0, 2 );
		return array_slice( explode( ' ', $now ), 0, count( $parts ) ) === $parts;
	}

	/**
	 * Fingerprint of the trash details WordPress keeps on a trashed post (when it went there and how it was
	 * before), without StageBridge's Undo mark and the comments added since (trash_details()). A person who
	 * restores the post and trashes it again changes it; a write of another resource the post refers to never
	 * does. Null when the post is not in the trash.
	 *
	 * @param string $local_key Post ID.
	 * @throws \RuntimeException When the database did not answer.
	 */
	public function removed_state( string $local_key ): ?string {
		if ( ! $this->kept_removed( $local_key ) ) {
			return null;
		}
		if ( ! PostCaches::load_meta( 'post', array( (int) $local_key ) ) ) {
			throw new \RuntimeException( 'The database did not answer a question about what is on this site.' );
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
		return count( $parts ) >= 2 && 'trash' === get_post_status( $id ) && self::state_of( self::trash_details( $id )[0] ) === $parts[1];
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
	 * of its trash details alone (removed_state()), which only a trash by StageBridge or a person changes,
	 * then that of what a save writes to the post's own row (refresh_undone()).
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
		$row = array( $post->post_title, $post->post_content, $post->post_excerpt, $post->post_password, $post->post_modified_gmt );
		return Fingerprint::of( $payload ) . ' ' . self::state_of( $details[0] ) . ' ' . Fingerprint::of( $row );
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
				$post = self::post_of( $id );
				if ( $post instanceof \WP_Post && ! ManagedPosts::covers( $post ) && $this->owns( $post ) ) {
					$found[] = (string) $id;
				}
			}
			PostCaches::forget( $chunk );
		}
		return $found;
	}

	/**
	 * A post of the list, null when it is gone since. Without an answer the list stops: a post left out of it counts
	 * as deleted.
	 *
	 * @param int $id Post ID.
	 */
	private static function post_of( int $id ): ?\WP_Post {
		return Answered::by(
			static function () use ( $id ) {
				return get_post( $id );
			}
		);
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
				$post = self::post_of( $id );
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
	 * Load the rows, meta, terms and term identities of posts that are read next, with a few queries for the page.
	 *
	 * Bounded by WARM_BYTES: a page of long designs is read one by one, as before, so it never fills the memory.
	 *
	 * @param string[] $keys Post IDs.
	 */
	public function warm( array $keys ): void {
		$ids = self::row_ids( $keys );
		if ( count( $ids ) < 2 ) {
			return;
		}
		$ids = PostCaches::within( PostCaches::text_bytes( $ids ), self::WARM_BYTES );
		_prime_post_caches( $ids, false, false );
		$posts = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post instanceof \WP_Post ) {
				$posts[ $id ] = $post->post_type;
			}
		}
		PostCaches::load_meta( 'post', PostCaches::within( PostCaches::weights( array_keys( $posts ) ), self::WARM_BYTES ) );

		$with_terms = array();
		foreach ( $posts as $id => $type ) {
			if ( array() !== $this->site->policy()->taxonomies_for( $type ) ) {
				$with_terms[] = $id;
			}
		}
		if ( array() === $with_terms ) {
			return;
		}
		try {
			PostCaches::keep_terms( $this->stored_terms( PostCaches::terms_missing( $with_terms ) ) );
		} catch ( DiscoveryUnreadable $e ) {
			// Each post's own read asks again and reports it.
			return;
		}
		$terms = array();
		foreach ( $with_terms as $id ) {
			$stored = (array) PostCaches::kept_terms( $id );
			foreach ( $this->site->policy()->taxonomies_for( $posts[ $id ] ) as $taxonomy ) {
				foreach ( $stored[ $taxonomy ] ?? array() as $term ) {
					$terms[ $term ] = true;
				}
			}
		}
		_prime_term_caches( array_keys( $terms ), false );
		$this->site->references()->warm( array(), array_keys( $terms ) );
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
		return array_keys( $this->unread_links( $local_key ) );
	}

	/**
	 * The same fields with the post ID each holds (HoldsLinks).
	 *
	 * @param string $local_key Post ID.
	 * @return array<string, int>
	 */
	public function unread_links( string $local_key ): array {
		$post  = $this->post( $local_key );
		$links = array();
		foreach ( null === $post ? array() : $this->link_fields() as $field => $meta_key ) {
			$id = $this->stored_link( $post, $meta_key );
			if ( $this->site->post_unread( $id ) ) {
				$links[ $field ] = $id;
			}
		}
		return $links;
	}

	/**
	 * Put links back that a recovery copy could not name (HoldsLinks). Only the link is written, so no plugin sees a save.
	 *
	 * @param string             $local_key Post ID.
	 * @param array<string, int> $links     Post IDs by field.
	 */
	public function restore_unread_links( string $local_key, array $links ): void {
		global $wpdb;
		$post = $this->post( $local_key );
		if ( null === $post ) {
			return;
		}
		foreach ( array_intersect_key( $this->link_fields(), $links ) as $field => $meta_key ) {
			$id = (int) $links[ $field ];
			if ( $this->stored_link( $post, $meta_key ) > 0 || $id === $post->ID || ! $this->site->post_unread( $id ) ) {
				continue;
			}
			if ( '' === $meta_key ) {
				$wpdb->update( $wpdb->posts, array( 'post_parent' => $id ), array( 'ID' => $post->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only this column; the cache is cleaned below.
			} else {
				update_post_meta( $post->ID, $meta_key, $id );
			}
		}
		clean_post_cache( $post->ID );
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
		$mark           = ( $this->own_mark['operation'] ?? '' ) === $operation_id ? $this->own_mark : array();
		$this->own_mark = array();
		$status         = (string) ( $payload['status'] ?? '' );
		if ( ! in_array( $status, $this->writable_statuses(), true ) ) {
			throw new \InvalidArgumentException( sprintf( 'Status "%s" cannot be written.', $status ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$opens_with          = $this->opens_with;
		$this->opens_with    = array();
		$first               = '' !== $operation_id && $this->first_attempt === $operation_id;
		$this->first_attempt = '';
		$existing            = null === $local_key ? null : $this->post( $local_key );
		$began               = false;
		if ( null === $existing && ! $first ) {
			// The first attempt has nothing to find (KnowsFirstAttempt): the lookup reads every marker of the site.
			$existing = $this->created_by( $operation_id, empty( $mark['again'] ) ? $payload : array() );
			$began    = null !== $existing;
		}
		if ( null !== $existing && ManagedPosts::covers( $existing ) ) {
			throw new \InvalidArgumentException( sprintf( 'Local key %s is a post its plugin manages on this site.', $existing->ID ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( null !== $existing && ! $this->handles_post_type( $existing->post_type ) ) {
			throw new \InvalidArgumentException( sprintf( 'Local key %1$s is not a %2$s.', $existing->ID, $this->get_type() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$waiting = $this->site->pending()->before_arrival( $uuid );
		if ( null !== $existing && get_post_meta( $existing->ID, self::APPLIED_META, true ) === $operation_id ) {
			// Written by an earlier attempt that may have stopped before resolving what waited for it.
			$this->map_identity( $uuid, $existing->ID, $operation_id );
			$this->site->pending()->resolve( $uuid, $waiting, PendingReferences::KIND_POST, (string) $existing->ID );
			return (string) $existing->ID;
		}
		$this->ask_for_links( $payload, $existing );
		if ( $began ) {
			$this->go_on_with( $existing, $payload, $mark );
		}

		$unresolved = new Unresolved();
		$payload    = (array) $this->site->tokens()->detokenize( $payload );
		$id         = $this->without_kses(
			function () use ( $existing, $mark, $payload, $unresolved, $operation_id, $opens_with ): int {
				return $this->as_marked(
					$existing,
					$mark,
					function () use ( $existing, $payload, $unresolved, $operation_id, $opens_with ): int {
						$this->opens_with = $opens_with;
						try {
							return $this->write( $existing, $payload, $unresolved, $operation_id );
						} finally {
							$this->opens_with = array();
						}
					}
				);
			}
		);

		$this->site->pending()->set( PendingReferences::KIND_POST, (string) $id, $unresolved->all() );
		// An earlier attempt of this write may have saved the row already: its mark knows the post was in the trash.
		if ( null !== $existing && 'trash' === ( $mark['status'] ?? $existing->post_status ) && 'trash' !== get_post_status( $id ) ) {
			$this->finish_untrash( $id );
		}
		update_post_meta( $id, self::APPLIED_META, $operation_id );
		clean_post_cache( $id );

		$this->map_identity( $uuid, $id, $operation_id );
		$this->site->pending()->resolve( $uuid, $waiting, PendingReferences::KIND_POST, (string) $id );

		return (string) $id;
	}

	/**
	 * Note what is left out of new content before the row holds it, so a request that dies in between leaves a post
	 * that reads as what was written (HeldTags). apply() stores the whole record at the end.
	 *
	 * @param \WP_Post|null         $existing   Post written over, null for a new one: the row itself says whose that is.
	 * @param Unresolved            $unresolved What the content waits for.
	 * @param array<string, string> $contents   New content by part.
	 */
	protected function note_held_tags( ?\WP_Post $existing, Unresolved $unresolved, array $contents ): void {
		if ( null === $existing ) {
			return;
		}
		$key  = (string) $existing->ID;
		$refs = HeldTags::before_write( $this->site->pending()->get( PendingReferences::KIND_POST, $key ), $unresolved->all(), $contents );
		if ( null !== $refs ) {
			$this->site->pending()->set( PendingReferences::KIND_POST, $key, $refs );
		}
	}

	/**
	 * Finish bringing a post back from the trash: its comments come back as wp_untrash_post() brings them back, which
	 * clears their recorded statuses, and what untrashing clears goes, so a later trash records it afresh.
	 *
	 * @param int $id Post ID, of a post in use again.
	 */
	private function finish_untrash( int $id ): void {
		$this->keep_changed_comments( $id );
		// WordPress reads the statuses once more. Without an answer it would leave every comment hidden.
		$this->ask_statuses( $id );
		wp_untrash_post_comments( $id );
		// WordPress leaves an empty record, which would hide the one the next trash makes.
		delete_post_meta( $id, self::COMMENTS_META );
		foreach ( self::UNTRASH_META as $key ) {
			delete_post_meta( $id, $key );
		}
	}

	/**
	 * Show the comments of a post an earlier attempt brought back from the trash, when it died before that. The row
	 * is saved long before, so the post already reads as put back.
	 *
	 * @param string                $local_key Post ID.
	 * @param array<string, string> $mark      Mark of the write, which knows the post was in the trash.
	 */
	public function mend_write( string $local_key, array $mark ): void {
		if ( 'trash' !== ( $mark['status'] ?? '' ) ) {
			return;
		}
		clean_post_cache( (int) $local_key );
		$post = $this->post( $local_key );
		if ( null !== $post && 'trash' !== $post->post_status && $this->handles_post_type( $post->post_type ) && ! ManagedPosts::covers( $post ) ) {
			$this->finish_untrash( (int) $post->ID );
		}
	}

	/**
	 * Load the fields of a post from the database, among them the statuses its comments had, and stop when it does not
	 * answer: the item then runs again and finishes (mend_write()).
	 *
	 * @param int $id Post ID.
	 * @throws \RuntimeException When the database did not answer.
	 */
	private function ask_statuses( int $id ): void {
		wp_cache_delete( (string) $id, 'post_meta' );
		if ( ! PostCaches::load_meta( 'post', array( $id ) ) ) {
			throw new \RuntimeException( 'The database did not say which statuses the comments of this post had.' );
		}
	}

	/**
	 * Take the comments that did not wait in the trash with their post off the statuses to give back: when an earlier
	 * attempt stopped half way, a person may have marked one as spam since.
	 *
	 * @param int $id Post ID.
	 */
	private function keep_changed_comments( int $id ): void {
		global $wpdb;
		$this->ask_statuses( $id );
		$statuses = get_post_meta( $id, self::COMMENTS_META, true );
		if ( ! is_array( $statuses ) || array() === $statuses ) {
			return;
		}
		// Read directly: WordPress keeps "none" of a read that was not answered, and then every status would be dropped.
		$hidden = $wpdb->get_col( $wpdb->prepare( 'SELECT comment_ID FROM %i WHERE comment_post_ID = %d AND comment_approved = %s', $wpdb->comments, $id, 'post-trashed' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read right before the comments come back, never cached.
		Answered::check( $wpdb );
		$keep = array_intersect_key( $statuses, array_flip( array_map( 'intval', $hidden ) ) );
		if ( count( $keep ) !== count( $statuses ) ) {
			update_post_meta( $id, self::COMMENTS_META, $keep );
		}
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
		$pending    = $this->site->pending()->get( PendingReferences::KIND_POST, $local_key );
		$payload    = $this->read( $post, $pending );
		$this->without_kses(
			function () use ( $post, $pending, $payload, $unresolved ): int {
				if ( isset( $pending['terms:category'] ) ) {
					// First: WordPress gives a post saved without any category the default one, and a request that dies right
					// after that would leave it as if it had always been there.
					$this->write_terms( $post->ID, $post->post_type, $payload['terms'] ?? array(), new Unresolved() );
				}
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
		return $post instanceof \WP_Post && $this->handles_post_type( $post->post_type )
			// Or its request died before the marker, and the row still says it (until_marked()).
			&& ( get_post_meta( $post->ID, self::OPERATION_META, true ) === $operation_id || self::UNMARKED . $operation_id === $post->guid );
	}

	/**
	 * Stop when the database did not answer the lookup of a create's earlier attempt: never a second post in its place.
	 *
	 * @param string $operation_id Operation ID.
	 * @throws \RuntimeException When the last query failed.
	 */
	private static function throw_on_lookup_error( string $operation_id ): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( sprintf( 'Could not look for the post of operation %1$s: %2$s', $operation_id, $wpdb->last_error ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
	}

	/**
	 * The next apply() of this operation is its first attempt, so it has no earlier post to look for.
	 *
	 * @param string $operation_id Operation ID of the create, '' to forget.
	 */
	public function first_attempt( string $operation_id ): void {
		$this->first_attempt = $operation_id;
	}

	/**
	 * Post an earlier attempt of this operation created, if any.
	 *
	 * Read from the posts and post meta tables, never through WP_Query: a plugin that hides posts
	 * in some requests (pre_get_posts, posts_pre_query) would hide the post from a retry, which then
	 * created a second one. It matches what get_posts() matched: any registered post type and status.
	 * The first one made: a plugin that copies a post with all its fields copies the mark too, and the copy is a person's.
	 *
	 * @param string               $operation_id Operation ID.
	 * @param array<string, mixed> $payload      Payload it was made from, when no earlier attempt is known of: a row without
	 *                                           its marker yet is then looked for by its date, which is quick.
	 * @throws \RuntimeException When the database does not answer: never a second post in its place.
	 */
	private function created_by( string $operation_id, array $payload = array() ): ?\WP_Post {
		global $wpdb;
		$types = array_values( array_map( 'strval', get_post_types() ) );
		$stati = array_values( array_map( 'strval', get_post_stati() ) );
		if ( array() === $types || array() === $stati ) {
			return null;
		}
		// The markers first, by their key's index. Joined in one query, the database walked every post of
		// the site and looked up each one's marker: on a large pull every new post cost more than the last.
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read as stored, past every post query filter; only runs when a create has no local key yet.
			$wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s', $wpdb->postmeta, self::OPERATION_META, $operation_id )
		);
		self::throw_on_lookup_error( $operation_id );
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
		if ( array() === $ids ) {
			return '' === $operation_id ? null : $this->unmarked( $operation_id, $types, $stati, $payload );
		}
		$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read as stored, past every post query filter.
			$wpdb->prepare(
				'SELECT ID FROM %i WHERE ID IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_status IN (' . implode( ', ', array_fill( 0, count( $stati ), '%s' ) ) . ') ORDER BY ID ASC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are generated.
				array_merge( array( $wpdb->posts ), $ids, $types, $stati )
			)
		);
		self::throw_on_lookup_error( $operation_id );
		return null === $id ? null : $this->post( (string) $id );
	}

	/**
	 * What already has the address a post of this payload needs, or null.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Post ID the write goes to, null for a new one.
	 * @param array<string, mixed> $payload      Payload.
	 * @param string               $operation_id Operation ID.
	 * @return array{uuids: list<string|null>, fields: list<string>, label: string, slug: string, address: string, needs_parent: bool, meanwhile: array<string, mixed>, beside?: bool}|null
	 */
	public function taken_address( string $uuid, ?string $local_key, array $payload, string $operation_id ): ?array {
		$type = $this->address_type( $payload );
		if ( null === $type || ! isset( $payload['slug'], $payload['status'] ) ) {
			return null;
		}
		$references = $this->site->references();
		$slug       = (string) $payload['slug'];
		$parent     = is_string( $payload['parent'] ?? null ) ? $references->local_post( $payload['parent'] ) : 0;
		$holders    = AddressHolder::posts( $slug, (string) $payload['status'], $type, (int) $parent, (int) $local_key );
		$languages  = $this->site->languages();
		$uuids      = array();
		foreach ( $holders as $holder ) {
			if ( '' !== $operation_id && $this->created_in_operation( (string) $holder->ID, $operation_id ) ) {
				return null;
			}
			if ( null !== $languages && ( $payload[ ContentLanguages::LANGUAGE ] ?? null ) !== $languages->post_language( $holder->ID ) ) {
				// A multilingual plugin may let two languages share an address: written as before, and checked after it.
				return null;
			}
			$uuids[] = $references->post_uuid( $holder->ID, false );
		}
		if ( array() !== $holders && $this instanceof \StageBridge\Kernel\Contracts\LinksGroupMembers && null !== $this->write_refusal( $local_key, $payload ) ) {
			// Its languages refuse it anyway, before anything is written, and say what to do about its translations.
			return null;
		}
		return array() === $holders ? null : array(
			'uuids'        => $uuids,
			'fields'       => array( 'slug', 'parent', 'status' ),
			'label'        => $holders[0]->post_title,
			'slug'         => $slug,
			'address'      => urldecode( $slug ),
			'needs_parent' => null === $parent && is_post_type_hierarchical( $type ),
			'meanwhile'    => array_merge( $payload, array( 'slug' => AddressHolder::free( $slug, $operation_id ) ) ),
			'beside'       => $this->fits_beside(),
		);
	}

	/**
	 * Whether a record whose address something else keeps is written with another one and still reads as on the other
	 * site.
	 */
	protected function fits_beside(): bool {
		return false;
	}

	/**
	 * Post type whose addresses this type's payload shares, or null when it is written with no address of its own.
	 *
	 * @param array<string, mixed> $payload Payload.
	 */
	protected function address_type( array $payload ): ?string {
		unset( $payload );
		return null;
	}

	/**
	 * Insert or update a post row, with the content exactly as given (EditorText::save_as_given()).
	 *
	 * Updates keep the destination author: users are not synchronized. They also keep every column $postarr does
	 * not name, such as the addresses a post already pinged: WordPress would reset those, and no review says so.
	 *
	 * @param array<string, mixed>      $postarr      Post fields.
	 * @param \WP_Post|null             $existing     Post to update.
	 * @param string                    $operation_id Operation ID, recorded on created posts.
	 * @param array<string, mixed>|null $editor_meta  Meta of a Markdown editor the post gets with its typed text, null to leave it. A
	 *                                                new post gets any meta given here with its row.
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
			if ( '' !== $operation_id ) {
				// A request that died right after the insert left it without its marker. Under a free address of this
				// operation (TakenAddress) it is still known: the address holds the operation.
				$half = AddressHolder::made_by( (string) ( $postarr['post_name'] ?? '' ), (string) ( $postarr['post_type'] ?? '' ), $operation_id );
				if ( null !== $half ) {
					$postarr['ID'] = $half;
				}
			}
		}

		$opens_with       = $this->opens_with;
		$this->opens_with = array();
		if ( array() !== $opens_with ) {
			return $this->save_closed( $postarr, $existing, $operation_id, $editor_meta, $opens_with );
		}

		$slug    = (string) ( $postarr['post_name'] ?? '' );
		$desired = null;
		if ( null !== $existing && 'trash' === $existing->post_status && '' !== $slug && '__trashed' !== substr( $slug, -9 ) ) {
			// WordPress gives a post that leaves the trash the address it had before, whatever it is saved with.
			$own     = (int) $existing->ID;
			$desired = static function ( $value, $object_id, $meta_key ) use ( $own ) {
				return (int) $object_id === $own && '_wp_desired_post_slug' === $meta_key ? '' : $value;
			};
			add_filter( 'get_post_metadata', $desired, PHP_INT_MAX, 3 );
		}
		// A menu set to add new pages by itself would list the page a second time: its own menu item is copied with
		// it, or was left out by the person.
		$adds = has_action( 'transition_post_status', '_wp_auto_add_pages_to_menu' );
		if ( false !== $adds ) {
			remove_action( 'transition_post_status', '_wp_auto_add_pages_to_menu', (int) $adds );
		}
		try {
			$save = static function () use ( $postarr ) {
				return wp_insert_post( wp_slash( $postarr ), true );
			};
			$row  = $this->take_row_change( $existing, $operation_id );
			$id   = $this->until_marked(
				null === $existing ? $operation_id : '',
				static function () use ( $save, $row ) {
					return EditorText::save_as_given( $save, $row );
				}
			);
		} finally {
			if ( null !== $desired ) {
				remove_filter( 'get_post_metadata', $desired, PHP_INT_MAX );
			}
			if ( false !== $adds ) {
				add_action( 'transition_post_status', '_wp_auto_add_pages_to_menu', (int) $adds, 3 );
			}
		}
		if ( $id instanceof \WP_Error ) {
			throw new \RuntimeException( $id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return (int) $id;
	}

	/**
	 * Save a post an Undo makes again so that no visitor sees it before the fields of other plugins are on it: one of
	 * them can say who may read it. A new one is saved as private first and takes its own status with a second save. A
	 * plugin that acts when a post is published then runs once, and finds those fields too. A menu link needs only the
	 * first save, because visitors see it once it is in its menu.
	 *
	 * @param array<string, mixed>                   $postarr      As save_post() gives it to WordPress.
	 * @param \WP_Post|null                          $existing     Post an earlier attempt made, null for a new one.
	 * @param string                                 $operation_id Operation ID.
	 * @param array<string, mixed>|null              $editor_meta  Meta of the post's editor.
	 * @param list<array{0: string, 1: string|null}> $rows         Fields of the copy.
	 * @throws \StageBridge\WordPress\FieldsNotTaken When the database refuses them. Nothing new is left then.
	 */
	private function save_closed( array $postarr, ?\WP_Post $existing, string $operation_id, ?array $editor_meta, array $rows ): int {
		$link = 'nav_menu_item' === ( $postarr['post_type'] ?? '' );
		if ( null !== $existing ) {
			try {
				$this->put_first( (int) $existing->ID, $rows );
			} catch ( \StageBridge\WordPress\FieldsNotTaken $e ) {
				if ( $link || ! self::is_open( $existing->post_status ) ) {
					throw $e;
				}
				// An earlier version opened it before it had them. The end tries again, and says when they stay away.
				unset( $e );
			}
			return $this->save_post( $postarr, $existing, $operation_id, $editor_meta );
		}
		$opens = ! $link && self::is_open( (string) ( $postarr['post_status'] ?? '' ) );
		$half  = isset( $postarr['ID'] );
		$id    = $this->save_post( ( $opens ? array( 'post_status' => 'private' ) : array() ) + $postarr, null, $operation_id, $editor_meta );
		$this->clear_unknown_fields( (string) $id, $rows, $this->opens_first_try );
		try {
			$this->put_first( $id, $rows );
		} catch ( \StageBridge\WordPress\FieldsNotTaken $e ) {
			// This very call made it. Left here, it would be in the way of the next Undo. Its fields go first, without a
			// word to anyone: some may be there already, and a plugin can delete the pictures they name with the post.
			global $wpdb;
			if ( ! $half && false !== $wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id ), array( '%d' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
				wp_cache_delete( (string) $id, 'post_meta' );
				wp_delete_post( $id, true );
			}
			throw $e;
		}
		$made = $opens ? get_post( $id ) : null;
		if ( ! $made instanceof \WP_Post ) {
			return $id;
		}
		// As a post saved once: its modified time is its date, by which the next request knows it (still_ours()), and it has no revision.
		$this->row_change = static function ( array $data ) use ( $made ): array {
			$data['post_modified']     = $made->post_modified;
			$data['post_modified_gmt'] = $made->post_modified_gmt;
			return $data;
		};
		add_filter( 'wp_revisions_to_keep', '__return_zero', PHP_INT_MAX );
		try {
			$this->save_post( $postarr, $made, $operation_id, $editor_meta );
		} finally {
			remove_filter( 'wp_revisions_to_keep', '__return_zero', PHP_INT_MAX );
		}
		try {
			// A plugin may have changed one or taken it off as it was published.
			$this->clear_unknown_fields( (string) $id, $rows, $this->opens_first_try );
			$this->put_first( $id, $rows );
		} catch ( \RuntimeException $e ) {
			// It is open now, and the fields are tried again at the end, which also says when they stay away.
			return $id;
		}
		return $id;
	}

	/**
	 * Whether visitors see a post of this status, now or once its date is there.
	 *
	 * @param string $status Status.
	 */
	protected static function is_open( string $status ): bool {
		$known = get_post_status_object( $status );
		return 'future' === $status || ( null !== $known && $known->public );
	}

	/**
	 * Whether visitors can open a post by an address of its own.
	 *
	 * @param string $local_key Post ID.
	 */
	public function opens( string $local_key ): bool {
		$post = $this->post( $local_key );
		return null !== $post && null !== $this->as_private( array( 'status' => $post->post_status ), $post->post_type );
	}

	/**
	 * A payload as a private post, null when visitors cannot open such a post by an address of its own.
	 *
	 * @param array<string, mixed> $payload   Payload.
	 * @param string               $post_type Its post type.
	 * @return array<string, mixed>|null
	 */
	protected function as_private( array $payload, string $post_type ): ?array {
		$type = get_post_type_object( $post_type );
		if ( ! self::is_open( (string) ( $payload['status'] ?? '' ) ) || ( null !== $type && ! is_post_type_viewable( $type ) ) ) {
			return null;
		}
		// A site can keep private posts out of StageBridge. A draft is closed too. WordPress also takes the password off a
		// private post, so one with a password waits as a draft: published without it, everyone could read it.
		$private = '' === (string) ( $payload['password'] ?? '' ) && in_array( 'private', $this->writable_statuses(), true );
		return array( 'status' => $private ? 'private' : 'draft' ) + $payload;
	}

	/**
	 * Put the fields on a post that is not open yet. When the database does not take them it stays closed.
	 *
	 * @param int                                    $id   Post ID.
	 * @param list<array{0: string, 1: string|null}> $rows Fields of the copy.
	 * @throws \StageBridge\WordPress\FieldsNotTaken When the database refuses them twice.
	 */
	private function put_first( int $id, array $rows ): void {
		try {
			\StageBridge\WordPress\UnknownFields::write( 'post', $id, $rows );
		} catch ( \RuntimeException $e ) {
			try {
				\StageBridge\WordPress\UnknownFields::write( 'post', $id, $rows );
			} catch ( \RuntimeException $e ) {
				throw new \StageBridge\WordPress\FieldsNotTaken( __( 'The database did not take the fields other plugins kept on it. One of them can say who may see it, so it is not shown to visitors. Run Undo again.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
			}
		}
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
			for ( $try = 1; $try <= 2; $try++ ) {
				delete_post_meta( $id, $key );
				foreach ( $values as $value ) {
					add_post_meta( $id, $key, wp_slash( $value ) );
				}
				// On two servers without a common file lock another request can have written the field while this one stood still.
				wp_cache_delete( (string) $id, 'post_meta' );
				if ( count( get_post_meta( $id, $key, false ) ) <= count( $values ) ) {
					break;
				}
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
	protected function terms_of( int $id ): array {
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
	 * Keep the terms of posts that are read next. What the database does not answer is not kept: the post's own read
	 * asks again and reports it.
	 *
	 * @param int[] $ids Post IDs.
	 */
	protected function keep_terms_of( array $ids ): void {
		try {
			PostCaches::keep_terms( $this->stored_terms( PostCaches::terms_missing( $ids ) ) );
		} catch ( DiscoveryUnreadable $e ) {
			return;
		}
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
	 * @param \WP_Post|null        $existing The post as it is here, null for a new one.
	 */
	private function ask_for_links( array $payload, ?\WP_Post $existing ): void {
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
		} elseif ( null !== $existing ) {
			// The link it has stays when it names something StageBridge does not read (LocalSite::import_post_over()).
			$this->site->post_unread( (int) get_post_meta( $existing->ID, '_thumbnail_id', true ) );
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

	/**
	 * Posts of a type nothing registers now, as while their plugin is off.
	 *
	 * @param string[] $local_keys Post IDs.
	 * @return list<string>
	 */
	public function unregistered( array $local_keys ): array {
		return \StageBridge\WordPress\UnregisteredTypes::posts( $local_keys );
	}

	/**
	 * Other plugins can keep fields on it.
	 */
	public function keeps_unknown_fields(): bool {
		return true;
	}

	/**
	 * Whether Undo brings it back out of the trash.
	 *
	 * @param string $local_key Post ID.
	 */
	public function keeps_row( string $local_key ): bool {
		return $this->keeps_removed() && $this->kept_removed( $local_key );
	}

	/**
	 * The stored fields StageBridge does not know, for the recovery copy of a removal.
	 *
	 * @param string $local_key Post ID.
	 * @return list<array{0: string, 1: string|null}>
	 */
	public function unknown_fields( string $local_key ): array {
		return \StageBridge\WordPress\UnknownFields::read( 'post', (int) $local_key, $this->written_fields() );
	}

	/**
	 * Fields the post the next apply() writes gets before visitors can see it.
	 *
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 * @param bool                                   $first_try Whether no earlier attempt wrote anything.
	 */
	public function opens_with( array $rows, bool $first_try ): void {
		$this->opens_with      = \StageBridge\WordPress\UnknownFields::to_open_with( $rows );
		$this->opens_first_try = $first_try;
	}

	/**
	 * Remove what other plugins put in these fields while an Undo made it again.
	 *
	 * @param string                                 $local_key Post ID.
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 * @param bool                                   $just_made Whether this very request made it.
	 */
	public function clear_unknown_fields( string $local_key, array $rows, bool $just_made ): bool {
		$own = $this->own_fields( (int) $local_key );
		return null === $own || \StageBridge\WordPress\UnknownFields::clear( 'post', (int) $local_key, $rows, $own, $just_made );
	}

	/**
	 * Put those it does not have back.
	 *
	 * @param string                                 $local_key Post ID.
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 */
	public function restore_unknown_fields( string $local_key, array $rows ): void {
		\StageBridge\WordPress\UnknownFields::write( 'post', (int) $local_key, $rows );
	}

	/**
	 * Fields the adapter writes itself, or null when only the plugin whose posts these are knows them.
	 *
	 * @param int $id Post ID.
	 * @return string[]|null
	 */
	protected function own_fields( int $id ): ?array {
		return $this->discovery_meta_keys( (string) get_post_type( $id ) );
	}

	/**
	 * Fields write() always sets or removes itself because they hold the number of something the payload names, or a
	 * file's place. Exactly those, for this kind of post alone: on another kind the same name is another plugin's.
	 *
	 * @return string[]
	 */
	protected function written_fields(): array {
		return array();
	}
}
