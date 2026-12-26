<?php
/**
 * Base for resources stored as terms.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Database\Answered;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\Resources\DiscoveredResource;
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
abstract class TermRecords implements ResourceAdapter, \StageBridge\Kernel\Contracts\KeyedByRowId, RewritesPending, \StageBridge\Kernel\Contracts\ProvesCreation, \StageBridge\Kernel\Contracts\PagesDiscovery, \StageBridge\Kernel\Contracts\ResumesRemoval {

	/**
	 * Operation that created the term.
	 */
	public const OPERATION_META = '_stagebridge_op';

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
				$term = get_term( $id );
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
				$term = get_term( $id );
				if ( $term instanceof \WP_Term && $this->owns( $term ) ) {
					yield new DiscoveredResource( (string) $id, Fingerprint::of( $this->payload( $term ) ) );
				}
			}
			PostCaches::forget_terms( $chunk );
		}
	}

	/**
	 * Load what the payloads of a page of terms read besides their meta, before discovery reads them.
	 *
	 * @param int[] $ids Term IDs of the page.
	 */
	protected function prime_page( array $ids ): void {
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
	 * Create or replace a term. Idempotent per operation ID.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Existing term ID, or null to create.
	 * @param array<string, mixed> $payload      Portable payload.
	 * @param string               $operation_id Operation ID.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		$existing = null === $local_key ? null : $this->load( $local_key );
		if ( null === $existing ) {
			$existing = $this->created_by( $operation_id );
		}

		if ( null !== $existing && get_term_meta( $existing->term_id, self::APPLIED_META, true ) === $operation_id ) {
			// Written by an earlier attempt that may have stopped before resolving what waited for it.
			$this->map_identity( $uuid, $existing->term_id, $operation_id );
			$this->site->pending()->resolve( $uuid );
			return (string) $existing->term_id;
		}

		$unresolved = new Unresolved();
		$payload    = (array) $this->site->tokens()->detokenize( $payload );
		$id         = $this->write_as_stored( $existing, $payload, $unresolved );

		if ( null === $existing ) {
			update_term_meta( $id, self::OPERATION_META, $operation_id );
		}
		$this->site->pending()->set( PendingReferences::KIND_TERM, (string) $id, $unresolved->all() );
		update_term_meta( $id, self::APPLIED_META, $operation_id );
		clean_term_cache( $id );

		$this->map_identity( $uuid, $id, $operation_id );
		$this->site->pending()->resolve( $uuid );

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
	 * A term is there or gone, never in between. But a request that died right after WordPress deleted it leaves
	 * it in a persistent object cache, where it would be deleted again and fail.
	 *
	 * @param string $local_key Term ID.
	 */
	public function rest_of_removal( string $local_key ): bool {
		$term = get_term( (int) $local_key );
		if ( $term instanceof \WP_Term ) {
			clean_term_cache( $term->term_id, $term->taxonomy );
		}
		return false;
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
		if ( '' === $operation_id || null === $this->load( $local_key ) ) {
			return false;
		}
		return get_term_meta( (int) $local_key, self::OPERATION_META, true ) === $operation_id;
	}

	/**
	 * Term an earlier attempt of this operation created, if any.
	 *
	 * Read from the term tables, never through get_terms(): a plugin that hides terms in some
	 * requests (get_terms_args, terms_clauses, get_terms) would hide the term from a retry, which
	 * then created a second one. It matches what get_terms() matched: a term of any taxonomy, the
	 * first by name. load() still accepts only a term of this adapter's taxonomies.
	 *
	 * @param string $operation_id Operation ID.
	 * @throws \RuntimeException When the database does not answer: never a second term in its place.
	 */
	private function created_by( string $operation_id ): ?\WP_Term {
		global $wpdb;
		$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read as stored, past every term query filter; only runs when a create has no local key yet.
			$wpdb->prepare(
				'SELECT t.term_id FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id INNER JOIN %i AS tm ON tm.term_id = t.term_id WHERE tm.meta_key = %s AND tm.meta_value = %s ORDER BY t.name ASC, t.term_id ASC LIMIT 1',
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
		return null === $id ? null : $this->load( (string) $id );
	}
}
