<?php
/**
 * Page checks of the staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\ChecksLinkedFiles;

defined( 'ABSPATH' ) || exit;

/**
 * Looks pages up in staging's database inside the staging scope, and makes
 * the HTTP requests outside it, so plugin code reacting to requests in
 * live's request never writes to staging.
 */
final class ScopedLinkedFiles implements ChecksLinkedFiles {

	/**
	 * Checks of the staging site.
	 *
	 * @var ChecksLinkedFiles
	 */
	private $inner;

	/**
	 * Staging scope.
	 *
	 * @var StagingScope
	 */
	private $scope;

	/**
	 * Constructor.
	 *
	 * @param ChecksLinkedFiles $inner Checks.
	 * @param StagingScope      $scope Staging scope.
	 */
	public function __construct( ChecksLinkedFiles $inner, StagingScope $scope ) {
		$this->inner = $inner;
		$this->scope = $scope;
	}

	/**
	 * Resource types.
	 *
	 * @return list<string>
	 */
	public function types(): array {
		return $this->inner->types();
	}

	/**
	 * A staging page.
	 *
	 * @param string $key Local key on staging.
	 * @return array{url: string, title: string, post: int}
	 */
	public function page( string $key ): array {
		$inner = $this->inner;
		return $this->scope->run(
			static function () use ( $inner, $key ): array {
				return $inner->page( $key );
			}
		);
	}

	/**
	 * Recent staging pages.
	 *
	 * @param int $limit Most pages.
	 * @return list<string>
	 */
	public function recent( int $limit ): array {
		$inner = $this->inner;
		return $this->scope->run(
			static function () use ( $inner, $limit ): array {
				return $inner->recent( $limit );
			}
		);
	}

	/**
	 * Open a few staging pages at the same time.
	 *
	 * @param string[] $urls     Page URLs.
	 * @param float    $deadline When every request must have ended.
	 */
	public function open( array $urls, float $deadline ): bool {
		return $this->inner->open( $urls, $deadline );
	}

	/**
	 * Check a staging page over HTTP.
	 *
	 * @param string              $url   Page URL.
	 * @param int                 $limit Most file requests.
	 * @param array<string, true> $seen  Present keys.
	 * @param float               $deadline When every request must have ended.
	 * @return array{status: string, missing: list<array{folder: string, kind: string}>, present: list<string>, requested: int, reason: string, partial: bool}
	 */
	public function check( string $url, int $limit, array $seen, float $deadline ): array {
		return $this->inner->check( $url, $limit, $seen, $deadline );
	}

	/**
	 * Translated note.
	 *
	 * @param string $title  Page title.
	 * @param string $folder Folder.
	 * @param string $kind   Kind.
	 */
	public function missing_note( string $title, string $folder, string $kind ): string {
		return $this->inner->missing_note( $title, $folder, $kind );
	}

	/**
	 * Translated note.
	 *
	 * @param string $reason Reason.
	 */
	public function skipped_note( string $reason ): string {
		return $this->inner->skipped_note( $reason );
	}
}
