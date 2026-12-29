<?php
/**
 * Checkpoint pack rows and the writer's private entry lookup.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\CheckpointPacks;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Portable metadata encoding, compared on idempotent inserts.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Uncached prepared lookup and publication in snapshots.

use StageBridge\Database\Schema;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Uuid;
use StageBridge\Storage\Packs\Format;
use StageBridge\Storage\Packs\PackIndex;

/**
 * Each checkpoint owns its packs. Copy and file rows are the published
 * locators and exist before sealing, so a sealed header needs no object row
 * of its own. Pending rows let a retry find an entry the writer completed
 * before its copy or file row was saved.
 */
final class CheckpointIndex implements PackIndex {

	public const PACK_TYPE    = 'checkpoint_pack';
	public const PENDING_TYPE = 'checkpoint_pending';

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
	 * Owner.
	 *
	 * @var CheckpointOwner
	 */
	private $owner;

	/**
	 * Pack rows of this owner read or written by this request, by pack UUID.
	 *
	 * A pack row's ID, owner, job and binding fields never change while it
	 * exists, and only owner removal, which holds the writer guard this
	 * request holds, deletes it. The owner itself is checked on every use.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $packs = array();

	/**
	 * Bind to one owner.
	 *
	 * @param \wpdb           $wpdb   Coordinator.
	 * @param Schema          $schema Tables.
	 * @param CheckpointOwner $owner  Owner.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, CheckpointOwner $owner ) {
		$this->wpdb  = $wpdb;
		$this->table = $schema->table( 'snapshots' );
		$this->owner = $owner;
	}

	/**
	 * Persist the descriptor and sealing receipts with full identity checks.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 */
	public function pack( array $pack ): void {
		$this->require_owner( $pack );
		$row = $this->pack_row( (string) $pack['uuid'] );
		if ( null === $row ) {
			$this->insert( self::PACK_TYPE, $pack['uuid'], 0, '', $pack );
			$row = $this->pack_row( (string) $pack['uuid'] );
		}
		Format::check( null !== $row );
		$this->binding( $row, $pack );
		$wpdb   = $this->wpdb;
		$status = 'sealed' === $pack['phase'] ? 'sealed' : ( 'writing' === $pack['phase'] ? 'writing' : 'sealing' );
		$result = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET manifest = %s, status = %s, storage_ref = %s, size_bytes = %d WHERE snapshot_type = %s AND id = %d AND owner_id = %d AND job_id = %d', $this->table, self::encode( $pack ), $status, $pack['name'], $pack['size'] ?? $pack['durable'], self::PACK_TYPE, (int) $row['id'], $this->owner->id, $this->owner->job_id ) );
		Format::check( false !== $result );
	}

	/**
	 * Private lookup binding owner, job, pack, kind and full entry ID.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param string              $id   Entry ID.
	 * @return array<string,mixed>|null
	 */
	public function find( array $pack, string $id ): ?array {
		Format::hex( $id );
		$row = $this->row( self::PENDING_TYPE, self::pending( $pack, $id ) );
		if ( null === $row ) {
			return null;
		}
		$pack_row = $this->require_pack( $pack );
		Format::check( (int) $row['owner_id'] === $this->owner->id && (int) $row['job_id'] === $this->owner->job_id && (int) $row['pack_id'] === (int) $pack_row['id'] && $row['content_id'] === $id );
		$entry = self::decode( (string) $row['manifest'] );
		Format::check( ( $entry['id'] ?? null ) === $id && ( $entry['pack'] ?? null ) === $pack['uuid'] );
		Format::kind( (int) $entry['kind'], 2 );
		return $entry;
	}

	/**
	 * Insert or compare a pending receipt. Sealed headers are already published.
	 *
	 * @param array<string,mixed> $pack   Descriptor.
	 * @param array<string,mixed> $entry  Locator.
	 * @param bool                $sealed Sealed publication.
	 */
	public function put( array $pack, array $entry, bool $sealed ): void {
		$pack_row = $this->require_pack( $pack );
		self::entry( $pack, $entry, $sealed );
		if ( $sealed ) {
			return;
		}
		$uuid = self::pending( $pack, $entry['id'] );
		if ( 1 === $this->insert( self::PENDING_TYPE, $uuid, (int) $pack_row['id'], $entry['id'], $entry ) ) {
			// This statement inserted exactly these values, so there is no raced row to read back and compare.
			Format::check( self::decode( self::encode( $entry ) ) === $entry );
			return;
		}
		$row = $this->row( self::PENDING_TYPE, $uuid );
		Format::check( null !== $row && (int) $row['owner_id'] === $this->owner->id && (int) $row['pack_id'] === (int) $pack_row['id'] && (int) $row['job_id'] === $this->owner->job_id && $row['content_id'] === $entry['id'] && self::decode( (string) $row['manifest'] ) === $entry );
	}

	/**
	 * Full check of one entry against its pack, which asks the database nothing.
	 *
	 * @param array<string,mixed> $pack   Descriptor.
	 * @param array<string,mixed> $entry  Locator.
	 * @param bool                $sealed Sealed publication.
	 */
	private static function entry( array $pack, array $entry, bool $sealed ): void {
		Format::check( $entry['pack'] === $pack['uuid'] && Format::add( $entry['offset'], $entry['length'] ) <= $pack['end'] );
		Format::kind( $entry['kind'], 2 );
		Format::hex( $entry['id'] );
		Format::hex( $entry['sha256'] );
		if ( $sealed ) {
			Format::check( isset( $pack['footer_digest'], $pack['size'] ) && in_array( $pack['phase'], array( 'publish', 'cleanup', 'sealed' ), true ) );
		}
	}

	/**
	 * Insert or compare several entries of one pack, one by one.
	 *
	 * Entries of a sealed pack write no row, and the writer guard the caller holds keeps the owner from being removed.
	 * So the owner and the pack are asked for once for all of them, and before each one that writes.
	 *
	 * @param array<string,mixed>       $pack    Descriptor.
	 * @param list<array<string,mixed>> $entries Locators.
	 * @param bool                      $sealed  Sealed publication.
	 */
	public function put_many( array $pack, array $entries, bool $sealed ): void {
		if ( $sealed && array() !== $entries ) {
			$this->require_pack( $pack );
			foreach ( $entries as $entry ) {
				self::entry( $pack, $entry, true );
			}
			return;
		}
		foreach ( $entries as $entry ) {
			$this->put( $pack, $entry, $sealed );
		}
	}

	/**
	 * Remove one batch of pending rows after sealing.
	 *
	 * @param array<string,mixed> $pack  Descriptor.
	 * @param int                 $limit Maximum rows.
	 */
	public function remove_pending( array $pack, int $limit ): bool {
		$row = $this->require_pack( $pack );
		Format::check( in_array( $pack['phase'], array( 'cleanup', 'sealed', 'abandoned' ), true ) && $limit > 0 && $limit <= Format::PACK_INDEX_BATCH );
		$wpdb = $this->wpdb;
		Format::check( false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE snapshot_type = %s AND pack_id = %d AND owner_id = %d ORDER BY id LIMIT %d', $this->table, self::PENDING_TYPE, (int) $row['id'], $this->owner->id, $limit ) ) );
		$remaining = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snapshot_type = %s AND pack_id = %d AND owner_id = %d LIMIT 1', $this->table, self::PENDING_TYPE, (int) $row['id'], $this->owner->id ) );
		Format::check( '' === $wpdb->last_error );
		return null === $remaining;
	}

	/**
	 * Row ID of one of this owner's packs.
	 *
	 * @param string $uuid Pack UUID.
	 */
	public function pack_id( string $uuid ): int {
		$row = $this->pack_row( $uuid );
		Format::check( null !== $row && (int) $row['owner_id'] === $this->owner->id && (int) $row['job_id'] === $this->owner->job_id );
		return (int) $row['id'];
	}

	/**
	 * Pack row of an authenticated descriptor.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @return array<string,mixed>
	 */
	public function require_pack( array $pack ): array {
		$row = $this->pack_row( (string) $pack['uuid'] );
		Format::check( null !== $row );
		$this->binding( $row, $pack );
		return $row;
	}

	/**
	 * Full binding of a stored pack row to this owner.
	 *
	 * @param array<string,mixed> $row  Stored row.
	 * @param array<string,mixed> $pack Descriptor.
	 */
	private function binding( array $row, array $pack ): void {
		$this->require_owner( $pack );
		$stored = self::decode( (string) $row['manifest'] );
		Format::check( (int) $row['owner_id'] === $this->owner->id && (int) $row['job_id'] === $this->owner->job_id );
		foreach ( array( 'uuid', 'family', 'site', 'owner', 'name' ) as $key ) {
			Format::check( ( $stored[ $key ] ?? null ) === $pack[ $key ] );
		}
	}

	/**
	 * A missing, deleting or mismatched owner never authorizes a pack.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 */
	private function require_owner( array $pack ): void {
		Format::check( 2 === ( $pack['family'] ?? null ) && ( $pack['owner'] ?? null ) === $this->owner->uuid && ( $pack['site'] ?? null ) === $this->owner->site() );
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT snapshot_uuid, job_id, status FROM %i WHERE snapshot_type = %s AND id = %d', $this->table, 'checkpoint', $this->owner->id ), ARRAY_A );
		Format::check( '' === $wpdb->last_error && is_array( $row ) && $row['snapshot_uuid'] === $this->owner->uuid && (int) $row['job_id'] === $this->owner->job_id && CheckpointOwner::STATUS_DELETING !== $row['status'] );
	}

	/**
	 * Pack row of this owner, read once per request.
	 *
	 * @param string $uuid Pack UUID.
	 * @return array<string,mixed>|null
	 */
	private function pack_row( string $uuid ): ?array {
		if ( isset( $this->packs[ $uuid ] ) ) {
			return $this->packs[ $uuid ];
		}
		$row = $this->row( self::PACK_TYPE, $uuid );
		if ( null !== $row && (int) $row['owner_id'] === $this->owner->id && (int) $row['job_id'] === $this->owner->job_id ) {
			$this->packs[ $uuid ] = $row;
		}
		return $row;
	}

	/**
	 * Lookup always filters its type.
	 *
	 * @param string $type Type.
	 * @param string $uuid UUID.
	 * @return array<string,mixed>|null
	 */
	private function row( string $type, string $uuid ): ?array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE snapshot_type = %s AND snapshot_uuid = %s', $this->table, $type, $uuid ), ARRAY_A );
		Format::check( '' === $wpdb->last_error );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Insert and let the caller compare a raced row.
	 *
	 * @param string              $type     Type.
	 * @param string              $uuid     UUID.
	 * @param int                 $pack     Pack row ID.
	 * @param string              $content  Entry ID.
	 * @param array<string,mixed> $manifest Metadata.
	 * @return int Rows inserted: 1, or 0 when a row with this UUID already existed.
	 */
	private function insert( string $type, string $uuid, int $pack, string $content, array $manifest ): int {
		$wpdb   = $this->wpdb;
		$result = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (snapshot_uuid, snapshot_type, pair_id, owner_id, job_id, pack_id, content_id, manifest, created_at) VALUES (%s, %s, %d, %d, %d, %d, %s, %s, %s)', $this->table, $uuid, $type, $this->owner->pair_id, $this->owner->id, $this->owner->job_id, $pack, $content, self::encode( $manifest ), UtcDatetime::format( time() ) ) );
		Format::check( false !== $result && '' === $wpdb->last_error );
		return (int) $result;
	}

	/**
	 * Pending lookup UUID in its own derivation domain.
	 *
	 * @param array<string,mixed> $pack Pack.
	 * @param string              $id   Entry ID.
	 */
	private static function pending( array $pack, string $id ): string {
		return Uuid::derive( (string) $pack['uuid'], 'checkpoint-pending-v2:' . $id );
	}

	/**
	 * Valid JSON metadata.
	 *
	 * @param string $json JSON.
	 * @return array<string,mixed>
	 */
	public static function decode( string $json ): array {
		$data = json_decode( $json, true );
		Format::check( is_array( $data ) );
		return $data;
	}

	/**
	 * Stable encoding without escaped Unicode or slashes.
	 *
	 * @param array<string,mixed> $data Data.
	 */
	public static function encode( array $data ): string {
		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		Format::check( is_string( $json ) );
		return $json;
	}
}
