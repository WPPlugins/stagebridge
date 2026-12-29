<?php
/**
 * Approved semantic fields.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Kernel\Resources\BaselineEntry;
use StageBridge\Kernel\Resources\SideState;

defined( 'ABSPATH' ) || exit;

/** Opt-in field masks; ordinary adapters retain their existing whole-payload path. */
final class FieldSelection {
	/**
	 * Key in the baseline field times holding the baseline's own time, used
	 * for fields the baseline has no hash for. Never a field name.
	 */
	public const SINCE = '@baseline';

	/**
	 * Comparison stand-in for a field whose baseline value is unknown. Never stored.
	 */
	private const UNKNOWN = 'stagebridge:unknown-baseline-value';

	/**
	 * Key beside the field times of a baseline that only says how far a failed job came with something new
	 * (Executor::keep_partial_create()), so the sites never agreed on it. What the other site holds was reviewed and not
	 * brought whole, so every field no job decided on since (a field time) counts there, whoever wrote it and whenever.
	 * Its value says which site has it whole. A job stores that by direction (Executor::HALF_MADE).
	 */
	public const HALF_MADE = '@half_made';

	/** The source has it whole. */
	public const WHOLE_ON_SOURCE = 1;

	/** The destination has it whole. */
	public const WHOLE_ON_DESTINATION = 2;

	/**
	 * Compare only authored states, retaining prior evidence for suppressed fields.
	 *
	 * Blocked fields (UnsupportedFields on either site, plus fields blocked for
	 * the whole pair) never travel: both sides compare as their baseline. One is
	 * reported only when a site that can read it changed it since the baseline
	 * and that difference was not already shown in the deployment that recorded
	 * the baseline; otherwise it does not turn an unchanged resource into a row.
	 *
	 * @param SelectedFields       $source Source adapter.
	 * @param SelectedFields       $destination Destination adapter.
	 * @param SideState            $from Source state.
	 * @param SideState|null       $to Destination state.
	 * @param BaselineEntry|null   $baseline Prior approved state.
	 * @param int                  $since Baseline time.
	 * @param array<string,int>    $times Approved times per field.
	 * @param array<string,string> $pair_blocked Fields blocked for the whole pair, with notes.
	 * @return array{source: SideState, destination: SideState|null, source_loader: callable(): array<string, string>, destination_loader: callable(): array<string, string>, fields: list<string>, blocked_fields: array<string,string>, blocked_observations: array<string,string>, source_fields: array<string,string>, destination_fields: array<string,string>, baseline_fields: array<string,string>, adopt_fields: array<string,string>}
	 */
	public static function compare( SelectedFields $source, SelectedFields $destination, SideState $from, ?SideState $to, ?BaselineEntry $baseline, int $since, array $times = array(), array $pair_blocked = array() ): array {
		$base               = null === $baseline || $baseline->is_tombstoned() ? array() : $baseline->fields();
		$source_fields      = $source->field_fingerprints( $from->local_key() );
		$destination_fields = null === $to ? array() : $destination->field_fingerprints( $to->local_key() );
		// A newly discovered resource has no approved history to filter against.
		// Identity assignment during discovery must not suppress its initial values.
		$whole  = (int) ( $times[ self::HALF_MADE ] ?? 0 );
		$ours   = ( null === $baseline || $baseline->is_tombstoned() ) ? $source_fields : self::authored( $source, $from->local_key(), $base, $since, $times, $source_fields );
		$theirs = null === $to ? array() : self::authored( $destination, $to->local_key(), $base, $since, $times, $destination_fields );
		if ( self::WHOLE_ON_SOURCE === $whole ) {
			$ours = self::undecided( $source_fields, $times ) + array_intersect_key( $ours, $times );
		} elseif ( self::WHOLE_ON_DESTINATION === $whole && null !== $to ) {
			$theirs = self::undecided( $destination_fields, $times ) + array_intersect_key( $theirs, $times );
		}

		if ( $source instanceof Contracts\ReconcilesRelationships && null !== $to ) {
			// A relationship whose source target was deleted flows as a source change.
			foreach ( $source->deleted_relationship_fields( $destination->export( $to->local_key() ) ) as $field ) {
				if ( isset( $source_fields[ $field ] ) ) {
					$ours[ $field ] = $source_fields[ $field ];
				}
			}
		}

		$source_blocked      = self::unsupported( $source, $from->local_key() );
		$destination_blocked = null === $to ? array() : self::unsupported( $destination, $to->local_key() );
		$blocked             = $pair_blocked + $source_blocked + $destination_blocked;

		// Fields the baseline has no hash for (an adapter learned them later, or an older baseline).
		$adopt = array();
		if ( null !== $baseline && ! $baseline->is_tombstoned() && null !== $to ) {
			$missing = array_diff( array_unique( array_merge( array_keys( $source_fields ), array_keys( $destination_fields ) ) ), array_keys( $base ), array_keys( $blocked ) );
			$time    = (int) ( $times[ self::SINCE ] ?? $since );
			$authors = array();
			foreach ( $missing as $field ) {
				$field = (string) $field;
				$value = array( $source_fields[ $field ] ?? null, $destination_fields[ $field ] ?? null );
				unset( $ours[ $field ], $theirs[ $field ] );
				if ( $value[0] === $value[1] ) {
					// Equal on both sites: no change; the baseline learns it when it is next written.
					$base[ $field ]   = (string) $value[0];
					$ours[ $field ]   = (string) $value[0];
					$theirs[ $field ] = (string) $value[0];
					$adopt[ $field ]  = (string) $value[0];
					continue;
				}
				if ( array() === $authors ) {
					$authors = array(
						$source->authored_fields( $from->local_key(), $time ),
						$destination->authored_fields( $to->local_key(), $time ),
					);
				}
				$by_source      = ( self::WHOLE_ON_SOURCE === $whole && ! isset( $times[ $field ] ) ) || in_array( $field, $authors[0], true );
				$by_destination = ( self::WHOLE_ON_DESTINATION === $whole && ! isset( $times[ $field ] ) ) || in_array( $field, $authors[1], true );
				if ( $by_source !== $by_destination ) {
					// Only one site has a person's change since the baseline: the other side stays as it was.
					$kept = $by_source ? $value[1] : $value[0];
					if ( null !== $kept ) {
						$base[ $field ] = $kept;
					}
				} elseif ( ! $by_source ) {
					// Neither site has a person's change: not a change (internal changes rule). Each
					// site keeps its value and nothing is adopted, so a later person edit is judged correctly.
					continue;
				} else {
					// Both sites have a person's change: a conflict on this field.
					$base[ $field ] = self::UNKNOWN;
				}
				if ( null !== $value[0] ) {
					$ours[ $field ] = $value[0];
				}
				if ( null !== $value[1] ) {
					$theirs[ $field ] = $value[1];
				}
			}
			ksort( $base, SORT_STRING );
		}
		$previous     = null === $baseline ? array() : $baseline->blocked_observations();
		$reported     = array();
		$observations = array();
		foreach ( $blocked as $field => $note ) {
			// The same pair of values in either direction is the same observation.
			$pair = array( $source_fields[ $field ] ?? '', $destination_fields[ $field ] ?? '' );
			sort( $pair, SORT_STRING );
			$observations[ $field ] = Fingerprint::of( $pair );
			// Only a change made where the field can be read is reported; never one on the unreadable side.
			$readable_change = ( ! isset( $source_blocked[ $field ] ) && ( $ours[ $field ] ?? null ) !== ( $base[ $field ] ?? null ) )
				|| ( null !== $to && ! isset( $destination_blocked[ $field ] ) && ( $theirs[ $field ] ?? null ) !== ( $base[ $field ] ?? null ) );
			if ( $readable_change && ( $previous[ $field ] ?? null ) !== $observations[ $field ] ) {
				$reported[ $field ] = $note;
			}
			unset( $ours[ $field ], $theirs[ $field ] );
			if ( isset( $base[ $field ] ) ) {
				$ours[ $field ] = $base[ $field ];
				if ( null !== $to ) {
					$theirs[ $field ] = $base[ $field ];
				}
			}
		}
		// Blocked fields were put back at the end; key order must not make equal states differ.
		ksort( $ours, SORT_STRING );
		ksort( $theirs, SORT_STRING );

		$changed = array();
		foreach ( array_unique( array_merge( array_keys( $base ), array_keys( $ours ) ) ) as $field ) {
			if ( ( $ours[ $field ] ?? null ) !== ( $base[ $field ] ?? null ) ) {
				$changed[] = $field;
			}
		}
		sort( $changed, SORT_STRING );
		$hash = static function ( array $fields ) use ( $base, $baseline ): string {
			ksort( $base, SORT_STRING );
			return null !== $baseline && $fields === $base ? $baseline->fingerprint() : Fingerprint::of( $fields );
		};
		return array(
			'source'               => new SideState( $from->local_key(), $hash( $ours ) ),
			'destination'          => null === $to ? null : new SideState( $to->local_key(), $hash( $theirs ) ),
			'source_loader'        => static function () use ( $ours ): array {
				return $ours;
			},
			'destination_loader'   => static function () use ( $theirs ): array {
				return $theirs;
			},
			'fields'               => array_values( array_diff( $changed, array_keys( $blocked ) ) ),
			'blocked_fields'       => $reported,
			'blocked_observations' => $observations,
			'source_fields'        => $source_fields,
			'destination_fields'   => $destination_fields,
			'baseline_fields'      => $base,
			'adopt_fields'         => $adopt,
		);
	}

	/**
	 * Fields of something half made that no job decided on since.
	 *
	 * @param array<string,string> $fields Field hashes of the site that has it whole.
	 * @param array<string,int>    $times  Approved times per field.
	 * @return array<string,string>
	 */
	public static function undecided( array $fields, array $times ): array {
		return array_diff_key( $fields, $times );
	}

	/**
	 * Fields one site cannot take part in, with notes.
	 *
	 * @param SelectedFields $adapter Adapter.
	 * @param string         $key     Local key.
	 * @return array<string,string>
	 */
	public static function unsupported( SelectedFields $adapter, string $key ): array {
		if ( ! $adapter instanceof Contracts\UnsupportedFields ) {
			return array();
		}
		$notes = array();
		foreach ( $adapter->unsupported_fields( $key ) as $field => $note ) {
			$notes[ (string) $field ] = (string) $note;
		}
		return $notes;
	}

	/**
	 * Approved authored evidence, excluding current background values.
	 *
	 * @param SelectedFields            $adapter Adapter.
	 * @param string                    $key Local key.
	 * @param array<string,string>      $base Baseline hashes.
	 * @param int                       $since Baseline time.
	 * @param array<string,int>         $times Field times.
	 * @param array<string,string>|null $current Already loaded hashes.
	 * @return array<string,string>
	 */
	public static function authored( SelectedFields $adapter, string $key, array $base, int $since, array $times = array(), ?array $current = null ): array {
		$current  = $current ?? $adapter->field_fingerprints( $key );
		$authored = array();
		foreach ( array_unique( array_merge( array_keys( $base ), array_keys( $current ) ) ) as $field ) {
			$time = $times[ $field ] ?? $since;
			if ( ! isset( $authored[ $time ] ) ) {
				$authored[ $time ] = $adapter->authored_fields( $key, $time );
			}
			if ( ! in_array( $field, $authored[ $time ], true ) ) {
				continue;
			}
			unset( $base[ $field ] );
			if ( isset( $current[ $field ] ) ) {
				$base[ $field ] = $current[ $field ];
			}
		}
		ksort( $base, SORT_STRING );
		return $base;
	}

	/**
	 * Values in a mask; absence stays absent and explicit null stays present.
	 *
	 * @param array<string,mixed> $payload Payload.
	 * @param string[]            $fields Mask.
	 * @return array<string,mixed>
	 */
	public static function values( array $payload, array $fields ): array {
		return array_intersect_key( $payload, array_fill_keys( $fields, true ) );
	}
}
