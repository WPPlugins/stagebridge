<?php
/**
 * Portable resumable SHA256.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

/** Standard SHA256 whose state can be saved: with whole words on 64 bit PHP, with 16 bit limbs on 32 bit PHP. */
final class Sha256 {
	private const INITIAL = '6a09e667bb67ae853c6ef372a54ff53a510e527f9b05688c1f83d9ab5be0cd19';
	private const ROUND   = '428a2f9871374491b5c0fbcfe9b5dba53956c25b59f111f1923f82a4ab1c5ed5d807aa9812835b01243185be550c7dc372be5d7480deb1fe9bdc06a7c19bf174e49b69c1efbe47860fc19dc6240ca1cc2de92c6f4a7484aa5cb0a9dc76f988da983e5152a831c66db00327c8bf597fc7c6e00bf3d5a7914706ca63511429296727b70a852e1b21384d2c6dfc53380d13650a7354766a0abb81c2c92e92722c85a2bfe8a1a81a664bc24b8b70c76c51a3d192e819d6990624f40e3585106aa07019a4c1161e376c082748774c34b0bcb5391c0cb34ed8aa4a5b9cca4f682e6ff3748f82ee78a5636f84c878148cc7020890befffaa4506cebbef9a3f7c67178f2';
	/**
	 * Words.
	 *
	 * @var list<array{int,int}>
	 */
	private $words;
	/**
	 * Count.
	 *
	 * @var int
	 */
	private $count = 0;
	/**
	 * Pending.
	 *
	 * @var string
	 */
	private $pending = '';

	/**
	 * Restore a validated cursor or initialize.
	 *
	 * @param array<string,mixed>|null $state Cursor.
	 */
	public function __construct( ?array $state = null ) {
		$this->words = self::words( self::INITIAL );
		if ( null === $state ) {
			return;
		}
		Format::check( 1 === ( $state['version'] ?? null ) && is_array( $state['words'] ?? null ) && array_keys( $state['words'] ) === range( 0, 7 ) && is_int( $state['count'] ?? null ) && $state['count'] >= 0 && is_string( $state['pending'] ?? null ) );
		foreach ( $state['words'] as $word ) {
			Format::check( is_string( $word ) && 1 === preg_match( '/^[a-f0-9]{8}$/D', $word ) );
		}
		Format::check( strlen( $state['pending'] ) <= 126 && 0 === strlen( $state['pending'] ) % 2 && ( '' === $state['pending'] || ctype_xdigit( $state['pending'] ) ) );
		$this->pending = (string) hex2bin( $state['pending'] );
		$this->count   = $state['count'];
		Format::check( strlen( $this->pending ) === $this->count % 64 );
		$this->words = self::words( implode( '', $state['words'] ) );
	}

	/**
	 * Consume bounded bytes; callers check their budget between calls.
	 *
	 * @param string $bytes Bytes.
	 */
	public function update( string $bytes ): void {
		Format::check( strlen( $bytes ) <= Format::PACK_HASH_BLOCK_BYTES );
		$this->count = Format::add( $this->count, strlen( $bytes ) );
		$bytes       = $this->pending . $bytes;
		$length      = strlen( $bytes );
		$at          = $length - $length % 64;
		$this->blocks( $at === $length ? $bytes : substr( $bytes, 0, $at ) );
		$this->pending = substr( $bytes, $at );
	}

	/**
	 * Serializable constant size cursor.
	 *
	 * @return array{version:int,words:list<string>,count:int,pending:string}
	 */
	public function state(): array {
		$words = array();
		foreach ( $this->words as $word ) {
			$words[] = sprintf( '%04x%04x', $word[0], $word[1] );
		}
		return array(
			'version' => 1,
			'words'   => $words,
			'count'   => $this->count,
			'pending' => bin2hex( $this->pending ),
		);
	}

	/** Finalize a copy so further updates remain legal. */
	public function digest(): string {
		$copy = clone $this;
		// Shift the 64 bit byte count as bytes, avoiding count * 8 overflow.
		$count = Format::uint( $this->count );
		$bits  = '';
		$carry = 0;
		for ( $i = 7; $i >= 0; --$i ) {
			$byte  = ord( $count[ $i ] );
			$bits  = chr( ( ( $byte << 3 ) & 255 ) | $carry ) . $bits;
			$carry = $byte >> 5;
		}
		Format::check( 0 === $carry );
		$padding  = $this->pending . "\x80";
		$padding .= str_repeat( "\0", ( 56 - strlen( $padding ) % 64 + 64 ) % 64 ) . $bits;
		$copy->blocks( $padding );
		return implode( '', $copy->state()['words'] );
	}

	/**
	 * Split hex words into safe integer limbs.
	 *
	 * @param string $hex Words.
	 * @return list<array{int,int}>
	 */
	private static function words( string $hex ): array {
		$words = array();
		foreach ( str_split( $hex, 8 ) as $word ) {
			$words[] = array( (int) hexdec( substr( $word, 0, 4 ) ), (int) hexdec( substr( $word, 4, 4 ) ) );
		}
		return $words;
	}
	/**
	 * Rotate right.
	 *
	 * @param array{int,int} $w Word.
	 * @param int            $n Bits.
	 * @return array{int,int}
	 */
	private static function rotate( array $w, int $n ): array {
		if ( $n >= 16 ) {
			$w  = array( $w[1], $w[0] );
			$n -= 16;
		}
		if ( 0 === $n ) {
			return $w;
		}
		return array( ( $w[0] >> $n ) | ( ( $w[1] << ( 16 - $n ) ) & 65535 ), ( $w[1] >> $n ) | ( ( $w[0] << ( 16 - $n ) ) & 65535 ) );
	}
	/**
	 * Logical right shift.
	 *
	 * @param array{int,int} $w Word.
	 * @param int            $n Bits.
	 * @return array{int,int}
	 */
	private static function shift( array $w, int $n ): array {
		if ( $n >= 16 ) {
			return array( 0, $w[0] >> ( $n - 16 ) );
		}
		return array( $w[0] >> $n, ( $w[1] >> $n ) | ( ( $w[0] << ( 16 - $n ) ) & 65535 ) );
	}
	/**
	 * XOR.
	 *
	 * @param array{int,int} $a Word.
	 * @param array{int,int} $b Word.
	 * @param array{int,int} $c Word.
	 * @return array{int,int}
	 */
	private static function xor_words( array $a, array $b, array $c ): array {
		return array( $a[0] ^ $b[0] ^ $c[0], $a[1] ^ $b[1] ^ $c[1] );
	}
	/**
	 * Modular addition.
	 *
	 * @param array{int,int} ...$words Words.
	 * @return array{int,int}
	 */
	private static function sum( array ...$words ): array {
		$high = 0;
		$low  = 0;
		foreach ( $words as $word ) {
			$high += $word[0];
			$low  += $word[1];
		}
		return array( ( $high + ( $low >> 16 ) ) & 65535, $low & 65535 );
	}
	/**
	 * Compress whole blocks, the quick way where PHP's numbers hold 64 bits. Both ways give the same words.
	 *
	 * @param string $bytes Whole blocks of 64 bytes, or nothing.
	 */
	private function blocks( string $bytes ): void {
		$length = strlen( $bytes );
		if ( 0 === $length ) {
			return;
		}
		if ( PHP_INT_SIZE >= 8 ) {
			$this->compress_wide( $bytes );
			return;
		}
		for ( $at = 0; $at < $length; $at += 64 ) {
			$this->compress( substr( $bytes, $at, 64 ) );
		}
	}
	/**
	 * Compress whole blocks with 64 bit numbers: each word is one number, cut back to 32 bits after an addition.
	 *
	 * No sum here has more than eight words, so none passes 35 bits. A word shifted left by up to 30 bits
	 * stays below 63 bits and is cut back before it is added.
	 *
	 * @param string $bytes Whole blocks of 64 bytes.
	 */
	private function compress_wide( string $bytes ): void {
		static $round = null;
		if ( null === $round ) {
			$round = array_values( (array) unpack( 'N*', (string) hex2bin( self::ROUND ) ) );
		}
		$state = array();
		foreach ( $this->words as $word ) {
			$state[] = ( $word[0] << 16 ) | $word[1];
		}
		// The mask of 32 bits, worked out so that 32 bit PHP can read this file too.
		$mask   = ( 65535 << 16 ) | 65535;
		$length = strlen( $bytes );
		for ( $at = 0; $at < $length; $at += 64 ) {
			$w = array_values( (array) unpack( 'N16', substr( $bytes, $at, 64 ) ) );
			for ( $i = 16; $i < 64; ++$i ) {
				$x   = $w[ $i - 15 ];
				$y   = $w[ $i - 2 ];
				$s0  = ( ( ( $x >> 7 ) | ( $x << 25 ) ) ^ ( ( $x >> 18 ) | ( $x << 14 ) ) ^ ( $x >> 3 ) ) & $mask;
				$s1  = ( ( ( $y >> 17 ) | ( $y << 15 ) ) ^ ( ( $y >> 19 ) | ( $y << 13 ) ) ^ ( $y >> 10 ) ) & $mask;
				$w[] = ( $w[ $i - 16 ] + $s0 + $w[ $i - 7 ] + $s1 ) & $mask;
			}
			list( $a, $b, $c, $d, $e, $f, $g, $h ) = $state;
			for ( $i = 0; $i < 64; ++$i ) {
				$s1 = ( ( ( $e >> 6 ) | ( $e << 26 ) ) ^ ( ( $e >> 11 ) | ( $e << 21 ) ) ^ ( ( $e >> 25 ) | ( $e << 7 ) ) ) & $mask;
				$t1 = $h + $s1 + ( ( $e & $f ) ^ ( ~$e & $mask & $g ) ) + $round[ $i ] + $w[ $i ];
				$s0 = ( ( ( $a >> 2 ) | ( $a << 30 ) ) ^ ( ( $a >> 13 ) | ( $a << 19 ) ) ^ ( ( $a >> 22 ) | ( $a << 10 ) ) ) & $mask;
				$t2 = $s0 + ( ( $a & $b ) ^ ( $a & $c ) ^ ( $b & $c ) );
				$h  = $g;
				$g  = $f;
				$f  = $e;
				$e  = ( $d + $t1 ) & $mask;
				$d  = $c;
				$c  = $b;
				$b  = $a;
				$a  = ( $t1 + $t2 ) & $mask;
			}
			foreach ( array( $a, $b, $c, $d, $e, $f, $g, $h ) as $i => $word ) {
				$state[ $i ] = ( $state[ $i ] + $word ) & $mask;
			}
		}
		$words = array();
		foreach ( $state as $word ) {
			$words[] = array( $word >> 16, $word & 65535 );
		}
		$this->words = $words;
	}
	/**
	 * Compress one block with 16 bit limbs, for 32 bit PHP.
	 *
	 * @param string $bytes Exactly 64 bytes.
	 */
	private function compress( string $bytes ): void {
		$round = self::words( self::ROUND );
		$w     = self::words( bin2hex( $bytes ) );
		for ( $i = 16; $i < 64; ++$i ) {
			$s0  = self::xor_words( self::rotate( $w[ $i - 15 ], 7 ), self::rotate( $w[ $i - 15 ], 18 ), self::shift( $w[ $i - 15 ], 3 ) );
			$s1  = self::xor_words( self::rotate( $w[ $i - 2 ], 17 ), self::rotate( $w[ $i - 2 ], 19 ), self::shift( $w[ $i - 2 ], 10 ) );
			$w[] = self::sum( $w[ $i - 16 ], $s0, $w[ $i - 7 ], $s1 );
		}
		list( $a, $b, $c, $d, $e, $f, $g, $h ) = $this->words;
		for ( $i = 0; $i < 64; ++$i ) {
			$s1       = self::xor_words( self::rotate( $e, 6 ), self::rotate( $e, 11 ), self::rotate( $e, 25 ) );
			$choice   = array( ( $e[0] & $f[0] ) ^ ( ( ~$e[0] & 65535 ) & $g[0] ), ( $e[1] & $f[1] ) ^ ( ( ~$e[1] & 65535 ) & $g[1] ) );
			$t1       = self::sum( $h, $s1, $choice, $round[ $i ], $w[ $i ] );
			$s0       = self::xor_words( self::rotate( $a, 2 ), self::rotate( $a, 13 ), self::rotate( $a, 22 ) );
			$majority = array( ( $a[0] & $b[0] ) ^ ( $a[0] & $c[0] ) ^ ( $b[0] & $c[0] ), ( $a[1] & $b[1] ) ^ ( $a[1] & $c[1] ) ^ ( $b[1] & $c[1] ) );
			$t2       = self::sum( $s0, $majority );
			$h        = $g;
			$g        = $f;
			$f        = $e;
			$e        = self::sum( $d, $t1 );
			$d        = $c;
			$c        = $b;
			$b        = $a;
			$a        = self::sum( $t1, $t2 );
		}
		foreach ( array( $a, $b, $c, $d, $e, $f, $g, $h ) as $i => $word ) {
			$this->words[ $i ] = self::sum( $this->words[ $i ], $word );
		}
	}
}
