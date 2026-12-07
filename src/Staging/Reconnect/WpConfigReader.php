<?php
/**
 * Reads a staging site's database settings from its wp-config.php as text.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Reconnect;

defined( 'ABSPATH' ) || exit;

/**
 * Takes the database name, user, password, host and table prefix out of a
 * wp-config.php, and only when each one is a plain string literal.
 *
 * The file is tokenised, never included, evaluated or run, so whatever it
 * contains cannot do anything. A value that is not a plain literal
 * (getenv(), a constant, a concatenation, a variable, an interpolated or
 * heredoc string, or one that is defined twice or inside a condition) is not
 * guessed: it is listed under "manual" and the person enters it.
 */
final class WpConfigReader {

	/**
	 * Values this reader returns.
	 */
	public const KEYS = array( 'db_name', 'db_user', 'db_password', 'db_host', 'table_prefix' );

	/**
	 * Largest file read, in bytes. A real wp-config.php is a few kilobytes.
	 */
	public const MAX_BYTES = 262144;

	/**
	 * Longest value taken as plain.
	 */
	private const MAX_VALUE = 4096;

	/**
	 * Constants and the value they hold.
	 */
	private const CONSTANTS = array(
		'DB_NAME'     => 'db_name',
		'DB_USER'     => 'db_user',
		'DB_PASSWORD' => 'db_password',
		'DB_HOST'     => 'db_host',
	);

	/**
	 * Read the values.
	 *
	 * @param string $source Contents of wp-config.php.
	 * @return array{values: array<string, string>, manual: list<string>, unreadable: bool}
	 */
	public static function read( string $source ): array {
		$unreadable = array(
			'values'     => array(),
			'manual'     => self::KEYS,
			'unreadable' => true,
		);
		if ( '' === $source || strlen( $source ) > self::MAX_BYTES || false !== strpos( $source, "\0" ) ) {
			return $unreadable;
		}
		try {
			$raw = token_get_all( $source, TOKEN_PARSE );
		} catch ( \Throwable $e ) {
			// A syntax error, or anything else the tokenizer refuses.
			return $unreadable;
		}

		$conditional = array( T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH, T_ENDDECLARE );
		foreach ( $raw as $token ) {
			// Control structures in the alternative syntax (if: ... endif;) have no braces to follow: nothing is trusted.
			if ( is_array( $token ) && in_array( $token[0], $conditional, true ) ) {
				return array(
					'values'     => array(),
					'manual'     => self::KEYS,
					'unreadable' => false,
				);
			}
		}

		$tokens = array();
		foreach ( $raw as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$tokens[] = $token;
		}

		$found  = array();
		$tried  = array();
		$depth  = 0;
		$count  = count( $tokens );
		$starts = array( ';', '}', T_OPEN_TAG, T_CLOSE_TAG );
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( '{' === $token || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
				continue;
			}
			if ( '}' === $token ) {
				$depth = max( 0, $depth - 1 );
				continue;
			}

			$at_start = 0 === $i || self::is_one_of( $tokens[ $i - 1 ], $starts );

			// A define call with a constant name first.
			if ( self::is_define( $token ) && isset( $tokens[ $i + 1 ], $tokens[ $i + 2 ] ) && '(' === $tokens[ $i + 1 ] ) {
				$name = self::literal( $tokens[ $i + 2 ] );
				if ( null === $name || ! isset( self::CONSTANTS[ $name ] ) ) {
					continue;
				}
				$key           = self::CONSTANTS[ $name ];
				$tried[ $key ] = ( $tried[ $key ] ?? 0 ) + 1;
				$before        = $i > 0 && is_array( $tokens[ $i - 1 ] ) && T_NS_SEPARATOR === $tokens[ $i - 1 ][0];
				$statement     = $before ? ( $i < 2 || self::is_one_of( $tokens[ $i - 2 ], $starts ) ) : $at_start;
				$value         = null;
				if ( $statement && 0 === $depth && isset( $tokens[ $i + 3 ], $tokens[ $i + 4 ], $tokens[ $i + 5 ] ) && ',' === $tokens[ $i + 3 ] && ')' === $tokens[ $i + 5 ] && self::ends( $tokens, $i + 6 ) ) {
					$value = self::literal( $tokens[ $i + 4 ] );
				}
				if ( null !== $value ) {
					$found[ $key ] = $value;
				}
				continue;
			}

			// An assignment to the table prefix variable.
			if ( is_array( $token ) && T_VARIABLE === $token[0] && '$table_prefix' === $token[1] ) {
				$tried['table_prefix'] = ( $tried['table_prefix'] ?? 0 ) + 1;
				if ( $at_start && 0 === $depth && isset( $tokens[ $i + 1 ], $tokens[ $i + 2 ] ) && '=' === $tokens[ $i + 1 ] && self::ends( $tokens, $i + 3 ) ) {
					$value = self::literal( $tokens[ $i + 2 ] );
					if ( null !== $value ) {
						$found['table_prefix'] = $value;
					}
				}
			}
		}

		$values = array();
		$manual = array();
		foreach ( self::KEYS as $key ) {
			// Exactly one definition, and it was a plain literal.
			if ( 1 === ( $tried[ $key ] ?? 0 ) && isset( $found[ $key ] ) ) {
				$values[ $key ] = $found[ $key ];
			} else {
				$manual[] = $key;
			}
		}
		return array(
			'values'     => $values,
			'manual'     => $manual,
			'unreadable' => false,
		);
	}

	/**
	 * Whether a statement ends at this position.
	 *
	 * @param array<int, mixed> $tokens Significant tokens.
	 * @param int               $at     Position after the value.
	 */
	private static function ends( array $tokens, int $at ): bool {
		return isset( $tokens[ $at ] ) && ( ';' === $tokens[ $at ] || ( is_array( $tokens[ $at ] ) && T_CLOSE_TAG === $tokens[ $at ][0] ) );
	}

	/**
	 * Whether a token is the define function name, with or without a leading backslash.
	 *
	 * @param mixed $token Token.
	 */
	private static function is_define( $token ): bool {
		return is_array( $token ) && in_array( strtolower( ltrim( (string) $token[1], '\\' ) ), array( 'define' ), true ) && ( T_STRING === $token[0] || ( defined( 'T_NAME_FULLY_QUALIFIED' ) && T_NAME_FULLY_QUALIFIED === $token[0] ) );
	}

	/**
	 * Whether a token is one of the given characters or token types.
	 *
	 * @param mixed             $token   Token.
	 * @param array<int, mixed> $choices Characters and token types.
	 */
	private static function is_one_of( $token, array $choices ): bool {
		return is_array( $token ) ? in_array( $token[0], $choices, true ) : in_array( $token, $choices, true );
	}

	/**
	 * The value of a plain string literal token, or null for anything else.
	 *
	 * @param mixed $token Token.
	 */
	private static function literal( $token ): ?string {
		if ( ! is_array( $token ) || T_CONSTANT_ENCAPSED_STRING !== $token[0] ) {
			return null;
		}
		$text = (string) $token[1];
		if ( strlen( $text ) < 2 ) {
			return null;
		}
		$quote = $text[0];
		$inner = substr( $text, 1, -1 );
		if ( "'" === $quote && "'" === substr( $text, -1 ) ) {
			$value = str_replace( array( '\\\\', "\\'" ), array( '\\', "'" ), $inner );
		} elseif ( '"' === $quote && '"' === substr( $text, -1 ) ) {
			$value = self::unescape_double( $inner );
		} else {
			return null;
		}
		return strlen( $value ) > self::MAX_VALUE ? null : $value;
	}

	/**
	 * Decode the escapes of a double quoted string that has no variables in it.
	 *
	 * @param string $inner Text between the quotes.
	 */
	private static function unescape_double( string $inner ): string {
		$simple = array(
			'n'  => "\n",
			'r'  => "\r",
			't'  => "\t",
			'v'  => "\v",
			'e'  => "\e",
			'f'  => "\f",
			'\\' => '\\',
			'$'  => '$',
			'"'  => '"',
		);
		$value  = '';
		$length = strlen( $inner );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $inner[ $i ];
			if ( '\\' !== $char || $i + 1 >= $length ) {
				$value .= $char;
				continue;
			}
			$next = $inner[ $i + 1 ];
			if ( isset( $simple[ $next ] ) ) {
				$value .= $simple[ $next ];
				++$i;
			} elseif ( 1 === preg_match( '/^[0-7]{1,3}/', substr( $inner, $i + 1 ), $found ) ) {
				$value .= chr( (int) octdec( $found[0] ) & 0xFF );
				$i     += strlen( $found[0] );
			} elseif ( 'x' === $next && 1 === preg_match( '/^[0-9A-Fa-f]{1,2}/', substr( $inner, $i + 2 ), $found ) ) {
				$value .= chr( (int) hexdec( $found[0] ) );
				$i     += 1 + strlen( $found[0] );
			} elseif ( 'u' === $next && 1 === preg_match( '/^\{([0-9A-Fa-f]{1,6})\}/', substr( $inner, $i + 2 ), $found ) && (int) hexdec( $found[1] ) <= 0x10FFFF ) {
				$value .= html_entity_decode( '&#' . (int) hexdec( $found[1] ) . ';', ENT_QUOTES, 'UTF-8' );
				$i     += 1 + strlen( $found[0] );
			} else {
				// Not an escape PHP knows: the backslash stays.
				$value .= $char;
			}
		}
		return $value;
	}
}
