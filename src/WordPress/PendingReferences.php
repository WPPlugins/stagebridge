<?php
/**
 * References waiting for their target.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\Answer;
use StageBridge\Database\Answered;
use StageBridge\Database\Unanswered;
use StageBridge\Kernel\Contracts\ResourceAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers references that pointed at resources not yet on this site.
 *
 * A post can arrive before its parent page, an attachment before the post it
 * belongs to, or a reference can point at a resource whose item was skipped
 * as a conflict. The adapter then writes an empty local value and records the
 * UUID here. Its export reports the recorded UUID for the empty value, so the
 * fingerprint still matches the source and verification passes.
 *
 * When the target is applied later, resolve() finds every resource waiting
 * for it and asks its adapter to write it again with the real local ID.
 *
 * Posts and terms keep the record in their own meta. Options share one
 * option, keyed by option name. An adapter that keeps a second resource on
 * a post, such as an Elementor design, registers a kind of its own with its
 * own post meta key, so the post's record and its record never overwrite
 * each other.
 */
final class PendingReferences {

	public const KIND_POST   = 'post';
	public const KIND_TERM   = 'term';
	public const KIND_OPTION = 'option';

	public const META_KEY = '_stagebridge_pending_refs';
	public const OPTION   = 'stagebridge_pending_option_refs';

	/**
	 * Key in a record that names the pair whose UUIDs it holds. It is no payload field: get() leaves it out.
	 */
	public const PAIR_KEY = '__pair';

	/**
	 * Pair whose identities this site uses, or 0 when none is known.
	 *
	 * @var int
	 */
	private $pair_id;

	/**
	 * Adapters per kind.
	 *
	 * @var array<string, list<RewritesPending>>
	 */
	private $handlers = array();

	/**
	 * Extra kinds kept in post meta, and their meta keys.
	 *
	 * @var array<string, string>
	 */
	private $post_meta_kinds = array();

	/**
	 * Optional activity checks of extra kinds: a kind whose plugin is inactive
	 * on this site is not looked up.
	 *
	 * @var array<string, callable():bool>
	 */
	private $post_meta_active = array();

	/**
	 * Whether resolve() is running, so rewrites do not cascade.
	 *
	 * @var bool
	 */
	private $resolving = false;

	/**
	 * Options tables whose database was asked in this request which options wait, and whether it had a list.
	 *
	 * @var array<string, bool>
	 */
	private $known = array();

	/**
	 * The options that wait, as read before the write whose arrival is being resolved. Null outside of it.
	 *
	 * @var array<mixed>|null
	 */
	private $held = null;

	/**
	 * Constructor.
	 *
	 * A live site with several staging sites keeps the UUIDs of one pair in each record (Pro 1.2). Another
	 * pair cannot resolve them, so for it the record does not exist and the empty value is what live holds.
	 *
	 * @param int $pair_id Pair whose identities this site uses, or 0 when none is known.
	 */
	public function __construct( int $pair_id = 0 ) {
		$this->pair_id = $pair_id;
	}

	/**
	 * Register an adapter that rewrites waiting resources of a kind.
	 *
	 * @param string          $kind    One of the KIND_* constants.
	 * @param RewritesPending $handler Adapter.
	 */
	public function register( string $kind, RewritesPending $handler ): void {
		$this->handlers[ $kind ][] = $handler;
	}

	/**
	 * Add a kind whose records live in their own post meta key.
	 *
	 * @param string               $kind     Kind name.
	 * @param string               $meta_key Post meta key, starting with _stagebridge so it is never synchronized.
	 * @param callable():bool|null $active   Optional cheap check, asked only when a resource arrives,
	 *                                       of whether the kind's plugin is active on this site.
	 * @throws \InvalidArgumentException When the meta key is not a StageBridge key.
	 */
	public function register_post_meta_kind( string $kind, string $meta_key, ?callable $active = null ): void {
		if ( 0 !== strpos( $meta_key, '_stagebridge_' ) ) {
			throw new \InvalidArgumentException( 'Waiting references are kept in _stagebridge_ meta keys.' );
		}
		$this->post_meta_kinds[ $kind ] = $meta_key;
		unset( $this->post_meta_active[ $kind ] );
		if ( null !== $active ) {
			$this->post_meta_active[ $kind ] = $active;
		}
	}

	/**
	 * Waiting references of one resource.
	 *
	 * @param string $kind One of the KIND_* constants or a registered post meta kind.
	 * @param string $key  Post ID, term ID or option name.
	 * @return array<string, list<string>> UUIDs per payload field.
	 */
	public function get( string $kind, string $key ): array {
		$refs = $this->stored( $kind, $key );
		if ( $this->pair_id > 0 && isset( $refs[ self::PAIR_KEY ] ) && (int) $refs[ self::PAIR_KEY ] !== $this->pair_id ) {
			// Another staging site's record. A record from before 1.2 carries no pair and counts for every one.
			return array();
		}
		$clean = array();
		foreach ( $refs as $field => $uuids ) {
			if ( self::PAIR_KEY === $field ) {
				continue;
			}
			if ( is_array( $uuids ) ) {
				$clean[ (string) $field ] = array_values( array_filter( $uuids, 'is_string' ) );
			}
		}
		return $clean;
	}

	/**
	 * The record of one resource as it is stored, with its pair.
	 *
	 * @param string $kind Kind.
	 * @param string $key  Post ID, term ID or option name.
	 * @return array<mixed>
	 */
	private function stored( string $kind, string $key ): array {
		$meta_key = $this->post_meta_key( $kind );
		switch ( null === $meta_key ? $kind : self::KIND_POST ) {
			case self::KIND_POST:
				$refs = $this->meta( 'post', (int) $key, $meta_key ?? self::META_KEY );
				break;
			case self::KIND_TERM:
				$refs = $this->meta( 'term', (int) $key, self::META_KEY );
				break;
			default:
				$refs = $this->options()[ $key ] ?? array();
		}
		return is_array( $refs ) ? $refs : array();
	}

	/**
	 * A record kept in the meta of a post or term. WordPress keeps "no meta" when the database did not answer, so
	 * that is dropped before the item stops.
	 *
	 * @param string $type     Post or term.
	 * @param int    $id       Post or term ID.
	 * @param string $meta_key Meta key.
	 * @return mixed
	 * @throws \RuntimeException When the database did not answer.
	 */
	private function meta( string $type, int $id, string $meta_key ) {
		try {
			return Answered::by(
				static function () use ( $type, $id, $meta_key ) {
					return get_metadata( $type, $id, $meta_key, true );
				}
			);
		} catch ( \RuntimeException $e ) {
			wp_cache_delete( (string) $id, $type . '_meta' );
			throw $e;
		}
	}

	/**
	 * Replace the waiting references of one resource. An empty list removes the record.
	 *
	 * @param string                      $kind One of the KIND_* constants or a registered post meta kind.
	 * @param string                      $key  Post ID, term ID or option name.
	 * @param array<string, list<string>> $refs UUIDs per payload field.
	 * @param array<mixed>|null           $all  For an option already written: what waiting_options() said before that.
	 */
	public function set( string $kind, string $key, array $refs, ?array $all = null ): void {
		global $wpdb;
		unset( $refs[ self::PAIR_KEY ] );
		if ( array() !== $refs ) {
			// A write that knows no pair (a restore) keeps the pair the record already names.
			$pair = $this->pair_id > 0 ? $this->pair_id : (int) ( $this->stored( $kind, $key )[ self::PAIR_KEY ] ?? 0 );
			if ( $pair > 0 ) {
				$refs[ self::PAIR_KEY ] = $pair;
			}
		}
		$meta_key = $this->post_meta_key( $kind );
		switch ( null === $meta_key ? $kind : self::KIND_POST ) {
			case self::KIND_POST:
				if ( array() === $refs ) {
					delete_post_meta( (int) $key, $meta_key ?? self::META_KEY );
				} else {
					update_post_meta( (int) $key, $meta_key ?? self::META_KEY, wp_slash( $refs ) );
				}
				return;
			case self::KIND_TERM:
				if ( array() === $refs ) {
					delete_term_meta( (int) $key, self::META_KEY );
				} else {
					update_term_meta( (int) $key, self::META_KEY, wp_slash( $refs ) );
				}
				return;
			default:
				$all = $all ?? $this->waiting_options();
				if ( array() === $refs ) {
					if ( ! isset( $all[ $key ] ) ) {
						return;
					}
					unset( $all[ $key ] );
				} else {
					$all[ $key ] = $refs;
				}
				update_option( self::OPTION, $all, false );
				// From here on there is a list, so an earlier "there is none" says nothing any more.
				$this->known[ $wpdb->options ] = true;
				if ( null !== $this->held ) {
					$this->held = $all;
				}
		}
	}

	/**
	 * Every option that waits, asked from the database itself, for a caller that saves the whole list again. Ask
	 * before the option is written: after it, a question without an answer would fail what is already there.
	 *
	 * @return array<mixed>
	 * @throws \StageBridge\Recovery\DatabaseFailure When the database did not answer.
	 */
	public function waiting_options(): array {
		if ( null !== $this->held ) {
			return $this->held;
		}
		$all = Answer::option( self::OPTION );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * Every option that waits, for reading. A lasting object cache can keep an older list, or "no such option", and a
	 * setting it does not name would stay without its page for good. So the database is asked once per site, then what
	 * WordPress remembers is right.
	 *
	 * @return array<mixed>
	 * @throws \StageBridge\Recovery\DatabaseFailure When the database did not answer.
	 */
	private function options(): array {
		global $wpdb;
		if ( null !== $this->held ) {
			return $this->held;
		}
		try {
			$all = isset( $this->known[ $wpdb->options ] ) ? get_option( self::OPTION ) : false;
		} catch ( Unanswered $e ) {
			// The guard on staging's values stops a refused read. Asked right after a write that must not fail it: when the
			// database said earlier that there is no list, that still holds, and else it is asked again below.
			$all = false;
		}
		if ( false === $all && ( $this->known[ $wpdb->options ] ?? true ) ) {
			// Not asked yet, or a list that was there is not: WordPress remembers a refused read as "no such option".
			$all = Answer::option( self::OPTION );

			$this->known[ $wpdb->options ] = null !== $all;
		}
		return is_array( $all ) ? $all : array();
	}

	/**
	 * Whether anything on this site waits for the resource of a UUID: a post, term or option that
	 * refers to it and was written before the resource arrived here under that UUID.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function waits_for( string $uuid ): bool {
		foreach ( $this->waiting( $uuid ) as $keys ) {
			if ( array() !== $keys ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every UUID a post, term or option on this site waits for, as keys, for the pair of this site.
	 *
	 * Only references of their own: a tag kept for a picture (HeldTags) can name a page that is linked already. The
	 * records are searched as they are stored, where a reference is a text of 36 letters, and never built. A post in
	 * the trash, or a post or term of a type nobody registers, is left out: nothing can write it, so the item would fail
	 * in every job.
	 *
	 * @return array<string, true>
	 * @throws \StageBridge\Recovery\DatabaseFailure When the database did not answer.
	 */
	public function waited(): array {
		global $wpdb;
		$kinds   = array_values( $this->post_kinds() );
		$records = array();
		$posts   = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
			$wpdb->prepare( 'SELECT m.meta_value, p.post_type FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key IN (' . implode( ', ', array_fill( 0, count( $kinds ), '%s' ) ) . ') AND p.post_status <> %s', array_merge( array( $wpdb->postmeta, $wpdb->posts ), $kinds, array( 'trash' ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each key.
			ARRAY_N
		);
		Answer::sure( $wpdb );
		foreach ( $posts as $post ) {
			// In the trash, or of a type whose plugin is off, it cannot be written, so it waits until it is back.
			if ( post_type_exists( (string) $post[1] ) ) {
				$records[] = (string) $post[0];
			}
		}
		$terms = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
			$wpdb->prepare( 'SELECT m.meta_value, t.taxonomy FROM %i m JOIN %i t ON t.term_id = m.term_id WHERE m.meta_key = %s', $wpdb->termmeta, $wpdb->term_taxonomy, self::META_KEY ),
			ARRAY_N
		);
		Answer::sure( $wpdb );
		foreach ( $terms as $term ) {
			if ( taxonomy_exists( (string) $term[1] ) ) {
				$records[] = (string) $term[0];
			}
		}
		foreach ( array_keys( $this->options() ) as $name ) {
			$records[] = (string) maybe_serialize( $this->get( self::KIND_OPTION, (string) $name ) );
		}
		$waited = array();
		foreach ( $records as $record ) {
			if ( $this->pair_id > 0 && 1 === preg_match( '/s:' . strlen( self::PAIR_KEY ) . ':"' . self::PAIR_KEY . '";i:(\d+);/', (string) $record, $pair ) && (int) $pair[1] !== $this->pair_id ) {
				continue;
			}
			preg_match_all( '/s:36:"([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})";/', (string) $record, $found );
			$waited += array_fill_keys( $found[1], true );
		}
		return $waited;
	}

	/**
	 * What waits for a resource that is about to be written, for resolve(). Asked before the write: when the database
	 * gives no answer nothing was changed yet. Asked after it, the item would fail with its content already there,
	 * and Undo offers no failed item.
	 *
	 * @param string $uuid UUID of the resource that is about to be written.
	 * @return array{keys: array<string, list<string>>, options: array<mixed>|null}
	 * @throws \StageBridge\Recovery\DatabaseFailure When the database did not answer.
	 */
	public function before_arrival( string $uuid ): array {
		if ( $this->resolving ) {
			return array(
				'keys'    => array(),
				'options' => null,
			);
		}
		$keys = $this->waiting( $uuid );
		return array(
			'keys'    => $keys,
			// The rewrite of an option saves the whole list again, so the list is read here too.
			'options' => array() === $keys[ self::KIND_OPTION ] ? null : $this->waiting_options(),
		);
	}

	/**
	 * A resource just arrived: write everything that waited for it again.
	 *
	 * Every waiting resource is tried, also after one of them failed; the failures
	 * are then thrown once, combined (see CombinesPendingFailures).
	 *
	 * @param string     $uuid  UUID of the resource that arrived.
	 * @param array|null $asked What before_arrival() said before it was written, or null to ask now.
	 * @param string     $kind  Its own kind, KIND_POST or KIND_TERM: it can name itself since the write.
	 * @param string     $key   Its local key.
	 * @phpstan-param array{keys: array<string, list<string>>, options: array<mixed>|null}|null $asked
	 * @throws \Exception When a waiting resource could not be written again.
	 */
	public function resolve( string $uuid, ?array $asked = null, string $kind = '', string $key = '' ): void {
		if ( $this->resolving ) {
			return;
		}
		$asked           = $asked ?? $this->before_arrival( $uuid );
		$waiting         = '' === $key ? $asked['keys'] : $this->with_itself( $asked['keys'], $uuid, $kind, $key );
		$this->resolving = true;
		$this->held      = $asked['options'];

		$failures = array();
		try {
			foreach ( $waiting as $waiting_kind => $keys ) {
				foreach ( $keys as $waiting_key ) {
					foreach ( $this->handlers[ $waiting_kind ] ?? array() as $handler ) {
						try {
							if ( $handler instanceof ResourceAdapter ) {
								// Written whole, from what is read now and without a copy: never from what a cache holds.
								PostCaches::read_again( $handler, (string) $waiting_key );
							}
							if ( $handler->rewrite_pending( $waiting_key ) ) {
								break;
							}
						} catch ( \Exception $failure ) {
							// Every other waiting resource still gets its rewrite; the arrival fails once at the end.
							$failures[] = $failure;
							break;
						}
					}
				}
			}
		} finally {
			$this->resolving = false;
			$this->held      = null;
		}
		if ( array() !== $failures ) {
			throw self::combined( $failures ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The handlers' own failures, escaped where shown.
		}
	}

	/**
	 * What waited before the write, and the resource itself when it names itself since.
	 *
	 * @param array<string, list<string>> $waiting Local keys per kind.
	 * @param string                      $uuid    UUID of the resource that arrived.
	 * @param string                      $kind    KIND_POST or KIND_TERM.
	 * @param string                      $key     Its local key.
	 * @return array<string, list<string>>
	 */
	private function with_itself( array $waiting, string $uuid, string $kind, string $key ): array {
		foreach ( self::KIND_POST === $kind ? array_merge( array( $kind ), array_keys( $this->post_meta_kinds ) ) : array( $kind ) as $own ) {
			if ( isset( $this->post_meta_active[ $own ] ) && ! ( $this->post_meta_active[ $own ] )() ) {
				continue;
			}
			if ( ! in_array( $key, $waiting[ $own ] ?? array(), true ) && false !== strpos( (string) wp_json_encode( $this->stored( $own, $key ) ), $uuid ) ) {
				$waiting[ $own ][] = $key;
			}
		}
		return $waiting;
	}

	/**
	 * One failure for every rewrite that failed: failures of a class that combines
	 * (CombinesPendingFailures) become one; a single failure is thrown as it is.
	 *
	 * @param \Exception[] $failures Failures, in order.
	 * @return \Exception
	 */
	private static function combined( array $failures ): \Exception {
		if ( 1 === count( $failures ) ) {
			return $failures[0];
		}
		foreach ( $failures as $failure ) {
			if ( $failure instanceof \StageBridge\Kernel\DestinationChanged ) {
				// The executor turns this into a late conflict; it must reach it as it is.
				return $failure;
			}
		}
		$groups = array();
		foreach ( $failures as $failure ) {
			$groups[ get_class( $failure ) ][] = $failure;
		}
		$parts = array();
		foreach ( $groups as $class => $group ) {
			if ( is_subclass_of( $class, CombinesPendingFailures::class ) ) {
				$parts[] = $class::combine( $group );
			} else {
				foreach ( $group as $failure ) {
					$parts[] = $failure;
				}
			}
		}
		if ( 1 === count( $parts ) ) {
			return $parts[0];
		}
		$messages = array();
		foreach ( $parts as $part ) {
			$messages[] = $part->getMessage();
		}
		return new \RuntimeException( implode( ' ', array_values( array_unique( $messages ) ) ), 0, $failures[0] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages of the failures themselves, escaped where shown.
	}

	/**
	 * Meta key of every kind kept in post meta whose plugin is active, by kind.
	 *
	 * @return array<string, string>
	 */
	private function post_kinds(): array {
		$kinds = array( self::KIND_POST => self::META_KEY );
		foreach ( $this->post_meta_kinds as $kind => $meta_key ) {
			if ( ! isset( $this->post_meta_active[ $kind ] ) || ( $this->post_meta_active[ $kind ] )() ) {
				$kinds[ $kind ] = $meta_key;
			}
		}
		return $kinds;
	}

	/**
	 * Resources waiting for a UUID.
	 *
	 * @param string $uuid Resource UUID.
	 * @return array<string, list<string>> Local keys per kind.
	 * @throws \StageBridge\Recovery\DatabaseFailure When the database did not answer: what waits would stay without its link for good.
	 */
	private function waiting( string $uuid ): array {
		global $wpdb;

		$like = '%' . $wpdb->esc_like( $uuid ) . '%';

		$kinds = $this->post_kinds();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
			$wpdb->prepare( 'SELECT meta_id, post_id, meta_key FROM %i WHERE meta_key IN (' . implode( ', ', array_fill( 0, count( $kinds ), '%s' ) ) . ') AND meta_value LIKE %s', array_merge( array( $wpdb->postmeta ), array_values( $kinds ), array( $like ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each key.
			ARRAY_A
		);
		Answer::sure( $wpdb );
		$terms = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
			$wpdb->prepare( 'SELECT term_id FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $wpdb->termmeta, self::META_KEY, $like )
		);
		Answer::sure( $wpdb );

		// Sorted here: an ORDER BY could make the database walk the whole table instead of the index of the keys.
		$rows  = array_column( (array) $rows, null, 'meta_id' );
		$found = array_fill_keys( array_keys( $kinds ), array() );
		ksort( $rows, SORT_NUMERIC );
		foreach ( $rows as $row ) {
			foreach ( array_keys( $kinds, $row['meta_key'], true ) as $kind ) {
				$found[ $kind ][] = (string) $row['post_id'];
			}
		}

		$options = array();
		foreach ( $this->options() as $name => $refs ) {
			if ( false !== strpos( (string) wp_json_encode( $refs ), $uuid ) ) {
				$options[] = (string) $name;
			}
		}

		return array(
			self::KIND_POST   => $found[ self::KIND_POST ],
			self::KIND_TERM   => array_map( 'strval', $terms ),
			self::KIND_OPTION => $options,
		) + $found;
	}

	/**
	 * Post meta key of a registered extra kind, or null for the built in kinds.
	 *
	 * @param string $kind Kind.
	 */
	private function post_meta_key( string $kind ): ?string {
		return $this->post_meta_kinds[ $kind ] ?? null;
	}
}
