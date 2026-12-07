<?php
/**
 * One resource in the shared baseline.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Resources;

defined( 'ABSPATH' ) || exit;

/**
 * The state both sites agreed on after the last successful sync of a resource,
 * or a tombstone recording that it was deleted.
 */
final class BaselineEntry {

	public const STATE_ACTIVE     = 'active';
	public const STATE_TOMBSTONED = 'tombstoned';

	/**
	 * Resource UUID.
	 *
	 * @var string
	 */
	private $uuid;

	/**
	 * Resource type.
	 *
	 * @var string
	 */
	private $type;

	/**
	 * Fingerprint at the last sync. Tombstones keep the last known fingerprint.
	 *
	 * @var string
	 */
	private $fingerprint;

	/**
	 * Field fingerprints at the last sync, empty for whole resource strategies.
	 *
	 * @var array<string, string>
	 */
	private $fields;

	/**
	 * Active or tombstoned.
	 *
	 * @var string
	 */
	private $state;

	/**
	 * Job that committed this entry.
	 *
	 * @var int
	 */
	private $job_id;

	/**
	 * Constructor.
	 *
	 * @param string                $uuid        Resource UUID.
	 * @param string                $type        Resource type.
	 * @param string                $fingerprint Resource fingerprint.
	 * @param array<string, string> $fields      Field fingerprints.
	 * @param string                $state       One of the STATE_* constants.
	 * @param int                   $job_id      Committing job.
	 * @throws \InvalidArgumentException When the state is unknown.
	 */
	public function __construct( string $uuid, string $type, string $fingerprint, array $fields, string $state, int $job_id ) {
		if ( self::STATE_ACTIVE !== $state && self::STATE_TOMBSTONED !== $state ) {
			throw new \InvalidArgumentException( 'Unknown baseline state.' );
		}
		$this->uuid        = $uuid;
		$this->type        = $type;
		$this->fingerprint = $fingerprint;
		$this->fields      = $fields;
		$this->state       = $state;
		$this->job_id      = $job_id;
	}

	/**
	 * An active entry.
	 *
	 * @param string                $uuid        Resource UUID.
	 * @param string                $type        Resource type.
	 * @param string                $fingerprint Resource fingerprint.
	 * @param array<string, string> $fields      Field fingerprints.
	 * @param int                   $job_id      Committing job.
	 */
	public static function active( string $uuid, string $type, string $fingerprint, array $fields, int $job_id ): self {
		return new self( $uuid, $type, $fingerprint, $fields, self::STATE_ACTIVE, $job_id );
	}

	/**
	 * A tombstone.
	 *
	 * @param string $uuid        Resource UUID.
	 * @param string $type        Resource type.
	 * @param string $fingerprint Last known fingerprint.
	 * @param int    $job_id      Deleting job.
	 */
	public static function tombstone( string $uuid, string $type, string $fingerprint, int $job_id ): self {
		return new self( $uuid, $type, $fingerprint, array(), self::STATE_TOMBSTONED, $job_id );
	}

	/**
	 * Resource UUID.
	 */
	public function uuid(): string {
		return $this->uuid;
	}

	/**
	 * Resource type.
	 */
	public function type(): string {
		return $this->type;
	}

	/**
	 * Fingerprint at the last sync.
	 */
	public function fingerprint(): string {
		return $this->fingerprint;
	}

	/**
	 * Prefix of stored observations of fields that could not travel
	 * (UnsupportedFields). They are kept beside the field fingerprints but
	 * never count as approved values.
	 */
	public const BLOCKED_PREFIX = '__stagebridge_blocked:';

	/**
	 * Prefix of a field value one site holds in place of the baseline's own, followed by the site's
	 * name, a colon and the field. StageBridge wrote that value there itself (a bring back linked
	 * without a group member the site keeps elsewhere, GroupFollowers::LINKS_WITHOUT), so on that
	 * site it reads as the baseline's value: no change in either direction until a person changes it.
	 * The value is the field's fingerprint there, empty when the site holds no such field.
	 */
	public const HELD_PREFIX = '__stagebridge_held:';

	/**
	 * Stored key of a field value a site holds in place of the baseline's.
	 *
	 * @param string $site  Site name.
	 * @param string $field Field.
	 */
	public static function held_key( string $site, string $field ): string {
		return self::HELD_PREFIX . $site . ':' . $field;
	}

	/**
	 * Field fingerprints at the last sync.
	 *
	 * @return array<string, string>
	 */
	public function fields(): array {
		return array_filter(
			$this->fields,
			static function ( $key ): bool {
				return 0 !== strpos( (string) $key, self::BLOCKED_PREFIX ) && 0 !== strpos( (string) $key, self::HELD_PREFIX );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Field values sites hold in place of the baseline's (HELD_PREFIX): site name to field to fingerprint.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function held(): array {
		$held = array();
		foreach ( $this->fields as $key => $hash ) {
			if ( 0 !== strpos( (string) $key, self::HELD_PREFIX ) ) {
				continue;
			}
			$parts = explode( ':', substr( (string) $key, strlen( self::HELD_PREFIX ) ), 2 );
			if ( 2 === count( $parts ) && '' !== $parts[0] && '' !== $parts[1] ) {
				$held[ $parts[0] ][ $parts[1] ] = (string) $hash;
			}
		}
		return $held;
	}

	/**
	 * Everything stored, including blocked field observations.
	 *
	 * @return array<string, string>
	 */
	public function stored_fields(): array {
		return $this->fields;
	}

	/**
	 * Blocked fields already shown when this entry was committed: a
	 * fingerprint of both sides' values per field.
	 *
	 * @return array<string, string>
	 */
	public function blocked_observations(): array {
		$observed = array();
		foreach ( $this->fields as $key => $hash ) {
			if ( 0 === strpos( (string) $key, self::BLOCKED_PREFIX ) ) {
				$observed[ substr( (string) $key, strlen( self::BLOCKED_PREFIX ) ) ] = $hash;
			}
		}
		return $observed;
	}

	/**
	 * Active or tombstoned.
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * Whether this entry records a deletion.
	 */
	public function is_tombstoned(): bool {
		return self::STATE_TOMBSTONED === $this->state;
	}

	/**
	 * Job that committed this entry.
	 */
	public function job_id(): int {
		return $this->job_id;
	}
}
