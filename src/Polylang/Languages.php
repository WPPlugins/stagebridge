<?php
/**
 * Polylang languages and translation groups of posts and terms.
 *
 * @package StageBridge
 */

namespace StageBridge\Polylang;

use StageBridge\Database\Answered;
use StageBridge\WordPress\ContentLanguages;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes what Polylang stores, as Polylang stores it, in the tables of the site
 * WordPress is on now:
 *
 * - a post's language is its term of the `language` taxonomy (slug `ja`); a term's is its
 *   term of `term_language` (slug `pll_ja`);
 * - a translation group is one term of `post_translations` or `term_translations` that every
 *   member is related to, whose description holds the members as language slug to local ID.
 *
 * Polylang's own API is not used: inside the staging scope its language list and caches
 * still belong to live, and language term IDs can differ between the sites. Languages are
 * matched by slug and members by StageBridge UUID, never by numeric ID.
 *
 * A group is carried by its members, not by its first post: each member names the group's
 * anchor in `translation_of` (language slug to UUID), and the anchor names nothing. The anchor
 * is chosen the same way on every site, from what the payloads carry, never from a site's own
 * settings: among the members StageBridge manages there (not in the trash), the oldest post
 * by its date, then the language slug that sorts first; for terms, the language slug that sorts
 * first. So both sites read the same group the same way whatever Polylang's default language
 * is on each, and adding a Japanese translation to an English post changes only the new post:
 * the English post's payload, its review row and its Undo stay as they were. A member that is
 * trashed or deleted drops out of the choice on both sites alike.
 *
 * A payload without `translation_of` holds its object in no group but one it anchors by that
 * same rule, so the destination keeps or leaves a group exactly as the source reads it. What a
 * write would do to another object is refused before anything is written (TranslationRefused):
 * a group that already has another managed member in the payload's language, or that has an
 * older member than the anchor the payload names.
 *
 * What Polylang decides by itself is no field: the group term's name and ID, the order of its
 * description, any extra data Polylang keeps there, and the language terms' own IDs. So
 * Polylang building a group again is no change, while a person changing a post's language or
 * its translations is.
 */
final class Languages implements ContentLanguages {

	public const POST_LANGUAGE = 'language';
	public const POST_GROUPS   = 'post_translations';
	public const TERM_LANGUAGE = 'term_language';
	public const TERM_GROUPS   = 'term_translations';

	/** Slug prefix of a language's term in term_language. */
	private const TERM_PREFIX = 'pll_';

	/** Waiting reference field of the anchor, followed by its language slug. */
	public const PENDING = 'translation_of:';

	/**
	 * The site.
	 *
	 * @var LocalSite
	 */
	private $site;

	/**
	 * Objects that anchored their group, with other members in it, when check() read them before a
	 * write: taxonomy and ID. join() never takes them out of it.
	 *
	 * @var array<string, true>
	 */
	private $anchoring = array();

	/**
	 * Constructor.
	 *
	 * @param LocalSite $site The site.
	 */
	public function __construct( LocalSite $site ) {
		$this->site = $site;
	}

	/**
	 * Language fields of a post.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	public function read_post( \WP_Post $post, array $pending ): array {
		$references = $this->site->references();
		return $this->read(
			(int) $post->ID,
			self::POST_LANGUAGE,
			self::POST_GROUPS,
			'',
			$pending,
			static function ( int $member ) use ( $references ): ?string {
				return $references->post_uuid( $member );
			}
		);
	}

	/**
	 * Language fields of a term.
	 *
	 * @param \WP_Term                    $term    Term.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	public function read_term( \WP_Term $term, array $pending ): array {
		$references = $this->site->references();
		return $this->read(
			(int) $term->term_id,
			self::TERM_LANGUAGE,
			self::TERM_GROUPS,
			self::TERM_PREFIX,
			$pending,
			static function ( int $member ) use ( $references ): ?string {
				return $references->term_uuid( $member );
			}
		);
	}

	/**
	 * The language slug of a term, or null when it has none.
	 *
	 * @param int $id Term ID.
	 */
	public function term_language( int $id ): ?string {
		$term = $this->object_term( $id, self::TERM_LANGUAGE );
		return null === $term ? null : self::without_prefix( $term->slug, self::TERM_PREFIX );
	}

	/**
	 * The language slug of a post, or null when it has none.
	 *
	 * @param int $id Post ID.
	 */
	public function post_language( int $id ): ?string {
		$term = $this->object_term( $id, self::POST_LANGUAGE );
		return null === $term ? null : $term->slug;
	}

	/**
	 * Refuse a payload whose language this site does not have, or whose translation group
	 * cannot be written here without changing another post or term.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @param bool                 $term    Whether it is a term's payload.
	 * @param int                  $id      Local ID of the object written, 0 for a new one.
	 * @throws TranslationRefused When the group here holds another member in its place.
	 */
	public function check( array $payload, bool $term, int $id = 0 ): void {
		$language = self::language_of( $payload );
		if ( null !== $language ) {
			$this->language_term( $term ? self::TERM_LANGUAGE : self::POST_LANGUAGE, $term ? self::TERM_PREFIX : '', $language );
		}
		$anchor   = self::anchor_of( $payload );
		$taxonomy = $term ? self::TERM_GROUPS : self::POST_GROUPS;
		if ( $id > 0 ) {
			// Read before the write changes its date: join() never takes an anchor out of the group it holds together.
			$own = $this->group_now( $id, $taxonomy );
			if ( null === $own || ! $this->anchors_others( $own, $taxonomy, $id ) ) {
				unset( $this->anchoring[ $taxonomy . ':' . $id ] );
			} else {
				$this->anchoring[ $taxonomy . ':' . $id ] = true;
			}
		}
		if ( null === $anchor || null === $language || $anchor[0] === $language ) {
			return;
		}
		$references = $this->site->references();
		$local      = $term ? $references->local_term( $anchor[1] ) : $references->local_post( $anchor[1] );
		$group      = null === $local ? null : $this->group_now( $local, $taxonomy );
		if ( null === $local || $local === $id || null === $group ) {
			// Not here yet, or not grouped yet: the write makes the group.
			return;
		}
		$self    = $id > 0 ? $id : -1;
		$members = array_filter(
			self::members( $group ),
			static function ( int $member ) use ( $self ): bool {
				return $member !== $self;
			}
		);
		$taken   = $members[ $language ] ?? 0;
		if ( $taken > 0 && $taken !== $local && $this->present( $taken, $taxonomy ) ) {
			if ( ! $term && 'attachment' === get_post_type( $taken ) ) {
				throw new TranslationRefused(
					sprintf(
						/* translators: 1: language code, for example "ja", 2: title of the media item already there. */
						esc_html__( 'This site already has a translation in %1$s of the same media item: %2$s. Keep it and leave this one unticked, or delete the one here in the Media Library and copy again.', 'stagebridge' ),
						esc_html( $language ),
						esc_html( $this->label( $taken, false ) )
					)
				);
			}
			throw new TranslationRefused(
				sprintf(
					/* translators: 1: language code, for example "ja", 2: title or name of the translation already there. */
					esc_html__( 'This site already has a translation in %1$s linked to the same original: %2$s. Unlink or delete it under Languages, then try again.', 'stagebridge' ),
					esc_html( $language ),
					esc_html( $this->label( $taken, $term ) )
				)
			);
		}
		$members[ $language ] = $self;
		if ( $this->anchor( $members, $taxonomy, $self, self::date_of( $payload ) ) !== $local ) {
			throw new TranslationRefused( esc_html__( 'On this site this translation group has an older member that it does not have where the change was made. Check the translations under Languages, then try again.', 'stagebridge' ) );
		}
	}

	/**
	 * A payload linked through the group this site keeps, when writing it as it is would unlink
	 * the group's other members here (R18-2, rc.19 review): the object names no anchor, it anchors
	 * its group here, and the payload's date makes another member older on this site. Where the
	 * change was made the dates differ (for example Polylang copied a date there to a member this
	 * write does not carry), so the payload names the member that anchors the group here instead,
	 * and the group stays exactly as it is. Without that, the write would take the object out of
	 * its group and every other member would lose its link. Null when the payload is written as it is.
	 *
	 * @param int                  $id      Object ID.
	 * @param bool                 $term    Whether it is a term.
	 * @param array<string, mixed> $payload Its payload.
	 * @return array{payload: array<string, mixed>, others: array<string, string>}|null The payload and the other
	 *         members whose link changes here, UUID to local key.
	 */
	public function link_kept( int $id, bool $term, array $payload ): ?array {
		$anchor   = self::anchor_of( $payload );
		$language = self::language_of( $payload );
		if ( null !== $anchor && null !== $language && $anchor[0] !== $language ) {
			return null;
		}
		$taxonomy = $term ? self::TERM_GROUPS : self::POST_GROUPS;
		$group    = $this->group_now( $id, $taxonomy );
		if ( null === $group ) {
			return null;
		}
		$members = self::members( $group );
		$date    = self::date_of( $payload );
		if ( ! in_array( $id, $members, true ) || $this->anchor( $members, $taxonomy, $id, null ) !== $id ) {
			return null;
		}
		$kept = $this->anchor( $members, $taxonomy, $id, $date );
		if ( null === $kept || $kept === $id ) {
			return null;
		}
		$references = $this->site->references();
		$uuid       = $term ? $references->term_uuid( $kept ) : $references->post_uuid( $kept );
		if ( null === $uuid ) {
			return null;
		}
		$others = array();
		foreach ( $members as $member ) {
			if ( $member === $id || ! $this->present( $member, $taxonomy ) ) {
				continue;
			}
			$other = $term ? $references->term_uuid( $member ) : $references->post_uuid( $member );
			if ( null !== $other ) {
				$others[ $other ] = (string) $member;
			}
		}
		$payload[ self::TRANSLATIONS ] = array( (string) array_search( $kept, $members, true ) => $uuid );
		return array(
			'payload' => $payload,
			'others'  => $others,
		);
	}

	/**
	 * Run a write of a post or term with nothing but the payload written:
	 *
	 * - without Polylang's term check (PLL_CRUD_Posts::set_object_terms()), which swaps each
	 *   term set on a post for its translation in the post's language and makes one when there
	 *   is none: the payload's terms are what the source holds, even where a post and its terms
	 *   disagree there;
	 * - without Polylang's synchronisation, which would copy the write's custom fields, terms
	 *   and post fields to the other members of its group (pll_copy_post_metas,
	 *   pll_copy_taxonomies and pll_copy_term_metas give nothing to copy, and PLL_Sync's
	 *   pll_save_post is held back): each member that changed where the change was made has
	 *   its own item, and one nobody approved is never changed;
	 * - without the records Polylang Pro makes of a new image in every other language (its
	 *   "duplicate media" setting, pll_enable_duplicate_media): the other site's own records
	 *   arrive as their own items, and Polylang's would come beside them.
	 *
	 * @param callable(): int $write Writes the object and returns its ID.
	 */
	public function exactly( callable $write ): int {
		$polylang = function_exists( 'PLL' ) ? PLL() : null;
		$held     = array();
		foreach ( array(
			array( 'set_object_terms', null === $polylang ? null : $polylang->posts, 4 ),
			array( 'pll_save_post', null === $polylang ? null : $polylang->sync, 3 ),
			array( 'edit_attachment', null === $polylang ? null : $polylang->sync, 1 ),
		) as $hook ) {
			if ( ! is_object( $hook[1] ) ) {
				continue;
			}
			$callback = array( $hook[1], $hook[0] );
			$priority = has_action( $hook[0], $callback );
			if ( false !== $priority ) {
				remove_action( $hook[0], $callback, (int) $priority );
				$held[] = array( $hook[0], $callback, (int) $priority, $hook[2] );
			}
		}
		// Last, after any other filter (Polylang Pro adds its own). Pro's synchronized posts feature, which
		// copies a whole post to its linked translations, is not paused here: it runs only where a person
		// ticked it for a post.
		$copies = array( 'pll_copy_post_metas', 'pll_copy_taxonomies', 'pll_copy_term_metas' );
		foreach ( $copies as $filter ) {
			add_filter( $filter, '__return_empty_array', PHP_INT_MAX );
		}
		add_filter( 'pll_enable_duplicate_media', '__return_false', PHP_INT_MAX );
		try {
			return $write();
		} finally {
			remove_filter( 'pll_enable_duplicate_media', '__return_false', PHP_INT_MAX );
			foreach ( $copies as $filter ) {
				remove_filter( $filter, '__return_empty_array', PHP_INT_MAX );
			}
			foreach ( $held as $hook ) {
				add_action( $hook[0], $hook[1], $hook[2], $hook[3] );
			}
		}
	}

	/**
	 * Give a post the payload's language.
	 *
	 * @param int                  $id      Post ID.
	 * @param array<string, mixed> $payload Payload.
	 */
	public function write_post_language( int $id, array $payload ): bool {
		$changed = $this->set_language( $id, self::POST_LANGUAGE, '', self::language_of( $payload ) );
		if ( $changed ) {
			// As Polylang does: cached post queries filtered by language read again.
			wp_cache_set_last_changed( 'posts' );
		}
		return $changed;
	}

	/**
	 * Link a post into the payload's translation group.
	 *
	 * @param int                  $id         Post ID.
	 * @param array<string, mixed> $payload    Payload.
	 * @param Unresolved           $unresolved Collects an anchor not here yet.
	 */
	public function write_post_translations( int $id, array $payload, Unresolved $unresolved ): void {
		$anchor = self::anchor_of( $payload );
		$local  = null === $anchor ? 0 : $this->site->import_post( $anchor[1], self::PENDING . $anchor[0], $unresolved );
		$this->join( $id, self::POST_GROUPS, self::language_of( $payload ), null === $anchor ? null : array( $anchor[0], $local ), self::date_of( $payload ) );
	}

	/**
	 * UUIDs of the other members of a post's or term's translation group that StageBridge manages here;
	 * a member with no UUID yet is listed as local: and its ID.
	 *
	 * @param int  $id   Object ID.
	 * @param bool $term Whether it is a term.
	 * @return list<string>
	 */
	public function group_members( int $id, bool $term ): array {
		$taxonomy = $term ? self::TERM_GROUPS : self::POST_GROUPS;
		$group    = $this->object_term( $id, $taxonomy );
		if ( null === $group ) {
			return array();
		}
		$references = $this->site->references();
		$uuids      = array();
		foreach ( self::members( $group ) as $member ) {
			if ( $member === $id || ! $this->present( $member, $taxonomy ) ) {
				continue;
			}
			$uuid    = $term ? $references->term_uuid( $member ) : $references->post_uuid( $member );
			$uuids[] = $uuid ?? 'local:' . $member;
		}
		return $uuids;
	}

	/**
	 * IDs of the other members of a post's or term's translation group here, those in the trash included.
	 *
	 * @param int  $id   Object ID.
	 * @param bool $term Whether it is a term.
	 * @return list<int>
	 */
	public function group_member_ids( int $id, bool $term ): array {
		$group = $this->object_term( $id, $term ? self::TERM_GROUPS : self::POST_GROUPS );
		if ( null === $group ) {
			return array();
		}
		$ids = array();
		foreach ( self::members( $group ) as $member ) {
			if ( $member !== $id && ( $term ? get_term( $member ) instanceof \WP_Term : get_post( $member ) instanceof \WP_Post ) ) {
				$ids[] = $member;
			}
		}
		return $ids;
	}

	/**
	 * A post's or term's payload with translation_of naming the anchor its group would have here
	 * without some members, by the rule every site reads with (anchor()), or with none when that is
	 * the object itself. A member with no UUID is no anchor a payload can name, so it is left out
	 * too. Unchanged when the payload's anchor is none of the members left out.
	 *
	 * @param int                  $id      Object ID.
	 * @param bool                 $term    Whether it is a term.
	 * @param array<string, mixed> $payload Its payload.
	 * @param string[]             $without UUIDs of the members left out.
	 * @return array<string, mixed>
	 */
	public function link_without( int $id, bool $term, array $payload, array $without ): array {
		$anchor = self::anchor_of( $payload );
		if ( null === $anchor || ! in_array( $anchor[1], $without, true ) ) {
			return $payload;
		}
		$taxonomy   = $term ? self::TERM_GROUPS : self::POST_GROUPS;
		$group      = $this->object_term( $id, $taxonomy );
		$references = $this->site->references();
		$members    = array();
		$uuids      = array();
		foreach ( null === $group ? array() : self::members( $group ) as $slug => $member ) {
			if ( $member !== $id ) {
				$uuid = $term ? $references->term_uuid( $member, false ) : $references->post_uuid( $member, false );
				if ( null === $uuid || in_array( $uuid, $without, true ) ) {
					continue;
				}
				$uuids[ $member ] = $uuid;
			}
			$members[ $slug ] = $member;
		}
		unset( $payload[ self::TRANSLATIONS ] );
		$found = $this->anchor( $members, $taxonomy, $id, null );
		if ( null !== $found && $found !== $id && isset( $uuids[ $found ] ) ) {
			$payload[ self::TRANSLATIONS ] = array( (string) array_search( $found, $members, true ) => $uuids[ $found ] );
		}
		return $payload;
	}

	/**
	 * Create a term with its language set as WordPress creates it, before Polylang gives it
	 * the default language (Polylang's own create_term action runs at priority 999). While
	 * WordPress picks the slug, Polylang is told the language and parent the way its own
	 * term translation does (pll_inserted_term_language, pll_inserted_term_parent), so where
	 * Polylang shares slugs between languages it decides with the right language.
	 *
	 * @param string               $taxonomy Taxonomy.
	 * @param array<string, mixed> $payload  Payload.
	 * @param int                  $parent_id Local parent term ID, 0 for none.
	 * @param callable(): mixed    $insert    Inserts the term.
	 * @return mixed What $insert returned.
	 */
	public function create_term( string $taxonomy, array $payload, int $parent_id, callable $insert ) {
		$language = self::language_of( $payload );
		if ( null === $language ) {
			return $insert();
		}
		$term        = $this->language_term( self::TERM_LANGUAGE, self::TERM_PREFIX, $language );
		$set         = static function ( $term_id, $tt_id, $created_taxonomy ) use ( $taxonomy, $term, &$set ): void {
			if ( $created_taxonomy !== $taxonomy ) {
				return;
			}
			remove_action( 'create_term', $set, 0 );
			wp_set_object_terms( (int) $term_id, array( (int) $term->term_id ), self::TERM_LANGUAGE );
		};
		$told        = static function ( $found, $inserted_taxonomy ) use ( $taxonomy, $language ) {
			if ( is_object( $found ) || $inserted_taxonomy !== $taxonomy || ! function_exists( 'PLL' ) ) {
				return $found;
			}
			// Polylang's own language object, as its filter expects. Inside the staging scope it is live's, matched by code.
			$found = PLL()->model->languages->get( $language );
			return is_object( $found ) ? $found : null;
		};
		$parent_told = static function ( $found, $inserted_taxonomy ) use ( $taxonomy, $parent_id ) {
			return empty( $found ) && $inserted_taxonomy === $taxonomy ? $parent_id : $found;
		};
		add_action( 'create_term', $set, 0, 3 );
		add_filter( 'pll_inserted_term_language', $told, 20, 2 );
		add_filter( 'pll_inserted_term_parent', $parent_told, 20, 2 );
		try {
			return $insert();
		} finally {
			remove_action( 'create_term', $set, 0 );
			remove_filter( 'pll_inserted_term_language', $told, 20 );
			remove_filter( 'pll_inserted_term_parent', $parent_told, 20 );
		}
	}

	/**
	 * Give a term the payload's language.
	 *
	 * @param int                  $id      Term ID.
	 * @param array<string, mixed> $payload Payload.
	 */
	public function write_term_language( int $id, array $payload ): bool {
		$changed = $this->set_language( $id, self::TERM_LANGUAGE, self::TERM_PREFIX, self::language_of( $payload ) );
		if ( $changed ) {
			wp_cache_set_last_changed( 'terms' );
		}
		return $changed;
	}

	/**
	 * Link a term into the payload's translation group.
	 *
	 * @param int                  $id         Term ID.
	 * @param array<string, mixed> $payload    Payload.
	 * @param Unresolved           $unresolved Collects an anchor not here yet.
	 */
	public function write_term_translations( int $id, array $payload, Unresolved $unresolved ): void {
		$anchor = self::anchor_of( $payload );
		$local  = null === $anchor ? 0 : $this->site->import_term( $anchor[1], self::PENDING . $anchor[0], $unresolved );
		$this->join( $id, self::TERM_GROUPS, self::language_of( $payload ), null === $anchor ? null : array( $anchor[0], $local ), null );
	}

	/**
	 * Load the language and group terms of a page of terms in one query.
	 *
	 * @param int[] $ids Term IDs.
	 */
	public function prime_terms( array $ids ): void {
		if ( array() !== $ids ) {
			\StageBridge\WordPress\PostCaches::load_terms( $ids, 'term' );
			$this->prime_members( array_map( 'intval', $ids ), self::TERM_GROUPS );
		}
	}

	/**
	 * Load the other members of the translation groups of a page of posts, whose dates and
	 * states choose each group's anchor, in one query, with their identities.
	 *
	 * @param int[] $ids Post IDs of the page, already primed with their terms.
	 */
	public function prime_posts( array $ids ): void {
		if ( array() !== $ids ) {
			$this->prime_members( array_map( 'intval', $ids ), self::POST_GROUPS );
		}
	}

	/**
	 * Language and anchor of an object.
	 *
	 * @param int                         $id       Object ID.
	 * @param string                      $language Language taxonomy.
	 * @param string                      $groups   Translation group taxonomy.
	 * @param string                      $prefix   Slug prefix of the language terms.
	 * @param array<string, list<string>> $pending  Waiting references.
	 * @param callable(int): ?string      $uuid_of  UUID of a member.
	 * @return array<string, mixed>
	 */
	private function read( int $id, string $language, string $groups, string $prefix, array $pending, callable $uuid_of ): array {
		$fields = array();
		$term   = $this->object_term( $id, $language );
		$slug   = null === $term ? null : self::without_prefix( $term->slug, $prefix );
		if ( null !== $slug ) {
			$fields[ self::LANGUAGE ] = $slug;
		}
		$group   = $this->object_term( $id, $groups );
		$members = null === $group ? array() : self::members( $group );
		$anchor  = in_array( $id, $members, true ) ? $this->anchor( $members, $groups, $id, null ) : null;
		if ( null !== $anchor && $anchor !== $id ) {
			$uuid = $uuid_of( $anchor );
			if ( null !== $uuid ) {
				$fields[ self::TRANSLATIONS ] = array( (string) array_search( $anchor, $members, true ) => $uuid );
			}
		}
		if ( ! isset( $fields[ self::TRANSLATIONS ] ) ) {
			foreach ( $pending as $field => $uuids ) {
				if ( 0 === strpos( $field, self::PENDING ) && isset( $uuids[0] ) && strlen( $field ) > strlen( self::PENDING ) ) {
					$fields[ self::TRANSLATIONS ] = array( substr( $field, strlen( self::PENDING ) ) => $uuids[0] );
					break;
				}
			}
		}
		return $fields;
	}

	/**
	 * The anchor of a group, chosen alike on every site: among the members StageBridge manages
	 * here, the oldest post by its date and then the language slug that sorts first; for terms
	 * the language slug that sorts first. Null when no member is managed here.
	 *
	 * @param array<string, int> $members   Members by language slug.
	 * @param string             $taxonomy  Translation group taxonomy.
	 * @param int                $own       The object written or read, always counted as managed.
	 * @param string|null        $own_date  Its post date when it is not written yet, null to read it.
	 */
	private function anchor( array $members, string $taxonomy, int $own, ?string $own_date ): ?int {
		$found = null;
		$best  = null;
		foreach ( $members as $slug => $member ) {
			if ( $member !== $own && ! $this->present( $member, $taxonomy ) ) {
				continue;
			}
			$date = '';
			if ( self::POST_GROUPS === $taxonomy ) {
				$post = $member === $own && null !== $own_date ? null : get_post( $member );
				$date = $member === $own && null !== $own_date ? $own_date : ( $post instanceof \WP_Post ? (string) $post->post_date : '' );
			}
			$key = array( $date, (string) $slug );
			if ( null === $best || $key < $best ) {
				$best  = $key;
				$found = $member;
			}
		}
		return $found;
	}

	/**
	 * Whether StageBridge manages a group member here: it exists and is not in the trash.
	 *
	 * @param int    $member   Object ID.
	 * @param string $taxonomy Translation group taxonomy.
	 */
	private function present( int $member, string $taxonomy ): bool {
		$references = $this->site->references();
		if ( self::POST_GROUPS === $taxonomy ) {
			$post = $member > 0 ? get_post( $member ) : null;
			return $post instanceof \WP_Post && null !== $references->post_resource_type( $post );
		}
		$term = $member > 0 ? get_term( $member ) : null;
		return $term instanceof \WP_Term && null !== $references->term_resource_type( $term );
	}

	/**
	 * Load the members of the groups of a page of objects that are not in the page.
	 *
	 * @param int[]  $ids      Object IDs of the page.
	 * @param string $taxonomy Translation group taxonomy.
	 */
	private function prime_members( array $ids, string $taxonomy ): void {
		$others = array();
		foreach ( $ids as $id ) {
			$group = $this->object_term( $id, $taxonomy );
			foreach ( null === $group ? array() : self::members( $group ) as $member ) {
				$others[ $member ] = $member;
			}
		}
		$others = array_values( array_diff( $others, $ids ) );
		if ( array() === $others ) {
			return;
		}
		if ( self::POST_GROUPS === $taxonomy ) {
			_prime_post_caches( $others, false, false );
			$this->site->references()->warm( $others, array() );
		} else {
			_prime_term_caches( $others, false );
			$this->site->references()->warm( array(), $others );
		}
	}

	/**
	 * Title of a post or name of a term, for a message.
	 *
	 * @param int  $id   Object ID.
	 * @param bool $term Whether it is a term.
	 */
	private function label( int $id, bool $term ): string {
		if ( $term ) {
			$found = get_term( $id );
			return $found instanceof \WP_Term ? $found->name : (string) $id;
		}
		$title = get_the_title( $id );
		return '' === $title ? '#' . $id : $title;
	}

	/**
	 * Put an object in its anchor's group, or, without an anchor, in no group but one it anchors.
	 *
	 * @param int                           $id       Object ID.
	 * @param string                        $taxonomy Translation group taxonomy.
	 * @param string|null                   $language The object's language slug.
	 * @param array{0: string, 1: int}|null $anchor   The anchor's language slug and local ID, 0 when it is not here yet.
	 * @param string|null                   $date     The post's date from the payload, null for a term.
	 * @throws \RuntimeException When WordPress refuses.
	 */
	private function join( int $id, string $taxonomy, ?string $language, ?array $anchor, ?string $date ): void {
		$own = $this->group_now( $id, $taxonomy );
		if ( null === $anchor || null === $language || $anchor[0] === $language ) {
			// The object carries no group: it stays only in a group it anchors here, by the rule both sites read with.
			// One that anchors its group here now never leaves it while other members remain: they would lose
			// their link (link_kept() names the member to link through instead).
			$anchoring = isset( $this->anchoring[ $taxonomy . ':' . $id ] );
			unset( $this->anchoring[ $taxonomy . ':' . $id ] );
			if ( null !== $own && ! $anchoring && $this->anchor( self::members( $own ), $taxonomy, $id, $date ) !== $id ) {
				$this->leave_group( $id, $taxonomy );
			}
			return;
		}
		list( $anchor_language, $anchor_id ) = $anchor;
		if ( $anchor_id < 1 || $anchor_id === $id ) {
			// The anchor is not here yet: no group until it arrives and this object is written again.
			if ( null !== $own ) {
				$this->leave_group( $id, $taxonomy );
			}
			return;
		}
		$group = $this->group_now( $anchor_id, $taxonomy );
		if ( null !== $group && null !== $own && (int) $own->term_id === (int) $group->term_id ) {
			$members = self::members( $group );
			if ( ( $members[ $language ] ?? 0 ) === $id && ( $members[ $anchor_language ] ?? 0 ) === $anchor_id && $this->anchor( $members, $taxonomy, $id, $date ) === $anchor_id ) {
				// Already linked so: nothing is written.
				return;
			}
		}
		if ( null !== $own && ( null === $group || (int) $own->term_id !== (int) $group->term_id ) ) {
			$this->leave_group( $id, $taxonomy );
			$group = $this->group_now( $anchor_id, $taxonomy );
		}
		if ( null !== $group ) {
			// One member per language, as Polylang keeps it. check() refused a managed one: what is left is in the trash or gone.
			$taken = self::members( $group )[ $language ] ?? 0;
			if ( $taken > 0 && $taken !== $id && $taken !== $anchor_id ) {
				if ( $this->present( $taken, $taxonomy ) ) {
					throw new \RuntimeException( 'The group holds another translation in this language.' );
				}
				$this->leave_group( $taken, $taxonomy );
			}
			$fresh = get_term( (int) $group->term_id, $taxonomy );
			$group = $fresh instanceof \WP_Term ? $fresh : null;
		}
		$description = null === $group ? array() : self::description( $group );
		foreach ( $description as $key => $value ) {
			if ( is_numeric( $value ) && in_array( (int) $value, array( $id, $anchor_id ), true ) ) {
				unset( $description[ $key ] );
			}
		}
		$description[ $anchor_language ] = $anchor_id;
		$description[ $language ]        = $id;
		$serialized                      = (string) maybe_serialize( $description );
		if ( null === $group ) {
			$created = wp_insert_term( uniqid( 'pll_' ), $taxonomy, array( 'description' => $serialized ) );
			self::check_result( $created );
			$group_id = is_array( $created ) ? (int) $created['term_id'] : 0;
			self::check_result( wp_set_object_terms( $anchor_id, array( $group_id ), $taxonomy ) );
		} else {
			$group_id = (int) $group->term_id;
			self::check_result( wp_update_term( $group_id, $taxonomy, array( 'description' => $serialized ) ) );
		}
		self::check_result( wp_set_object_terms( $id, array( $group_id ), $taxonomy ) );
	}

	/**
	 * An object's translation group as the database holds it now. A group is written whole, so a copy WordPress still
	 * holds from before a person linked another translation would drop that link.
	 *
	 * @param int    $id       Object ID.
	 * @param string $taxonomy Translation group taxonomy.
	 * @throws \RuntimeException When the database did not answer.
	 */
	private function group_now( int $id, string $taxonomy ): ?\WP_Term {
		wp_cache_delete( (string) $id, $taxonomy . '_relationships' );
		wp_cache_set_terms_last_changed();
		try {
			$group = Answered::by(
				function () use ( $id, $taxonomy ): ?\WP_Term {
					return $this->object_term( $id, $taxonomy );
				}
			);
			if ( null === $group ) {
				return null;
			}
			wp_cache_delete( (string) $group->term_id, 'terms' );
			$now = Answered::by(
				static function () use ( $group, $taxonomy ) {
					return get_term( (int) $group->term_id, $taxonomy );
				}
			);
		} catch ( \RuntimeException $e ) {
			wp_cache_delete( (string) $id, $taxonomy . '_relationships' );
			throw $e;
		}
		return $now instanceof \WP_Term ? $now : null;
	}

	/**
	 * Whether an object anchors its group here now while other members StageBridge manages remain in it.
	 *
	 * @param \WP_Term $group    Its group term.
	 * @param string   $taxonomy Translation group taxonomy.
	 * @param int      $id       Object ID.
	 */
	private function anchors_others( \WP_Term $group, string $taxonomy, int $id ): bool {
		$members = self::members( $group );
		if ( ! in_array( $id, $members, true ) || $this->anchor( $members, $taxonomy, $id, null ) !== $id ) {
			return false;
		}
		foreach ( $members as $member ) {
			if ( $member !== $id && $this->present( $member, $taxonomy ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Relate an object to the language term of a slug, or to none. Whether it changed.
	 *
	 * @param int         $id       Object ID.
	 * @param string      $taxonomy Language taxonomy.
	 * @param string      $prefix   Slug prefix of its terms.
	 * @param string|null $slug     Language slug, null for no language.
	 * @throws \RuntimeException When WordPress refuses.
	 */
	private function set_language( int $id, string $taxonomy, string $prefix, ?string $slug ): bool {
		$current = $this->object_term( $id, $taxonomy );
		if ( ( null === $current ? null : self::without_prefix( $current->slug, $prefix ) ) === $slug ) {
			return false;
		}
		if ( null === $slug ) {
			wp_delete_object_term_relationships( $id, $taxonomy );
			return true;
		}
		$term   = $this->language_term( $taxonomy, $prefix, $slug );
		$result = wp_set_object_terms( $id, array( (int) $term->term_id ), $taxonomy );
		if ( $result instanceof \WP_Error ) {
			throw new \RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return true;
	}

	/**
	 * Take an object out of its translation group, as Polylang's delete_translation() does, and drop its
	 * relationship to the group. A group left without members is deleted.
	 *
	 * @param int    $id       Object ID.
	 * @param string $taxonomy Translation group taxonomy.
	 */
	private function leave_group( int $id, string $taxonomy ): void {
		$group = $this->group_now( $id, $taxonomy );
		if ( null === $group ) {
			return;
		}
		$description = self::description( $group );
		foreach ( $description as $key => $value ) {
			if ( is_numeric( $value ) && (int) $value === $id ) {
				unset( $description[ $key ] );
			}
		}
		$left = array_filter(
			$description,
			static function ( $value ): bool {
				return is_numeric( $value ) && (int) $value > 0;
			}
		);
		if ( array() === $left ) {
			wp_delete_term( (int) $group->term_id, $taxonomy );
			return;
		}
		wp_update_term( (int) $group->term_id, $taxonomy, array( 'description' => (string) maybe_serialize( $description ) ) );
		// Last, as Polylang does: a description that can't be written leaves the object where it was.
		wp_remove_object_terms( $id, array( (int) $group->term_id ), $taxonomy );
	}

	/**
	 * The term of a language slug on this site.
	 *
	 * @param string $taxonomy Language taxonomy.
	 * @param string $prefix   Slug prefix of its terms.
	 * @param string $slug     Language slug.
	 * @throws LanguageMissing When this site has no such language.
	 */
	private function language_term( string $taxonomy, string $prefix, string $slug ): \WP_Term {
		$term = get_term_by( 'slug', $prefix . $slug, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			throw new LanguageMissing(
				sprintf(
					/* translators: %s: language code, for example "ja". */
					esc_html__( 'This site has no Polylang language with the code %s. Add the language under Languages, then try again.', 'stagebridge' ),
					esc_html( $slug )
				)
			);
		}
		return $term;
	}

	/**
	 * An object's term of a taxonomy, the lowest ID when there are several, read as get_the_terms()
	 * reads it (from the object term cache, primed with a page of posts) but without its filter.
	 *
	 * @param int    $id       Object ID.
	 * @param string $taxonomy Taxonomy.
	 */
	private function object_term( int $id, string $taxonomy ): ?\WP_Term {
		if ( $id < 1 || ! taxonomy_exists( $taxonomy ) ) {
			return null;
		}
		$terms = get_object_term_cache( $id, $taxonomy );
		if ( false === $terms ) {
			$terms = wp_get_object_terms( $id, $taxonomy, array( 'update_term_meta_cache' => false ) );
			if ( $terms instanceof \WP_Error ) {
				return null;
			}
			wp_cache_add( (string) $id, wp_list_pluck( $terms, 'term_id' ), $taxonomy . '_relationships' );
		}
		$found = null;
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( null === $found || $term->term_id < $found->term_id ) {
				$found = $term;
			}
		}
		return $found;
	}

	/**
	 * The description of a group term, unserialized without objects.
	 *
	 * @param \WP_Term $group Group term.
	 * @return array<int|string, mixed>
	 */
	private static function description( \WP_Term $group ): array {
		$raw = (string) $group->description;
		if ( ! is_serialized( $raw ) ) {
			return array();
		}
		$value = @unserialize( trim( $raw ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- Polylang's own storage; no objects are ever built.
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Members of a group: language slug to object ID.
	 *
	 * @param \WP_Term $group Group term.
	 * @return array<string, int>
	 */
	private static function members( \WP_Term $group ): array {
		$members = array();
		foreach ( self::description( $group ) as $slug => $value ) {
			if ( is_string( $slug ) && '' !== $slug && is_numeric( $value ) && (int) $value > 0 ) {
				$members[ $slug ] = (int) $value;
			}
		}
		return $members;
	}

	/**
	 * The language slug of a payload, or null.
	 *
	 * @param array<string, mixed> $payload Payload.
	 */
	private static function language_of( array $payload ): ?string {
		$language = $payload[ self::LANGUAGE ] ?? null;
		return is_string( $language ) && '' !== $language ? $language : null;
	}

	/**
	 * The post date a payload carries, or null.
	 *
	 * @param array<string, mixed> $payload Payload.
	 */
	private static function date_of( array $payload ): ?string {
		$date = $payload['date'] ?? null;
		return is_string( $date ) ? $date : null;
	}

	/**
	 * The anchor a payload names: its language slug and UUID, or null.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @return array{0: string, 1: string}|null
	 */
	private static function anchor_of( array $payload ): ?array {
		$found = $payload[ self::TRANSLATIONS ] ?? array();
		foreach ( is_array( $found ) ? $found : array() as $slug => $uuid ) {
			if ( is_string( $slug ) && '' !== $slug && is_string( $uuid ) && '' !== $uuid ) {
				return array( $slug, $uuid );
			}
		}
		return null;
	}

	/**
	 * A language slug without the term prefix.
	 *
	 * @param string $slug   Term slug.
	 * @param string $prefix Prefix.
	 */
	private static function without_prefix( string $slug, string $prefix ): ?string {
		if ( '' !== $prefix ) {
			if ( 0 !== strpos( $slug, $prefix ) ) {
				return null;
			}
			$slug = substr( $slug, strlen( $prefix ) );
		}
		return '' === $slug ? null : $slug;
	}

	/**
	 * Throw a WordPress error.
	 *
	 * @param mixed $result Result of a WordPress call.
	 * @throws \RuntimeException When the result is an error.
	 */
	private static function check_result( $result ): void {
		if ( $result instanceof \WP_Error ) {
			throw new \RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
	}
}
