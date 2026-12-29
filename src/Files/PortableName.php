<?php
/**
 * File names that are not UTF-8.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Writes a file name of any bytes as valid UTF-8, and back.
 *
 * Old Windows and FTP programs leave names that are not UTF-8, such as "é" as
 * the single byte E9. Portable paths are fingerprinted, saved as JSON and kept
 * in the database, which take only UTF-8. So each byte that is not part of a
 * UTF-8 character stands in a portable path as one character of a block that
 * Unicode keeps for private use: byte 80 is U+EF80, byte FF is U+EFFF. A
 * character of that block that is really in a name is written as its own three
 * bytes, so every name has exactly one portable form and always comes back as
 * the bytes it was. Any other name, also one with "é" in UTF-8, stays as it is.
 *
 * Only bytes from 80 up are ever written this way. A portable path can never
 * hide a slash, a dot or a control character in it.
 */
final class PortableName {

	/**
	 * A character of the private block as UTF-8 bytes.
	 */
	private const STANDS_FOR = '\xEE[\xBE\xBF][\x80-\xBF]';

	/**
	 * A character of two to four bytes, as RFC 3629 allows them.
	 */
	private const CHARACTER = '[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';

	/**
	 * The portable form of a name or path as the file system gave it.
	 *
	 * @param string $name Bytes from the file system.
	 */
	public static function encode( string $name ): string {
		if ( 1 !== preg_match( '/[\x80-\xFF]/', $name ) || ( 1 === preg_match( '//u', $name ) && 1 !== preg_match( '/' . self::STANDS_FOR . '/', $name ) ) ) {
			return $name;
		}
		return (string) preg_replace_callback(
			'/(' . self::STANDS_FOR . ')|(?:' . self::CHARACTER . ')|([\x80-\xFF])/',
			static function ( array $found ): string {
				$bytes = '' !== ( $found[1] ?? '' ) ? $found[1] : ( $found[2] ?? '' );
				if ( '' === $bytes ) {
					return $found[0];
				}
				$portable = '';
				foreach ( str_split( $bytes ) as $byte ) {
					$portable .= "\xEE" . chr( 0xBC | ( ord( $byte ) >> 6 ) ) . chr( 0x80 | ( ord( $byte ) & 0x3F ) );
				}
				return $portable;
			},
			$name
		);
	}

	/**
	 * The bytes the file system knows a portable name or path by.
	 *
	 * @param string $name Portable name or path.
	 */
	public static function decode( string $name ): string {
		return self::replace(
			$name,
			static function ( int $byte ): string {
				return chr( $byte );
			}
		);
	}

	/**
	 * Whether this is the one portable form of the name it stands for.
	 *
	 * Two forms of one file would be two resources, and a rule that names one
	 * would not see the other.
	 *
	 * @param string $name Portable name or path.
	 */
	public static function is_portable( string $name ): bool {
		return false === strpos( $name, "\xEE" ) || self::encode( self::decode( $name ) ) === $name;
	}

	/**
	 * A backup's list entry for a file, marked when its path holds a written name.
	 *
	 * @param array<string,mixed> $entry Entry with a portable path.
	 * @return array<string,mixed>
	 */
	public static function mark( array $entry ): array {
		return self::encode( (string) $entry['path'] ) === $entry['path'] ? $entry : $entry + array( 'written' => true );
	}

	/**
	 * A backup's list entry for a file, with its path in the portable form.
	 *
	 * A backup made before names were written holds each name as it is. A
	 * character of the private block without the mark is then a real one.
	 *
	 * @param array<string,mixed> $entry Entry as the backup holds it.
	 * @return array<string,mixed>
	 */
	public static function entry( array $entry ): array {
		if ( ! empty( $entry['written'] ) || ! is_string( $entry['path'] ?? null ) ) {
			return $entry;
		}
		$path = self::encode( $entry['path'] );
		return $path === $entry['path'] ? $entry : array_merge(
			$entry,
			array(
				'path'    => $path,
				'written' => true,
			)
		);
	}

	/**
	 * The file name at the end of a path.
	 *
	 * Before PHP 8 basename() can leave out letters of other alphabets at the start of a name.
	 *
	 * @param string $path Portable path.
	 */
	public static function last( string $path ): string {
		return (string) substr( (string) strrchr( '/' . $path, '/' ), 1 );
	}

	/**
	 * A portable name or path for a person to read: "é" for the byte E9, as old
	 * Windows programs meant it, and "?" where that says nothing.
	 *
	 * Only for showing. It never names a file again.
	 *
	 * @param string $name Portable name or path.
	 */
	public static function shown( string $name ): string {
		return self::replace(
			$name,
			static function ( int $byte ): string {
				return $byte > 0xA0 ? chr( 0xC0 | ( $byte >> 6 ) ) . chr( 0x80 | ( $byte & 0x3F ) ) : '?';
			}
		);
	}

	/**
	 * Replace every character that stands for a byte.
	 *
	 * @param string   $name Portable name or path.
	 * @param callable $with Gives the text for a byte.
	 * @phpstan-param callable(int): string $with
	 */
	private static function replace( string $name, callable $with ): string {
		if ( false === strpos( $name, "\xEE" ) ) {
			return $name;
		}
		return (string) preg_replace_callback(
			'/' . self::STANDS_FOR . '/',
			static function ( array $found ) use ( $with ): string {
				return $with( ( ( ord( $found[0][1] ) & 0x03 ) << 6 ) | ( ord( $found[0][2] ) & 0x3F ) );
			},
			$name
		);
	}
}
