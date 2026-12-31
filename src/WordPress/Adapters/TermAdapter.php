<?php
/**
 * Terms of portable taxonomies.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Database\Answered;
use StageBridge\Kernel\Contracts\LinksGroupMembers;
use StageBridge\Kernel\Contracts\MatchesNewResources;
use StageBridge\Kernel\Contracts\UserFacingFailure;
use StageBridge\WordPress\AddressHolder;
use StageBridge\WordPress\ContentLanguages;
use StageBridge\WordPress\OlderForm;
use StageBridge\WordPress\PendingReferences;
use StageBridge\WordPress\References;
use StageBridge\WordPress\RemovedPosts;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Categories, tags, post formats, block theme terms and terms of public
 * custom taxonomies. Menus are handled by the menu adapter.
 *
 * Payload fields: taxonomy, name, slug, description, parent and meta, for a product
 * category or brand its picture, and with a multilingual module (ContentLanguages) the
 * term's language and translations when it has them. The term count is derived data and
 * is left out.
 */
final class TermAdapter extends TermRecords implements LinksGroupMembers, MatchesNewResources, \StageBridge\Kernel\Contracts\HoldsLinks, \StageBridge\Kernel\Contracts\ChecksAddress {

	/**
	 * Where WooCommerce keeps the number of a term's picture, by taxonomy. Earlier versions left it out (OlderForm).
	 */
	private const PICTURES = array(
		'product_cat'   => 'thumbnail_id',
		'product_brand' => 'thumbnail_id',
	);

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return References::TYPE_TERM;
	}

	/**
	 * Fields merge independently.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}

	/**
	 * Whether the term belongs to a portable taxonomy.
	 *
	 * @param \WP_Term $term Term.
	 */
	protected function owns( \WP_Term $term ): bool {
		return References::TYPE_TERM === $this->site->references()->term_resource_type( $term );
	}

	/**
	 * Term IDs by taxonomy, parents first.
	 *
	 * @return list<int>
	 */
	protected function discovery_ids(): array {
		$taxonomies = $this->site->policy()->taxonomies();
		sort( $taxonomies, SORT_STRING );
		return $this->ids_parents_first( $taxonomies );
	}

	/**
	 * Taxonomy and slug of every term, parents first: WordPress keeps a slug once in a taxonomy.
	 *
	 * @return array<int|string, string>
	 * @throws DiscoveryUnreadable When the database does not return the list.
	 */
	public function new_match_keys(): array {
		global $wpdb;
		$ids = $this->discovery_ids();
		if ( array() === $ids ) {
			return array();
		}
		$taxonomies = $this->site->policy()->taxonomies();
		$rows       = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Planning reads current state, one query.
			$wpdb->prepare(
				'SELECT t.term_id, t.slug, tt.taxonomy FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy IN (' . implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are generated.
				array_merge( array( $wpdb->terms, $wpdb->term_taxonomy ), $taxonomies )
			),
			ARRAY_N
		);
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			throw new DiscoveryUnreadable( $this->get_type(), (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
		}
		$slugs = array();
		foreach ( $rows as $row ) {
			if ( '' !== (string) $row[1] ) {
				$slugs[ (int) $row[0] ] = $row[2] . '|' . $row[1];
			}
		}
		$keys = array();
		foreach ( $ids as $id ) {
			if ( isset( $slugs[ $id ] ) ) {
				$keys[ $id ] = $slugs[ $id ];
			}
		}
		return $keys;
	}

	/**
	 * Its parent and language: "Events" under Music and "Events" under Sports are two categories.
	 *
	 * @param string $local_key Term ID.
	 */
	public function new_match_context( string $local_key ): ?string {
		$term = $this->load( $local_key );
		if ( null === $term ) {
			return null;
		}
		$languages = $this->site->languages();
		$parent    = $term->parent > 0
			? $this->site->references()->term_uuid( (int) $term->parent, false )
			: (string) $this->site->term_ref( 0, $this->site->pending()->get( PendingReferences::KIND_TERM, $local_key ), 'parent' );
		if ( null === $parent ) {
			// Its parent has no identity yet, so it is not the other site's parent. None is given here: the
			// parent may be the next one to match.
			return null;
		}
		return $parent . '|' . ( null === $languages ? '' : (string) $languages->term_language( (int) $term->term_id ) );
	}

	/**
	 * Null: a term has no date.
	 *
	 * @param string $local_key Term ID.
	 */
	public function new_match_state( string $local_key ): ?string {
		unset( $local_key );
		return null;
	}

	/**
	 * Whether a post, term or option on this site waits for a term under a UUID.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function waits_for_identity( string $uuid ): bool {
		return $this->site->pending()->waits_for( $uuid );
	}

	/**
	 * Every UUID something on this site waits for.
	 *
	 * @return array<string, true>
	 */
	public function waited_identities(): array {
		return $this->site->pending()->waited();
	}

	/**
	 * Fill in what waits on this site for a term that is here.
	 *
	 * @param string $uuid      Resource UUID.
	 * @param string $local_key Term ID.
	 */
	public function fill_waiting( string $uuid, string $local_key ): void {
		$this->site->pending()->resolve( $uuid, null, PendingReferences::KIND_TERM, $local_key );
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Term                    $term    Term.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Term $term, array $pending ): array {
		$meta = array();
		foreach ( $this->site->policy()->term_meta_keys( $term->taxonomy ) as $key ) {
			$values = get_term_meta( $term->term_id, $key, false );
			if ( is_array( $values ) && array() !== $values ) {
				$meta[ $key ] = array_values( $values );
			}
		}

		$payload   = array(
			'taxonomy'    => $term->taxonomy,
			'name'        => $term->name,
			'slug'        => $term->slug,
			'description' => $term->description,
			'parent'      => $this->site->term_ref( (int) $term->parent, $pending, 'parent' ),
			'meta'        => $meta,
		);
		if ( isset( self::PICTURES[ $term->taxonomy ] ) && ! OlderForm::is_on() ) {
			$payload['picture'] = $this->site->post_ref( self::picture_of( $term ), $pending, 'picture' );
		}
		$languages = $this->site->languages();
		return null === $languages ? $payload : array_merge( $payload, $languages->read_term( $term, $pending ) );
	}

	/**
	 * Media ID of a term's picture as stored, 0 for none.
	 *
	 * @param \WP_Term $term Term.
	 */
	private static function picture_of( \WP_Term $term ): int {
		return isset( self::PICTURES[ $term->taxonomy ] ) ? max( 0, (int) get_term_meta( $term->term_id, self::PICTURES[ $term->taxonomy ], true ) ) : 0;
	}

	/**
	 * Parent and picture a payload names that are not here (HoldsLinks).
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function lacking_links( array $payload ): array {
		$uuid    = $payload['parent'] ?? null;
		$picture = $payload['picture'] ?? null;
		$lacking = is_string( $uuid ) && '' !== $uuid && null === $this->site->references()->local_term( $uuid ) ? array( $uuid ) : array();
		if ( is_string( $picture ) && '' !== $picture && null === $this->site->references()->local_post( $picture ) ) {
			$lacking[] = $picture;
		}
		return $lacking;
	}

	/**
	 * Whether the term's parent or picture is there but reads as no link (HoldsLinks).
	 *
	 * @param string $local_key Term ID.
	 * @return list<string>
	 */
	public function lost_links( string $local_key ): array {
		$term = $this->load( $local_key );
		return array_merge( null !== $term && $this->parent_unread( $term ) ? array( 'parent' ) : array(), array_keys( $this->unread_links( $local_key ) ) );
	}

	/**
	 * A picture in the trash, kept beside the copy (HoldsLinks). Terms have no trash, so a parent is never in it.
	 *
	 * @param string $local_key Term ID.
	 * @return array<string, int>
	 */
	public function unread_links( string $local_key ): array {
		$term    = OlderForm::is_on() ? null : $this->load( $local_key );
		$picture = null === $term ? 0 : self::picture_of( $term );
		return $this->site->post_unread( $picture ) ? array( 'picture' => $picture ) : array();
	}

	/**
	 * Put that picture back (unread_links()).
	 *
	 * @param string             $local_key Term ID.
	 * @param array<string, int> $links     Links.
	 */
	public function restore_unread_links( string $local_key, array $links ): void {
		$term    = $this->load( $local_key );
		$picture = (int) ( $links['picture'] ?? 0 );
		if ( null !== $term && isset( self::PICTURES[ $term->taxonomy ] ) && 0 === self::picture_of( $term ) && $this->site->post_unread( $picture ) ) {
			update_term_meta( $term->term_id, self::PICTURES[ $term->taxonomy ], $picture );
		}
	}

	/**
	 * A payload with the term's own parent and picture where the new one is not here (HoldsLinks).
	 *
	 * @param string               $local_key Term ID.
	 * @param array<string, mixed> $payload   Payload to write.
	 * @param string[]             $absent    UUIDs that are not here and do not come.
	 * @param string[]             $lost      Fields the source lost without a person clearing them.
	 * @return array<string, mixed>
	 */
	public function keep_links( string $local_key, array $payload, array $absent, array $lost ): array {
		$term = $this->load( $local_key );
		$uuid = $payload['parent'] ?? null;
		if ( null !== $term && $term->parent > 0 && ( null === $uuid ? in_array( 'parent', $lost, true ) : in_array( $uuid, $absent, true ) ) ) {
			$payload['parent'] = $this->site->references()->term_uuid( (int) $term->parent );
		}
		$own  = null === $term || ! array_key_exists( 'picture', $payload ) ? 0 : self::picture_of( $term );
		$uuid = $payload['picture'] ?? null;
		if ( $own > 0 && ( null === $uuid ? in_array( 'picture', $lost, true ) : in_array( $uuid, $absent, true ) ) ) {
			$payload['picture'] = $this->site->references()->post_uuid( $own );
		}
		return $payload;
	}

	/**
	 * Parent to write: the term keeps one that reads as no link when the payload names none.
	 *
	 * @param \WP_Term|null $existing   Term to replace.
	 * @param mixed         $uuid       UUID from the payload, or null.
	 * @param Unresolved    $unresolved Collects references not here yet.
	 */
	private function parent_over( ?\WP_Term $existing, $uuid, Unresolved $unresolved ): int {
		if ( null === $uuid && null !== $existing && $this->parent_unread( $existing ) ) {
			return (int) $existing->parent;
		}
		return $this->site->import_term( $uuid, 'parent', $unresolved );
	}

	/**
	 * Whether a term has a parent that is there but reads as no link.
	 *
	 * @param \WP_Term $term Term.
	 */
	private function parent_unread( \WP_Term $term ): bool {
		return $term->parent > 0 && null === $this->site->references()->term_uuid( (int) $term->parent ) && get_term( (int) $term->parent ) instanceof \WP_Term;
	}

	/**
	 * The pictures of a page of terms load together, and with a multilingual module their language and group.
	 *
	 * @param int[] $ids Term IDs of the page.
	 */
	protected function prime_page( array $ids ): void {
		$pictures = array();
		foreach ( OlderForm::is_on() ? array() : $ids as $id ) {
			$term = get_term( $id );
			if ( $term instanceof \WP_Term && self::picture_of( $term ) > 0 ) {
				$pictures[] = self::picture_of( $term );
			}
		}
		if ( array() !== $pictures ) {
			_prime_post_caches( $pictures, false, false );
			$this->site->references()->warm( array_values( array_unique( $pictures ) ), array() );
		}
		$languages = $this->site->languages();
		if ( null !== $languages ) {
			$languages->prime_terms( $ids );
		}
	}

	/**
	 * Write the term and its owned meta.
	 *
	 * @param \WP_Term|null        $existing   Term to replace.
	 * @param array<string, mixed> $payload    Payload.
	 * @param Unresolved           $unresolved Collects references not here yet.
	 * @throws \InvalidArgumentException When the taxonomy is not portable here or differs from the existing term.
	 */
	protected function write( ?\WP_Term $existing, array $payload, Unresolved $unresolved ): int {
		$taxonomy = (string) ( $payload['taxonomy'] ?? '' );
		if ( ! $this->site->policy()->is_portable_taxonomy( $taxonomy ) ) {
			throw new \InvalidArgumentException( sprintf( 'Taxonomy "%s" is not portable on this site.', $taxonomy ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( null !== $existing && $existing->taxonomy !== $taxonomy ) {
			throw new \InvalidArgumentException( 'A term cannot move to another taxonomy.' );
		}

		$args      = array(
			'slug'        => (string) ( $payload['slug'] ?? '' ),
			'description' => (string) ( $payload['description'] ?? '' ),
			'parent'      => $this->parent_over( $existing, $payload['parent'] ?? null, $unresolved ),
		);
		$name      = (string) ( $payload['name'] ?? '' );
		$languages = $this->site->languages();
		if ( null === $languages ) {
			return $this->write_term( $existing, $payload, $unresolved, $taxonomy, $args, $name, null );
		}
		$languages->check( $payload, true, null === $existing ? 0 : (int) $existing->term_id );
		return $languages->exactly(
			function () use ( $existing, $payload, $unresolved, $taxonomy, $args, $name, $languages ): int {
				return $this->write_term( $existing, $payload, $unresolved, $taxonomy, $args, $name, $languages );
			}
		);
	}

	/**
	 * Write a term: its language as it is created or before it is updated, its translation group last.
	 *
	 * @param \WP_Term|null                                         $existing   Term to replace.
	 * @param array<string, mixed>                                  $payload    Payload.
	 * @param Unresolved                                            $unresolved Collects references not here yet.
	 * @param string                                                $taxonomy   Taxonomy.
	 * @param array{slug: string, description: string, parent: int} $args    Term arguments.
	 * @param string                                                $name       Name.
	 * @param ContentLanguages|null                                 $languages  Languages, null without a multilingual module.
	 */
	private function write_term( ?\WP_Term $existing, array $payload, Unresolved $unresolved, string $taxonomy, array $args, string $name, ?ContentLanguages $languages ): int {
		// A payload of an earlier version says nothing about a picture: the term keeps its own. Looked up before anything
		// is written, so a database that does not answer stops the item first.
		$picture = isset( self::PICTURES[ $taxonomy ] ) && array_key_exists( 'picture', $payload )
			? $this->site->import_post_over( null === $existing ? 0 : self::picture_of( $existing ), $payload['picture'], 'picture', $unresolved )
			: null;
		if ( null !== $existing && null !== $languages ) {
			$languages->write_term_language( $existing->term_id, $payload );
		}

		if ( null === $existing && null !== $languages ) {
			// The language is set as WordPress creates the term, before Polylang would give it the default one.
			$result = $languages->create_term(
				$taxonomy,
				$payload,
				(int) $args['parent'],
				static function () use ( $name, $taxonomy, $args ) {
					return wp_insert_term( wp_slash( $name ), $taxonomy, wp_slash( $args ) );
				}
			);
		} elseif ( null === $existing ) {
			$result = wp_insert_term( wp_slash( $name ), $taxonomy, wp_slash( $args ) );
		} else {
			$result = wp_update_term( $existing->term_id, $taxonomy, wp_slash( array_merge( $args, array( 'name' => $name ) ) ) );
		}
		self::check( $result );
		$id = is_array( $result ) ? (int) $result['term_id'] : 0;

		$meta = isset( $payload['meta'] ) && is_array( $payload['meta'] ) ? $payload['meta'] : array();
		foreach ( $this->site->policy()->term_meta_keys( $taxonomy ) as $key ) {
			$values = isset( $meta[ $key ] ) && is_array( $meta[ $key ] ) ? array_values( $meta[ $key ] ) : array();
			delete_term_meta( $id, $key );
			foreach ( $values as $value ) {
				add_term_meta( $id, $key, wp_slash( $value ) );
			}
		}
		if ( null !== $picture ) {
			self::write_picture( $id, self::PICTURES[ $taxonomy ], $picture );
		}
		if ( null !== $languages ) {
			$languages->write_term_language( $id, $payload );
			$languages->write_term_translations( $id, $payload, $unresolved );
		}

		return $id;
	}

	/**
	 * Store a term's picture. WooCommerce's own "0" for none stays as it is.
	 *
	 * @param int    $id      Term ID.
	 * @param string $key     Meta key.
	 * @param int    $picture Media ID, 0 for none.
	 */
	private static function write_picture( int $id, string $key, int $picture ): void {
		if ( $picture > 0 ) {
			update_term_meta( $id, $key, $picture );
		} elseif ( (int) get_term_meta( $id, $key, true ) > 0 ) {
			delete_term_meta( $id, $key );
		}
	}

	/**
	 * The stored fields the payload does not carry. A picture it names comes back with it, under the number it then has.
	 *
	 * @param string $local_key Term ID.
	 * @return list<array{0: string, 1: string|null}>
	 */
	public function unknown_fields( string $local_key ): array {
		$term  = $this->load( $local_key );
		$named = null !== $term && ! OlderForm::is_on() && null !== $this->site->references()->post_uuid( self::picture_of( $term ) );
		return \StageBridge\WordPress\UnknownFields::read( 'term', (int) $local_key, $named ? array( self::PICTURES[ $term->taxonomy ] ) : array() );
	}

	/**
	 * Also the picture.
	 *
	 * @param int $id Term ID.
	 * @return string[]|null
	 */
	protected function own_fields( int $id ): ?array {
		$own  = parent::own_fields( $id );
		$term = null === $own ? null : $this->load( (string) $id );
		return null !== $term && isset( self::PICTURES[ $term->taxonomy ] ) ? array_merge( $own, array( self::PICTURES[ $term->taxonomy ] ) ) : $own;
	}

	/**
	 * Delete the term.
	 *
	 * Deleting a term also takes it off every post filed under it, moves its
	 * child terms to its parent and deletes menu items that link to it. Writes
	 * run before deletions and a removed child or post goes before its term, so
	 * whatever still uses the term here is this site's own or a change left
	 * unticked: the term stays and the review of what happened says why, as for menus.
	 * Posts StageBridge moved to the trash do not hold it back.
	 *
	 * @param \WP_Term $term Term.
	 * @throws TermInUse         When the term is still in use here, or is the default category.
	 * @throws \RuntimeException When WordPress refuses.
	 */
	protected function delete( \WP_Term $term ): void {
		if ( self::in_use( $term ) ) {
			throw TermInUse::of( $term ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
		}

		// WordPress files each post under what it reads there without this term, so a read that was not answered
		// would take the post out of all its terms. This term is always among them: none means no answer.
		$filed = static function ( $terms ) {
			if ( array() === $terms ) {
				Answered::check( $GLOBALS['wpdb'] );
			}
			return $terms;
		};
		add_filter( 'get_object_terms', $filed, PHP_INT_MIN );
		try {
			$result = wp_delete_term( $term->term_id, $term->taxonomy );
		} finally {
			remove_filter( 'get_object_terms', $filed, PHP_INT_MIN );
		}
		self::check( $result );
		if ( 0 === $result ) {
			// WordPress's answer for the default category, and for the default term of any other taxonomy.
			throw TermInUse::as_default(); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
		}
		if ( true !== $result ) {
			throw new \RuntimeException( 'WordPress did not delete the term.' );
		}
	}

	/**
	 * Whether a post, a child term or a published menu item still uses the term here.
	 *
	 * Read from the tables, in every language and without loading the posts: rows left behind for posts
	 * that no longer exist, and menu items WordPress keeps as drafts, use nothing. A post in the trash
	 * keeps its identity and uses the term, unless it is still in the trash StageBridge put it in: gone on
	 * the source (RemovedPosts) or put back to before a pull by Undo (PostRecords::UNDONE_META), with a mark
	 * that still holds (RemovedPosts::still_stagebridge_s()).
	 *
	 * @param \WP_Term $term Term.
	 * @throws \RuntimeException When the database did not answer: whether something uses the term is not known.
	 */
	private static function in_use( \WP_Term $term ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read right before the delete, never cached.
		$child = $wpdb->get_var( $wpdb->prepare( 'SELECT term_id FROM %i WHERE taxonomy = %s AND parent = %d LIMIT 1', $wpdb->term_taxonomy, $term->taxonomy, $term->term_id ) );
		if ( null !== $child ) {
			return true;
		}
		Answered::check( $wpdb );
		$post = $wpdb->get_var( $wpdb->prepare( 'SELECT p.ID FROM %i r INNER JOIN %i p ON p.ID = r.object_id WHERE r.term_taxonomy_id = %d AND p.post_status NOT IN ( %s, %s ) LIMIT 1', $wpdb->term_relationships, $wpdb->posts, $term->term_taxonomy_id, 'auto-draft', 'trash' ) );
		if ( null !== $post ) {
			return true;
		}
		Answered::check( $wpdb );
		// A post in the trash keeps the term unless it is still in the trash StageBridge put it in. Posts a
		// removal marked no earlier than WordPress's newest trash time are let through here, in one read, by
		// the rule of RemovedPosts::still_stagebridge_s(). The rest
		// are checked one by one (an Undo mark), and past a hundred of them the term is kept: reading each
		// would cost too much, and keeping it loses nothing.
		$trashed = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					'SELECT p.ID FROM %i r INNER JOIN %i p ON p.ID = r.object_id LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s WHERE r.term_taxonomy_id = %d AND p.post_status = %s AND NOT ( CAST( COALESCE( m.meta_value, 0 ) AS UNSIGNED ) > 0 AND COALESCE( ( SELECT MAX( CAST( t.meta_value AS UNSIGNED ) ) FROM %i t WHERE t.post_id = p.ID AND t.meta_key = %s ), 0 ) BETWEEN 1 AND CAST( COALESCE( m.meta_value, 0 ) AS UNSIGNED ) ) LIMIT 101',
					$wpdb->term_relationships,
					$wpdb->posts,
					$wpdb->postmeta,
					RemovedPosts::META,
					$term->term_taxonomy_id,
					'trash',
					$wpdb->postmeta,
					'_wp_trash_meta_time'
				)
			)
		);
		Answered::check( $wpdb );
		if ( count( $trashed ) > 100 ) {
			return true;
		}
		foreach ( $trashed as $id ) {
			if ( ! RemovedPosts::still_stagebridge_s( $id ) ) {
				return true;
			}
		}
		$item = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT p.ID FROM %i p INNER JOIN %i t ON t.post_id = p.ID AND t.meta_key = %s AND t.meta_value = %s INNER JOIN %i o ON o.post_id = p.ID AND o.meta_key = %s AND o.meta_value = %s INNER JOIN %i i ON i.post_id = p.ID AND i.meta_key = %s AND i.meta_value = %s WHERE p.post_type = %s AND p.post_status = %s LIMIT 1',
				$wpdb->posts,
				$wpdb->postmeta,
				'_menu_item_type',
				'taxonomy',
				$wpdb->postmeta,
				'_menu_item_object',
				$term->taxonomy,
				$wpdb->postmeta,
				'_menu_item_object_id',
				(string) $term->term_id,
				'nav_menu_item',
				'publish'
			)
		);
		// phpcs:enable
		Answered::check( $wpdb );
		return null !== $item;
	}

	/**
	 * Translations are linked through their original (ContentLanguages::TRANSLATIONS).
	 */
	public function group_field(): string {
		return null === $this->site->languages() ? '' : ContentLanguages::TRANSLATIONS;
	}

	/**
	 * UUIDs of the other managed members of its translation group here.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function group_members( string $local_key ): array {
		$languages = $this->site->languages();
		$found     = $this->load( $local_key );
		return null === $languages || null === $found ? array() : $languages->group_members( (int) $found->term_id, true );
	}

	/**
	 * Local keys of the other members of its translation group here, those in the trash included.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function group_member_keys( string $local_key ): array {
		$languages = $this->site->languages();
		$found     = $this->load( $local_key );
		return null === $languages || null === $found ? array() : array_map( 'strval', $languages->group_member_ids( (int) $found->term_id, true ) );
	}

	/**
	 * Its payload linked as its translation group would be here without some members.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Payload.
	 * @param string[]             $without   UUIDs of the members left out.
	 * @return array<string, mixed>
	 */
	public function link_without( string $local_key, array $payload, array $without ): array {
		$languages = $this->site->languages();
		$found     = $this->load( $local_key );
		return null === $languages || null === $found ? $payload : $languages->link_without( (int) $found->term_id, true, $payload, $without );
	}

	/**
	 * Its payload linked through the translation group this site keeps, when writing it as it is would unlink the others.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Payload.
	 * @return array{payload: array<string, mixed>, others: array<string, string>}|null
	 */
	public function link_kept( string $local_key, array $payload ): ?array {
		$languages = $this->site->languages();
		$found     = $this->load( $local_key );
		return null === $languages || null === $found ? null : $languages->link_kept( (int) $found->term_id, true, $payload );
	}

	/**
	 * Why its languages would refuse a write here (TranslationRefused, LanguageMissing), or null.
	 *
	 * @param string|null          $local_key Local key, null when it is new here.
	 * @param array<string, mixed> $payload   Payload.
	 * @throws \RuntimeException When the check fails for another reason.
	 */
	public function write_refusal( ?string $local_key, array $payload ): ?string {
		$languages = $this->site->languages();
		if ( null === $languages ) {
			return null;
		}
		$found = null === $local_key ? null : $this->load( $local_key );
		try {
			$languages->check( $payload, true, null === $found ? 0 : (int) $found->term_id );
		} catch ( \RuntimeException $e ) {
			if ( ! $e instanceof UserFacingFailure ) {
				throw $e;
			}
			// Its message is escaped for HTML; the review escapes what it shows.
			return wp_specialchars_decode( $e->getMessage(), ENT_QUOTES );
		}
		return null;
	}

	/**
	 * What already has the address a term of this payload needs in its taxonomy, or null.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Term ID the write goes to, null for a new one.
	 * @param array<string, mixed> $payload      Payload.
	 * @param string               $operation_id Operation ID.
	 * @return array{uuids: list<string|null>, fields: list<string>, label: string, slug: string, address: string, needs_parent: bool, meanwhile: array<string, mixed>, beside?: bool}|null
	 */
	public function taken_address( string $uuid, ?string $local_key, array $payload, string $operation_id ): ?array {
		$slug   = (string) ( $payload['slug'] ?? '' );
		$parent = is_string( $payload['parent'] ?? null ) ? (int) $this->site->references()->local_term( $payload['parent'] ) : 0;
		$holder = AddressHolder::term( $slug, (string) ( $payload['taxonomy'] ?? '' ), $parent, (int) $local_key );
		if ( null === $holder || ( '' !== $operation_id && $this->created_in_operation( (string) $holder->term_id, $operation_id ) ) ) {
			return null;
		}
		$languages = $this->site->languages();
		if ( null !== $languages && ( $payload[ ContentLanguages::LANGUAGE ] ?? null ) !== $languages->term_language( $holder->term_id ) ) {
			// A multilingual plugin may let two languages share an address: written as before, and checked after it.
			return null;
		}
		if ( null !== $this->write_refusal( $local_key, $payload ) ) {
			// Its languages refuse it anyway, before anything is written, and say what to do about its translations.
			return null;
		}
		return array(
			'uuids'        => array( $this->site->references()->term_uuid( $holder->term_id, false ) ),
			'fields'       => array( 'slug' ),
			'label'        => $holder->name,
			'slug'         => $slug,
			'address'      => urldecode( $slug ),
			'needs_parent' => false,
			'meanwhile'    => array_merge( $payload, array( 'slug' => AddressHolder::free( $slug, $operation_id ) ) ),
		);
	}
}
