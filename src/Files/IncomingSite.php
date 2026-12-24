<?php
/**
 * A read only view of a sealed incoming package.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Contracts\IncomingPackages;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\Kernel\Site;

defined( 'ABSPATH' ) || exit;

/**
 * The files of a sealed incoming package (IncomingPackageStore), seen as a site that holds
 * only wp-content/plugins/<slug>/... or wp-content/themes/<slug>/...
 *
 * It is the source of a package install: the file planner reads it through its adapter, and
 * the destination's file adapter copies the bytes from it, through read(). Nothing is ever
 * written to it. A path outside the one package folder is unknown here.
 */
final class IncomingSite implements FileSource {

	/**
	 * Store holding the package, null for a closed package.
	 *
	 * @var IncomingPackageStore|null
	 */
	private $store;

	/**
	 * Reads of file content so far.
	 *
	 * @var int
	 */
	private $reads = 0;

	/**
	 * Whole file sha256 by portable path.
	 *
	 * @var array<string, string>
	 */
	private $sums = array();

	/**
	 * Package handle.
	 *
	 * @var string
	 */
	private $handle;

	/**
	 * Portable path of the package folder.
	 *
	 * @var string
	 */
	private $package;

	/**
	 * Files by portable path: size and relative path in the store.
	 *
	 * @var array<string, array{size: int, relative: string}>
	 */
	private $files = array();

	/**
	 * Constructor.
	 *
	 * @param IncomingPackageStore|null $store   Store, or null for a package that is gone: it holds no files.
	 * @param string                    $handle  Handle of a sealed package.
	 * @param string                    $package Package folder, only for a closed package, for example "plugins/akismet".
	 * @throws IncomingRefused When the package is unknown, expired or not sealed.
	 */
	public function __construct( ?IncomingPackageStore $store, string $handle, string $package = '' ) {
		if ( null === $store ) {
			$this->store   = null;
			$this->handle  = $handle;
			$this->package = $package;
			return;
		}
		$manifest = $store->manifest( $handle );
		if ( true !== $manifest['sealed'] ) {
			throw new IncomingRefused( IncomingRefused::INCOMPLETE, ( function_exists( '__' ) ? __( 'The package is not complete yet.', 'stagebridge' ) : 'The package is not complete yet.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$this->store   = $store;
		$this->handle  = $handle;
		$this->package = ( IncomingPackages::KIND_THEME === $manifest['kind'] ? Location::THEMES : Location::PLUGINS ) . '/' . $manifest['slug'];
		foreach ( $manifest['files'] as $relative => $entry ) {
			if ( true === $entry['complete'] ) {
				$this->files[ $this->package . substr( (string) $relative, strlen( $manifest['slug'] ) ) ] = array(
					'size'     => $entry['size'],
					'relative' => (string) $relative,
				);
				$this->sums[ $this->package . substr( (string) $relative, strlen( $manifest['slug'] ) ) ]  = (string) $entry['sha256'];
			}
		}
		ksort( $this->files, SORT_STRING );
	}

	/**
	 * Portable path of the package folder, for example "plugins/akismet".
	 */
	public function package(): string {
		return $this->package;
	}

	/**
	 * Handle of the package.
	 */
	public function handle(): string {
		return $this->handle;
	}

	/**
	 * Every file of the package: portable path and size.
	 *
	 * @return array<string, int>
	 */
	public function files(): array {
		return array_map(
			static function ( array $file ): int {
				return $file['size'];
			},
			$this->files
		);
	}

	/**
	 * Whole file sha256 the sealed manifest holds, or an empty string.
	 *
	 * @param string $path Portable path.
	 */
	public function sha256( string $path ): string {
		return $this->sums[ $path ] ?? '';
	}

	/**
	 * How many times file content was read.
	 */
	public function reads(): int {
		return $this->reads;
	}

	/**
	 * Read part of a file of the package.
	 *
	 * @param string $path   Portable path.
	 * @param int    $offset Offset.
	 * @param int    $length Most bytes.
	 * @throws UnsafePath When the path is not a file of the package.
	 */
	public function read( string $path, int $offset, int $length ): string {
		if ( null === $this->store || ! isset( $this->files[ $path ] ) ) {
			throw new UnsafePath( 'The path is not part of the package.' );
		}
		++$this->reads;
		return $this->store->read( $this->handle, $this->files[ $path ]['relative'], $offset, $length );
	}

	/**
	 * A downloaded or uploaded package gives its files no rights of their own.
	 *
	 * @param string $path Portable path.
	 * @return array{int, int|null}|null
	 */
	public function rights( string $path ): ?array {
		return null;
	}

	/**
	 * Read only adapter of the package's files for the planner.
	 *
	 * @param TransferPolicy $policy     Transfer policy, the same as the destination's.
	 * @param WorkBudget     $budget     Work budget of the request.
	 * @param Exclusions     $exclusions Paths the destination never takes.
	 */
	public function adapter( TransferPolicy $policy, WorkBudget $budget, Exclusions $exclusions ): IncomingFileAdapter {
		return new IncomingFileAdapter( $this, $policy, $budget, $exclusions );
	}

	/**
	 * A kernel site that holds the package's files and nothing else.
	 *
	 * @param TransferPolicy $policy     Transfer policy.
	 * @param WorkBudget     $budget     Work budget of the request.
	 * @param Exclusions     $exclusions Paths the destination never takes.
	 */
	public function site( TransferPolicy $policy, WorkBudget $budget, Exclusions $exclusions ): Site {
		$registry = new AdapterRegistry();
		$registry->register( $this->adapter( $policy, $budget, $exclusions ) );
		return new Site( 'incoming', new IncomingIdentities(), $registry );
	}
}
