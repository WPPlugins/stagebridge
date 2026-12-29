<?php
/**
 * An authenticated checkpoint owner row.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\CheckpointPacks;

use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Uuid;
use StageBridge\Storage\Packs\Format;

defined( 'ABSPATH' ) || exit;

/**
 * The only expiry authority of its captures. Its descriptor names the site
 * whose protected storage holds every pack the checkpoint owns.
 */
final class CheckpointOwner {

	public const PURPOSE_UNDO     = 'undo';
	public const PURPOSE_RECOVERY = 'failure_recovery';

	public const STATUS_OPEN     = 'open';
	public const STATUS_SEALED   = 'sealed';
	public const STATUS_DELETING = 'deleting';

	/**
	 * Row ID.
	 *
	 * @var int
	 */
	public $id;

	/**
	 * Checkpoint UUID, derived from the owning job's operation ID.
	 *
	 * @var string
	 */
	public $uuid;

	/**
	 * Owning job.
	 *
	 * @var int
	 */
	public $job_id;

	/**
	 * Owning job operation ID.
	 *
	 * @var string
	 */
	public $operation_id;

	/**
	 * Pair.
	 *
	 * @var int
	 */
	public $pair_id;

	/**
	 * Undo or failure_recovery.
	 *
	 * @var string
	 */
	public $purpose;

	/**
	 * Direction of the owning job.
	 *
	 * @var string
	 */
	public $direction;

	/**
	 * Destination: pair, role (live or staging) and site storage identity.
	 *
	 * @var array{pair: int, role: string, site: string}
	 */
	public $destination;

	/**
	 * Opening time.
	 *
	 * @var int
	 */
	public $created_at;

	/**
	 * Stored expiry.
	 *
	 * @var int
	 */
	public $expires_at;

	/**
	 * Open, sealed or deleting.
	 *
	 * @var string
	 */
	public $status;

	/**
	 * Decode and validate a format 2 row. Anything else is unavailable.
	 *
	 * @param array<string, mixed> $row Snapshots row.
	 * @throws \RuntimeException When the row is not a valid format 2 owner.
	 */
	public static function from_row( array $row ): self {
		$manifest = json_decode( (string) ( $row['manifest'] ?? '' ), true );
		Format::check( is_array( $manifest ) && 2 === ( $manifest['format'] ?? null ) && 'checkpoint' === ( $row['snapshot_type'] ?? null ) );
		$destination = self::destination( $manifest['destination'] ?? null );
		$owner       = new self();
		$owner->id   = (int) $row['id'];
		$owner->uuid = (string) $row['snapshot_uuid'];
		Format::check( $owner->id > 0 && Uuid::is_valid( $owner->uuid ) && ( $manifest['uuid'] ?? null ) === $owner->uuid );
		$owner->job_id       = (int) $row['job_id'];
		$owner->pair_id      = (int) $row['pair_id'];
		$owner->operation_id = (string) ( $manifest['operation_id'] ?? '' );
		$owner->purpose      = (string) ( $manifest['purpose'] ?? '' );
		$owner->direction    = (string) ( $manifest['direction'] ?? '' );
		$owner->destination  = $destination;
		$owner->created_at   = (int) UtcDatetime::parse( (string) $row['created_at'] );
		$owner->expires_at   = null === $row['expires_at'] ? 0 : (int) UtcDatetime::parse( (string) $row['expires_at'] );
		$owner->status       = (string) $row['status'];
		Format::check(
			Uuid::is_valid( $owner->operation_id )
			&& in_array( $owner->purpose, array( self::PURPOSE_UNDO, self::PURPOSE_RECOVERY ), true )
			&& ( $manifest['job_id'] ?? null ) === $owner->job_id
			&& ( $manifest['pair_id'] ?? null ) === $owner->pair_id
			&& ( $manifest['created_at'] ?? null ) === $owner->created_at
			&& $owner->expires_at > $owner->created_at
			&& $owner->expires_at <= (int) ( $manifest['expires_ceiling'] ?? 0 )
			&& in_array( $owner->status, array( self::STATUS_OPEN, self::STATUS_SEALED, self::STATUS_DELETING ), true )
		);
		return $owner;
	}

	/**
	 * Validate a destination descriptor.
	 *
	 * @param mixed $value Descriptor.
	 * @return array{pair: int, role: string, site: string}
	 * @throws \RuntimeException When it is not one.
	 */
	public static function destination( $value ): array {
		Format::check( is_array( $value ) && is_int( $value['pair'] ?? null ) && in_array( $value['role'] ?? null, array( 'live', 'staging' ), true ) && is_string( $value['site'] ?? null ) );
		Format::hex( $value['site'] );
		return array(
			'pair' => $value['pair'],
			'role' => $value['role'],
			'site' => $value['site'],
		);
	}

	/**
	 * Whether another checkpoint keeps copies of the same site. Live is the same site after its folder
	 * moved; a staging site only at the same path (CheckpointReader::kept_in()).
	 *
	 * @param self $other Other checkpoint.
	 */
	public function same_destination( self $other ): bool {
		return $this->destination === $other->destination
			|| ( 'live' === $this->destination['role'] && 'live' === $other->destination['role'] && $this->destination['pair'] === $other->destination['pair'] );
	}

	/**
	 * Storage identity of the destination, the pack header site binding.
	 */
	public function site(): string {
		return $this->destination['site'];
	}

	/**
	 * Undo material that public readers may use.
	 */
	public function public_undo(): bool {
		return self::PURPOSE_UNDO === $this->purpose && self::STATUS_SEALED === $this->status;
	}
}
