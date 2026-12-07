<?php
/**
 * Shared services of one site's WordPress adapters.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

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
	 * Languages of posts and terms, when a multilingual module handed them over.
	 *
	 * @var ContentLanguages|null
	 */
	private $languages = null;

	/**
	 * Constructor.
	 *
	 * @param IdentityMap          $identities   Identity map of this site and pair.
	 * @param array<string,string> $partner_urls The other site's "home" and "siteurl", for a pair.
	 * @param array<string,string> $own_urls     This site's own "home" and "siteurl"; read from the running site when empty.
	 */
	public function __construct( IdentityMap $identities, array $partner_urls = array(), array $own_urls = array() ) {
		$this->identities   = $identities;
		$this->partner_urls = $partner_urls;
		$this->own_urls     = $own_urls;
		$this->pending      = new PendingReferences();
	}

	/**
	 * Content policy.
	 */
	public function policy(): ContentPolicy {
		if ( null === $this->policy ) {
			$this->policy = new ContentPolicy();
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
			$this->tokens = UrlTokens::for_current_site();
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
