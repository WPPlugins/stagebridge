<?php
/**
 * Three way comparison.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Compare;

use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Resources\BaselineEntry;
use StageBridge\Kernel\Resources\SideState;

defined( 'ABSPATH' ) || exit;

/**
 * Decides what happens to one resource from its baseline, source and destination state.
 *
 * Pure: no storage, no side effects. Field fingerprints are loaded through
 * callbacks only when both sites changed a field merged resource.
 */
final class ThreeWayComparator {

	/**
	 * Compare one resource.
	 *
	 * @param string                                   $strategy           Adapter merge strategy.
	 * @param BaselineEntry|null                       $baseline           Baseline entry, null when never synced.
	 * @param SideState|null                           $source             Source state, null when absent.
	 * @param SideState|null                           $destination        Destination state, null when absent.
	 * @param (callable(): array<string, string>)|null $source_fields      Loads source field fingerprints.
	 * @param (callable(): array<string, string>)|null $destination_fields Loads destination field fingerprints.
	 */
	public function compare( string $strategy, ?BaselineEntry $baseline, ?SideState $source, ?SideState $destination, ?callable $source_fields = null, ?callable $destination_fields = null ): Decision {
		if ( null === $baseline || $baseline->is_tombstoned() ) {
			return $this->compare_without_baseline( null !== $baseline, $source, $destination );
		}

		$base = $baseline->fingerprint();

		if ( null === $source && null === $destination ) {
			return Decision::act( Action::TOMBSTONE, Reason::ALREADY_DELETED );
		}

		if ( null === $source ) {
			// Section 13.1 and 13.3: delete only an unchanged destination.
			return $destination->fingerprint() === $base
				? Decision::act( Action::DELETE, Reason::CONFIRMED_DELETION )
				: Decision::conflict( ConflictType::DELETE_VS_MODIFY );
		}

		if ( null === $destination ) {
			return $source->fingerprint() === $base
				? Decision::act( Action::SKIP, Reason::DESTINATION_DELETED )
				: Decision::conflict( ConflictType::MODIFY_VS_DELETE );
		}

		$source_changed      = $source->fingerprint() !== $base;
		$destination_changed = $destination->fingerprint() !== $base;

		if ( ! $source_changed ) {
			return $destination_changed
				? Decision::act( Action::SKIP, Reason::DESTINATION_MODIFIED )
				: Decision::act( Action::NONE, '' );
		}

		if ( ! $destination_changed ) {
			return Decision::act( Action::UPDATE, Reason::SOURCE_MODIFIED );
		}

		if ( $source->fingerprint() === $destination->fingerprint() ) {
			return Decision::act( Action::ADOPT, Reason::CONVERGED );
		}

		if ( ResourceAdapter::MERGE_FIELDS !== $strategy || array() === $baseline->fields() || null === $source_fields || null === $destination_fields ) {
			return Decision::conflict( ConflictType::BOTH_MODIFIED );
		}

		return $this->compare_fields( $baseline->fields(), $source_fields(), $destination_fields() );
	}

	/**
	 * Resources that were never synced, or whose baseline is a tombstone.
	 *
	 * @param bool           $tombstoned  The baseline is a tombstone.
	 * @param SideState|null $source      Source state.
	 * @param SideState|null $destination Destination state.
	 */
	private function compare_without_baseline( bool $tombstoned, ?SideState $source, ?SideState $destination ): Decision {
		if ( null === $source ) {
			// Section 13.2 and 13.4: destination only, including a resurrection on the destination. Never deleted.
			return null === $destination
				? Decision::act( Action::NONE, '' )
				: Decision::act( Action::SKIP, Reason::DESTINATION_ONLY );
		}

		if ( null === $destination ) {
			return Decision::act( Action::CREATE, $tombstoned ? Reason::RESURRECTED : Reason::NEW_RESOURCE );
		}

		if ( $source->fingerprint() === $destination->fingerprint() ) {
			return Decision::act( Action::ADOPT, Reason::ADOPTED );
		}

		return Decision::conflict( $tombstoned ? ConflictType::RESURRECTION_COLLISION : ConflictType::UNKNOWN_CHANGED_ON_BOTH );
	}

	/**
	 * Field level comparison for resources changed on both sites.
	 *
	 * @param array<string, string> $base        Baseline field fingerprints.
	 * @param array<string, string> $source      Source field fingerprints.
	 * @param array<string, string> $destination Destination field fingerprints.
	 */
	private function compare_fields( array $base, array $source, array $destination ): Decision {
		$fields = array_unique( array_merge( array_keys( $base ), array_keys( $source ), array_keys( $destination ) ) );
		sort( $fields, SORT_STRING );

		$conflicting = array();
		$merge       = array();
		foreach ( $fields as $field ) {
			$was                 = $base[ $field ] ?? null;
			$source_value        = $source[ $field ] ?? null;
			$destination_value   = $destination[ $field ] ?? null;
			$source_changed      = $source_value !== $was;
			$destination_changed = $destination_value !== $was;

			if ( ! $source_changed || $source_value === $destination_value ) {
				continue;
			}

			if ( $destination_changed ) {
				$conflicting[] = (string) $field;
			} else {
				$merge[] = (string) $field;
			}
		}

		if ( array() !== $conflicting ) {
			return Decision::conflict( ConflictType::SAME_FIELD_CHANGED, $conflicting );
		}

		return Decision::merge( $merge );
	}
}
