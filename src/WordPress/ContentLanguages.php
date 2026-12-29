<?php
/**
 * Languages and translation groups of posts and terms.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * A module that knows a multilingual plugin's storage (the Polylang module) hands one of
 * these to each site's adapters (LocalSite::use_languages()). The post and term adapters
 * then carry two more payload fields: `language`, the language's slug, and `translation_of`,
 * the member that anchors its translation group, as its language slug to its StageBridge
 * UUID (the anchor itself names none). The anchor is chosen from what both sites hold alike,
 * never from one site's own settings, so both read the same group the same way. Both are left out when a post or term has neither,
 * so without such a module, or for content the plugin does not translate, payloads are
 * exactly what they were.
 *
 * Every read and write goes to the tables of the site WordPress is on now (the staging scope
 * included), never to the plugin's own in-memory state, which belongs to live.
 */
interface ContentLanguages {

	/** Payload field of the language slug. */
	public const LANGUAGE = 'language';

	/** Payload field of the group's anchor, its language slug to its UUID. */
	public const TRANSLATIONS = 'translation_of';

	/**
	 * Language fields of a post's payload: empty when it has no language and no translations.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param array<string, list<string>> $pending Waiting references of the post.
	 * @return array<string, mixed>
	 */
	public function read_post( \WP_Post $post, array $pending ): array;

	/**
	 * Language fields of a term's payload: empty when it has no language and no translations.
	 *
	 * @param \WP_Term                    $term    Term.
	 * @param array<string, list<string>> $pending Waiting references of the term.
	 * @return array<string, mixed>
	 */
	public function read_term( \WP_Term $term, array $pending ): array;

	/**
	 * The language slug of a term, or null when it has none. Gives no identity to anything.
	 *
	 * @param int $id Term ID.
	 */
	public function term_language( int $id ): ?string;

	/**
	 * The language slug of a post, or null when it has none. Gives no identity to anything.
	 *
	 * @param int $id Post ID.
	 */
	public function post_language( int $id ): ?string;

	/**
	 * Refuse, before anything is written, a payload whose language this site does not have, or
	 * whose translation group cannot be written here without changing another post or term.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @param bool                 $term    Whether it is a term's payload.
	 * @param int                  $id      Local ID of the object written, 0 for a new one.
	 */
	public function check( array $payload, bool $term, int $id = 0 ): void;

	/**
	 * Run a write of a post or term with exactly the payload written: the plugin neither swaps
	 * its terms for their translations nor copies anything to the other members of its group
	 * meanwhile (each member that changed has its own item).
	 *
	 * @param callable(): int $write Writes the object and returns its ID.
	 */
	public function exactly( callable $write ): int;

	/**
	 * Give a post the payload's language, before its terms are written. Whether it changed.
	 *
	 * @param int                  $id      Post ID.
	 * @param array<string, mixed> $payload Payload.
	 */
	public function write_post_language( int $id, array $payload ): bool;

	/**
	 * Link a post into the payload's translation group, once the post is written.
	 *
	 * @param int                  $id         Post ID.
	 * @param array<string, mixed> $payload    Payload.
	 * @param Unresolved           $unresolved Collects an anchor not here yet.
	 */
	public function write_post_translations( int $id, array $payload, Unresolved $unresolved ): void;

	/**
	 * UUIDs of the other members of a post's or term's translation group that StageBridge manages here;
	 * a member with no UUID yet is listed as local: and its ID.
	 *
	 * @param int  $id   Object ID.
	 * @param bool $term Whether it is a term.
	 * @return list<string>
	 */
	public function group_members( int $id, bool $term ): array;

	/**
	 * IDs of the other members of a post's or term's translation group here, those in the trash included.
	 *
	 * @param int  $id   Object ID.
	 * @param bool $term Whether it is a term.
	 * @return list<int>
	 */
	public function group_member_ids( int $id, bool $term ): array;

	/**
	 * A post's or term's payload with translation_of naming the anchor its group would have here
	 * without some members, or with none when that is the object itself. Unchanged when the
	 * payload's anchor is none of them.
	 *
	 * @param int                  $id      Object ID.
	 * @param bool                 $term    Whether it is a term.
	 * @param array<string, mixed> $payload Its payload.
	 * @param string[]             $without UUIDs of the members left out.
	 * @return array<string, mixed>
	 */
	public function link_without( int $id, bool $term, array $payload, array $without ): array;

	/**
	 * A payload linked through the group this site keeps when writing it as it is would unlink the
	 * group's other members here, with those members (UUID to local key); null to write it as it is.
	 *
	 * @param int                  $id      Object ID.
	 * @param bool                 $term    Whether it is a term.
	 * @param array<string, mixed> $payload Its payload.
	 * @return array{payload: array<string, mixed>, others: array<string, string>}|null
	 */
	public function link_kept( int $id, bool $term, array $payload ): ?array;

	/**
	 * Create a term with the payload's language set as WordPress creates it.
	 *
	 * @param string               $taxonomy Taxonomy.
	 * @param array<string, mixed> $payload  Payload.
	 * @param int                  $parent_id Local parent term ID, 0 for none.
	 * @param callable(): mixed    $insert    Inserts the term and returns wp_insert_term()'s result.
	 * @return mixed What $insert returned.
	 */
	public function create_term( string $taxonomy, array $payload, int $parent_id, callable $insert );

	/**
	 * Give a term the payload's language. Whether it changed.
	 *
	 * @param int                  $id      Term ID.
	 * @param array<string, mixed> $payload Payload.
	 */
	public function write_term_language( int $id, array $payload ): bool;

	/**
	 * Link a term into the payload's translation group, once the term is written.
	 *
	 * @param int                  $id         Term ID.
	 * @param array<string, mixed> $payload    Payload.
	 * @param Unresolved           $unresolved Collects an anchor not here yet.
	 */
	public function write_term_translations( int $id, array $payload, Unresolved $unresolved ): void;

	/**
	 * Load the language and group of a page of terms in one query, before their payloads are read.
	 *
	 * @param int[] $ids Term IDs.
	 */
	public function prime_terms( array $ids ): void;

	/**
	 * Load what choosing the anchors of a page of posts reads, before their payloads are read.
	 *
	 * @param int[] $ids Post IDs, already primed with their terms.
	 */
	public function prime_posts( array $ids ): void;
}
