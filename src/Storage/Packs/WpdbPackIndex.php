<?php
/**
 * Restore pack lookup rows in snapshots.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Portable cursor encoding also runs without WordPress.

use StageBridge\Database\Schema;
use StageBridge\Kernel\Uuid;
use StageBridge\Kernel\Storage\UtcDatetime;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Uncached prepared lookup and publication in snapshots.

/** Builder-private pending rows and immutable sealed object identities. */
final class WpdbPackIndex implements PackIndex {
	/** Most rows one INSERT holds. A row takes about 700 bytes, so it stays far below any packet limit. */
	private const INSERT_ROWS = 100;
	/**
	 * Wpdb.
	 *
	 * @var \wpdb
	 */
	private $wpdb;
	/**
	 * Table.
	 *
	 * @var string
	 */
	private $table;
	/**
	 * Owner.
	 *
	 * @var int
	 */
	private $owner;
	/**
	 * Job.
	 *
	 * @var int
	 */
	private $job;
	/**
	 * The pack row authenticated with its owner earlier in this request, by pack UUID.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private $verified = array();
	/**
	 * Content IDs with a private row in the pack being written, read once per request and kept with every insert.
	 *
	 * Only the holder of the builder's job guard writes these rows. Anything that fails drops the list.
	 *
	 * @var array{pack:string,ids:array<string,bool>}|null
	 */
	private $waiting;
	/**
	 * Bind owner row and builder job.
	 *
	 * @param \wpdb  $wpdb Coordinator.
	 * @param Schema $schema Tables.
	 * @param int    $owner Point row.
	 * @param int    $job Builder job.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, int $owner, int $job ) {
		Format::check( $owner > 0 && $job > 0 );
		$this->wpdb  = $wpdb;
		$this->table = $schema->table( 'snapshots' );
		$this->owner = $owner;
		$this->job   = $job;
	}
	/**
	 * Persist pack receipts with full immutable identity checks.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 */
	public function pack( array $pack ): void {
		$this->verified = array();
		$this->require_owner( $pack );
		Format::check( 1 === $pack['family'] );
		$row = $this->row( 'restore_pack', $pack['uuid'] );
		if ( null === $row ) {
			$this->insert( 'restore_pack', $pack['uuid'], 0, '', $pack );
			$row = $this->row( 'restore_pack', $pack['uuid'] );
		}
		Format::check( null !== $row );
		$this->binding( $row, $pack );
		$wpdb   = $this->wpdb;
		$json   = self::encode( $pack );
		$result = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET manifest = %s, status = %s, storage_ref = %s, size_bytes = %d WHERE snapshot_type = %s AND id = %d AND job_id = %d AND owner_id = %d', $this->table, $json, 'sealed' === $pack['phase'] ? 'sealed' : ( 'writing' === $pack['phase'] ? 'writing' : 'sealing' ), $pack['name'], $pack['size'] ?? $pack['durable'], 'restore_pack', (int) $row['id'], $this->job, $this->owner ) );
		Format::check( false !== $result );
	}
	/**
	 * Private lookup binds job, pack, kind and full content identity.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param string              $id Content ID.
	 * @return array<string,mixed>|null
	 */
	public function find( array $pack, string $id ): ?array {
		Format::hex( $id );
		if ( ! $this->waits( $pack, $id ) ) {
			return null;
		}
		$row = $this->row( 'restore_pending_object', self::identity( $pack, $id, false ) );
		if ( null === $row ) {
			return null;
		}
		$pack_row = $this->require_pack( $pack );
		Format::check( (int) $row['owner_id'] === $this->owner && (int) $row['job_id'] === $this->job && (int) $row['pack_id'] === (int) $pack_row['id'] && $row['content_id'] === $id );
		$manifest = self::decode( $row['manifest'] );
		Format::check( $manifest['builder_job'] === $this->job && $manifest['entry']['id'] === $id && $manifest['entry']['pack'] === $pack['uuid'] );
		Format::kind( $manifest['entry']['kind'], 1 );
		return $manifest['entry'];
	}
	/**
	 * Whether the pack being written has a private row of some content. The row itself is always read and compared.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param string              $id Content ID.
	 */
	private function waits( array $pack, string $id ): bool {
		if ( null === $this->waiting || $this->waiting['pack'] !== $pack['uuid'] ) {
			$pack_row = $this->require_pack( $pack );
			$wpdb     = $this->wpdb;
			$ids      = $wpdb->get_col( $wpdb->prepare( 'SELECT content_id FROM %i WHERE snapshot_type = %s AND pack_id = %d', $this->table, 'restore_pending_object', (int) $pack_row['id'] ) );
			Format::check( '' === $wpdb->last_error );
			$this->waiting = array(
				'pack' => $pack['uuid'],
				'ids'  => array_fill_keys( $ids, true ),
			);
		}
		return isset( $this->waiting['ids'][ $id ] );
	}
	/**
	 * Keep the private IDs true after rows of a pack were stored or found there.
	 *
	 * @param array{pack:string,ids:array<string,bool>}|null $waiting The list from before the write.
	 * @param array<string,mixed>                            $pack Descriptor.
	 * @param list<array<string,mixed>>                      $entries Entries that have a row now.
	 * @param bool                                           $sealed Public rows, which the list does not name.
	 */
	private function stored( ?array $waiting, array $pack, array $entries, bool $sealed ): void {
		if ( ! $sealed && null !== $waiting && $waiting['pack'] === $pack['uuid'] ) {
			foreach ( $entries as $entry ) {
				$waiting['ids'][ $entry['id'] ] = true;
			}
		}
		$this->waiting = $waiting;
	}
	/**
	 * Insert without replacing a conflicting locator.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param array<string,mixed> $entry Locator.
	 * @param bool                $sealed Public row.
	 */
	public function put( array $pack, array $entry, bool $sealed ): void {
		$pack_row = $this->require_pack( $pack );
		$this->admit( $pack, $entry, $sealed );
		$waiting       = $this->waiting;
		$this->waiting = null;
		$type          = $sealed ? 'restore_object' : 'restore_pending_object';
		$uuid          = self::identity( $pack, $entry['id'], $sealed );
		$manifest      = array(
			'builder_job' => $this->job,
			'entry'       => $entry,
		);
		if ( 1 === $this->insert( $type, $uuid, (int) $pack_row['id'], $entry['id'], $manifest, $entry['length'] ) ) {
			// This statement created the row from exactly these values.
			$this->stored( $waiting, $pack, array( $entry ), $sealed );
			return;
		}
		$row = $this->row( $type, $uuid );
		Format::check( null !== $row && (int) $row['owner_id'] === $this->owner && (int) $row['pack_id'] === (int) $pack_row['id'] && (int) $row['job_id'] === $this->job && $row['content_id'] === $entry['id'] && self::decode( $row['manifest'] ) === $manifest );
		$this->stored( $waiting, $pack, array( $entry ), $sealed );
	}
	/**
	 * Insert or compare several entries of one pack, with few statements.
	 *
	 * When a statement created every row it holds, they are exactly these values. When any row was there
	 * already, each entry goes through put(), which compares the stored row in full.
	 *
	 * @param array<string,mixed>       $pack Descriptor.
	 * @param list<array<string,mixed>> $entries Locators, at most one index batch.
	 * @param bool                      $sealed Public rows.
	 */
	public function put_many( array $pack, array $entries, bool $sealed ): void {
		Format::check( count( $entries ) <= Format::PACK_INDEX_BATCH );
		if ( array() === $entries ) {
			return;
		}
		$pack_row = $this->require_pack( $pack );
		foreach ( $entries as $entry ) {
			$this->admit( $pack, $entry, $sealed );
		}
		$waiting       = $this->waiting;
		$this->waiting = null;
		$wpdb          = $this->wpdb;
		$type          = $sealed ? 'restore_object' : 'restore_pending_object';
		$now           = UtcDatetime::format( time() );
		foreach ( array_chunk( $entries, self::INSERT_ROWS ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $entry ) {
				$manifest = array(
					'builder_job' => $this->job,
					'entry'       => $entry,
				);
				array_push( $values, self::identity( $pack, $entry['id'], $sealed ), $type, $this->owner, $this->job, (int) $pack_row['id'], $entry['id'], self::encode( $manifest ), $entry['length'], $now );
			}
			$rows   = implode( ', ', array_fill( 0, count( $chunk ), '(%s, %s, %d, %d, %d, %s, %s, %d, %s)' ) );
			$result = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (snapshot_uuid, snapshot_type, owner_id, job_id, pack_id, content_id, manifest, size_bytes, created_at) VALUES ' . $rows, $this->table, ...$values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed columns and placeholders only.
			Format::check( false !== $result && '' === $wpdb->last_error );
			if ( count( $chunk ) !== (int) $result ) {
				foreach ( $chunk as $entry ) {
					$this->put( $pack, $entry, $sealed );
				}
			}
		}
		$this->stored( $waiting, $pack, $entries, $sealed );
	}
	/**
	 * Refuse a locator that does not belong to the pack, before it is written.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param array<string,mixed> $entry Locator.
	 * @param bool                $sealed Public row.
	 */
	private function admit( array $pack, array $entry, bool $sealed ): void {
		Format::check( $entry['pack'] === $pack['uuid'] && Format::add( $entry['offset'], $entry['length'] ) <= $pack['end'] );
		Format::kind( $entry['kind'], 1 );
		Format::hex( $entry['id'] );
		Format::hex( $entry['sha256'] );
		Format::check( Format::restore_id( $entry['kind'], $entry['sha256'] ) === $entry['id'] );
		if ( $sealed ) {
			Format::check( isset( $pack['footer_digest'], $pack['size'] ) && in_array( $pack['phase'], array( 'publish', 'cleanup', 'sealed' ), true ) );
		}
	}
	/**
	 * Remove one pending batch only for an authenticated published pack.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param int                 $limit Maximum rows.
	 */
	public function remove_pending( array $pack, int $limit ): bool {
		$this->waiting = null;
		$row           = $this->require_pack( $pack );
		Format::check( in_array( $pack['phase'], array( 'cleanup', 'sealed', 'abandoned' ), true ) && $limit > 0 && $limit <= Format::PACK_INDEX_BATCH );
		$wpdb   = $this->wpdb;
		$result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE snapshot_type = %s AND pack_id = %d AND job_id = %d ORDER BY id LIMIT %d', $this->table, 'restore_pending_object', (int) $row['id'], $this->job, $limit ) );
		Format::check( false !== $result );
		$remaining = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snapshot_type = %s AND pack_id = %d AND job_id = %d LIMIT 1', $this->table, 'restore_pending_object', (int) $row['id'], $this->job ) );
		Format::check( '' === $wpdb->last_error );
		return null === $remaining;
	}
	/**
	 * Authenticate the owning pack row.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @return array<string,mixed>
	 */
	private function require_pack( array $pack ): array {
		if ( isset( $this->verified[ $pack['uuid'] ] ) ) {
			return $this->verified[ $pack['uuid'] ];
		}
		// One statement reads the pack row and its owning point, with the same checks as binding().
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT p.*, r.snapshot_uuid AS point_uuid, r.job_id AS point_job, r.status AS point_status FROM %i AS p LEFT JOIN %i AS r ON r.snapshot_type = %s AND r.id = %d WHERE p.snapshot_type = %s AND p.snapshot_uuid = %s', $this->table, $this->table, 'restore_point', $this->owner, 'restore_pack', $pack['uuid'] ), ARRAY_A );
		Format::check( '' === $wpdb->last_error && is_array( $row ) );
		Format::check( $row['point_uuid'] === $pack['owner'] && (int) $row['point_job'] === $this->job && 'deleting' !== $row['point_status'] );
		$stored = self::decode( $row['manifest'] );
		Format::check( 1 === $pack['family'] && (int) $row['job_id'] === $this->job && (int) $row['owner_id'] === $this->owner );
		foreach ( array( 'uuid', 'family', 'site', 'owner', 'name' ) as $key ) {
			Format::check( $stored[ $key ] === $pack[ $key ] );
		}
		// Only the holder of the builder's job guard writes or deletes this point and its
		// pack while the guard is held, so the binding holds for the rest of this request.
		$this->verified = array( $pack['uuid'] => $row );
		return $row;
	}
	/**
	 * Full binding check on derived identity.
	 *
	 * @param array<string,mixed> $row Stored row.
	 * @param array<string,mixed> $pack Descriptor.
	 */
	private function binding( array $row, array $pack ): void {
		$this->require_owner( $pack );
		$stored = self::decode( $row['manifest'] );
		Format::check( 1 === $pack['family'] && (int) $row['job_id'] === $this->job && (int) $row['owner_id'] === $this->owner );
		foreach ( array( 'uuid', 'family', 'site', 'owner', 'name' ) as $key ) {
			Format::check( $stored[ $key ] === $pack[ $key ] );
		}
	}
	/**
	 * Missing or mismatched point ownership never authorizes a locator.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 */
	private function require_owner( array $pack ): void {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT snapshot_uuid, job_id, status FROM %i WHERE snapshot_type = %s AND id = %d', $this->table, 'restore_point', $this->owner ), ARRAY_A );
		Format::check( '' === $wpdb->last_error && is_array( $row ) && $row['snapshot_uuid'] === $pack['owner'] && (int) $row['job_id'] === $this->job && 'deleting' !== $row['status'] );
	}

	/**
	 * Lookup always filters its snapshot type.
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
	 * Insert and let the caller compare a raced existing row.
	 *
	 * @param string              $type Type.
	 * @param string              $uuid UUID.
	 * @param int                 $pack Pack row ID.
	 * @param string              $content Full ID.
	 * @param array<string,mixed> $manifest Structured metadata.
	 * @param int                 $size Payload length of an entry row, for live share sums without JSON functions.
	 * @return int Rows inserted: 1 when this statement created the row, 0 when it already existed.
	 */
	private function insert( string $type, string $uuid, int $pack, string $content, array $manifest, int $size = 0 ): int {
		$wpdb   = $this->wpdb;
		$result = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (snapshot_uuid, snapshot_type, owner_id, job_id, pack_id, content_id, manifest, size_bytes, created_at) VALUES (%s, %s, %d, %d, %d, %s, %s, %d, %s)', $this->table, $uuid, $type, $this->owner, $this->job, $pack, $content, self::encode( $manifest ), $size, UtcDatetime::format( time() ) ) );
		Format::check( false !== $result && '' === $wpdb->last_error );
		return (int) $result;
	}
	/**
	 * Separate derivation domains within the pack namespace.
	 *
	 * @param array<string,mixed> $pack Pack.
	 * @param string              $id Full content ID.
	 * @param bool                $sealed Public object.
	 */
	private static function identity( array $pack, string $id, bool $sealed ): string {
		return Uuid::derive( $pack['uuid'], ( $sealed ? 'restore-object-v2:' : 'restore-pending-object-v2:' ) . $id );
	}
	/**
	 * Valid JSON metadata.
	 *
	 * @param string $json JSON.
	 * @return array<string,mixed>
	 */
	private static function decode( string $json ): array {
		$data = json_decode( $json, true );
		Format::check( is_array( $data ) );
		return $data;
	}
	/**
	 * Encode without escaped Unicode or slashes.
	 *
	 * @param array<string,mixed> $data Data.
	 */
	private static function encode( array $data ): string {
		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		Format::check( is_string( $json ) );
		return $json;
	}
}
