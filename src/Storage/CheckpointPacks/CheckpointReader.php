<?php
/**
 * Authenticated reads of checkpoint pack entries.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\CheckpointPacks;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Uncached prepared lookups in snapshots.

use StageBridge\Database\Schema;
use StageBridge\Files\WorkBudget;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Storage\Packs\BlockDigest;
use StageBridge\Storage\Packs\Format;
use StageBridge\Storage\Packs\PackIO;
use StageBridge\Storage\Packs\PackReader;
use StageBridge\Storage\ProtectedStorage;

/**
 * Resolves an owner's storage only from its saved destination, never from a
 * recovery payload, and checks every pack against the owner's identity.
 * Authorization (who may read which owner) belongs to the caller. An active
 * pack is read only through the owning writer's durable cursor descriptor.
 */
final class CheckpointReader {

	/**
	 * Coordinator database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Snapshots table.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Destination storage resolver.
	 *
	 * @var callable(array{pair: int, role: string, site: string}): ProtectedStorage
	 */
	private $resolve;

	/**
	 * Clock for unbounded single entry reads.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Storage per site identity, for this request.
	 *
	 * @var array<string, ProtectedStorage>
	 */
	private $storages = array();

	/**
	 * Live's storage at its present path, for this request.
	 *
	 * @var ProtectedStorage|null
	 */
	private $live = null;

	/**
	 * Whether that storage is another site's, null before it was asked.
	 *
	 * @var bool|null
	 */
	private $live_foreign = null;

	/**
	 * Pack rows per row ID, for this request.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $packs = array();

	/**
	 * One stat per pack and request.
	 *
	 * @var array<string, int|null>
	 */
	private $stats = array();

	/**
	 * Structural readers per owner, caching validation per request.
	 *
	 * @var array<string, PackReader>
	 */
	private $readers = array();

	/**
	 * Owner rows read ahead for a read only screen, by row ID (null for an owner that is absent), or null when no screen reads ahead.
	 *
	 * @var array<int, CheckpointOwner|null>|null
	 */
	private $owners = null;

	/**
	 * Constructor.
	 *
	 * @param \wpdb    $wpdb    Coordinator.
	 * @param Schema   $schema  Tables.
	 * @param callable $resolve Destination storage resolver.
	 * @param Clock    $clock   Clock.
	 * @phpstan-param callable(array{pair: int, role: string, site: string}): ProtectedStorage $resolve
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, callable $resolve, Clock $clock ) {
		$this->wpdb    = $wpdb;
		$this->table   = $schema->table( 'snapshots' );
		$this->resolve = $resolve;
		$this->clock   = $clock;
	}

	/**
	 * Start a new request: stats, pack rows and structural checks are per request.
	 */
	public function forget(): void {
		$this->packs   = array();
		$this->stats   = array();
		$this->readers = array();
		$this->owners  = null;
	}

	/**
	 * Read the owners and packs of a read only screen ahead, a few queries for all of them.
	 *
	 * Answers owner() and pack() from what was read until forget(). A row that cannot be read
	 * or is not valid is left out, so the single read fails exactly as it did before.
	 *
	 * @param int[] $owner_ids Checkpoint row IDs.
	 * @param int[] $pack_ids  Pack row IDs.
	 */
	public function read_ahead( array $owner_ids, array $pack_ids ): void {
		$wpdb         = $this->wpdb;
		$this->owners = $this->owners ?? array();
		foreach ( array_chunk( array_values( array_diff( array_unique( array_map( 'intval', $owner_ids ) ), array_keys( $this->owners ) ) ), 500 ) as $ids ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE snapshot_type = %s AND id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...array_merge( array( $this->table, 'checkpoint' ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Request-local read ahead, only generated placeholders are concatenated.
			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				continue;
			}
			$present = array();
			foreach ( $rows as $row ) {
				$present[ (int) $row['id'] ] = true;
				try {
					$this->owners[ (int) $row['id'] ] = CheckpointOwner::from_row( $row );
				} catch ( \RuntimeException $e ) {
					continue;
				}
			}
			foreach ( $ids as $id ) {
				if ( ! isset( $present[ $id ] ) ) {
					// The row does not exist: the single read would say null too.
					$this->owners[ $id ] = null;
				}
			}
		}
		foreach ( array_chunk( array_values( array_diff( array_unique( array_map( 'intval', $pack_ids ) ), array_keys( $this->packs ) ) ), 500 ) as $ids ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, snapshot_uuid, owner_id, job_id, status, manifest FROM %i WHERE snapshot_type = %s AND id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...array_merge( array( $this->table, CheckpointIndex::PACK_TYPE ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Request-local read ahead, only generated placeholders are concatenated.
			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				continue;
			}
			foreach ( $rows as $row ) {
				$this->packs[ (int) $row['id'] ] = $row;
			}
		}
	}

	/**
	 * Owner row by ID, or null when absent. Invalid rows throw.
	 *
	 * @param int $id Checkpoint row ID.
	 */
	public function owner( int $id ): ?CheckpointOwner {
		if ( null !== $this->owners && array_key_exists( $id, $this->owners ) ) {
			return $this->owners[ $id ];
		}
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE snapshot_type = %s AND id = %d', $this->table, 'checkpoint', $id ), ARRAY_A );
		Format::check( '' === $wpdb->last_error );
		return is_array( $row ) ? CheckpointOwner::from_row( $row ) : null;
	}

	/**
	 * Destination storage of an owner, checked against its saved identity.
	 *
	 * @param CheckpointOwner $owner Owner.
	 * @throws \RuntimeException When the destination is unreachable or is a different site.
	 */
	public function storage( CheckpointOwner $owner ): ProtectedStorage {
		$site = $owner->site();
		if ( ! isset( $this->storages[ $site ] ) ) {
			try {
				$storage = ( $this->resolve )( $owner->destination );
			} catch ( \InvalidArgumentException $e ) {
				// A removed staging site makes its checkpoints unavailable; never another root.
				throw new \RuntimeException( 'The destination of this checkpoint is not registered.' );
			}
			Format::check( hash_equals( $site, hash( 'sha256', $storage->base() ) ) );
			$this->storages[ $site ] = $storage;
		}
		return $this->storages[ $site ];
	}

	/**
	 * Storage to read an owner's copies from. For live it may have had another path when they were made:
	 * the site moved, and the size, framing and checksums of each pack still prove the file. A staging
	 * site must be the very one: after a copy of live, its record can name the staging site of another
	 * live site. Writing and deleting always go through storage().
	 *
	 * @param CheckpointOwner $owner Owner.
	 * @throws \RuntimeException When the destination is unreachable or is a different site, or the folder is another site's.
	 */
	private function kept_in( CheckpointOwner $owner ): ProtectedStorage {
		if ( 'live' !== $owner->destination['role'] ) {
			return $this->storage( $owner );
		}
		if ( null === $this->live ) {
			try {
				$this->live = ( $this->resolve )( $owner->destination );
			} catch ( \InvalidArgumentException $e ) {
				throw new \RuntimeException( 'The destination of this checkpoint is not registered.' );
			}
			$this->live_foreign = null;
		}
		if ( ! hash_equals( $owner->site(), hash( 'sha256', $this->live->base() ) ) ) {
			// A copy of a site brings the rows of the first one along. In a folder that is another site's it finds nothing of its own under them.
			$this->live_foreign = $this->live_foreign ?? \StageBridge\Storage\StorageOwner::of_another( $this->live->base(), \StageBridge\Staging\LiveEnvironment::for_current_site() );
			if ( $this->live_foreign ) {
				throw new \RuntimeException( 'The copies were kept in another folder, and the folder used now belongs to another site.' );
			}
		}
		return $this->live;
	}

	/**
	 * Descriptor of an owner's pack row.
	 *
	 * @param CheckpointOwner $owner   Owner.
	 * @param int             $pack_id Pack row ID.
	 * @return array<string, mixed>
	 */
	public function pack( CheckpointOwner $owner, int $pack_id ): array {
		if ( ! isset( $this->packs[ $pack_id ] ) ) {
			$wpdb = $this->wpdb;
			$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT id, snapshot_uuid, owner_id, job_id, status, manifest FROM %i WHERE snapshot_type = %s AND id = %d', $this->table, CheckpointIndex::PACK_TYPE, $pack_id ), ARRAY_A );
			Format::check( '' === $wpdb->last_error && is_array( $row ) );
			$this->packs[ $pack_id ] = $row;
		}
		$row  = $this->packs[ $pack_id ];
		$pack = CheckpointIndex::decode( (string) $row['manifest'] );
		Format::check( (int) $row['owner_id'] === $owner->id && (int) $row['job_id'] === $owner->job_id && ( $pack['uuid'] ?? null ) === $row['snapshot_uuid'] && 2 === ( $pack['family'] ?? null ) && ( $pack['owner'] ?? null ) === $owner->uuid && ( $pack['site'] ?? null ) === $owner->site() );
		return $pack;
	}

	/**
	 * Metadata only: the sealed pack has its recorded size. No payload is hashed.
	 *
	 * @param CheckpointOwner $owner   Owner.
	 * @param int             $pack_id Pack row ID.
	 */
	public function present( CheckpointOwner $owner, int $pack_id ): bool {
		try {
			$pack = $this->pack( $owner, $pack_id );
			if ( 'sealed' !== ( $pack['phase'] ?? null ) ) {
				return false;
			}
			$uuid = (string) $pack['uuid'];
			if ( ! array_key_exists( $uuid, $this->stats ) ) {
				$this->stats[ $uuid ] = ( new PackIO( $this->kept_in( $owner ) ) )->size( $pack, true );
			}
			return $this->stats[ $uuid ] === $pack['size'];
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * A whole verified entry, for recovery JSON.
	 *
	 * @param CheckpointOwner           $owner  Owner.
	 * @param array<string, mixed>      $entry  Trusted locator with its pack row ID.
	 * @param array<string, mixed>|null $active Owning writer's durable descriptor, when it reads its own active pack.
	 */
	public function bytes( CheckpointOwner $owner, array $entry, ?array $active ): string {
		list( $pack, $sealed ) = $this->locate( $owner, $entry, $active );
		$io                    = new PackIO( $this->kept_in( $owner ) );
		$out                   = '';
		if ( $sealed ) {
			$state = array();
			$done  = $this->reader( $owner )->consume(
				$pack,
				$entry,
				$state,
				new WorkBudget( $this->clock ),
				static function ( string $bytes ) use ( &$out ): void {
					$out .= $bytes;
				}
			);
			Format::check( $done );
			return $out;
		}
		$hash = new BlockDigest( (int) $entry['length'] );
		while ( ! $hash->done() ) {
			$take  = $hash->take();
			$bytes = $io->read( $pack, false, Format::add( (int) $entry['offset'], $hash->offset() ), $take );
			$hash->update( $bytes );
			$out .= $bytes;
		}
		Format::check( hash_equals( (string) $entry['sha256'], $hash->digest() ) );
		return $out;
	}

	/**
	 * An exact range inside an authenticated entry. The file engine verifies the
	 * restored file's content hash before it replaces anything.
	 *
	 * @param CheckpointOwner           $owner  Owner.
	 * @param array<string, mixed>      $entry  Trusted locator with its pack row ID.
	 * @param int                       $offset Offset inside the payload.
	 * @param int                       $length Bytes.
	 * @param array<string, mixed>|null $active Owning writer's durable descriptor.
	 */
	public function range( CheckpointOwner $owner, array $entry, int $offset, int $length, ?array $active ): string {
		Format::check( $offset >= 0 && $length >= 0 && Format::add( $offset, $length ) <= (int) $entry['length'] );
		list( $pack, $sealed ) = $this->locate( $owner, $entry, $active );
		$io                    = new PackIO( $this->kept_in( $owner ) );
		$out                   = '';
		$at                    = Format::add( (int) $entry['offset'], $offset );
		for ( $done = 0; $done < $length; $done += $take ) {
			$take = min( Format::PACK_IO_BYTES, $length - $done );
			$out .= $io->read( $pack, $sealed, Format::add( $at, $done ), $take );
		}
		return $out;
	}

	/**
	 * Check the pack and the entry header against the trusted locator.
	 *
	 * @param CheckpointOwner           $owner  Owner.
	 * @param array<string, mixed>      $entry  Locator.
	 * @param array<string, mixed>|null $active Active descriptor.
	 * @return array{0: array<string, mixed>, 1: bool} Descriptor and whether it is sealed.
	 */
	private function locate( CheckpointOwner $owner, array $entry, ?array $active ): array {
		Format::check( is_int( $entry['pack_id'] ?? null ) && is_int( $entry['offset'] ?? null ) && is_int( $entry['length'] ?? null ) && $entry['offset'] >= 224 );
		$pack   = $this->pack( $owner, $entry['pack_id'] );
		$sealed = 'sealed' === ( $pack['phase'] ?? null );
		$end    = 0;
		if ( $sealed ) {
			$end = $this->reader( $owner )->validate( $pack )['end'];
		} else {
			// Only the owning writer's durable cursor authorizes an unsealed range.
			Format::check( null !== $active && ( $active['uuid'] ?? null ) === $pack['uuid'] && in_array( $active['phase'] ?? null, array( 'writing', 'footer' ), true ) );
			$pack = $active;
			$end  = (int) $active['end'];
		}
		$io     = new PackIO( $this->kept_in( $owner ) );
		$header = Format::parse_entry( $io->read( $pack, $sealed, (int) $entry['offset'] - 128, 128 ), (int) $entry['offset'] - 128, $end, 2 );
		foreach ( array( 'kind', 'id', 'offset', 'length', 'sha256' ) as $field ) {
			Format::check( $header[ $field ] === $entry[ $field ] );
		}
		Format::check( ( $entry['pack'] ?? null ) === $pack['uuid'] );
		return array( $pack, $sealed );
	}

	/**
	 * Structural reader of one owner.
	 *
	 * @param CheckpointOwner $owner Owner.
	 */
	private function reader( CheckpointOwner $owner ): PackReader {
		if ( ! isset( $this->readers[ $owner->uuid ] ) ) {
			$this->readers[ $owner->uuid ] = new PackReader( new PackIO( $this->kept_in( $owner ) ), 2, $owner->site(), $owner->uuid );
		}
		return $this->readers[ $owner->uuid ];
	}
}
