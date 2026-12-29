<?php
/**
 * Authenticated bounded pack ranges.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Portable cursor encoding also runs without WordPress.

use StageBridge\Files\WorkBudget;

/** Structural validation is cached per reader/request, payloads are always hashed. */
final class PackReader {
	/**
	 * Io.
	 *
	 * @var PackIO
	 */
	private $io;
	/**
	 * Family.
	 *
	 * @var int
	 */
	private $family;
	/**
	 * Site.
	 *
	 * @var string
	 */
	private $site;
	/**
	 * Owner.
	 *
	 * @var string
	 */
	private $owner;
	/**
	 * Checked.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private $checked = array();
	/**
	 * Trusted ownership is required separately from an untrusted locator.
	 *
	 * @param PackIO $io Storage.
	 * @param int    $family Family.
	 * @param string $site Registered site.
	 * @param string $owner Authenticated owner.
	 */
	public function __construct( PackIO $io, int $family, string $site, string $owner ) {
		$this->io     = $io;
		$this->family = $family;
		$this->site   = $site;
		$this->owner  = $owner;
	}

	/**
	 * Authenticate sealing receipts without scanning payloads.
	 *
	 * @param array<string,mixed> $pack Trusted indexed descriptor.
	 * @return array<string,mixed> Footer.
	 */
	public function validate( array $pack ): array {
		Format::check( $pack['family'] === $this->family && $pack['site'] === $this->site && $pack['owner'] === $this->owner && isset( $pack['size'], $pack['header_digest'], $pack['footer_digest'] ) );
		$key = hash( 'sha256', (string) json_encode( $pack ) );
		if ( isset( $this->checked[ $key ] ) ) {
			return $this->checked[ $key ];
		}
		Format::check( $this->io->sealed_size( $pack ) === $pack['size'] );
		$header = $this->exact( $pack, 0, 96 );
		Format::parse_header( $header, $this->family, $pack['uuid'], 2 === $this->family ? $this->owner : '' );
		Format::check( hash_equals( $pack['header_digest'], bin2hex( substr( $header, 64 ) ) ) && 320 <= $pack['size'] );
		$bytes  = $this->exact( $pack, $pack['size'] - 96, 96 );
		$footer = Format::parse_footer( $bytes, $pack['size'] );
		Format::check( hash_equals( $pack['footer_digest'], bin2hex( substr( $bytes, 64 ) ) ) && $footer['count'] === $pack['count'] && $footer['end'] === $pack['end'] && ( new Sha256( $pack['headers'] ) )->digest() === $footer['headers'] );
		$this->checked[ $key ] = $footer;
		return $footer;
	}

	/**
	 * Stream into an unpublished consumer; true only after full digest verification.
	 *
	 * The caller persists state together with its own temporary destination offset.
	 * JSON consumers decode only after true. A reader never authorizes replacement.
	 *
	 * @param array<string,mixed>   $pack Trusted indexed descriptor.
	 * @param array<string,mixed>   $entry Trusted indexed locator.
	 * @param array<string,mixed>   $state Bounded resumable read/hash cursor.
	 * @param WorkBudget            $budget Shared request allowance.
	 * @param callable(string):void $consume Unpublished destination sink.
	 */
	public function consume( array $pack, array $entry, array &$state, WorkBudget $budget, callable $consume ): bool {
		if ( $budget->charged() > 0 && $budget->exhausted() ) {
			return false;
		}
		Format::check( 'sealed' === $pack['phase'] );
		$footer = $this->validate( $pack );
		Format::check( $entry['pack'] === $pack['uuid'] && is_int( $entry['offset'] ?? null ) && is_int( $entry['length'] ?? null ) && $entry['length'] >= 0 && 224 <= $entry['offset'] );
		Format::add( $entry['offset'], $entry['length'] );
		$actual = Format::parse_entry( $this->exact( $pack, $entry['offset'] - 128, 128 ), $entry['offset'] - 128, $footer['end'], $this->family );
		foreach ( array( 'kind', 'id', 'offset', 'length', 'sha256' ) as $field ) {
			Format::check( $entry[ $field ] === $actual[ $field ] );
		}
		if ( 1 === $this->family ) {
			Format::check( Format::restore_id( $entry['kind'], $entry['sha256'] ) === $entry['id'] );
		}
		$identity = hash( 'sha256', (string) json_encode( array( $pack['uuid'], $entry ) ) );
		if ( array() === $state ) {
			$state = array(
				'identity' => $identity,
				'hash'     => ( new BlockDigest( $entry['length'] ) )->state(),
			);
		}
		Format::check( ( $state['identity'] ?? null ) === $identity && is_array( $state['hash'] ?? null ) );
		$hash   = new BlockDigest( $entry['length'], $state['hash'] );
		$worked = false;
		while ( ! $hash->done() ) {
			if ( $worked && $budget->exhausted() ) {
				return false;
			}
			$take  = $hash->take();
			$bytes = $this->exact( $pack, Format::add( $entry['offset'], $hash->offset() ), $take );
			$hash->update( $bytes );
			$consume( $bytes );
			$state['hash'] = $hash->state();
			$budget->charge( $take );
			$worked = true;
		}
		Format::check( hash_equals( $entry['sha256'], $hash->digest() ) );
		return true;
	}
	/**
	 * Exact read across injected adapters.
	 *
	 * @param array<string,mixed> $pack Pack.
	 * @param int                 $offset Offset.
	 * @param int                 $length Length.
	 */
	private function exact( array $pack, int $offset, int $length ): string {
		$bytes = $this->io->read( $pack, true, $offset, $length );
		Format::check( strlen( $bytes ) === $length );
		return $bytes;
	}
}
