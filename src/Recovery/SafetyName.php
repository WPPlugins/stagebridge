<?php
/**
 * Names of the safety restore points a full restore makes.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

defined( 'ABSPATH' ) || exit;

/**
 * Restoring a safety point names the new one after the original point once, never "Before restoring Before restoring …".
 *
 * A safety point stores the name of the original point (its base) when it is made, so later names come from that and
 * not from its wording, which was saved in the language of the day. Points saved without a base are read by their wording
 * in English and in the language now in use.
 */
final class SafetyName {

	private const FIRST = 'Before restoring %s';
	private const AGAIN = 'Before restoring %1$s (again, %2$s)';
	private const PLAIN = 'Before restoring %s (again)';

	/**
	 * Translator for tests: a callable taking the English text.
	 *
	 * @var (callable(string):string)|null
	 */
	private static $translator;

	/**
	 * Replace the translation, for tests.
	 *
	 * @param (callable(string):string)|null $translator Translator, or null for WordPress.
	 */
	public static function translate_with( ?callable $translator ): void {
		self::$translator = $translator;
	}

	/**
	 * Name of the safety point made before restoring a point.
	 *
	 * @param string      $label Name of the point being restored.
	 * @param string|null $base  Original name stored with that point when it is a safety point, else null.
	 * @param string      $date  Day of this restore, so repeated names stay apart. Empty for none.
	 */
	public static function for_restore_of( string $label, ?string $base = null, string $date = '' ): string {
		if ( null === $base || '' === $base ) {
			$base = self::base( $label );
		}
		if ( null === $base ) {
			return sprintf( self::text( self::FIRST ), $label );
		}
		return '' === $date ? sprintf( self::text( self::PLAIN ), $base ) : sprintf( self::text( self::AGAIN ), $base, $date );
	}

	/**
	 * The original name behind a safety name, or null for a name that is not one.
	 *
	 * @param string $label Name.
	 */
	public static function base_of( string $label ): ?string {
		return self::base( $label );
	}

	/**
	 * A name as the screens show it: a name nested by an earlier version is shown once.
	 *
	 * @param string $label Saved name.
	 */
	public static function display( string $label ): string {
		foreach ( self::prefixes() as $prefix ) {
			foreach ( self::prefixes() as $inner ) {
				if ( 0 === strpos( $label, $prefix . $inner ) ) {
					$base = self::base( $label );
					return null === $base ? $label : self::for_restore_of( $label, $base );
				}
			}
		}
		return $label;
	}

	/**
	 * Words every safety name starts with: English, and the language now in use.
	 *
	 * @return list<string>
	 */
	private static function prefixes(): array {
		$prefixes = array();
		foreach ( array( self::FIRST, self::text( self::FIRST ) ) as $format ) {
			$prefix = (string) strstr( $format, '%s', true );
			if ( '' !== $prefix && ! in_array( $prefix, $prefixes, true ) ) {
				$prefixes[] = $prefix;
			}
		}
		return $prefixes;
	}

	/**
	 * Translated format text.
	 *
	 * @param string $text English text.
	 */
	private static function text( string $text ): string {
		if ( null !== self::$translator ) {
			return (string) ( self::$translator )( $text );
		}
		if ( ! function_exists( '__' ) ) {
			return $text;
		}
		switch ( $text ) {
			case self::FIRST:
				/* translators: %s: name of the restore point being restored. */
				return __( 'Before restoring %s', 'stagebridge' );
			case self::AGAIN:
				/* translators: 1: name of the restore point that was restored the first time, 2: date. */
				return __( 'Before restoring %1$s (again, %2$s)', 'stagebridge' );
			default:
				/* translators: %s: name of the restore point that was restored the first time. */
				return __( 'Before restoring %s (again)', 'stagebridge' );
		}
	}

	/**
	 * The name of the original point under any safety wording, or null when the name has none.
	 *
	 * @param string $label Name.
	 */
	private static function base( string $label ): ?string {
		$base  = $label;
		$found = false;
		$strip = true;
		while ( $strip ) {
			$strip = false;
			foreach ( self::prefixes() as $prefix ) {
				if ( 0 === strpos( $base, $prefix ) && strlen( $base ) > strlen( $prefix ) ) {
					$base  = substr( $base, strlen( $prefix ) );
					$found = true;
					$strip = true;
				}
			}
		}
		if ( ! $found ) {
			return null;
		}
		$stripped = preg_replace( '/ \((?:again|' . self::again_words() . ')(?:, [^)]*)?\)$/u', '', $base );
		return '' === (string) $stripped ? $base : (string) $stripped;
	}

	/**
	 * Pattern words for the "again" of the language now in use.
	 */
	private static function again_words(): string {
		$format = self::text( self::PLAIN );
		if ( 1 === preg_match( '/\(([^()%]+)\)\s*$/u', $format, $m ) ) {
			return preg_quote( $m[1], '/' );
		}
		return 'again';
	}
}
