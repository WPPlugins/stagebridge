<?php
/**
 * Shared services of one site's WordPress adapters.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\Answered;
use StageBridge\Kernel\Contracts\IdentityMap;

defined( 'ABSPATH' ) || exit;

/**
 * The WordPress site the adapters run on: its identity map, content policy,
 * reference translation, waiting references and URL tokens.
 *
 * Everything is built on first use, inside whatever request runs the
 * adapters, so the URL tokens always belong to the site that is loaded.
 */
final class LocalSite {

	/**
	 * Identity map.
	 *
	 * @var IdentityMap
	 */
	private $identities;

	/**
	 * Content policy.
	 *
	 * @var ContentPolicy|null
	 */
	private $policy = null;

	/**
	 * Reference translation.
	 *
	 * @var References|null
	 */
	private $references = null;

	/**
	 * Block and content reference translation.
	 *
	 * @var BlockReferences|null
	 */
	private $blocks = null;

	/**
	 * Waiting references.
	 *
	 * @var PendingReferences
	 */
	private $pending;

	/**
	 * URL tokens.
	 *
	 * @var UrlTokens|null
	 */
	private $tokens = null;

	/**
	 * Pair-aware tokens for URL-valued fields.
	 *
	 * @var PairUrls|null
	 */
	private $pair_urls = null;

	/**
	 * The other site's "home" and "siteurl", empty outside a pair.
	 *
	 * @var array<string,string>
	 */
	private $partner_urls;

	/**
	 * This site's own "home" and "siteurl", when it is not the running site.
	 *
	 * @var array<string,string>
	 */
	private $own_urls;

	/**
	 * Says whether Events Manager is active on the other site of the pair, null for no.
	 *
	 * @var (callable(): bool)|null
	 */
	private $partner_has_events_manager;

	/**
	 * Languages of posts and terms, when a multilingual module handed them over.
	 *
	 * @var ContentLanguages|null
	 */
	private $languages = null;

	/**
	 * Fields modules add to posts, by post type.
	 *
	 * @var array<string, CarriesPostFields>
	 */
	private $post_fields = array();

	/**
	 * Constructor.
	 *
	 * @param IdentityMap             $identities   Identity map of this site and pair.
	 * @param array<string,string>    $partner_urls The other site's "home" and "siteurl", for a pair.
	 * @param array<string,string>    $own_urls     This site's own "home" and "siteurl"; read from the running site when empty.
	 * @param (callable(): bool)|null $partner_has_events_manager Says whether Events Manager is active on the other site of the pair (EventPosts), asked only when post types are read.
	 */
	public function __construct( IdentityMap $identities, array $partner_urls = array(), array $own_urls = array(), ?callable $partner_has_events_manager = null ) {
		$this->partner_has_events_manager = $partner_has_events_manager;
		$this->identities                 = $identities;
		$this->partner_urls               = $partner_urls;
		$this->own_urls                   = $own_urls;
		// Waiting references hold the UUIDs of this site's pair: another pair's records are not its own.
		$this->pending = new PendingReferences( $identities instanceof \StageBridge\Kernel\Storage\WpdbResourceTable ? $identities->pair_id() : 0 );
	}

	/**
	 * Content policy.
	 */
	public function policy(): ContentPolicy {
		if ( null === $this->policy ) {
			$this->policy = new ContentPolicy( $this->partner_has_events_manager );
		}
		return $this->policy;
	}

	/**
	 * Reference translation.
	 */
	public function references(): References {
		if ( null === $this->references ) {
			$this->references = new References( $this->identities, $this->policy() );
		}
		return $this->references;
	}

	/**
	 * Block and content reference translation.
	 */
	public function blocks(): BlockReferences {
		if ( null === $this->blocks ) {
			$this->blocks = new BlockReferences( $this->references() );
		}
		return $this->blocks;
	}

	/**
	 * Languages of posts and terms, or null on a site without a multilingual module.
	 */
	public function languages(): ?ContentLanguages {
		return $this->languages;
	}

	/**
	 * Carry languages of posts and terms with them (ContentLanguages). Set while the site's
	 * adapters are registered, before any of them reads or writes.
	 *
	 * @param ContentLanguages|null $languages Languages, or null for none.
	 */
	public function use_languages( ?ContentLanguages $languages ): void {
		$this->languages = $languages;
	}

	/**
	 * Fields a module adds to the posts of a type, or null.
	 *
	 * @param string $post_type Post type.
	 */
	public function post_fields( string $post_type ): ?CarriesPostFields {
		return $this->post_fields[ $post_type ] ?? null;
	}

	/**
	 * Carry fields of a plugin with the posts of its public type. Set while the site's adapters are
	 * registered, before any of them reads or writes.
	 *
	 * @param string            $post_type Post type.
	 * @param CarriesPostFields $fields    Fields.
	 */
	public function use_post_fields( string $post_type, CarriesPostFields $fields ): void {
		$this->post_fields[ $post_type ] = $fields;
	}

	/**
	 * Waiting references.
	 */
	public function pending(): PendingReferences {
		return $this->pending;
	}

	/**
	 * URL tokens of this site.
	 */
	public function tokens(): UrlTokens {
		if ( null === $this->tokens ) {
			// The other site's address counts as this site's own when comparing; see UrlTokens.
			$this->tokens = isset( $this->own_urls['home'] )
				? new UrlTokens( $this->own_urls['home'], $this->own_urls['siteurl'] ?? $this->own_urls['home'], $this->partner_urls )
				: UrlTokens::for_current_site( $this->partner_urls );
		}
		return $this->tokens;
	}

	/**
	 * Pair-aware tokens for fields whose whole value is one URL, such as a
	 * canonical URL: both sites' addresses map to the same token.
	 */
	public function pair_urls(): PairUrls {
		if ( null === $this->pair_urls ) {
			// A site's own values, never whichever site happens to be current at first use.
			$this->pair_urls = isset( $this->own_urls['home'] )
				? new PairUrls( $this->own_urls['home'], $this->own_urls['siteurl'] ?? $this->own_urls['home'], $this->partner_urls )
				: PairUrls::for_current_site( $this->partner_urls );
		}
		return $this->pair_urls;
	}

	/**
	 * Export side of a reference to a post, attachment or menu item.
	 *
	 * A local value of zero reports the UUID still waiting for that field.
	 *
	 * @param int                         $id      Local post ID, 0 for none.
	 * @param array<string, list<string>> $pending Waiting references of the resource.
	 * @param string                      $field   Payload field.
	 */
	public function post_ref( int $id, array $pending, string $field ): ?string {
		if ( $id > 0 ) {
			return $this->references()->post_uuid( $id );
		}
		return $pending[ $field ][0] ?? null;
	}

	/**
	 * Export side of a reference to a term or menu.
	 *
	 * @param int                         $id      Local term ID, 0 for none.
	 * @param array<string, list<string>> $pending Waiting references of the resource.
	 * @param string                      $field   Payload field.
	 */
	public function term_ref( int $id, array $pending, string $field ): ?string {
		if ( $id > 0 ) {
			return $this->references()->term_uuid( $id );
		}
		return $pending[ $field ][0] ?? null;
	}

	/**
	 * Import side of a reference to a post, attachment or menu item.
	 *
	 * @param mixed      $uuid       UUID from the payload, or null.
	 * @param string     $field      Payload field.
	 * @param Unresolved $unresolved Collects references whose target is not here yet.
	 * @return int Local ID, 0 for none or not here yet.
	 */
	public function import_post( $uuid, string $field, Unresolved $unresolved ): int {
		if ( ! is_string( $uuid ) || '' === $uuid ) {
			return 0;
		}
		$local = $this->references()->local_post( $uuid );
		if ( null === $local ) {
			$unresolved->add( $field, $uuid );
			return 0;
		}
		return $local;
	}

	/**
	 * Import side of a reference written over one this site has. Where the payload names nothing and what the site
	 * has cannot be read, such as a page in the trash, both read the same: the link stays as it is.
	 *
	 * @param int        $stored     Local post ID held now, 0 for none.
	 * @param mixed      $uuid       UUID from the payload, or null.
	 * @param string     $field      Payload field.
	 * @param Unresolved $unresolved Collects references whose target is not here yet.
	 * @return int Local ID, 0 for none or not here yet.
	 */
	public function import_post_over( int $stored, $uuid, string $field, Unresolved $unresolved ): int {
		if ( ( ! is_string( $uuid ) || '' === $uuid ) && $this->post_unread( $stored ) ) {
			return $stored;
		}
		return $this->import_post( $uuid, $field, $unresolved );
	}

	/**
	 * Whether a post ID held here names a post that is there but reads as no link (post_ref()).
	 *
	 * @param int $id Local post ID, 0 for none.
	 */
	public function post_unread( int $id ): bool {
		$post = $id > 0 ? Answered::by(
			static function () use ( $id ) {
				return get_post( $id );
			}
		) : null;
		return $post instanceof \WP_Post && null === $this->references()->post_uuid( $id );
	}

	/**
	 * The same as import_post_over(), for a term.
	 *
	 * @param int        $stored     Local term ID held now, 0 for none.
	 * @param mixed      $uuid       UUID from the payload, or null.
	 * @param string     $field      Payload field.
	 * @param Unresolved $unresolved Collects references whose target is not here yet.
	 * @return int Local ID, 0 for none or not here yet.
	 */
	public function import_term_over( int $stored, $uuid, string $field, Unresolved $unresolved ): int {
		if ( ( ! is_string( $uuid ) || '' === $uuid ) && $stored > 0 ) {
			$term = Answered::by(
				static function () use ( $stored ) {
					return get_term( $stored );
				}
			);
			if ( $term instanceof \WP_Term && null === $this->references()->term_uuid( $stored ) ) {
				return $stored;
			}
		}
		return $this->import_term( $uuid, $field, $unresolved );
	}

	/**
	 * The same for the term a menu link opens.
	 *
	 * @param int        $stored     Local term ID held now, 0 for none.
	 * @param mixed      $uuid       UUID from the payload, or null.
	 * @param string     $taxonomy   Taxonomy the link names.
	 * @param string     $field      Payload field.
	 * @param Unresolved $unresolved Collects references whose target is not here yet.
	 * @return int Local ID, 0 for none or not here yet.
	 */
	public function import_linked_term_over( int $stored, $uuid, string $taxonomy, string $field, Unresolved $unresolved ): int {
		$local = is_string( $uuid ) ? $this->references()->local_linked_term( $uuid, $taxonomy ) : null;
		return $local ?? $this->import_term_over( $stored, $uuid, $field, $unresolved );
	}

	/**
	 * Import side of a reference to a term or menu.
	 *
	 * @param mixed      $uuid       UUID from the payload, or null.
	 * @param string     $field      Payload field.
	 * @param Unresolved $unresolved Collects references whose target is not here yet.
	 * @return int Local ID, 0 for none or not here yet.
	 */
	public function import_term( $uuid, string $field, Unresolved $unresolved ): int {
		if ( ! is_string( $uuid ) || '' === $uuid ) {
			return 0;
		}
		$local = $this->references()->local_term( $uuid );
		if ( null === $local ) {
			$unresolved->add( $field, $uuid );
			return 0;
		}
		return $local;
	}
}
