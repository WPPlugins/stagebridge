<?php
/**
 * Base for resources stored as terms.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Database\Answered;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\ChangedWhileStopped;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\WordPress\AddressHolder;
use StageBridge\WordPress\CharacterForms;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\PendingReferences;
use StageBridge\WordPress\PostCaches;
use StageBridge\WordPress\RewritesPending;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Discovery, fingerprints, idempotent apply and removal for term backed resources.
 *
 * The local key is the term ID.
 */
abstract class TermRecords implements \StageBridge\Kernel\Contracts\KnowsUnregistered, ResourceAdapter, \StageBridge\Kernel\Contracts\KeyedByRowId, RewritesPending, \StageBridge\Kernel\Contracts\ProvesCreation, \StageBridge\Kernel\Contracts\FindsOwnCreation, \StageBridge\Kernel\Contracts\PagesDiscovery, \StageBridge\Kernel\Contracts\KnowsFirstAttempt, \StageBridge\Kernel\Contracts\MendsStoppedWrite, \StageBridge\Kernel\Contracts\ReadsTogether, \StageBridge\Kernel\Contracts\ResumesRemoval, \StageBridge\Kernel\Contracts\KnowsHalfRemoved, \StageBridge\Kernel\Contracts\KeepsUnknownFields {
	use WarmsPages;

	/**
	 * Operation that created the term.
	 */
	public const OPERATION_META = '_stagebridge_op';

	/**
	 * Operation whose next apply() is its first attempt (KnowsFirstAttempt), '' for none.
	 *
	 * @var string
	 */
	private $first_attempt = '';

	/**
	 * Last operation that finished writing the term.
	 */
	public const APPLIED_META = '_stagebridge_applied_op';

	/**
	 * The site.
	 *
	 * @var LocalSite
	 */
	protected $site;

	/**
	 * Constructor.
	 *
	 * @param LocalSite $site The site.
	 */
	public function __construct( LocalSite $site ) {
		$this->site = $site;
		$site->pending()->register( PendingReferences::KIND_TERM, $this );
	}

	/**
	 * The local key is a term ID.
	 */
	public function id_space(): string {
		return \StageBridge\Kernel\IdSpaces::TERMS;
	}

	/**
	 * A term is a resource of one adapter of terms only.
	 */
	public function owns_rows(): bool {
		return true;
	}

	/**
	 * Whether this adapter manages the term.
	 *
	 * @param \WP_Term $term Term.
	 */
	abstract protected function owns( \WP_Term $term ): bool;

	/**
	 * Term IDs to discover, in dependency order.
	 *
	 * @return list<int>
	 */
	abstract protected function discovery_ids(): array;

	/**
	 * Portable payload, before URL tokens.
	 *
	 * @param \WP_Term                    $term    Term.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	abstract protected function read( \WP_Term $term, array $pending ): array;

	/**
	 * Write a payload and return the term ID.
	 *
	 * @param \WP_Term|null        $existing   Term to replace, or null to create.
	 * @param array<string, mixed> $payload    Payload with this site's URLs.
	 * @param Unresolved           $unresolved Collects references not here yet.
	 */
	abstract protected function write( ?\WP_Term $existing, array $payload, Unresolved $unresolved ): int;

	/**
	 * Delete the term.
	 *
	 * @param \WP_Term $term Term.
	 */
	abstract protected function delete( \WP_Term $term ): void;

	/**
	 * Every managed term.
	 *
	 * @return \Generator<int, DiscoveredResource>
	 */
	public function discover(): iterable {
		return $this->discover_ids( $this->discovery_ids() );
	}

	/**
	 * Terms page their discovery, like posts do: a site can hold tens of
	 * thousands of tags.
	 */
	public function pages_discovery(): bool {
		return true;
	}

	/**
	 * Term IDs discover() reads, in its order: parents first.
	 *
	 * @return list<string>
	 */
	public function discovery_keys(): array {
		return array_map( 'strval', $this->discovery_ids() );
	}

	/**
	 * What discover() yields for these term IDs.
	 *
	 * @param string[] $keys Term IDs from discovery_keys().
	 * @return \Generator<int, DiscoveredResource>
	 */
	public function discover_keys( array $keys ): iterable {
		return $this->discover_ids( array_map( 'intval', $keys ) );
	}

	/**
	 * Which of these term IDs this adapter manages.
	 *
	 * @param string[] $keys Term IDs from discovery_keys().
	 * @return list<string>
	 */
	public function discovers( array $keys ): array {
		$found = array();
		foreach ( array_chunk( array_map( 'intval', $keys ), 250 ) as $chunk ) {
			_prime_term_caches( $chunk, false );
			foreach ( $chunk as $id ) {
				$term = self::term_of( $id );
				if ( $term instanceof \WP_Term && $this->owns( $term ) ) {
					$found[] = (string) $id;
				}
			}
			PostCaches::forget_terms( $chunk );
		}
		return $found;
	}

	/**
	 * Managed terms among these IDs, a chunk at a time.
	 *
	 * @param int[] $ids Term IDs.
	 * @return \Generator<int, DiscoveredResource>
	 */
	private function discover_ids( array $ids ): \Generator {
		foreach ( array_chunk( $ids, 250 ) as $chunk ) {
			PostCaches::load_meta( 'term', $chunk );
			$this->prime_page( $chunk );
			foreach ( $chunk as $id ) {
				$term = self::term_of( $id );
				if ( $term instanceof \WP_Term && $this->owns( $term ) ) {
					yield new DiscoveredResource( (string) $id, Fingerprint::of( $this->payload( $term ) ) );
				}
			}
			PostCaches::forget_terms( $chunk );
		}
	}

	/**
	 * A term of the list, null when it is gone since. Without an answer the list stops: a term left out of it counts
	 * as deleted.
	 *
	 * @param int $id Term ID.
	 * @return \WP_Term|\WP_Error|null
	 */
	private static function term_of( int $id ) {
		return Answered::by(
			static function () use ( $id ) {
				return get_term( $id );
			}
		);
	}

	/**
	 * Load what the payloads of a page of terms read besides their meta, before discovery reads them.
	 *
	 * @param int[] $ids Term IDs of the page.
	 */
	protected function prime_page( array $ids ): void {
	}

	/**
	 * Load the rows and meta of terms that are read next.
	 *
	 * @param string[] $keys Term IDs.
	 */
	public function warm( array $keys ): void {
		$ids = self::row_ids( $keys );
		if ( count( $ids ) > 1 ) {
			_prime_term_caches( $ids, false );
			\StageBridge\WordPress\PostCaches::load_meta( 'term', $ids );
		}
	}

	/**
	 * Current fingerprint, or null when the term is gone.
	 *
	 * @param string $local_key Term ID.
	 */
	public function fingerprint( string $local_key ): ?string {
		$term = $this->load( $local_key );
		return null === $term ? null : Fingerprint::of( $this->payload( $term ) );
	}

	/**
	 * Field fingerprints.
	 *
	 * @param string $local_key Term ID.
	 * @return array<string, string>
	 */
	public function field_fingerprints( string $local_key ): array {
		$term = $this->load( $local_key );
		return null === $term ? array() : Fingerprint::fields( $this->payload( $term ) );
	}

	/**
	 * Portable payload.
	 *
	 * @param string $local_key Term ID.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the term is not managed here.
	 */
	public function export( string $local_key ): array {
		$term = $this->load( $local_key );
		if ( null === $term ) {
			throw new \RuntimeException( sprintf( 'No %1$s with local key %2$s.', $this->get_type(), $local_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $this->payload( $term );
	}

	/**
	 * The next apply() of this operation is its first attempt (KnowsFirstAttempt).
	 *
	 * @param string $operation_id Operation ID of the create, '' to forget.
	 */
	public function first_attempt( string $operation_id ): void {
		$this->first_attempt = $operation_id;
	}

	/**
	 * Create or replace a term. Idempotent per operation ID.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Existing term ID, or null to create.
	 * @param array<string, mixed> $payload      Portable payload.
	 * @param string               $operation_id Operation ID.
	 * @throws ChangedWhileStopped When a person changed what an earlier attempt that died left half made.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		$first               = '' !== $operation_id && $this->first_attempt === $operation_id;
		$this->first_attempt = '';
		$existing            = null === $local_key ? null : $this->load( $local_key );
		$began               = false;
		if ( null === $existing && ! $first ) {
			// The first attempt has nothing to find (KnowsFirstAttempt): the lookup reads every marker of the site.
			$existing = $this->created_by( $operation_id );
			$began    = null !== $existing;
		}

		$waiting = $this->site->pending()->before_arrival( $uuid );
		if ( null !== $existing && get_term_meta( $existing->term_id, self::APPLIED_META, true ) === $operation_id ) {
			// Written by an earlier attempt that may have stopped before resolving what waited for it.
			$this->map_identity( $uuid, $existing->term_id, $operation_id );
			$this->site->pending()->resolve( $uuid, $waiting, PendingReferences::KIND_TERM, (string) $existing->term_id );
			return (string) $existing->term_id;
		}
		if ( $began ) {
			$this->go_on_with( $this->payload( $existing ), $payload, $operation_id );
		}

		$unresolved = new Unresolved();
		$payload    = (array) $this->site->tokens()->detokenize( $payload );
		$write      = function () use ( $existing, $payload, $unresolved ): int {
			return $this->write_as_stored( $existing, $payload, $unresolved );
		};
		$id         = null === $existing && '' !== $operation_id ? self::marked_as_made( $operation_id, (string) ( $payload['taxonomy'] ?? 'nav_menu' ), $write ) : $write();

		if ( null === $existing ) {
			update_term_meta( $id, self::OPERATION_META, $operation_id );
		}
		$this->site->pending()->set( PendingReferences::KIND_TERM, (string) $id, $unresolved->all() );
		update_term_meta( $id, self::APPLIED_META, $operation_id );
		clean_term_cache( $id );

		$this->map_identity( $uuid, $id, $operation_id );
		$this->site->pending()->resolve( $uuid, $waiting, PendingReferences::KIND_TERM, (string) $id );

		return (string) $id;
	}

	/**
	 * Write a payload so that its name and description are stored as the source stored them.
	 *
	 * @param \WP_Term|null        $existing   Term to replace, or null to create.
	 * @param array<string, mixed> $payload    Payload with this site's URLs.
	 * @param Unresolved           $unresolved Collects references not here yet.
	 */
	private function write_as_stored( ?\WP_Term $existing, array $payload, Unresolved $unresolved ): int {
		return CharacterForms::kept(
			$payload,
			function () use ( $existing, $payload, $unresolved ): int {
				return $this->write( $existing, $payload, $unresolved );
			}
		);
	}

	/**
	 * Stop when a person changed a half made term. Its rows were written in full as it was made, so they hold what the
	 * write gives them. What comes after them, its meta and the places of a menu, is there or not yet.
	 *
	 * @param array<string, mixed> $now          Payload now.
	 * @param array<string, mixed> $target       Payload written.
	 * @param string               $operation_id Operation ID.
	 * @throws ChangedWhileStopped When it holds anything else.
	 */
	private function go_on_with( array $now, array $target, string $operation_id ): void {
		$slug = (string) ( $target['slug'] ?? '' );
		$same = ( $now['name'] ?? '' ) === ( $target['name'] ?? '' ) && ( $now['description'] ?? '' ) === ( $target['description'] ?? '' )
			// Made without an address, or under a free one while another term had its own (TakenAddress).
			&& ( '' === $slug || in_array( $now['slug'] ?? '', array( $slug, AddressHolder::free( $slug, $operation_id ) ), true ) );
		if ( ( $now['parent'] ?? null ) !== ( $target['parent'] ?? null ) ) {
			// A parent that is not on this site yet is written as none.
			$same = $same && null === ( $now['parent'] ?? null ) && is_string( $target['parent'] ?? null ) && null === $this->site->references()->local_term( $target['parent'] );
		}
		// The same for a picture, and one is written after the row.
		$same = $same && in_array( $now['picture'] ?? null, array( null, $target['picture'] ?? null ), true );
		foreach ( array( 'meta', 'locations' ) as $field ) {
			foreach ( is_array( $now[ $field ] ?? null ) ? $now[ $field ] : array() as $key => $values ) {
				foreach ( (array) $values as $value ) {
					$same = $same && in_array( $value, (array) ( $target[ $field ][ $key ] ?? array() ), true );
				}
			}
		}
		if ( ! $same ) {
			throw ChangedWhileStopped::now();
		}
	}

	/**
	 * Record the term of a UUID. A term this operation created is new, so an older mapping of its id is stale.
	 *
	 * @param string $uuid         Resource UUID.
	 * @param int    $id           Term ID.
	 * @param string $operation_id Operation ID.
	 */
	private function map_identity( string $uuid, int $id, string $operation_id ): void {
		if ( '' !== $operation_id && get_term_meta( $id, self::OPERATION_META, true ) === $operation_id ) {
			$this->site->references()->map_created( $uuid, $this->get_type(), (string) $id );
			return;
		}
		$this->site->references()->map( $uuid, $this->get_type(), (string) $id );
	}

	/**
	 * Delete the term. A term that is already gone is left alone.
	 *
	 * @param string $local_key    Term ID.
	 * @param string $operation_id Operation ID.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		$term = $this->load( $local_key );
		if ( null !== $term ) {
			$this->delete( $term );
		}
	}

	/**
	 * Have WordPress make its list of child terms again (category_children). It does so last, after a term was saved
	 * under another parent or deleted, so a request that died before that leaves a list nothing else renews.
	 *
	 * @param string                $local_key Term ID.
	 * @param array<string, string> $mark      Mark, unused.
	 */
	public function mend_write( string $local_key, array $mark ): void {
		clean_term_cache( (int) $local_key );
		$term = $this->load( $local_key );
		foreach ( null === $term ? get_taxonomies( array( 'hierarchical' => true ) ) : array( $term->taxonomy ) as $taxonomy ) {
			if ( is_taxonomy_hierarchical( $taxonomy ) ) {
				clean_taxonomy_cache( $taxonomy );
			}
		}
	}

	/**
	 * A term is there or gone, never in between. But a request that died right after WordPress deleted it leaves
	 * it in a persistent object cache, where it would be deleted again and fail. Only that copy is dropped here,
	 * for this is asked before every removal: WordPress's list of child terms is made again where a removal was
	 * cut off (mend_write()), and by WordPress at the end of one that was not.
	 *
	 * @param string $local_key Term ID.
	 */
	public function rest_of_removal( string $local_key ): bool {
		wp_cache_delete( $local_key, 'terms' );
		return false;
	}

	/**
	 * Its row is whole until WordPress deletes it, after its fields: only what is kept in fields may be missing.
	 *
	 * @param string                                      $local_key Term ID.
	 * @param array<string, mixed>                        $payload   Payload of the copy.
	 * @param list<array{0: string, 1: string|null}>|null $fields    Its fields of other plugins, null when the copy names none.
	 */
	public function half_removed( string $local_key, array $payload, ?array $fields ): bool {
		$term = $this->load( $local_key );
		if ( null === $term ) {
			return false;
		}
		$now  = $this->payload( $term );
		$less = false;
		foreach ( $payload + $now as $field => $unused ) {
			$is  = $now[ $field ] ?? null;
			$was = $payload[ $field ] ?? null;
			if ( $is === $was ) {
				continue;
			}
			if ( 'meta' === $field && is_array( $is ) && is_array( $was ) ) {
				foreach ( $is as $key => $values ) {
					if ( array() !== array_udiff( (array) $values, (array) ( $was[ $key ] ?? array() ), array( self::class, 'in_order' ) ) ) {
						return false;
					}
				}
			} elseif ( 'picture' !== $field || null !== $is ) {
				return false;
			}
			$less = true;
		}
		if ( null === $fields ) {
			return $less;
		}
		$left = $fields;
		foreach ( $this->unknown_fields( $local_key ) as $row ) {
			$at = array_search( $row, $left, true );
			if ( false === $at ) {
				return false;
			}
			unset( $left[ $at ] );
		}
		return $less || array() !== $left;
	}

	/**
	 * Order of two values of any kind.
	 *
	 * @param mixed $one   Value.
	 * @param mixed $other Value.
	 */
	private static function in_order( $one, $other ): int {
		return strcmp( (string) wp_json_encode( $one ), (string) wp_json_encode( $other ) );
	}

	/**
	 * Write a waiting term again so references that arrived since are filled in.
	 *
	 * @param string $local_key Term ID.
	 */
	public function rewrite_pending( string $local_key ): bool {
		$term = $this->load( $local_key );
		if ( null === $term ) {
			return false;
		}

		$unresolved = new Unresolved();
		$this->write_as_stored( $term, $this->read( $term, $this->site->pending()->get( PendingReferences::KIND_TERM, $local_key ) ), $unresolved );
		$this->site->pending()->set( PendingReferences::KIND_TERM, $local_key, $unresolved->all() );
		clean_term_cache( $term->term_id );

		return true;
	}

	/**
	 * Payload with URL tokens.
	 *
	 * @param \WP_Term $term Term.
	 * @return array<string, mixed>
	 */
	protected function payload( \WP_Term $term ): array {
		$pending = $this->site->pending()->get( PendingReferences::KIND_TERM, (string) $term->term_id );
		return (array) $this->site->tokens()->tokenize( $this->read( $term, $pending ) );
	}

	/**
	 * Managed term by local key.
	 *
	 * @param string $local_key Term ID.
	 */
	protected function load( string $local_key ): ?\WP_Term {
		if ( '' === $local_key || ! ctype_digit( $local_key ) ) {
			return null;
		}
		$term = Answered::by(
			static function () use ( $local_key ) {
				return get_term( (int) $local_key );
			}
		);
		return $term instanceof \WP_Term && $this->owns( $term ) ? $term : null;
	}

	/**
	 * Throw a WordPress error.
	 *
	 * @param mixed $result Result of a WordPress call.
	 * @throws \RuntimeException When the result is an error.
	 */
	protected static function check( $result ): void {
		if ( $result instanceof \WP_Error ) {
			throw new \RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
	}

	/**
	 * Term IDs of taxonomies, parents before children.
	 *
	 * Read from the term tables, never through WP_Term_Query (R12-1): its get_terms_args,
	 * terms_clauses and terms_pre_query filters run for every query, so a plugin that narrows
	 * term queries in some requests would hide terms on both sites at once, as it did posts.
	 * A taxonomy that is not registered lists nothing, as get_terms() did.
	 *
	 * @param string[] $taxonomies Taxonomies.
	 * @return list<int>
	 * @throws DiscoveryUnreadable When the database does not return the list.
	 */
	protected function ids_parents_first( array $taxonomies ): array {
		global $wpdb;
		$ordered = array();
		foreach ( $taxonomies as $taxonomy ) {
			if ( ! taxonomy_exists( (string) $taxonomy ) ) {
				continue;
			}
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Discovery reads current state, one query per taxonomy.
				$wpdb->prepare(
					'SELECT t.term_id, tt.parent FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s ORDER BY t.term_id ASC',
					$wpdb->terms,
					$wpdb->term_taxonomy,
					(string) $taxonomy
				),
				ARRAY_N
			);
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				// Never an empty list in its place: that would plan every baseline term of the taxonomy as deleted.
				throw new DiscoveryUnreadable( 'taxonomy ' . (string) $taxonomy, (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
			}
			$terms = array();
			foreach ( $rows as $row ) {
				$terms[ (int) $row[0] ] = (int) $row[1];
			}

			$depth = array();
			foreach ( $terms as $id => $parent ) {
				$level   = 0;
				$current = (int) $parent;
				while ( $current > 0 && isset( $terms[ $current ] ) && $level < 100 ) {
					++$level;
					$current = (int) $terms[ $current ];
				}
				$depth[ (int) $id ] = $level;
			}

			$ids = array_keys( $depth );
			usort(
				$ids,
				static function ( int $a, int $b ) use ( $depth ): int {
					return array( $depth[ $a ], $a ) <=> array( $depth[ $b ], $b );
				}
			);
			$ordered = array_merge( $ordered, $ids );
		}
		return $ordered;
	}

	/**
	 * Whether the term at an ID was created by an operation: it carries that operation's marker.
	 *
	 * @param string $local_key    Term ID.
	 * @param string $operation_id Operation ID of the create.
	 */
	public function created_in_operation( string $local_key, string $operation_id ): bool {
		$term = '' === $operation_id ? null : $this->load( $local_key );
		// Or its request died before the marker, and the row still says it (marked_as_made()).
		return null !== $term && ( get_term_meta( $term->term_id, self::OPERATION_META, true ) === $operation_id || self::group_of( $operation_id ) === (int) $term->term_group );
	}

	/**
	 * The term this create operation made, found by the operation it names itself.
	 *
	 * @param string $uuid         Resource UUID.
	 * @param string $operation_id Operation ID of the create.
	 */
	public function created_by_operation( string $uuid, string $operation_id ): ?string {
		$term = '' === $operation_id ? null : $this->created_by( $operation_id );
		return null === $term ? null : (string) $term->term_id;
	}

	/**
	 * Term an earlier attempt of this operation created, if any.
	 *
	 * Read from the term tables, never through get_terms(): a plugin that hides terms in some
	 * requests (get_terms_args, terms_clauses, get_terms) would hide the term from a retry, which
	 * then created a second one. It matches what get_terms() matched: a term of any taxonomy, the
	 * first one made, because a copy of a term can hold its mark too. load() still accepts only a term of this adapter's taxonomies.
	 *
	 * @param string $operation_id Operation ID.
	 * @throws \RuntimeException When the database does not answer: never a second term in its place.
	 */
	private function created_by( string $operation_id ): ?\WP_Term {
		global $wpdb;
		$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read as stored, past every term query filter; only runs when a create has no local key yet.
			$wpdb->prepare(
				'SELECT t.term_id FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id INNER JOIN %i AS tm ON tm.term_id = t.term_id WHERE tm.meta_key = %s AND tm.meta_value = %s ORDER BY t.term_id ASC LIMIT 1',
				$wpdb->terms,
				$wpdb->term_taxonomy,
				$wpdb->termmeta,
				self::OPERATION_META,
				$operation_id
			)
		);
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( sprintf( 'Could not look for the term of operation %1$s: %2$s', $operation_id, $wpdb->last_error ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( null === $id ) {
			return $this->unmarked( $operation_id );
		}
		$term = $this->load( (string) $id );
		if ( null !== $term && self::group_of( $operation_id ) === (int) $term->term_group ) {
			// The request died right after the marker.
			self::mark_made( $term->term_id, $operation_id );
			$term = $this->load( (string) $id );
		}
		return $term;
	}

	/**
	 * The term an attempt of this operation made before its request died, too early for its marker. It gets the
	 * marker now.
	 *
	 * @param string $operation_id Operation ID.
	 * @throws \RuntimeException When the database does not answer.
	 */
	private function unmarked( string $operation_id ): ?\WP_Term {
		global $wpdb;
		if ( '' === $operation_id ) {
			return null;
		}
		// A request that died between the two rows of a term leaves the first alone, which is no term and is not found here.
		$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read as stored, past every term query filter.
			$wpdb->prepare( 'SELECT t.term_id FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE t.term_group = %d ORDER BY t.term_id DESC LIMIT 1', $wpdb->terms, $wpdb->term_taxonomy, self::group_of( $operation_id ) )
		);
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( sprintf( 'Could not look for the term of operation %1$s: %2$s', $operation_id, $wpdb->last_error ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$term = null === $id ? null : $this->load( (string) $id );
		if ( null === $term ) {
			return null;
		}
		self::mark_made( $term->term_id, $operation_id );
		return $this->load( (string) $term->term_id );
	}

	/**
	 * Run the creation of a term so that its row names the operation until the term has its marker.
	 *
	 * @param string          $operation_id Operation ID.
	 * @param string          $taxonomy     Taxonomy of the term.
	 * @param callable(): int $write        Creates the term.
	 */
	private static function marked_as_made( string $operation_id, string $taxonomy, callable $write ): int {
		return self::while_named(
			$operation_id,
			$taxonomy,
			$write,
			static function ( int $id ) use ( $operation_id ): void {
				self::mark_made( $id, $operation_id );
			}
		);
	}

	/**
	 * Run the creation of a term with the number of the operation in its row, and hand over the term as soon as it
	 * is stored. WordPress no longer uses the column for that, term_group, and gives every new term a 0 there.
	 *
	 * Only the term of the creation itself gets the number: a plugin may make others while it runs, also before
	 * WordPress stores this one (pre_insert_term).
	 *
	 * @template T
	 * @param string              $operation_id Operation ID.
	 * @param string              $taxonomy     Taxonomy of the term.
	 * @param callable(): T       $write        Creates the term.
	 * @param callable(int): void $made         Gets the ID of the term, notes it and gives the row its 0 back.
	 * @return T What the creation returns.
	 */
	public static function while_named( string $operation_id, string $taxonomy, callable $write, callable $made ) {
		$group  = self::group_of( $operation_id );
		$inside = 0;
		$ours   = false;
		$begins = static function ( $term ) use ( &$inside ) {
			++$inside;
			return $term;
		};
		$passed = static function ( $term, $of ) use ( &$inside, &$ours, $taxonomy ) {
			--$inside;
			// Terms a plugin makes in this filter are stored by now. The next row is the one the creation asked for.
			$ours = $ours || ( 0 === $inside && $of === $taxonomy );
			return $term;
		};
		$row    = static function ( $data, $of ) use ( &$row, &$ours, $taxonomy, $group ) {
			if ( $ours && is_array( $data ) && $of === $taxonomy ) {
				// Only the first: a plugin may make other terms after this one too.
				remove_filter( 'wp_insert_term_data', $row, PHP_INT_MAX );
				$data['term_group'] = $group;
			}
			return $data;
		};
		$stored = static function ( $id, $tt_id, $of ) use ( &$stored, $taxonomy, $group, $made ): void {
			$term = $of === $taxonomy ? get_term( (int) $id, $taxonomy ) : null;
			if ( $term instanceof \WP_Term && (int) $term->term_group === $group ) {
				remove_action( 'create_term', $stored, PHP_INT_MIN );
				$made( (int) $id );
			}
		};
		add_filter( 'pre_insert_term', $begins, PHP_INT_MIN );
		add_filter( 'pre_insert_term', $passed, PHP_INT_MAX, 2 );
		add_filter( 'wp_insert_term_data', $row, PHP_INT_MAX, 2 );
		add_action( 'create_term', $stored, PHP_INT_MIN, 3 );
		try {
			return $write();
		} finally {
			remove_filter( 'pre_insert_term', $begins, PHP_INT_MIN );
			remove_filter( 'pre_insert_term', $passed, PHP_INT_MAX );
			remove_filter( 'wp_insert_term_data', $row, PHP_INT_MAX );
			remove_action( 'create_term', $stored, PHP_INT_MIN );
		}
	}

	/**
	 * Give a term the marker of the operation that made it, and its row the usual 0 back.
	 *
	 * @param int    $id           Term ID.
	 * @param string $operation_id Operation ID.
	 */
	private static function mark_made( int $id, string $operation_id ): void {
		global $wpdb;
		update_term_meta( $id, self::OPERATION_META, $operation_id );
		$wpdb->update( $wpdb->terms, array( 'term_group' => 0 ), array( 'term_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The column as WordPress fills it.
		// Also while a plugin has cache invalidation suspended: wp_update_term() writes the cached value back.
		wp_cache_delete( (string) $id, 'terms' );
		clean_term_cache( $id );
	}

	/**
	 * An operation as a number no term group has.
	 *
	 * @param string $operation_id Operation ID.
	 */
	public static function group_of( string $operation_id ): int {
		return (int) hexdec( substr( sha1( $operation_id ), 0, 7 ) ) + 1000000000;
	}

	/**
	 * Terms of a taxonomy nothing registers now, as while their plugin is off.
	 *
	 * @param string[] $local_keys Term IDs.
	 * @return list<string>
	 */
	public function unregistered( array $local_keys ): array {
		return \StageBridge\WordPress\UnregisteredTypes::terms( $local_keys );
	}

	/**
	 * Other plugins can keep fields on it.
	 */
	public function keeps_unknown_fields(): bool {
		return true;
	}

	/**
	 * Terms have no trash.
	 *
	 * @param string $local_key Term ID.
	 */
	public function keeps_row( string $local_key ): bool {
		return false;
	}

	/**
	 * The stored fields StageBridge does not know, for the recovery copy of a removal.
	 *
	 * @param string $local_key Term ID.
	 * @return list<array{0: string, 1: string|null}>
	 */
	public function unknown_fields( string $local_key ): array {
		return \StageBridge\WordPress\UnknownFields::read( 'term', (int) $local_key, array() );
	}

	/**
	 * Remove what other plugins put in these fields while an Undo made it again.
	 *
	 * @param string                                 $local_key Term ID.
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 * @param bool                                   $just_made Whether this very request made it.
	 */
	public function clear_unknown_fields( string $local_key, array $rows, bool $just_made ): bool {
		$own = $this->own_fields( (int) $local_key );
		return null === $own || \StageBridge\WordPress\UnknownFields::clear( 'term', (int) $local_key, $rows, $own, $just_made );
	}

	/**
	 * Put those it does not have back.
	 *
	 * @param string                                 $local_key Term ID.
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 */
	public function restore_unknown_fields( string $local_key, array $rows ): void {
		\StageBridge\WordPress\UnknownFields::write( 'term', (int) $local_key, $rows );
	}

	/**
	 * Fields the adapter writes itself, or null when they are not known.
	 *
	 * @param int $id Term ID.
	 * @return string[]|null
	 */
	protected function own_fields( int $id ): ?array {
		$term = $this->load( (string) $id );
		return null === $term ? null : $this->site->policy()->term_meta_keys( $term->taxonomy );
	}
}
