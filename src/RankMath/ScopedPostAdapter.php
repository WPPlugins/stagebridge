<?php
/**
 * Scoped Rank Math SEO reads with writes in the staging site's own WordPress.
 *
 * @package StageBridge
 */

namespace StageBridge\RankMath;

use StageBridge\Kernel\Contracts\CreationData;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\RepairsDerivedData;
use StageBridge\Kernel\Contracts\RestoresSelectedFields;
use StageBridge\Kernel\Contracts\ReviewLabels;
use StageBridge\Kernel\Contracts\UnsupportedFields;
use StageBridge\Staging\RuntimeSelectedAdapter;
use StageBridge\Staging\StagingScope;
use StageBridge\WordPress\AdapterRuntimeClient;
use StageBridge\WordPress\RewritesPending;

defined( 'ABSPATH' ) || exit;

/**
 * Reads run in the staging scope; apply, verify, regenerate, restore, remove and
 * pending completion go through the shared adapter runtime (RuntimeSelectedAdapter).
 */
final class ScopedPostAdapter extends RuntimeSelectedAdapter implements RestoresSelectedFields, OverlayAdapter, UnsupportedFields, CreationData, RepairsDerivedData, ReviewLabels, RewritesPending {

	/** Pages queued for completion while the staging scope is open, with their titles.
	 *
	 * @var array<string,string>
	 */
	private $waiting = array();
	/** Scope run the queue belongs to.
	 *
	 * @var int
	 */
	private $session = 0;
	/** Results of completions run outside the scope.
	 *
	 * @var array<string,bool|null>
	 */
	private $completed = array();
	/** Typed SEO reader.
	 *
	 * @var PostAdapter
	 */
	private $seo;

	/** Constructor.
	 *
	 * @param PostAdapter          $inner Read adapter.
	 * @param StagingScope         $scope Database read scope.
	 * @param AdapterRuntimeClient $runtime Staging runtime bound to this type.
	 */
	public function __construct( PostAdapter $inner, StagingScope $scope, AdapterRuntimeClient $runtime ) {
		parent::__construct( $inner, $scope, $runtime );
		$this->seo = $inner;
		// A term or attachment arriving on staging completes waiting Rank Math fields through staging's own
		// runtime, only where Rank Math is active on staging, read in the scope when a term or attachment arrives.
		$inner->register_pending_handler(
			$this,
			function (): bool {
				return $this->rankmath_active();
			}
		);
	}

	/** Whether Rank Math is active on staging, from staging's own options. */
	private function rankmath_active(): bool {
		return $this->scope->run(
			function (): bool {
				return $this->seo->source_active();
			}
		);
	}

	/** Check dormant data in the staging posts table. */
	public function has_creation_data(): bool {
		return $this->scope->run(
			function (): bool {
				return $this->seo->has_creation_data();
			}
		);
	}

	/** Destination selected writes repair the owner's caches. */
	public function repairs_derived_data(): bool {
		return $this->seo->repairs_derived_data();
	}

	/** A complete write (undo, creation) uses every field, so absent inputs are removed,
	 * except fields this site cannot take part in, which are kept as they are.
	 *
	 * @param string              $uuid UUID.
	 * @param string|null         $local_key Key.
	 * @param array<string,mixed> $payload Values.
	 * @param string              $operation_id Operation.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		$keep = null === $local_key ? array() : $this->scope->run(
			function () use ( $local_key ): array {
				return $this->seo->unreadable_fields( $local_key );
			}
		);
		return $this->apply_fields( $uuid, $local_key, $payload, array_values( array_diff( array_keys( Manifest::FIELDS ), array_keys( $keep ) ) ), $operation_id );
	}

	/** Finish waiting fields through the staging runtime (method pending).
	 *
	 * Inside a staging scope the runtime calls wait until the outermost scope has
	 * restored the coordinator, as Yoast's and WooCommerce's do; every page queued
	 * meanwhile is tried. When staging refuses or times out for any of them, one note
	 * naming each such page is thrown when that scope exits: the arriving term or
	 * attachment item fails, and those Rank Math fields stay pending with their review warning.
	 *
	 * @param string $local_key Owner key.
	 */
	public function rewrite_pending( string $local_key ): bool {
		if ( ! $this->rankmath_active() ) {
			return false;
		}
		// Read now, in the staging scope, for the note should staging refuse.
		$title   = $this->scope->run(
			static function () use ( $local_key ): string {
				return get_the_title( (int) $local_key );
			}
		);
		$session = $this->scope->session();
		if ( $session !== $this->session ) {
			// A queue left by an earlier run (one whose own work failed, so its deferred pass was
			// dropped) never leaks into this one.
			$this->session = $session;
			$this->waiting = array();
		}
		$this->waiting[ $local_key ]   = $title;
		$this->completed[ $local_key ] = null;
		// Registered on every call: one pass for every page queued while the scope is open runs
		// first, later ones find the queue empty. Every page is tried and one note names all that failed.
		$this->scope->after(
			function () use ( $session ): void {
				$this->finish_waiting( $session );
			}
		);
		return $this->completed[ $local_key ] ?? true;
	}

	/**
	 * Finish every queued page through staging's runtime, then fail once naming each page that failed.
	 *
	 * @param int $session Scope run the pages were queued in.
	 * @throws UnfinishedFields When staging refused or failed for any page.
	 */
	private function finish_waiting( int $session ): void {
		if ( $session !== $this->session || array() === $this->waiting ) {
			return;
		}
		$queue         = $this->waiting;
		$this->waiting = array();
		$failures      = array();
		foreach ( $queue as $key => $title ) {
			try {
				$this->completed[ $key ] = parent::rewrite_pending( (string) $key );
			} catch ( \RuntimeException $error ) {
				$failures[] = PostAdapter::unfinished( array( $title ), $error );
			}
		}
		if ( array() !== $failures ) {
			throw UnfinishedFields::combine( $failures ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text note, escaped where shown.
		}
	}
}
