<?php
/**
 * An adapter that knows its own unfinished write of an existing resource.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A resource written in several steps, such as a post's row and then its terms, is half changed when the
 * request dies between two of them. It then holds neither what the review read nor what the job writes, which
 * looks like a person's change. An adapter with this contract tells the two apart, so the executor finishes
 * its own write and stops only for a person's change.
 *
 * It answers yes only when it is certain. Whenever a person may have changed the resource since, it says no.
 */
interface FinishesOwnWrite {

	/**
	 * What the adapter needs to know its own write of a resource again. Asked before the write and stored with
	 * the job item before anything is written. Empty when it cannot tell for this resource.
	 *
	 * @param string $local_key    Local key of the resource about to be written, '' for one about to be created.
	 * @param string $operation_id Operation ID of the write.
	 * @return array<string, string>
	 */
	public function write_mark( string $local_key, string $operation_id ): array;

	/**
	 * The next apply() is the write of this mark. Called just before it, on the first attempt and on every later one.
	 * The adapter forgets it at that apply(), whatever happens there.
	 *
	 * @param array<string, string> $mark What write_mark() returned, with "again" when an earlier attempt began.
	 */
	public function writes_as( array $mark ): void;

	/**
	 * Whether the resource holds now exactly what a write of this mark that stopped somewhere leaves, and nobody
	 * may have changed it since.
	 *
	 * @param string                $local_key Local key.
	 * @param array<string, mixed>  $before    Payload before the write, from its recovery copy.
	 * @param array<string, mixed>  $target    Payload the write writes.
	 * @param array<string, string> $mark      What write_mark() returned.
	 */
	public function left_by_own_write( string $local_key, array $before, array $target, array $mark ): bool;

	/**
	 * Put right what a removal by StageBridge that stopped before its end left on a resource still in use, such as
	 * the address of a page that WordPress changed on its way to the trash. Asked before a removal is tried again.
	 * Nothing happens when no removal began, or when the resource is gone.
	 *
	 * @param string $local_key Local key.
	 */
	public function mend_removal( string $local_key ): void;
}
