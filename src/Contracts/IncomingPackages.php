<?php
/**
 * Incoming packages contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

use StageBridge\Files\WorkBudget;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the files of a newer version of a plugin or theme that is already
 * installed on a same host staging site, until staging installs it.
 *
 * Served from the container as `incoming_packages` (contract 1.1). Pro fills
 * it with a package it downloaded through live's own WordPress update data,
 * or with a zip a person uploaded on live. Community never downloads code.
 *
 * The caller checks the person's capabilities and nonce. The store checks
 * everything about the package itself: the pair is same host, the plugin or
 * theme is installed on staging as a folder, every path is safe and sits in
 * one folder named after the slug, and the version is the expected one and
 * newer than staging's.
 *
 * Files are kept in protected storage as opaque blobs, so no executable name
 * ever exists under uploads. Unsealed and unused packages expire.
 */
interface IncomingPackages {

	public const KIND_PLUGIN = 'plugin';
	public const KIND_THEME  = 'theme';

	public const ORIGIN_UPDATE = 'update';
	public const ORIGIN_UPLOAD = 'upload';

	/**
	 * Start an incoming package, or return the one this operation already started.
	 *
	 * Reserves room for the package limits in protected storage.
	 *
	 * @param int    $pair_id          Live pair ID of a same host staging site.
	 * @param string $kind             KIND_PLUGIN or KIND_THEME.
	 * @param string $slug             Folder name of the plugin or theme.
	 * @param string $expected_version Version the package must declare.
	 * @param string $origin           ORIGIN_UPDATE or ORIGIN_UPLOAD.
	 * @param string $operation_id     Immutable operation ID. A retry returns the same handle.
	 * @return string Handle.
	 * @throws \InvalidArgumentException When an argument is malformed.
	 * @throws \StageBridge\Files\IncomingRefused When the package cannot be accepted.
	 * @throws \StageBridge\Storage\StorageFull When there is no room for the limits.
	 */
	public function open( int $pair_id, string $kind, string $slug, string $expected_version, string $origin, string $operation_id ): string;

	/**
	 * Write files within one request.
	 *
	 * Claims the handle's lease for the owner, calls the writer with a writer
	 * and the request's work budget, and releases the lease again. The writer
	 * should stop when the budget is exhausted and continue in a later request.
	 *
	 * @param string                                     $handle Handle from open().
	 * @param string                                     $owner  Lease owner token of this request.
	 * @param callable(IncomingWriter, WorkBudget): void $writer Writes files with IncomingWriter::put().
	 * @return array{files: int, bytes: int} Totals held so far, complete files only.
	 * @throws \StageBridge\Files\IncomingRefused When the handle is unknown, busy or sealed, or a put is refused.
	 * @throws \StageBridge\Files\UnsafePath When a path is unsafe.
	 */
	public function work( string $handle, string $owner, callable $writer ): array;

	/**
	 * Check the complete package and freeze it.
	 *
	 * A retry of a sealed package returns the same result.
	 *
	 * @param string $handle Handle from open().
	 * @return array{files: int, bytes: int, header_version: string, main_file: string}
	 * @throws \StageBridge\Files\IncomingRefused When the package is incomplete or fails a check.
	 */
	public function seal( string $handle ): array;

	/**
	 * Remove the package and all its files. Unknown handles are ignored.
	 *
	 * @param string $handle Handle from open().
	 */
	public function discard( string $handle ): void;
}
