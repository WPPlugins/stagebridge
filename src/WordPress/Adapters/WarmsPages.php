<?php
/**
 * Reads known posts or terms a page at a time.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\Jobs\MemoryRelief;

defined( 'ABSPATH' ) || exit;

/**
 * ReadsTogether for the adapters of posts and of terms, which say in warm() what a page needs.
 */
trait WarmsPages {

	/**
	 * Posts and terms are loaded a page at a time.
	 */
	public function reads_together(): bool {
		return true;
	}

	/**
	 * Read resources a page at a time, each page loaded first.
	 *
	 * @template T
	 * @param string[]                                                           $keys Local keys.
	 * @param callable(\StageBridge\Kernel\Contracts\ResourceAdapter, string): T $read Reads one resource.
	 * @return array<string, T>
	 */
	public function read_together( array $keys, callable $read ): array {
		$out = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $keys ) ) ), 100 ) as $page ) {
			$this->warm( $page );
			foreach ( $page as $key ) {
				$out[ $key ] = $read( $this, $key );
				// What was loaded for the page may go: the reads after it then ask on their own.
				MemoryRelief::trim();
			}
		}
		return $out;
	}

	/**
	 * Local keys as row IDs.
	 *
	 * @param string[] $keys Local keys.
	 * @return list<int>
	 */
	protected static function row_ids( array $keys ): array {
		$ids = array();
		foreach ( $keys as $key ) {
			if ( ctype_digit( (string) $key ) && (int) $key > 0 ) {
				$ids[] = (int) $key;
			}
		}
		return array_values( array_unique( $ids ) );
	}
}
