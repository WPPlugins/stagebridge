<?php
/**
 * Pack version two byte framing.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

use StageBridge\Kernel\Uuid;

defined( 'ABSPATH' ) || exit;

/** Encodes and authenticates fixed size frames without reading payloads. */
final class Format {
	public const PACK_FORMAT_VERSION             = 2;
	public const PACK_TARGET_BYTES               = 52428800;
	public const PACK_MAX_ENTRIES                = 4096;
	public const PACK_IO_BYTES                   = 1048576;
	public const PACK_HASH_BLOCK_BYTES           = 65536;
	public const PACK_CONTENT_BLOCK_BYTES        = 1048576;
	public const HASH_SCHEME_PLAIN               = 'sha256';
	public const HASH_SCHEME_BLOCKS              = 'sha256-1mib-blocks';
	public const PACK_COPY_FORWARD_LIVE_RATIO    = 0.50;
	public const PACK_INDEX_BATCH                = 250;
	public const PACK_DATABASE_CHUNK_BYTES       = 1048576;
	public const PACK_METADATA_PAGE_BYTES        = 1048576;
	public const PACK_DATABASE_BATCH_ROWS        = 16;
	public const PACK_DATABASE_BATCH_BYTES       = 16777216;
	public const PACK_DATABASE_KEYED_BATCH_BYTES = 4194304;
	public const HEADER_BYTES                    = 96;
	public const ENTRY_BYTES                     = 128;
	public const FOOTER_BYTES                    = 96;

	/**
	 * Encode an unsigned, representable integer.
	 *
	 * @param int $value Integer.
	 */
	public static function uint( int $value ): string {
		self::check( $value >= 0 );
		$hex = str_pad( dechex( $value ), 16, '0', STR_PAD_LEFT );
		return (string) hex2bin( $hex );
	}

	/**
	 * Decode only after comparing against this PHP build's maximum.
	 *
	 * @param string $bytes Eight bytes.
	 */
	public static function decode_uint( string $bytes ): int {
		self::check( 8 === strlen( $bytes ) );
		$hex = bin2hex( $bytes );
		self::check( strcmp( $hex, str_pad( dechex( PHP_INT_MAX ), 16, '0', STR_PAD_LEFT ) ) <= 0 );
		return (int) hexdec( $hex );
	}

	/**
	 * Checked addition.
	 *
	 * @param int $a First value.
	 * @param int $b Second value.
	 */
	public static function add( int $a, int $b ): int {
		self::check( $a >= 0 && $b >= 0 && $b <= PHP_INT_MAX - $a );
		return $a + $b;
	}

	/**
	 * Header.
	 *
	 * @param int    $family Family.
	 * @param string $uuid Pack UUID.
	 * @param string $owner Checkpoint UUID or empty.
	 */
	public static function header( int $family, string $uuid, string $owner ): string {
		self::check( in_array( $family, array( 1, 2 ), true ) && Uuid::is_valid( $uuid ) );
		self::check( 1 === $family ? '' === $owner : Uuid::is_valid( $owner ) );
		return self::signed( 'SBPACK02' . pack( 'NN', self::PACK_FORMAT_VERSION, $family ) . self::uuid_bytes( $uuid ) . ( 1 === $family ? str_repeat( "\0", 16 ) : self::uuid_bytes( $owner ) ) . self::uint( 96 ) . str_repeat( "\0", 8 ) );
	}

	/**
	 * Authenticate every header field against trusted identity.
	 *
	 * @param string $bytes Header.
	 * @param int    $family Expected family.
	 * @param string $uuid Expected UUID.
	 * @param string $owner Expected owner.
	 */
	public static function parse_header( string $bytes, int $family, string $uuid, string $owner ): void {
		self::check( hash_equals( self::header( $family, $uuid, $owner ), $bytes ) );
	}

	/**
	 * Entry header.
	 *
	 * @param int    $kind Kind.
	 * @param string $id Hex ID.
	 * @param int    $at Header offset.
	 * @param int    $length Payload size.
	 * @param string $sha Hex digest.
	 */
	public static function entry( int $kind, string $id, int $at, int $length, string $sha ): string {
		self::kind( $kind );
		self::hex( $id );
		self::hex( $sha );
		return self::signed( 'SBENTRY2' . pack( 'NN', $kind, 0 ) . (string) hex2bin( $id ) . self::uint( self::add( $at, 128 ) ) . self::uint( $length ) . (string) hex2bin( $sha ) );
	}

	/**
	 * Parse a bounded entry.
	 *
	 * @param string $bytes Header.
	 * @param int    $at Header offset.
	 * @param int    $end Authorized data end.
	 * @param int    $family Expected family.
	 * @return array{kind:int,id:string,offset:int,length:int,sha256:string}
	 */
	public static function parse_entry( string $bytes, int $at, int $end, int $family ): array {
		self::verify( $bytes, 128 );
		self::check( 'SBENTRY2' === substr( $bytes, 0, 8 ) && str_repeat( "\0", 4 ) === substr( $bytes, 12, 4 ) && $at >= 96 );
		$kind = self::decode_uint( str_repeat( "\0", 4 ) . substr( $bytes, 8, 4 ) );
		self::kind( $kind, $family );
		$offset = self::decode_uint( substr( $bytes, 48, 8 ) );
		$length = self::decode_uint( substr( $bytes, 56, 8 ) );
		self::check( self::add( $at, 128 ) === $offset && self::add( $offset, $length ) <= $end );
		return array(
			'kind'   => $kind,
			'id'     => bin2hex( substr( $bytes, 16, 32 ) ),
			'offset' => $offset,
			'length' => $length,
			'sha256' => bin2hex( substr( $bytes, 64, 32 ) ),
		);
	}

	/**
	 * Footer.
	 *
	 * @param int    $count Entry count.
	 * @param int    $end Data end.
	 * @param string $headers Hex digest of ordered headers.
	 */
	public static function footer( int $count, int $end, string $headers ): string {
		self::hex( $headers );
		self::check( $count > 0 && $count <= self::PACK_MAX_ENTRIES && $end >= 224 );
		return self::signed( 'SBSEAL02' . self::uint( $count ) . self::uint( $end ) . self::uint( self::add( $end, 96 ) ) . (string) hex2bin( $headers ) );
	}

	/**
	 * Authenticate footer fields.
	 *
	 * @param string $bytes Footer.
	 * @param int    $size Recorded file size.
	 * @return array{count:int,end:int,size:int,headers:string}
	 */
	public static function parse_footer( string $bytes, int $size ): array {
		self::verify( $bytes, 96 );
		self::check( 'SBSEAL02' === substr( $bytes, 0, 8 ) );
		$count = self::decode_uint( substr( $bytes, 8, 8 ) );
		$end   = self::decode_uint( substr( $bytes, 16, 8 ) );
		$total = self::decode_uint( substr( $bytes, 24, 8 ) );
		self::check( $count > 0 && $count <= self::PACK_MAX_ENTRIES && $end >= 224 && self::add( $end, 96 ) === $size && $total === $size );
		return array(
			'count'   => $count,
			'end'     => $end,
			'size'    => $size,
			'headers' => bin2hex( substr( $bytes, 32, 32 ) ),
		);
	}

	/**
	 * Content hash scheme, derived only from the payload length.
	 *
	 * A payload of at most one content block uses ordinary SHA256 of its bytes.
	 * A longer payload uses SHA256 over the concatenated raw 32 byte SHA256
	 * digests of its consecutive PACK_CONTENT_BLOCK_BYTES blocks, the last
	 * block possibly shorter. Readers derive the scheme from the recorded length.
	 *
	 * @param int $length Payload length.
	 */
	public static function hash_scheme( int $length ): string {
		self::check( $length >= 0 );
		return $length > self::PACK_CONTENT_BLOCK_BYTES ? self::HASH_SCHEME_BLOCKS : self::HASH_SCHEME_PLAIN;
	}

	/**
	 * Restore domain identity.
	 *
	 * @param int    $kind Kind.
	 * @param string $sha Raw payload hash in hex.
	 */
	public static function restore_id( int $kind, string $sha ): string {
		self::kind( $kind, 1 );
		self::hex( $sha );
		return hash( 'sha256', (string) $kind . "\0" . $sha );
	}

	/**
	 * Checkpoint retry identity.
	 *
	 * @param string $owner Owner UUID.
	 * @param string $operation Item UUID.
	 * @param int    $kind Kind.
	 * @param string $path Normalized portable path.
	 */
	public static function checkpoint_id( string $owner, string $operation, int $kind, string $path ): string {
		self::kind( $kind, 2 );
		self::check( Uuid::is_valid( $owner ) && Uuid::is_valid( $operation ) );
		self::check( 5 === $kind ? '' === $path : '' !== $path && '/' !== $path[0] && ! preg_match( '~(^|/)\.{1,2}(/|$)|[\\\\\x00-\x1f:]|//~', $path ) );
		return hash( 'sha256', $owner . "\0" . $operation . "\0" . (string) $kind . "\0" . $path );
	}

	/**
	 * Valid hex digest.
	 *
	 * @param string $hex Digest.
	 */
	public static function hex( string $hex ): void {
		self::check( 1 === preg_match( '/^[a-f0-9]{64}$/D', $hex ) );
	}

	/**
	 * Kind and family.
	 *
	 * @param int $kind Kind.
	 * @param int $family Family, zero for either.
	 */
	public static function kind( int $kind, int $family = 0 ): void {
		self::check( in_array( $kind, 1 === $family ? array( 1, 2, 3, 4, 7 ) : ( 2 === $family ? array( 5, 6 ) : array( 1, 2, 3, 4, 5, 6, 7 ) ), true ) );
	}

	/**
	 * Fail closed on unsupported framing.
	 *
	 * @param bool $valid Condition.
	 * @throws \RuntimeException When storage or ownership is unavailable.
	 */
	public static function check( bool $valid ): void {
		if ( ! $valid ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'Invalid or unsupported pack framing or identity.', 'stagebridge' ) : 'Invalid or unsupported pack framing or identity.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped by the caller.
		}
	}

	/**
	 * Binary UUID.
	 *
	 * @param string $uuid UUID.
	 */
	private static function uuid_bytes( string $uuid ): string {
		return (string) hex2bin( str_replace( '-', '', $uuid ) );
	}
	/**
	 * Attach raw digest.
	 *
	 * @param string $bytes Frame prefix.
	 */
	private static function signed( string $bytes ): string {
		return $bytes . hash( 'sha256', $bytes, true );
	}
	/**
	 * Verify fixed length and digest.
	 *
	 * @param string $bytes Frame.
	 * @param int    $size Length.
	 */
	private static function verify( string $bytes, int $size ): void {
		self::check( strlen( $bytes ) === $size && hash_equals( hash( 'sha256', substr( $bytes, 0, $size - 32 ), true ), substr( $bytes, -32 ) ) );
	}
}
