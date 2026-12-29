<?php
/**
 * Pack metadata publication boundary.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

/** Implementations authenticate complete identities on idempotent inserts. */
interface PackIndex {
	/**
	 * Save pack descriptor and sealing receipts.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 */
	public function pack( array $pack ): void;
	/**
	 * Private builder lookup only.
	 *
	 * @param array<string,mixed> $pack Pack.
	 * @param string              $id Full content ID.
	 * @return array<string,mixed>|null
	 */
	public function find( array $pack, string $id ): ?array;
	/**
	 * Idempotent insert or compare; never replace conflicting bytes.
	 *
	 * @param array<string,mixed> $pack Pack.
	 * @param array<string,mixed> $entry Locator.
	 * @param bool                $sealed Public sealed entry.
	 */
	public function put( array $pack, array $entry, bool $sealed ): void;
	/**
	 * Insert or compare several entries of one pack, each exactly as put() does.
	 *
	 * All are checked before the first one is written.
	 *
	 * @param array<string,mixed>       $pack Pack.
	 * @param list<array<string,mixed>> $entries Locators, at most one index batch.
	 * @param bool                      $sealed Public sealed entries.
	 */
	public function put_many( array $pack, array $entries, bool $sealed ): void;
	/**
	 * Delete at most one batch after publication or authorized abandonment.
	 *
	 * @param array<string,mixed> $pack Pack.
	 * @param int                 $limit Row ceiling.
	 */
	public function remove_pending( array $pack, int $limit ): bool;
}
