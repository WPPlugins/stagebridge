<?php
/**
 * References waiting for their target.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\Answered;
use StageBridge\Database\SureOption;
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
				$all  = $this->option();
				$refs = is_array( $all ) ? ( $all[ $key ] ?? array() ) : array();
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
	 * The records of all options, read the same way.
	 *
	 * @return mixed
	 * @throws \RuntimeException When the database did not answer.
	 */
	private function option() {
		try {
			return Answered::by(
				static function () {
					return get_option( self::OPTION, array() );
				}
			);
		} catch ( \RuntimeException $e ) {
			SureOption::forget( self::OPTION );
			throw $e;
		}
	}

	/**
	 * Replace the waiting references of one resource. An empty list removes the record.
	 *
	 * @param string                      $kind One of the KIND_* constants or a registered post meta kind.
	 * @param string                      $key  Post ID, term ID or option name.
	 * @param array<string, list<string>> $refs UUIDs per payload field.
	 */
	public function set( string $kind, string $key, array $refs ): void {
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
					update_post_meta( (int) $key, $meta_key ?? self::META_KEY, $refs );
				}
				return;
			case self::KIND_TERM:
				if ( array() === $refs ) {
					delete_term_meta( (int) $key, self::META_KEY );
				} else {
					update_term_meta( (int) $key, self::META_KEY, $refs );
				}
				return;
			default:
				// One setting holds the records of all: an older copy would drop what others wait for.
				StoredOption::read_again( self::OPTION );
				$all = $this->option();
				$all = is_array( $all ) ? $all : array();
				if ( array() === $refs ) {
					if ( ! isset( $all[ $key ] ) ) {
						return;
					}
					unset( $all[ $key ] );
				} else {
					$all[ $key ] = $refs;
				}
				update_option( self::OPTION, $all, false );
		}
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
	 * A resource just arrived: write everything that waited for it again.
	 *
	 * Every waiting resource is tried, also after one of them failed; the failures
	 * are then thrown once, combined (see CombinesPendingFailures).
	 *
	 * @param string $uuid UUID of the resource that arrived.
	 * @throws \Exception When a waiting resource could not be written again.
	 */
	public function resolve( string $uuid ): void {
		if ( $this->resolving ) {
			return;
		}
		$this->resolving = true;

		$failures = array();
		try {
			foreach ( $this->waiting( $uuid ) as $kind => $keys ) {
				foreach ( $keys as $key ) {
					foreach ( $this->handlers[ $kind ] ?? array() as $handler ) {
						try {
							if ( $handler instanceof ResourceAdapter ) {
								// Written whole, from what is read now and without a copy: never from what a cache holds.
								PostCaches::read_again( $handler, (string) $key );
							}
							if ( $handler->rewrite_pending( $key ) ) {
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
		}
		if ( array() !== $failures ) {
			throw self::combined( $failures ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The handlers' own failures, escaped where shown.
		}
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
	 * Resources waiting for a UUID.
	 *
	 * @param string $uuid Resource UUID.
	 * @return array<string, list<string>> Local keys per kind.
	 * @throws \RuntimeException When the database did not answer.
	 */
	private function waiting( string $uuid ): array {
		global $wpdb;

		$like = '%' . $wpdb->esc_like( $uuid ) . '%';

		$posts = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
			$wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $wpdb->postmeta, self::META_KEY, $like )
		);
		Answered::check( $wpdb );
		$terms = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
			$wpdb->prepare( 'SELECT term_id FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $wpdb->termmeta, self::META_KEY, $like )
		);
		Answered::check( $wpdb );

		$extra = array();
		foreach ( $this->post_meta_kinds as $kind => $meta_key ) {
			if ( isset( $this->post_meta_active[ $kind ] ) && ! ( $this->post_meta_active[ $kind ] )() ) {
				continue;
			}
			$extra[ $kind ] = array_map(
				'strval',
				$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
					$wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $wpdb->postmeta, $meta_key, $like )
				)
			);
			Answered::check( $wpdb );
		}

		$options = array();
		$all     = $this->option();
		foreach ( is_array( $all ) ? $all : array() as $name => $refs ) {
			if ( false !== strpos( (string) wp_json_encode( $refs ), $uuid ) ) {
				$options[] = (string) $name;
			}
		}

		return array(
			self::KIND_POST   => array_map( 'strval', $posts ),
			self::KIND_TERM   => array_map( 'strval', $terms ),
			self::KIND_OPTION => $options,
		) + $extra;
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
