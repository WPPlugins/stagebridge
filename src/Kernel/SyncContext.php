<?php
/**
 * Everything one sync needs.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\BaselineStore;

defined( 'ABSPATH' ) || exit;

/**
 * Pair, source, destination and shared baseline for one direction.
 *
 * Push and pull use the same kernel with the sites swapped.
 */
final class SyncContext {

	/**
	 * Pair ID.
	 *
	 * @var int
	 */
	private $pair_id;

	/**
	 * Site changes are read from.
	 *
	 * @var Site
	 */
	private $source;

	/**
	 * Site changes are written to.
	 *
	 * @var Site
	 */
	private $destination;

	/**
	 * Latest baseline of the pair.
	 *
	 * @var BaselineStore
	 */
	private $baseline;

	/**
	 * Types this sync is limited to, null for every shared type.
	 *
	 * @var list<string>|null
	 */
	private $only = null;

	/**
	 * Whether the sync commits baselines.
	 *
	 * @var bool
	 */
	private $advance_baseline = true;

	/**
	 * Whether package folders are replaced as a whole.
	 *
	 * @var bool
	 */
	private $replace_folders = false;

	/** Unrecorded module types for this pair.
	 *
	 * @var list<string>
	 */
	private $unrecorded = array();

	/** Require creation-time identities for these module types.
	 *
	 * @param string[] $types Unrecorded types.
	 */
	public function with_unrecorded_types( array $types ): self {
		$context             = clone $this;
		$context->unrecorded = $types;
		return $context;
	}

	/**
	 * A full restore of either site set the pair's baselines aside (Daniel, 2026-11-17).
	 *
	 * Baselines committed by jobs up to and including `boundary` (live job IDs) are older than
	 * the restore: they are no common ancestor any more. Since 2026-11-30 `parts` holds that
	 * boundary per restored part, and only baselines of those parts are set aside (Daniel).
	 * Without `parts` every part counts.
	 *
	 * @var array{boundary: int, site: string, at: int, label: string, parts?: array<string, int>, restores?: list<array{site: string, at: int, label: string, parts: list<string>}>}|null
	 */
	private $restored = null;

	/**
	 * The same context with the restore that set the pair's older baselines aside.
	 *
	 * @param array{boundary: int, site: string, at: int, label: string, parts?: array<string, int>, restores?: list<array{site: string, at: int, label: string, parts: list<string>}>}|null $restored Restore, or null.
	 */
	public function with_restore( ?array $restored ): self {
		$context           = clone $this;
		$context->restored = $restored;
		return $context;
	}

	/**
	 * The restore that set older baselines aside, or null.
	 *
	 * @return array{boundary: int, site: string, at: int, label: string, parts?: array<string, int>, restores?: list<array{site: string, at: int, label: string, parts: list<string>}>}|null
	 */
	public function restored(): ?array {
		return $this->restored;
	}

	/**
	 * The last full restore each site recorded (RestoreMarker), read once while planning.
	 *
	 * @var array{live: array<string,mixed>|null, staging: array<string,mixed>|null}|null
	 */
	private $restore_marks = null;

	/**
	 * The same context with both sites' restore markers.
	 *
	 * @param array{live: array<string,mixed>|null, staging: array<string,mixed>|null}|null $marks Markers, or null.
	 */
	public function with_restore_marks( ?array $marks ): self {
		$context                = clone $this;
		$context->restore_marks = $marks;
		return $context;
	}

	/**
	 * The last full restore a site recorded, or null. Only a planning context holds it.
	 *
	 * @param string $site Live or staging.
	 * @return array<string,mixed>|null
	 */
	public function restore_mark( string $site ): ?array {
		return null === $this->restore_marks ? null : ( $this->restore_marks[ $site ] ?? null );
	}

	/**
	 * Whether a baseline is older than a full restore of either site that restored its part, so it is no common ancestor.
	 *
	 * Only the restored parts count (Daniel, 2026-11-30): files by their folder, every database
	 * backed type by the database, and plugin and theme activation by the plugins and themes parts.
	 *
	 * @param Resources\BaselineEntry $entry Baseline entry.
	 * @param string|null             $path  A file's portable path or bucket name, null when not known or not a file.
	 */
	public function set_aside( Resources\BaselineEntry $entry, ?string $path = null ): bool {
		if ( null === $this->restored ) {
			return false;
		}
		$boundaries = $this->restored['parts'] ?? array_fill_keys( \StageBridge\Recovery\RestorePoints::PARTS, $this->restored['boundary'] );
		return $entry->job_id() <= \StageBridge\Recovery\RestoredParts::boundary( $boundaries, \StageBridge\Recovery\RestoredParts::of( $entry->type(), $path ) );
	}

	/** Whether this pair predates the adapter type.
	 *
	 * @param string $type Resource type.
	 */
	public function predates_type( string $type ): bool {
		return in_array( $type, $this->unrecorded, true );
	}

	/**
	 * Constructor.
	 *
	 * @param int           $pair_id     Pair ID.
	 * @param Site          $source      Source site.
	 * @param Site          $destination Destination site.
	 * @param BaselineStore $baseline    Pair baseline.
	 */
	public function __construct( int $pair_id, Site $source, Site $destination, BaselineStore $baseline ) {
		$this->pair_id     = $pair_id;
		$this->source      = $source;
		$this->destination = $destination;
		$this->baseline    = $baseline;
	}

	/**
	 * Pair ID.
	 */
	public function pair_id(): int {
		return $this->pair_id;
	}

	/**
	 * Source site.
	 */
	public function source(): Site {
		return $this->source;
	}

	/**
	 * Destination site.
	 */
	public function destination(): Site {
		return $this->destination;
	}

	/**
	 * Pair baseline. A context without baseline advance reads and keeps nothing.
	 */
	public function baseline(): BaselineStore {
		return $this->advance_baseline ? $this->baseline : new NoBaseline();
	}

	/**
	 * Whether this sync moves the pair's baseline. Only a package install on staging does not.
	 */
	public function advances_baseline(): bool {
		return $this->advance_baseline;
	}

	/**
	 * The same context with advance_baseline off: the job reads no baseline and commits none, so the
	 * destination counts as changed afterwards and the next ordinary sync carries what this one wrote.
	 */
	public function without_baseline(): self {
		$context                   = clone $this;
		$context->advance_baseline = false;
		return $context;
	}

	/**
	 * Whether a package's folder is replaced as a whole (package_install only): what the source folder
	 * lacks is removed from the destination, and edits in the destination folder are not conflicts.
	 */
	public function replaces_folders(): bool {
		return $this->replace_folders;
	}

	/**
	 * The same context replacing package folders as a whole.
	 */
	public function replacing_folders(): self {
		$context                  = clone $this;
		$context->replace_folders = true;
		return $context;
	}

	/**
	 * The same context limited to some resource types, for a sync with a chosen scope.
	 *
	 * Unknown types are ignored. Limits combine, so a limited context can only narrow further.
	 *
	 * @param string[] $types Resource types.
	 */
	public function only( array $types ): self {
		$limited       = clone $this;
		$limited->only = array_values( array_intersect( $this->shared_types(), $types ) );
		return $limited;
	}

	/**
	 * Types both sites can handle, in the source's dependency order, within any limit.
	 *
	 * @return list<string>
	 */
	public function shared_types(): array {
		$types = array_values( array_intersect( $this->source->adapters()->types(), $this->destination->adapters()->types() ) );
		return null === $this->only ? $types : array_values( array_intersect( $types, $this->only ) );
	}
}
