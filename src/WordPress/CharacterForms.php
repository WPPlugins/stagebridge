<?php
/**
 * Characters HTML can write in more than one way.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * An apostrophe is `&#039;`, `&#39;`, `&#x27;` or `&apos;`. WordPress cleans HTML into one of these forms, and which
 * one depends on its version: 7.1 writes `&#039;` and 7.2 `&#39;`. What an earlier version stored stays as it is, so
 * a copy WordPress cleans again would not be the text of the other site.
 */
final class CharacterForms {

	/**
	 * Characters with a special meaning in HTML, by name.
	 */
	private const NAMED = array(
		'&amp;'  => '&#38;',
		'&lt;'   => '&#60;',
		'&gt;'   => '&#62;',
		'&quot;' => '&#34;',
		'&apos;' => '&#39;',
	);

	/**
	 * A text with every character written by its number in one form: no leading zeros, and hex in capitals.
	 *
	 * @param string $text Text.
	 */
	public static function numbered( string $text ): string {
		$found = preg_replace_callback(
			'/&#(?:[xX]([0-9a-fA-F]++)|([0-9]++));/',
			static function ( array $found ): string {
				$number = ltrim( $found[2] ?? $found[1], '0' );
				$number = '' === $number ? '0' : $number;
				return isset( $found[2] ) ? '&#' . $number . ';' : '&#x' . strtoupper( $number ) . ';';
			},
			$text
		);
		// A text PHP could not go through is compared as it is.
		return null === $found ? $text : $found;
	}

	/**
	 * Whether two texts differ at most in how they write the same characters. A sign that is not written as a
	 * character reference (`<`, `&`) is never the same as one that is.
	 *
	 * @param string $one   Text.
	 * @param string $other Text.
	 */
	public static function same( string $one, string $other ): bool {
		return $one === $other || self::in_one_form( $one ) === self::in_one_form( $other );
	}

	/**
	 * Save a term so that its name and description are stored in the forms they have. WordPress and plugins clean
	 * them as always, and only a result that is the same text in other forms is given its own forms back. Whatever
	 * the cleaning takes out stays out.
	 *
	 * @template T
	 * @param array<string, mixed> $texts The name and description about to be saved, others are left alone.
	 * @param callable(): T        $save  Saves the term.
	 * @return T
	 */
	public static function kept( array $texts, callable $save ) {
		$filters = array();
		foreach ( array( 'name', 'description' ) as $field ) {
			$text = $texts[ $field ] ?? null;
			if ( ! is_string( $text ) || false === strpos( $text, '&' ) ) {
				continue;
			}
			$text                            = (string) wp_slash( $text );
			$filters[ 'pre_term_' . $field ] = static function ( $cleaned ) use ( $text ) {
				return is_string( $cleaned ) && self::same( $cleaned, $text ) ? $text : $cleaned;
			};
		}
		foreach ( $filters as $name => $filter ) {
			add_filter( $name, $filter, PHP_INT_MAX );
		}
		try {
			return $save();
		} finally {
			foreach ( $filters as $name => $filter ) {
				remove_filter( $name, $filter, PHP_INT_MAX );
			}
		}
	}

	/**
	 * A text with every character reference as a decimal number, but for names other than the five of NAMED.
	 *
	 * @param string $text Text.
	 */
	private static function in_one_form( string $text ): string {
		$found = preg_replace_callback(
			'/&#x([0-9A-F]{1,6});/',
			static function ( array $found ): string {
				return '&#' . hexdec( $found[1] ) . ';';
			},
			self::numbered( $text )
		);
		// One pass, so what a replacement writes is never read again.
		return strtr( null === $found ? $text : $found, self::NAMED );
	}
}
