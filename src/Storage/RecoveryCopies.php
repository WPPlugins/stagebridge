<?php
/**
 * Recovery copies of overwritten and deleted resources.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage;

use StageBridge\Database\Schema;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Contracts\RecoveryStore;
use StageBridge\Kernel\Recovery\CorruptRecoveryCopy;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Uuid;
use StageBridge\Kernel\Executor;
use StageBridge\Recovery\RecoverySettings;
use StageBridge\Recovery\Checkpoints;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Contracts\SealsRecovery;
use StageBridge\Storage\CheckpointPacks\CheckpointBinding;
use StageBridge\Storage\CheckpointPacks\CheckpointOwner;
use StageBridge\Storage\CheckpointPacks\CheckpointReader;
use StageBridge\Storage\Packs\BlockDigest;
use StageBridge\Storage\Packs\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the destination version of a resource before a push or pull
 * overwrites or deletes it.
 *
 * Orchestration binds the checkpoint of the job being run. The payload is
 * then captured as recovery JSON into that checkpoint's own packs on the
 * destination, and the "recovery_copy" row is an index entry owned by the
 * checkpoint: its locator, digest and the file entries the payload needs.
 * File bytes are kept by the file engine's vault in the same checkpoint,
 * and the payload holds only their versioned locator. The checkpoint row is
 * the only expiry authority of its copies.
 *
 * Nothing is captured without a bound checkpoint, and rows of the older
 * loose format are unavailable until the one time reset removes them.
 */
final class RecoveryCopies implements RecoveryStore, SealsRecovery {

	public const SNAPSHOT_TYPE = 'recovery_copy';

	/**
	 * Namespace of recovery copy UUIDs, derived from item operation IDs.
	 */
	private const UUID_NAMESPACE = '0c6f9e8a-2d47-4b1e-8f53-71a9d4c2b6e0';

	/**
	 * Live database.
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
	 * Checkpoint review deadlines.
	 *
	 * @var Checkpoints
	 */
	private $checkpoints;



	/**
	 * Live protected storage.
	 *
	 * @var ProtectedStorage
	 */
	private $storage;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;


	/**
	 * Live schema.
	 *
	 * @var Schema
	 */
	private $schema;

	/**
	 * Checkpoint reader, routed by orchestration to registered destinations.
	 *
	 * @var CheckpointReader|null
	 */
	private $reader;

	/**
	 * Checkpoint of the job this request runs.
	 *
	 * @var CheckpointBinding|null
	 */
	private $binding;

	/**
	 * Copy rows read ahead for a read only screen, by reference (null when there is no such row), or null when none are.
	 *
	 * @var array<string, array<string, mixed>|null>|null
	 */
	private $rows = null;

	/**
	 * Vault file rows read ahead with them, by file UUID (null when there is no such row).
	 *
	 * @var array<string, array<string, mixed>|null>
	 */
	private $files = array();

	/**
	 * Checkpoint rows an already admitted rollback reads, even after expiry.
	 *
	 * @var array<int, bool>
	 */
	private $held = array();


	/**
	 * Constructor.
	 *
	 * @param \wpdb            $wpdb      Live database.
	 * @param Schema           $schema    Live schema.
	 * @param ProtectedStorage $storage   Live protected storage.
	 * @param Clock            $clock     Clock.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, ProtectedStorage $storage, Clock $clock ) {
		$this->wpdb        = $wpdb;
		$this->table       = $schema->table( 'snapshots' );
		$this->storage     = $storage;
		$this->clock       = $clock;
		$this->checkpoints = new Checkpoints( $wpdb, $schema, $clock );
		$this->schema      = $schema;
	}

	/**
	 * Route checkpoint reads to registered destinations.
	 *
	 * @param callable $resolve Destination descriptor to its protected storage.
	 * @phpstan-param callable(array{pair: int, role: string, site: string}): ProtectedStorage $resolve
	 */
	public function route( callable $resolve ): void {
		$this->reader = new CheckpointReader( $this->wpdb, $this->schema, $resolve, $this->clock );
	}

	/**
	 * Checkpoint reader.
	 *
	 * @throws \RuntimeException When orchestration routed no destinations.
	 */
	public function reader(): CheckpointReader {
		if ( null === $this->reader ) {
			throw new \RuntimeException( 'Checkpoint storage is not routed.' );
		}
		return $this->reader;
	}

	/**
	 * Bind the checkpoint of the job this request runs, or unbind it.
	 *
	 * @param CheckpointBinding|null $binding Binding.
	 */
	public function bind( ?CheckpointBinding $binding ): void {
		$this->binding = $binding;
		if ( null === $binding ) {
			$this->held = array();
		}
	}

	/**
	 * Current binding.
	 */
	public function binding(): ?CheckpointBinding {
		return $this->binding;
	}

	/**
	 * Let an already admitted rollback read its source checkpoint after expiry.
	 *
	 * @param int $checkpoint Checkpoint row ID.
	 */
	public function hold( int $checkpoint ): void {
		$this->held[ $checkpoint ] = true;
	}

	/**
	 * End the holds of this request.
	 */
	public function release_holds(): void {
		$this->held = array();
	}

	/**
	 * Start a new request: pack stats and structural checks are per request.
	 */
	public function forget(): void {
		$this->rows  = null;
		$this->files = array();
		if ( null !== $this->reader ) {
			$this->reader->forget();
		}
	}

	/**
	 * Read the rows, owners, packs and vault files of many copies ahead, in a few queries.
	 *
	 * For History, which asks whether every copy of every row it lists is kept. available()
	 * then answers from what was read, with the same checks, until forget(). Nothing reads
	 * file bytes or checks a pack on disk here.
	 *
	 * @param string[] $references Copy references.
	 */
	public function read_ahead( array $references ): void {
		if ( null === $this->reader ) {
			return;
		}
		$wpdb       = $this->wpdb;
		$this->rows = $this->rows ?? array();
		$want       = array();
		foreach ( array_unique( $references ) as $reference ) {
			if ( ! isset( $this->rows[ $reference ] ) && ! array_key_exists( $reference, $this->rows ) && Uuid::is_valid( $reference ) ) {
				$want[] = $reference;
			}
		}
		$owners = array();
		$packs  = array();
		$vaults = array();
		foreach ( array_chunk( $want, 500 ) as $chunk ) {
			$found = $wpdb->get_results( $wpdb->prepare( 'SELECT snapshot_uuid, owner_id, pack_id, content_id, storage_ref, manifest, expires_at, created_at FROM %i WHERE snapshot_type = %s AND snapshot_uuid IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')', ...array_merge( array( $this->table, self::SNAPSHOT_TYPE ), $chunk ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Request-local read ahead, only generated placeholders are concatenated.
			if ( '' !== $wpdb->last_error || ! is_array( $found ) ) {
				continue;
			}
			$present = array();
			foreach ( $found as $row ) {
				$present[ (string) $row['snapshot_uuid'] ]    = true;
				$this->rows[ (string) $row['snapshot_uuid'] ] = $row;
				$owners[]                                     = (int) $row['owner_id'];
				$packs[]                                      = (int) $row['pack_id'];
			}
			foreach ( $chunk as $reference ) {
				if ( ! isset( $present[ $reference ] ) ) {
					$this->rows[ $reference ] = null;
				}
			}
		}
		$this->reader->read_ahead( $owners, $packs );

		// The files of copies that keep file material, found by the owner each copy names.
		foreach ( $this->rows as $row ) {
			if ( null === $row ) {
				continue;
			}
			try {
				$owner = $this->reader->owner( (int) $row['owner_id'] );
			} catch ( \RuntimeException $e ) {
				// A damaged checkpoint row: its copies are unavailable, as the single check says.
				continue;
			}
			$manifest = json_decode( (string) $row['manifest'], true );
			if ( null === $owner || ! is_array( $manifest ) || ! is_array( $manifest['vault'] ?? null ) ) {
				continue;
			}
			foreach ( $manifest['vault'] as $vault ) {
				if ( is_array( $vault ) && is_string( $vault['entry'] ?? null ) ) {
					$vaults[ CheckpointBinding::file_uuid( $owner->uuid, $vault['entry'] ) ] = true;
				}
			}
		}
		$file_packs = array();
		foreach ( array_chunk( array_values( array_diff( array_keys( $vaults ), array_keys( $this->files ) ) ), 500 ) as $chunk ) {
			$found = $wpdb->get_results( $wpdb->prepare( 'SELECT snapshot_uuid, owner_id, pack_id, size_bytes FROM %i WHERE snapshot_type = %s AND snapshot_uuid IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')', ...array_merge( array( $this->table, CheckpointBinding::FILE_TYPE ), $chunk ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Request-local read ahead, only generated placeholders are concatenated.
			if ( '' !== $wpdb->last_error || ! is_array( $found ) ) {
				continue;
			}
			$present = array();
			foreach ( $found as $row ) {
				$present[ (string) $row['snapshot_uuid'] ]     = true;
				$this->files[ (string) $row['snapshot_uuid'] ] = $row;
				$file_packs[]                                  = (int) $row['pack_id'];
			}
			foreach ( $chunk as $uuid ) {
				if ( ! isset( $present[ $uuid ] ) ) {
					$this->files[ $uuid ] = null;
				}
			}
		}
		$this->reader->read_ahead( array(), $file_packs );
	}

	/**
	 * Seal the bound checkpoint at job commit.
	 *
	 * @param Job $job Job whose items are all terminal.
	 */
	public function seal_recovery( Job $job ): bool {
		if ( null === $this->binding || $this->binding->owner()->job_id !== $job->id ) {
			return true;
		}
		return $this->binding->seal();
	}

	/**
	 * Protected storage the copies are kept in.
	 */
	public function storage(): ProtectedStorage {
		return $this->storage;
	}

	/**
	 * Store a recovery copy. The same operation ID always returns the same reference.
	 *
	 * @param string               $operation_id Item operation ID.
	 * @param string               $type         Resource type.
	 * @param string               $uuid         Resource UUID.
	 * @param array<string, mixed> $payload      Destination payload before the change.
	 * @throws \RuntimeException When the copy cannot be stored, so nothing is changed.
	 */
	public function capture( string $operation_id, string $type, string $uuid, array $payload ): string {
		if ( ! Uuid::is_valid( $operation_id ) ) {
			throw new \RuntimeException( 'Recovery copies need a UUID operation ID.' );
		}
		$snapshot = Uuid::derive( self::UUID_NAMESPACE, $operation_id );
		if ( null === $this->binding ) {
			// No loose copies are written any more: every capture belongs to a bound checkpoint.
			throw new \RuntimeException( 'Recovery copies are captured only into the checkpoint of the job that runs.' );
		}
		return $this->capture_packed( $snapshot, $operation_id, $type, $uuid, $payload );
	}

	/**
	 * Read a copy back and check it against the checksum recorded when it was stored.
	 *
	 * @param string $reference Snapshot UUID returned by capture().
	 * @return array{operation_id: string, type: string, uuid: string, payload: array<string, mixed>}
	 * @throws CorruptRecoveryCopy When the copy is missing, expired, damaged or edited.
	 */
	public function load( string $reference ): array {
		$row = $this->row( $reference );
		if ( null === $row ) {
			throw new CorruptRecoveryCopy( 'The recovery copy no longer exists or has expired.' );
		}
		if ( ! self::packed( $row ) ) {
			throw new CorruptRecoveryCopy( 'This recovery copy uses the older storage format and is unavailable.' );
		}
		return $this->load_packed( $row );
	}

	/**
	 * Whether a copy is still kept.
	 *
	 * @param string $reference Snapshot UUID.
	 */
	public function exists( string $reference ): bool {
		$row = $this->row( $reference );
		return null !== $row && self::packed( $row ) && $this->available_packed( $row );
	}


	/**
	 * Check only file stats for History and approval, never hash vault bytes.
	 *
	 * @param string           $reference Copy reference.
	 * @param ProtectedStorage $vault     Deployment destination's vault.
	 */
	public function available( string $reference, ProtectedStorage $vault ): bool {
		unset( $vault );
		return $this->exists( $reference );
	}


	/**
	 * Row of a copy.
	 *
	 * @param string $reference Snapshot UUID.
	 * @return array<string, mixed>|null
	 */
	private function row( string $reference ): ?array {
		if ( ! Uuid::is_valid( $reference ) ) {
			return null;
		}
		if ( null !== $this->rows && array_key_exists( $reference, $this->rows ) ) {
			return $this->rows[ $reference ];
		}
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT snapshot_uuid, owner_id, pack_id, content_id, storage_ref, manifest, expires_at, created_at FROM %i WHERE snapshot_uuid = %s AND snapshot_type = %s', $this->table, $reference, self::SNAPSHOT_TYPE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Recovery state, never cached.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Whether a copy row is an index entry of a packed checkpoint.
	 *
	 * @param array<string, mixed> $row Copy row.
	 */
	private static function packed( array $row ): bool {
		$manifest = json_decode( (string) $row['manifest'], true );
		return is_array( $manifest ) && 2 === ( $manifest['format'] ?? null );
	}

	/**
	 * Capture into the bound checkpoint. A retry authenticates and reuses the
	 * first capture; a different payload for the same operation is an error.
	 *
	 * @param string               $snapshot     Copy UUID.
	 * @param string               $operation_id Item operation ID.
	 * @param string               $type         Resource type.
	 * @param string               $uuid         Resource UUID.
	 * @param array<string, mixed> $payload      Destination payload before the change.
	 * @throws \RuntimeException When the copy cannot be kept or conflicts with the first capture.
	 */
	private function capture_packed( string $snapshot, string $operation_id, string $type, string $uuid, array $payload ): string {
		$binding = $this->binding;
		Format::check( null !== $binding );
		$owner = $binding->owner();
		$json  = json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Stable UTF-8 encoding with unescaped slashes, as hashed.
			array(
				'operation_id' => $operation_id,
				'type'         => $type,
				'uuid'         => $uuid,
				'payload'      => $payload,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
		);
		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( 'The recovery copy cannot be encoded.' );
		}
		if ( strlen( $json ) > self::json_limit() ) {
			// Reading it back for undo would not fit this host's memory, so the resource is left unchanged.
			throw new \RuntimeException( function_exists( '__' ) ? __( 'This item is too large to keep an undo copy within this host\'s PHP memory limit, so StageBridge left it unchanged. Raise memory_limit or change it by hand.', 'stagebridge' ) : 'This item is too large to keep an undo copy within the PHP memory limit.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where shown.
		}
		$sha      = BlockDigest::of( $json );
		$existing = $this->row( $snapshot );
		if ( null !== $existing ) {
			$manifest = json_decode( (string) $existing['manifest'], true );
			if ( ! self::packed( $existing ) || (int) $existing['owner_id'] !== $owner->id || ! is_array( $manifest ) || ( $manifest['operation_id'] ?? null ) !== $operation_id || ( $manifest['type'] ?? null ) !== $type || ( $manifest['uuid'] ?? null ) !== $uuid ) {
				throw new \RuntimeException( 'The recovery copy of this operation belongs to another checkpoint.' );
			}
			if ( ( $manifest['sha256'] ?? null ) !== $sha ) {
				throw new \RuntimeException( 'A different recovery copy was already kept for this operation. The first copy is kept.' );
			}
			return $snapshot;
		}

		$locator  = $binding->json( $operation_id, $json, $sha );
		$material = $payload[ Executor::RECOVERY_MATERIAL ] ?? null;
		$vault    = array();
		if ( $binding->recognizes( $material ) && is_array( $material ) ) {
			$vault[] = array(
				'owner' => (string) $material['owner'],
				'entry' => (string) $material['entry'],
				'size'  => (int) $material['size'],
			);
		}
		$manifest = array(
			'format'       => 2,
			'entry'        => $locator,
			'operation_id' => $operation_id,
			'type'         => $type,
			'uuid'         => $uuid,
			'sha256'       => $sha,
			'vault'        => $vault,
		);
		$encoded  = (string) json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Compared byte for byte below.
		$binding->guard()->check();
		$wpdb = $this->wpdb;
		$done = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (snapshot_uuid, pair_id, job_id, owner_id, pack_id, content_id, snapshot_type, status, storage_ref, manifest, size_bytes, expires_at, created_at) VALUES (%s, %d, %d, %d, %d, %s, %s, %s, %s, %s, %d, NULL, %s)', $this->table, $snapshot, $owner->pair_id, $owner->job_id, $owner->id, (int) $locator['pack_id'], (string) $locator['id'], self::SNAPSHOT_TYPE, 'stored', '', $encoded, strlen( $json ), UtcDatetime::format( (int) $this->clock->now() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Recovery state, never cached.
		if ( 1 === $done && '' === $wpdb->last_error ) {
			// This statement inserted exactly these values: there is no raced row to read back and compare.
			return $snapshot;
		}
		$row = $this->row( $snapshot );
		if ( false === $done || null === $row || (int) $row['owner_id'] !== $owner->id || (int) $row['pack_id'] !== (int) $locator['pack_id'] || $row['content_id'] !== $locator['id'] || $row['manifest'] !== $encoded ) {
			throw new \RuntimeException( 'The recovery copy could not be recorded.' );
		}
		return $snapshot;
	}

	/**
	 * Largest recovery JSON kept: one eighth of the PHP memory limit, so that
	 * the encoded copy, its decoded array and the restored payload fit together
	 * when it is read back. 32 MiB without a limit, and never above the pack target.
	 */
	public static function json_limit(): int {
		$limit = function_exists( 'wp_convert_hr_to_bytes' ) ? (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) : -1;
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * PHP memory limit in bytes that sizes the largest recovery copy, for tests and hosts that report it wrongly.
			 *
			 * @param int $limit Bytes, zero or less for no limit.
			 */
			$limit = (int) apply_filters( 'stagebridge_memory_limit_bytes', $limit );
		}
		if ( $limit <= 0 ) {
			return 33554432;
		}
		return min( Format::PACK_TARGET_BYTES, max( 65536, intdiv( $limit, 8 ) ) );
	}

	/**
	 * Read a packed copy through its owner, verifying every byte before decoding.
	 *
	 * @param array<string, mixed> $row Copy row.
	 * @return array{operation_id: string, type: string, uuid: string, payload: array<string, mixed>}
	 * @throws CorruptRecoveryCopy When the owner, pack or entry is unavailable or damaged.
	 */
	private function load_packed( array $row ): array {
		try {
			$manifest = json_decode( (string) $row['manifest'], true );
			Format::check( is_array( $manifest ) && is_array( $manifest['entry'] ?? null ) );
			$owner = $this->readable_owner( (int) $row['owner_id'] );
			if ( null === $owner ) {
				throw new CorruptRecoveryCopy( 'The recovery copy no longer exists or has expired.' );
			}
			$entry            = $manifest['entry'];
			$entry['pack_id'] = (int) $row['pack_id'];
			Format::check( 5 === ( $entry['kind'] ?? null ) && ( $entry['id'] ?? null ) === $row['content_id'] && ( $entry['sha256'] ?? null ) === $manifest['sha256'] );
			$mine = null !== $this->binding && $this->binding->owner()->id === $owner->id;
			$raw  = $this->reader()->bytes( $owner, $entry, $mine ? $this->binding->active() : null );
		} catch ( CorruptRecoveryCopy $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			throw new CorruptRecoveryCopy( 'The recovery copy is missing or does not match its checksum.' );
		}
		$copy = json_decode( $raw, true );
		if ( ! is_array( $copy ) || ( $copy['operation_id'] ?? null ) !== $manifest['operation_id'] || ( $copy['type'] ?? null ) !== $manifest['type'] || ( $copy['uuid'] ?? null ) !== $manifest['uuid'] || ! is_array( $copy['payload'] ?? null ) ) {
			throw new CorruptRecoveryCopy( 'The recovery copy cannot be read.' );
		}
		return array(
			'operation_id' => (string) $copy['operation_id'],
			'type'         => (string) $copy['type'],
			'uuid'         => (string) $copy['uuid'],
			'payload'      => $copy['payload'],
		);
	}

	/**
	 * Metadata only: the owner is readable and every needed pack has its sealed size.
	 * No recovery JSON is read and no vault payload is hashed.
	 *
	 * @param array<string, mixed> $row Copy row.
	 */
	private function available_packed( array $row ): bool {
		try {
			$owner = $this->readable_owner( (int) $row['owner_id'] );
			if ( null === $owner || ! $this->reader()->present( $owner, (int) $row['pack_id'] ) ) {
				return false;
			}
			$manifest = json_decode( (string) $row['manifest'], true );
			Format::check( is_array( $manifest ) && is_array( $manifest['vault'] ?? null ) );
			$wpdb = $this->wpdb;
			foreach ( $manifest['vault'] as $vault ) {
				Format::check( is_array( $vault ) && ( $vault['owner'] ?? null ) === $owner->uuid && is_string( $vault['entry'] ?? null ) );
				$file_uuid = CheckpointBinding::file_uuid( $owner->uuid, $vault['entry'] );
				$file      = array_key_exists( $file_uuid, $this->files ) ? $this->files[ $file_uuid ] : $wpdb->get_row( $wpdb->prepare( 'SELECT owner_id, pack_id, size_bytes FROM %i WHERE snapshot_type = %s AND snapshot_uuid = %s', $this->table, CheckpointBinding::FILE_TYPE, $file_uuid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Indexed availability metadata, never payloads.
				if ( ! is_array( $file ) || $owner->id !== (int) $file['owner_id'] || (int) ( $vault['size'] ?? -1 ) !== (int) $file['size_bytes'] || ! $this->reader()->present( $owner, (int) $file['pack_id'] ) ) {
					return false;
				}
			}
			return true;
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * The owner of a copy when this request may read it: the bound job's own
	 * checkpoint, or sealed undo material of a deployment that has not expired
	 * or that an admitted rollback holds. A private rollback checkpoint is never
	 * a public source.
	 *
	 * @param int $owner_id Checkpoint row ID.
	 */
	private function readable_owner( int $owner_id ): ?CheckpointOwner {
		if ( null !== $this->binding && $this->binding->owner()->id === $owner_id ) {
			return $this->binding->owner();
		}
		$owner = $this->reader()->owner( $owner_id );
		if ( null === $owner || ! $owner->public_undo() ) {
			return null;
		}
		$expires = min( $owner->expires_at, $owner->created_at + RecoverySettings::retention() );
		if ( $expires > (int) $this->clock->now() || isset( $this->held[ $owner->id ] ) ) {
			return $owner;
		}
		// Read every time: a hold ends at its deadline even within one long request.
		if ( ! $this->checkpoints->held_by_rollback( $owner ) ) {
			return null;
		}
		return $owner;
	}
}
