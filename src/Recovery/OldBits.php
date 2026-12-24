<?php
/**
 * Reads the BIT values of backups made before 2.3.1.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Database\ColumnKinds;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the BIT values of an older backup into their bytes.
 *
 * Those backups read BIT columns through CASE, and some servers changed the
 * number on its way to PHP:
 *
 * - Newer releases of MariaDB, within every series, sent the digits of the
 *   number as if they were its bytes. "0" became 48 and "257" became 3290423.
 *   Older releases sent the right number. The version does not tell which.
 * - MySQL sent the bytes turned from its Latin 1 into the character set of the
 *   connection, and MySQL 5.6 in reverse order. The version recorded in the
 *   backup tells it was MySQL, but the character set is not recorded.
 *
 * PHP read 0 for anything over eight bytes, so such a value is gone.
 *
 * A number is only changed on proof. Digits that make a number too large for
 * the column prove the MariaDB fault, and any other number proves its absence.
 * UTF-8 that is too long for the column proves that MySQL sent UTF-8. One proof
 * counts for the rest of the backup, because one server made it. Without proof
 * the number stays as it is, and the restore says so. Newer backups hold the
 * bytes themselves ({"x": hex}) and are never touched here.
 */
final class OldBits {

	/** Proven: the numbers are the digits of the values, as bytes (MariaDB). */
	private const DIGITS = 'digits';

	/** Proven: the numbers are right (MariaDB). */
	private const NUMBERS = 'numbers';

	/** Proven: the numbers are the values turned into UTF-8 (MySQL). */
	private const UTF8 = 'utf8';

	/**
	 * Bytes that MySQL's Latin 1 reads as another character, with its UTF-8 bytes in hexadecimal.
	 * 0x81, 0x8d, 0x8f, 0x90 and 0x9d have none.
	 */
	private const WINDOWS_1252 = array(
		0x80 => 'e282ac',
		0x82 => 'e2809a',
		0x83 => 'c692',
		0x84 => 'e2809e',
		0x85 => 'e280a6',
		0x86 => 'e280a0',
		0x87 => 'e280a1',
		0x88 => 'cb86',
		0x89 => 'e280b0',
		0x8a => 'c5a0',
		0x8b => 'e280b9',
		0x8c => 'c592',
		0x8e => 'c5bd',
		0x91 => 'e28098',
		0x92 => 'e28099',
		0x93 => 'e2809c',
		0x94 => 'e2809d',
		0x95 => 'e280a2',
		0x96 => 'e28093',
		0x97 => 'e28094',
		0x98 => 'cb9c',
		0x99 => 'e284a2',
		0x9a => 'c5a1',
		0x9b => 'e280ba',
		0x9c => 'c593',
		0x9e => 'c5be',
		0x9f => 'c5b8',
	);

	/**
	 * Rows with every old BIT value as its bytes.
	 *
	 * @param ColumnKinds               $kinds  The table's columns that need care.
	 * @param list<array<string,mixed>> $rows   Rows of one chunk.
	 * @param string                    $server Version of the database server that made the backup, as recorded in it.
	 * @param string                    $proof  What this backup proved so far, empty for nothing. Updated.
	 * @param int                       $unsure Receives the number of values that may differ from the original.
	 * @return list<array<string,mixed>>
	 */
	public static function read( ColumnKinds $kinds, array $rows, string $server, string &$proof, int &$unsure ): array {
		$unsure = 0;
		$cells  = array();
		foreach ( $rows as $index => $row ) {
			foreach ( $kinds->bits() as $column => $width ) {
				$value = $row[ $column ] ?? null;
				if ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,20}$/D', $value ) ) {
					$bytes   = self::bytes( $value );
					$cells[] = array( $index, $column, $width, $bytes );
					$proof   = '' === $proof ? self::proof( $bytes, $width, $server ) : $proof;
				}
			}
		}
		foreach ( $cells as list( $index, $column, $width, $bytes ) ) {
			if ( self::DIGITS === $proof ) {
				// A 0 was sent as the digit "0", so a stored 0 is a number that is gone. Anything but digits does not belong here.
				$sure  = self::digits( $bytes );
				$bytes = $sure ? self::bytes( $bytes ) : $bytes;
			} elseif ( self::is_mysql( $server ) ) {
				list( $bytes, $sure ) = self::from_mysql( $bytes, $width, $server, self::UTF8 === $proof );
			} else {
				$sure = self::is_right( $bytes, $width, $server, self::NUMBERS === $proof );
			}
			$unsure                   += $sure ? 0 : 1;
			$rows[ $index ][ $column ] = array( 'x' => bin2hex( $bytes ) );
		}
		return $rows;
	}

	/**
	 * What one stored number proves about its backup, or empty when it could be more than one thing.
	 *
	 * @param string $bytes  Bytes of the stored number.
	 * @param int    $width  Bits of the column.
	 * @param string $server Recorded version.
	 */
	private static function proof( string $bytes, int $width, string $server ): string {
		if ( "\0" === $bytes ) {
			return '';
		}
		if ( self::digits( $bytes ) ) {
			// The first digit is 0x30 to 0x39, so it takes six bits.
			return 8 * ( strlen( $bytes ) - 1 ) + 6 > $width ? self::DIGITS : '';
		}
		if ( ! self::is_mysql( $server ) ) {
			return self::NUMBERS;
		}
		$value = self::from_utf8( self::is_reversed( $server ) ? strrev( $bytes ) : $bytes );
		return null !== $value && strlen( $bytes ) > self::size( $width ) && strlen( $value ) <= self::size( $width ) ? self::UTF8 : '';
	}

	/**
	 * Whether bytes are digits.
	 *
	 * @param string $bytes Bytes of a stored number.
	 */
	private static function digits( string $bytes ): bool {
		return 1 === preg_match( '/^[0-9]{1,8}$/D', $bytes );
	}

	/**
	 * Bytes of a column.
	 *
	 * @param int $width Bits.
	 */
	private static function size( int $width ): int {
		return intdiv( $width + 7, 8 );
	}

	/**
	 * Whether a recorded version can only be MySQL. MariaDB has 10 or more, or calls itself 5.5.5.
	 *
	 * @param string $server Recorded version.
	 */
	private static function is_mysql( string $server ): bool {
		return version_compare( $server, '5.6', '>=' ) && version_compare( $server, '10', '<' );
	}

	/**
	 * Whether MySQL sent the last byte first.
	 *
	 * @param string $server Recorded version.
	 */
	private static function is_reversed( string $server ): bool {
		return version_compare( $server, '5.7', '<' );
	}

	/**
	 * Whether a stored number of MariaDB, or of an unknown server, is certainly the value.
	 *
	 * @param string $bytes  Bytes of the stored number.
	 * @param int    $width  Bits of the column.
	 * @param string $server Recorded version.
	 * @param bool   $proven Whether the backup is proven free of the MariaDB fault.
	 */
	private static function is_right( string $bytes, int $width, string $server, bool $proven ): bool {
		if ( '5.5.5' === $server || version_compare( $server, '10', '>=' ) ) {
			// A lost number has at least nine digits.
			return $proven || ( ! self::digits( $bytes ) && ( "\0" !== $bytes || $width < 27 ) );
		}
		// MySQL or MariaDB 5.5, or no version: one byte below 128 is the same on all of them.
		return $width < 8 && ( $proven || ! self::digits( $bytes ) );
	}

	/**
	 * The value of a stored number of MySQL, and whether it is certain.
	 *
	 * @param string $bytes  Bytes of the stored number.
	 * @param int    $width  Bits of the column.
	 * @param string $server Recorded version.
	 * @param bool   $utf8   Whether the backup is proven to hold UTF-8.
	 * @return array{string, bool}
	 */
	private static function from_mysql( string $bytes, int $width, string $server, bool $utf8 ): array {
		$size     = self::size( $width );
		$reversed = self::is_reversed( $server );
		if ( "\0" === $bytes ) {
			// A lost number took over eight bytes, of which each byte of the value took at most three. MySQL 5.6 lost more.
			return array( $bytes, $reversed ? $width < 8 : $size < 3 );
		}
		$value = $reversed ? strrev( $bytes ) : $bytes;
		$sure  = true;
		if ( $utf8 ) {
			$value = self::from_utf8( $value );
		} elseif ( 1 === preg_match( '/[\x80-\xFF?]/', $value ) ) {
			// Another character set may have changed it. A character it does not have became a question mark.
			$sure = $width < 6;
		}
		if ( null === $value || strlen( $value ) > $size ) {
			return array( $bytes, false );
		}
		// In reverse order, zero bytes at the end of the value came first, so the number does not show them.
		return array( $reversed ? str_pad( $value, $size, "\0" ) : $value, $sure );
	}

	/**
	 * The bytes MySQL turned from its Latin 1 into UTF-8, or null when they are something else.
	 *
	 * MySQL's Latin 1 is Windows 1252, so 0x80 to 0x9F became characters such as the euro sign.
	 *
	 * @param string $text UTF-8.
	 */
	private static function from_utf8( string $text ): ?string {
		$out = '';
		if ( false === preg_match_all( '/./su', $text, $match ) || implode( '', $match[0] ) !== $text ) {
			return null;
		}
		foreach ( $match[0] as $character ) {
			$place = array_search( bin2hex( $character ), self::WINDOWS_1252, true );
			if ( false !== $place ) {
				$out .= chr( $place );
			} elseif ( 1 === strlen( $character ) ) {
				$out .= $character;
			} elseif ( 1 === preg_match( '/^([\xC2\xC3])([\x80-\xBF])$/D', $character, $part ) ) {
				$out .= "\xC3" === $part[1] ? chr( ord( $part[2] ) + 64 ) : $part[2];
			} else {
				return null;
			}
		}
		return $out;
	}

	/**
	 * A whole number as its bytes, highest first, at least one. Works past PHP's largest integer.
	 *
	 * @param string $number Decimal digits.
	 */
	private static function bytes( string $number ): string {
		$bytes = '';
		do {
			$rest = 0;
			$next = '';
			foreach ( str_split( $number ) as $digit ) {
				$rest  = $rest * 10 + (int) $digit;
				$next .= intdiv( $rest, 256 );
				$rest %= 256;
			}
			$bytes  = chr( $rest ) . $bytes;
			$number = ltrim( $next, '0' );
		} while ( '' !== $number );
		return $bytes;
	}
}
