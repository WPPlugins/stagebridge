<?php
/**
 * Queries that list every language on a multilingual site.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Polylang filters WordPress's post and term queries by the request's current
 * language unless the query asks for every language with an empty lang
 * argument. The argument is added only where Polylang runs, so WordPress and
 * other plugins (WPML among them) never see an argument they do not expect.
 */
final class Multilingual {

	/**
	 * Polylang's hidden taxonomies: languages of posts and terms, and their translation
	 * groups. They travel as fields of their posts and terms (Polylang\Languages), never as terms.
	 */
	public const POLYLANG_TAXONOMIES = array( 'language', 'term_language', 'post_translations', 'term_translations' );

	/**
	 * Whether Polylang is loaded.
	 */
	public static function polylang(): bool {
		return defined( 'POLYLANG_VERSION' ) || function_exists( 'pll_languages_list' );
	}

	/**
	 * Query arguments that list every language.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<string, mixed>
	 */
	public static function every_language( array $args ): array {
		if ( self::polylang() ) {
			$args['lang'] = '';
		}
		return $args;
	}
}
