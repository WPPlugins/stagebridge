<?php
/**
 * Community Polylang module.
 *
 * @package StageBridge
 */

namespace StageBridge\Polylang;

use StageBridge\Container;
use StageBridge\Contracts\AdapterModule;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\Multilingual;

defined( 'ABSPATH' ) || exit;

/**
 * Carries each post's and term's Polylang language and translation group with it, as two
 * more fields of the post and term adapters' payloads (WordPress\ContentLanguages). The
 * language is written before a post's terms, so Polylang, which files a post's terms under
 * the post's language, finds them already in it and changes nothing StageBridge wrote.
 *
 * Only where Polylang is loaded: without it no site gets the languages, and payloads,
 * fingerprints and writes are exactly what they were. No Polylang PHP is loaded here.
 */
final class Module implements AdapterModule {

	/** Module ID. */
	public function get_id(): string {
		return 'polylang';
	}

	/** Community contract. */
	public function get_contract_version(): string {
		return '1.0.0';
	}

	/**
	 * The languages are handed to each site with its adapters. Only Polylang's synchronisation
	 * is held back while StageBridge fires save events (Synchronisation).
	 *
	 * @param Container $container Community container.
	 */
	public function register( Container $container ): void {
		Synchronisation::register();
	}

	/**
	 * Hand the languages to this site's post and term adapters, where Polylang runs. Both sites
	 * of a pair run in the same request, so both carry the same fields or neither does.
	 *
	 * @param AdapterRegistry $registry     Registry.
	 * @param LocalSite       $site         Site.
	 * @param bool            $running_site Runtime ownership.
	 */
	public function register_adapters( AdapterRegistry $registry, LocalSite $site, bool $running_site ): void {
		$site->use_languages( Multilingual::polylang() ? new Languages( $site ) : null );
	}

	/**
	 * Polylang keeps its data in WordPress's own tables.
	 *
	 * @return array<string,string>
	 */
	public function table_classifications(): array {
		return array();
	}
}
