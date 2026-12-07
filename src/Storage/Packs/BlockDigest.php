<?php
/**
 * Resumable content identity hashed one native block at a time.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

/**
 * Each PACK_CONTENT_BLOCK_BYTES block is hashed with native SHA256 in one call.
 * A payload of at most one block is identified by its ordinary SHA256. A longer
 * payload is identified by SHA256 over the concatenated raw block digests. Only
 * that small running hash over 32 byte digests crosses a request boundary, so
 * progress resumes at a block boundary and never hashes the same bytes twice.
 */
final class BlockDigest {
	private const VERSION = 1;
	/**
	 * Payload length.
	 *
	 * @var int
	 */
	private $length;
	/**
	 * Bytes consumed, always a block boundary or the end.
	 *
	 * @var int
	 */
	private $offset = 0;
	/**
	 * Running hash over raw block digests, for multi-block payloads.
	 *
	 * @var Sha256
	 */
	private $outer;
	/**
	 * Ordinary digest of a single-block payload.
	 *
	 * @var string|null
	 */
	private $single;

	/**
	 * Start or resume a validated identity.
	 *
	 * @param int                      $length Exact payload length.
	 * @param array<string,mixed>|null $state Saved progress.
	 */
	public function __construct( int $length, ?array $state = null ) {
		Format::check( $length >= 0 );
		$this->length = $length;
		$this->outer  = new Sha256( null === $state ? null : ( is_array( $state['outer'] ?? null ) ? $state['outer'] : array() ) );
		if ( null === $state ) {
			return;
		}
		Format::check( self::VERSION === ( $state['v'] ?? null ) && ( $state['length'] ?? null ) === $length && is_int( $state['offset'] ?? null ) && $state['offset'] >= 0 && $state['offset'] <= $length );
		$offset = $state['offset'];
		Format::check( $length === $offset || 0 === $offset % Format::PACK_CONTENT_BLOCK_BYTES );
		$single = $state['single'] ?? null;
		if ( $this->multi() ) {
			$blocks = intdiv( $offset + Format::PACK_CONTENT_BLOCK_BYTES - 1, Format::PACK_CONTENT_BLOCK_BYTES );
			Format::check( null === $single && 32 * $blocks === $this->outer->state()['count'] );
		} else {
			Format::check( 0 === $this->outer->state()['count'] && ( 0 === $offset ? null === $single : is_string( $single ) ) );
			if ( null !== $single ) {
				Format::hex( $single );
			}
		}
		$this->offset = $offset;
		$this->single = $single;
	}

	/**
	 * Identity of bytes already in memory, at most one I/O buffer for callers that hold them.
	 *
	 * @param string $bytes Complete payload.
	 */
	public static function of( string $bytes ): string {
		$length = strlen( $bytes );
		if ( $length <= Format::PACK_CONTENT_BLOCK_BYTES ) {
			return hash( 'sha256', $bytes );
		}
		$digest = new self( $length );
		for ( $offset = 0; $offset < $length; $offset += Format::PACK_CONTENT_BLOCK_BYTES ) {
			$digest->update( substr( $bytes, $offset, Format::PACK_CONTENT_BLOCK_BYTES ) );
		}
		return $digest->digest();
	}

	/** Bytes consumed so far. */
	public function offset(): int {
		return $this->offset;
	}

	/** Exact length of the next block, zero when complete. */
	public function take(): int {
		return min( Format::PACK_CONTENT_BLOCK_BYTES, $this->length - $this->offset );
	}

	/** Whether every byte was consumed. */
	public function done(): bool {
		return $this->offset === $this->length;
	}

	/**
	 * Consume exactly the next block with one native hash call.
	 *
	 * @param string $block Next block, exactly take() bytes.
	 */
	public function update( string $block ): void {
		$take = $this->take();
		Format::check( $take > 0 && strlen( $block ) === $take );
		if ( $this->multi() ) {
			$this->outer->update( hash( 'sha256', $block, true ) );
		} else {
			$this->single = hash( 'sha256', $block );
		}
		$this->offset += $take;
	}

	/** Lowercase hex identity of the complete payload. */
	public function digest(): string {
		Format::check( $this->done() );
		if ( $this->multi() ) {
			return ( new Sha256( $this->outer->state() ) )->digest();
		}
		return $this->single ?? hash( 'sha256', '' );
	}

	/**
	 * Small JSON-safe progress.
	 *
	 * @return array<string,mixed>
	 */
	public function state(): array {
		return array(
			'v'      => self::VERSION,
			'length' => $this->length,
			'offset' => $this->offset,
			'outer'  => $this->outer->state(),
			'single' => $this->single,
		);
	}

	/** Whether this payload uses the block scheme. */
	private function multi(): bool {
		return Format::HASH_SCHEME_BLOCKS === Format::hash_scheme( $this->length );
	}
}
