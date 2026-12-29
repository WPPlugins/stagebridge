<?php
/** Bounded linked metadata traversal shared by every consumer.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Storage\Packs\Format;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Exact portable JSON, also used without WordPress.

/** The durable position contains one locator and three counters. */
final class Catalogue {
	/** Read.
	 *
	 * @var callable(array<string,mixed>):array<string,mixed>
	 */
	private $read;
	/** Page.
	 *
	 * @var array<string,mixed>
	 */
	private $page = array();
	/** Identity.
	 *
	 * @var string
	 */
	private $identity = '';
	/** Persist semantic damage.
	 *
	 * @var (callable():void)|null
	 */
	private $damage;
	/** Read an entry of an older backup as one made now.
	 *
	 * @var (callable(array<string,mixed>):array<string,mixed>)|null
	 */
	private $entry;
	/**
	 * Restore saved hashing state.
	 *
	 * @param callable                                                 $read Authenticated bounded JSON reader.
	 * @param (callable():void)|null                                   $damage Persist semantic damage in the authenticated owner.
	 * @param (callable(array<string,mixed>):array<string,mixed>)|null $entry Reads an entry of an older backup as one made now.
	 * @phpstan-param callable(array<string,mixed>):array<string,mixed> $read
	 */
	public function __construct( callable $read, ?callable $damage = null, ?callable $entry = null ) {
		$this->entry  = $entry;
		$this->read   = $read;
		$this->damage = $damage;
	}
	/**
	 * Next.
	 *
	 * @param array<string,mixed> $root First reference and finite counts.
	 * @param array<string,mixed> $cursor Durable iterator position.
	 * @return array<string,mixed>|null
	 * @throws \StageBridge\Kernel\IncompleteWork When authentication needs another request.
	 * @throws \RuntimeException When counts, order or payload authentication fail.
	 * @throws ReadFailure Internally wraps reader errors before their original cause is rethrown.
	 */
	public function next( array $root, array &$cursor ): ?array {
		try {
			Format::check( is_int( $root['pages'] ?? null ) && $root['pages'] >= 0 && is_int( $root['count'] ?? null ) && $root['count'] >= 0 );
			if ( array() === $cursor ) {
				$cursor = array(
					'ref'      => $root['first'] ?? null,
					'page'     => 0,
					'position' => 0,
					'count'    => 0,
				);
			}
			while ( null !== $cursor['ref'] ) {
				Format::check( $cursor['page'] < $root['pages'] && is_array( $cursor['ref'] ) );
				$key = self::encode( $cursor['ref'] );
				if ( $key !== $this->identity ) {
					$this->page     = $this->read_page( $cursor['ref'] );
					$this->identity = $key;
				}
				$page = $this->page;
				Format::check( strlen( self::encode( $page ) ) <= Format::PACK_METADATA_PAGE_BYTES && ( $page['ordinal'] ?? null ) === $cursor['page'] && is_array( $page['entries'] ?? null ) && count( $page['entries'] ) > 0 && count( $page['entries'] ) <= Format::PACK_INDEX_BATCH );
				if ( $cursor['position'] < count( $page['entries'] ) ) {
					Format::check( $cursor['count'] < $root['count'] );
					$entry = $page['entries'][ $cursor['position'] ];
					Format::check( is_array( $entry ) );
					++$cursor['position'];
					++$cursor['count'];
					return null === $this->entry ? $entry : ( $this->entry )( $entry );
				}
				$cursor['ref']      = $page['next'] ?? null;
				$cursor['page']     = Format::add( $cursor['page'], 1 );
				$cursor['position'] = 0;
			}
			Format::check( $cursor['page'] === $root['pages'] && $cursor['count'] === $root['count'] );
			return null;
		} catch ( ReadFailure $failure ) {
			throw $failure->cause();
		} catch ( \StageBridge\Kernel\IncompleteWork $yield ) {
			throw $yield;
		} catch ( \RuntimeException $error ) {
			if ( null !== $this->damage ) {
				( $this->damage )();
			}
			throw $error;
		}
	}
	/**
	 * Isolate read/lease/staging errors from catalogue semantic checks.
	 *
	 * @param array<string,mixed> $ref Chosen page.
	 * @return array<string,mixed>
	 * @throws ReadFailure When the authenticated reader cannot continue.
	 */
	private function read_page( array $ref ): array {
		try {
			return ( $this->read )( $ref );
		} catch ( \RuntimeException $error ) {
			throw new ReadFailure( $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal wrapper, escaped by the authenticated consumer.
		}
	}

	/**
	 * Encode only bounded JSON. Callers bound input admission as well.
	 *
	 * @param mixed $data Metadata or a scalar table name.
	 */
	public static function encode( $data ): string {
		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		Format::check( is_string( $json ) && strlen( $json ) <= Format::PACK_METADATA_PAGE_BYTES );
		return $json;
	}
}
