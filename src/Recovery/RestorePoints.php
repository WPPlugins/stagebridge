<?php
/**
 * Local full restore points.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Recovery state, never cached.

use StageBridge\Database\Schema;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Recovery\CorruptRecoveryCopy;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Uuid;
use StageBridge\Storage\ProtectedStorage;

/**
 * Restore points as rows of the snapshots table and packs in the snapshots
 * area of protected storage (sections 19.2 and 24, docs/packed-recovery-storage.md).
 *
 * A restore point's database chunks, file list pages, blobs and root are entries
 * of authenticated restore packs, found through indexed rows. The row holds the
 * root's content ID, pack and SHA-256, so every part is checked before use.
 * Points of the old loose format are never read; StorageReset removes them once.
 */
final class RestorePoints {

	/** Minimum age in seconds before unreferenced storage may be reclaimed. */
	public const SWEEP_GRACE = 3600;

	/** Catalogue admission shared by download pins, point deletion and the storage reset. */
	public const CATALOGUE_LOCK = 'restore-catalogue-v2';

	public const SNAPSHOT_TYPE = 'restore_point';

	public const JOB_CREATE  = 'restore_point';
	public const JOB_RESTORE = 'full_restore';

	public const STATUS_CREATING = 'creating';
	public const STATUS_COMPLETE = 'complete';
	public const STATUS_FAILED   = 'failed';
	/** A point whose references are being released before its row goes. */
	public const STATUS_DELETING = 'deleting';
	/** Seconds one deletion call spends releasing references before it continues later. */
	private const RELEASE_SECONDS = 5.0;
	/** Seconds one cleanup call spends inspecting points and removing packs. */
	private const RECLAIM_SECONDS = 2.0;
	/** Catalogue and file list entries one cleanup call inspects for damage. */
	private const INSPECT_ENTRIES = 5000;
	/** The last cleanup result, with its inspection progress. */
	public const CLEANUP_OPTION = 'stagebridge_restore_point_cleanup';

	/** A legacy point the storage reset marked for removal. Never offered or read. */
	public const STATUS_UNAVAILABLE = 'unavailable';

	public const DATABASE = 'database';

	/**
	 * Parts a restore point can hold.
	 */
	public const PARTS = array( self::DATABASE, 'uploads', 'plugins', 'themes', 'mu-plugins' );

	/**
	 * Namespace of restore point UUIDs, derived from job operation IDs.
	 */
	private const UUID_NAMESPACE = '6d1f3b52-8a0e-4c97-b4d2-0f5e7a9c3e18';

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

	/** Schema.
	 *
	 * @var Schema
	 */
	private $schema;
	/** Pack store.
	 *
	 * @var Packed\Store|null
	 */
	private $pack_store;
	/** Bounded request-local authenticated roots.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private $roots = array();
	/** One current page per catalogue or list iterator.
	 *
	 * @var array<string,Packed\Catalogue>
	 */
	private $iterators = array();
	/** Packed restore content for this registered storage. */
	public function packed(): Packed\Store {
		if ( null === $this->pack_store ) {
			$this->pack_store = new Packed\Store( $this->wpdb, $this->schema, $this->storage );
		}
		return $this->pack_store;
	}
	/** Sharing, copy forward and whole pack deletion for this registered storage. */
	public function references(): Packed\References {
		if ( null === $this->references ) {
			$this->references = new Packed\References( $this->wpdb, $this->schema, $this->storage, $this->packed() );
		}
		return $this->references;
	}
	/** References.
	 *
	 * @var Packed\References|null
	 */
	private $references;
	/**
	 * Durable bounded work for one job.
	 *
	 * @param \StageBridge\Kernel\Jobs\Job $job Current job.
	 */
	public function work( \StageBridge\Kernel\Jobs\Job $job ): Packed\WorkRows {
		return new Packed\WorkRows( $this->wpdb, $this->schema, $job->id, $job->operation_id );
	}
	/**
	 * Restore-only index writer. Ownership comes from the point row.
	 *
	 * @param \StageBridge\Kernel\Jobs\Job            $job Current builder.
	 * @param \StageBridge\Storage\Packs\RequestGuard $guard Current request guard.
	 */
	public function writer( \StageBridge\Kernel\Jobs\Job $job, \StageBridge\Storage\Packs\RequestGuard $guard ): \StageBridge\Storage\Packs\PackWriter {
		$row = $this->for_job( $job->id );
		\StageBridge\Storage\Packs\Format::check( null !== $row );
		return new \StageBridge\Storage\Packs\PackWriter( new \StageBridge\Storage\Packs\PackIO( $this->storage ), $guard, new \StageBridge\Storage\Packs\WpdbPackIndex( $this->wpdb, $this->schema, $row['id'], $job->id ), 1, hash( 'sha256', $this->storage->base() ), $row['uuid'] );
	}
	/**
	 * Register an ordinary guarded download job before any archive bytes leave PHP.
	 *
	 * @param int $id Selected complete point.
	 * @throws Packed\DatabaseUnavailable When the point's row cannot be read; it is not damaged then.
	 */
	public function download_pin( int $id ): Packed\DownloadPin {
		return $this->admit(
			function () use ( $id ): Packed\DownloadPin {
				if ( ! StorageReset::restore_ready() ) {
					throw new \StageBridge\Deploy\Refusal( StorageReset::busy_message(), \StageBridge\Deploy\Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated response.
				}
				$row = $this->get( $id );
				if ( null === $row && '' !== $this->wpdb->last_error ) {
					// A failed read says nothing about the point: the download can be tried again.
					throw new Packed\DatabaseUnavailable( 'The restore point row could not be read.' );
				}
				if ( null === $row || self::STATUS_COMPLETE !== $row['status'] || 2 !== ( $row['summary']['format'] ?? null ) || ! empty( $row['summary']['damage'] ) ) {
					throw new CorruptRecoveryCopy( 'The restore point is unavailable for download.' );
				}
				return new Packed\DownloadPin( $this->wpdb, $this->schema, $this->storage, $this->clock, $id );
			}
		);
	}

	/**
	 * Serialize reader publication and point deletion on the registered storage.
	 *
	 * @template T
	 * @param callable():T $work Small catalogue admission interval, no payload work.
	 * @return T
	 */
	private function admit( callable $work ) {
		$io     = new \StageBridge\Storage\Packs\PackIO( $this->storage );
		$handle = $io->lock( self::CATALOGUE_LOCK );
		try {
			return $work();
		} finally {
			$io->unlock( $handle );
		}
	}

	/**
	 * Selected points held by active download jobs; expired leases hold nothing.
	 *
	 * @return list<int>
	 * @throws Packed\DatabaseUnavailable When the database does not answer.
	 * @throws \RuntimeException When download holds cannot be checked.
	 */
	public function active_downloads(): array {
		$wpdb  = $this->wpdb;
		$after = 0;
		$ids   = array();
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT j.id, j.scope FROM %i AS j INNER JOIN %i AS l ON l.job_id = j.id AND l.lease_key = CONCAT('pack-job:', j.id) AND l.expires_at > %s WHERE j.job_type = %s AND j.status = %s AND j.id > %d ORDER BY j.id LIMIT %d", $this->schema->table( 'jobs' ), $this->schema->table( 'leases' ), UtcDatetime::format( (int) $this->clock->now() ), 'restore_download', 'running', $after, 250 ), ARRAY_A );
			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				throw new Packed\DatabaseUnavailable( 'Active download pins cannot be checked.' );
			}
			foreach ( $rows as $row ) {
				$scope = json_decode( $row['scope'], true );
				if ( ! is_array( $scope ) || ! isset( $scope['restore_point'] ) ) {
					throw new \RuntimeException( 'An active download pin is invalid.' );
				} $ids[] = (int) $scope['restore_point'];
				$after   = (int) $row['id'];
			}
			$count = count( $rows );
		} while ( 250 === $count );
		return $ids;
	}

	/**
	 * Close download jobs whose lease expired, so a stalled stream holds nothing and is not left running.
	 *
	 * The pin itself stopped holding when its lease expired; this only records that. Runs under
	 * catalogue admission, so it cannot race a pin being registered.
	 *
	 * @return int Jobs closed.
	 * @throws \RuntimeException When download holds cannot be checked.
	 */
	public function release_expired_pins(): int {
		return $this->admit(
			function (): int {
				$wpdb   = $this->wpdb;
				$jobs   = $this->schema->table( 'jobs' );
				$leases = $this->schema->table( 'leases' );
				$now    = UtcDatetime::format( (int) $this->clock->now() );
				$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT j.id FROM %i AS j LEFT JOIN %i AS l ON l.lease_key = CONCAT('pack-job:', j.id) AND l.expires_at > %s WHERE j.job_type = %s AND j.status = %s AND l.lease_key IS NULL ORDER BY j.id LIMIT %d", $jobs, $leases, $now, 'restore_download', 'running', 250 ) );
				if ( '' !== $wpdb->last_error ) {
					throw new \RuntimeException( 'Expired download pins cannot be checked.' );
				}
				if ( array() === $ids ) {
					return 0;
				}
				$ids  = array_map( 'intval', $ids );
				$args = array_merge( array( $jobs, 'failed', 'done', $now, $now, 'restore_download', 'running' ), $ids, array( $leases, $now ) );
				$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i AS j SET j.status = %s, j.phase = %s, j.finished_at = %s, j.updated_at = %s WHERE j.job_type = %s AND j.status = %s AND j.id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ") AND NOT EXISTS (SELECT 1 FROM %i AS l WHERE l.lease_key = CONCAT('pack-job:', j.id) AND l.expires_at > %s)", ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed clause with one %d placeholder per ID.
				if ( false === $done ) {
					throw new \RuntimeException( 'Expired download pins cannot be released.' );
				}
				return (int) $done;
			}
		);
	}

	/**
	 * Constructor.
	 *
	 * @param \wpdb            $wpdb    Live database.
	 * @param Schema           $schema  Live schema.
	 * @param ProtectedStorage $storage Live protected storage.
	 * @param Clock            $clock   Clock.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, ProtectedStorage $storage, Clock $clock ) {
		$this->schema  = $schema;
		$this->wpdb    = $wpdb;
		$this->table   = $schema->table( 'snapshots' );
		$this->storage = $storage;
		$this->clock   = $clock;
	}

	/**
	 * Protected storage.
	 */
	public function storage(): ProtectedStorage {
		return $this->storage;
	}

	/**
	 * Create the row of a restore point a job builds, or return the one it already has.
	 *
	 * @param int      $job_id       Job ID.
	 * @param string   $operation_id Job operation ID.
	 * @param string   $label        Label.
	 * @param string[] $parts        Parts.
	 * @throws \RuntimeException When the bounded operation cannot continue safely.
	 */
	public function open( int $job_id, string $operation_id, string $label, array $parts ): int {
		$uuid = Uuid::derive( self::UUID_NAMESPACE, $operation_id );
		$row  = $this->find_by_uuid( $uuid );
		if ( null !== $row ) {
			return (int) $row['id'];
		}

		$wpdb = $this->wpdb;
		$done = $wpdb->insert(
			$this->table,
			array(
				'snapshot_uuid' => $uuid,
				'pair_id'       => 0,
				'job_id'        => $job_id,
				'snapshot_type' => self::SNAPSHOT_TYPE,
				'status'        => self::STATUS_CREATING,
				'storage_ref'   => '',
				'manifest'      => (string) wp_json_encode(
					array(
						'label' => $label,
						'parts' => array_values( $parts ),
					)
				),
				'size_bytes'    => 0,
				'created_at'    => UtcDatetime::format( (int) $this->clock->now() ),
			)
		);
		if ( false === $done ) {
			throw new \RuntimeException( 'The restore point could not be recorded.' );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * A restore point row with its summary decoded, or null.
	 *
	 * @param int $id Row ID.
	 * @return array<string, mixed>|null
	 */
	public function get( int $id ): ?array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND snapshot_type = %s', $this->table, $id, self::SNAPSHOT_TYPE ), ARRAY_A );
		return is_array( $row ) ? self::decode( $row ) : null;
	}

	/**
	 * The restore point a job builds, or null.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, mixed>|null
	 */
	public function for_job( int $job_id ): ?array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d AND snapshot_type = %s', $this->table, $job_id, self::SNAPSHOT_TYPE ), ARRAY_A );
		return is_array( $row ) ? self::decode( $row ) : null;
	}

	/**
	 * The database triggers of a site, noted in StageBridge's own table while a full restore replaces its tables.
	 *
	 * @param LocalDatabase $database Tables of the site.
	 */
	public function triggers( LocalDatabase $database ): TableTriggers {
		return $database->triggers( $this->wpdb, $this->table );
	}

	/**
	 * Restore points with a status, newest first. Complete points of the old format are left out; a packed point whose summary is unreadable is listed as damaged.
	 *
	 * @param string $status Status.
	 * @return list<array<string, mixed>>
	 */
	public function all( string $status = self::STATUS_COMPLETE ): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE snapshot_type = %s AND status = %s ORDER BY created_at DESC, id DESC', $this->table, self::SNAPSHOT_TYPE, $status ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$row = self::decode( (array) $row );
			if ( self::STATUS_COMPLETE === $status && 2 !== ( $row['summary']['format'] ?? null ) ) {
				if ( ! $this->owns_pack( $row['id'] ) ) {
					// Old loose format points are never offered, kept or removed by retention; the reset removes them.
					continue;
				}
				$row['summary'] = self::damaged_summary( $row['summary'] );
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Real disk space each complete point holds, by point ID, from one grouped query over the pack rows.
	 *
	 * A sealed pack belongs to the point that wrote it while that point is complete. When that point
	 * was deleted and a later point still uses the pack, the oldest complete point that uses it holds
	 * it now, so deleting a backup moves the space it shared to the backup that keeps it on disk.
	 * A pack no complete point holds is waiting for clean up and is in no point's total. Every pack
	 * counts once, so the values add up to the space all backups take together.
	 *
	 * @return array<int,int> Bytes by point ID; points holding nothing are left out.
	 * @throws Packed\DatabaseUnavailable When the pack rows cannot be read.
	 */
	public function held_bytes(): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT h.holder, SUM(h.size_bytes) AS bytes FROM ( SELECT p.size_bytes, COALESCE( c.id, ( SELECT MIN( r.owner_id ) FROM %i AS r INNER JOIN %i AS u ON u.id = r.owner_id AND u.snapshot_type = %s AND u.status = %s WHERE r.snapshot_type = %s AND r.pack_id = p.id ) ) AS holder FROM %i AS p LEFT JOIN %i AS c ON c.id = p.owner_id AND c.snapshot_type = %s AND c.status = %s WHERE p.snapshot_type = %s AND p.status = %s ) AS h WHERE h.holder IS NOT NULL GROUP BY h.holder',
				$this->table,
				$this->table,
				self::SNAPSHOT_TYPE,
				self::STATUS_COMPLETE,
				'restore_pack_reference',
				$this->table,
				$this->table,
				self::SNAPSHOT_TYPE,
				self::STATUS_COMPLETE,
				'restore_pack',
				'sealed'
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			throw new Packed\DatabaseUnavailable( 'The restore index could not be read.' );
		}
		$held = array();
		foreach ( (array) $rows as $row ) {
			$held[ (int) $row['holder'] ] = (int) $row['bytes'];
		}
		return $held;
	}

	/**
	 * Whether a point row created any restore pack. The reset keeps such rows as packed points.
	 *
	 * @param int $id Point row.
	 * @throws Packed\DatabaseUnavailable When the index cannot be read.
	 */
	public function owns_pack( int $id ): bool {
		$wpdb = $this->wpdb;
		$pack = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snapshot_type = %s AND owner_id = %d LIMIT 1', $this->table, 'restore_pack', $id ) );
		if ( '' !== $wpdb->last_error ) {
			throw new Packed\DatabaseUnavailable( 'The restore index could not be read.' );
		}
		return null !== $pack;
	}

	/**
	 * The summary shown for a packed point whose stored summary is unreadable.
	 *
	 * It is listed as damaged, counted by retention and may be deleted, never restored or downloaded.
	 *
	 * @param array<string,mixed> $summary Decoded stored summary, possibly empty.
	 * @return array<string,mixed>
	 */
	private static function damaged_summary( array $summary ): array {
		return array(
			'format' => 2,
			'damage' => true,
			'label'  => is_string( $summary['label'] ?? null ) ? $summary['label'] : '',
			'parts'  => is_array( $summary['parts'] ?? null ) ? array_values( $summary['parts'] ) : array(),
		);
	}

	/**
	 * Read a packed JSON part by its logical locator and check it against its SHA-256.
	 *
	 * @param string $name   Logical locator, pack UUID and content ID.
	 * @param string $sha256 Expected SHA-256.
	 * @return array<mixed>
	 * @throws CorruptRecoveryCopy When the bounded operation cannot continue safely.
	 */
	public function read_part( string $name, string $sha256 ): array {
		if ( false === strpos( $name, ':' ) ) {
			// Loose parts are never read after the restore family switched to packs.
			throw new CorruptRecoveryCopy( 'A part of the restore point is missing or damaged.' );
		}
		$ref  = Packed\Store::reference( $name, $sha256 );
		$kind = $this->object_kind( $ref );
		return $this->packed()->json( $ref, $kind );
	}

	/**
	 * Indexed JSON kind for the legacy-shaped logical read API.
	 *
	 * @param array<string,mixed> $ref Chosen reference.
	 * @throws CorruptRecoveryCopy When the bounded operation cannot continue safely.
	 * @throws Packed\DatabaseUnavailable When the index cannot be read; nothing is marked damaged then.
	 */
	private function object_kind( array $ref ): int {
		$wpdb = $this->wpdb;
		$raw  = $wpdb->get_var( $wpdb->prepare( 'SELECT o.manifest FROM %i AS o INNER JOIN %i AS p ON p.id = o.pack_id AND p.snapshot_type = %s WHERE o.snapshot_type = %s AND o.content_id = %s AND p.snapshot_uuid = %s', $this->table, $this->table, 'restore_pack', 'restore_object', $ref['id'], $ref['pack'] ) );
		if ( '' !== $wpdb->last_error ) {
			// A failed read says nothing about the stored point: retryable, never damage.
			throw new Packed\DatabaseUnavailable( 'The restore index could not be read.' );
		}
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || ! in_array( $data['entry']['kind'] ?? null, array( 2, 3, 4, 7 ), true ) ) {
			throw new CorruptRecoveryCopy( 'A restore JSON locator is unavailable.' );
		}
		return $data['entry']['kind'];
	}
	/**
	 * Publish only after the root and every owned pack are sealed.
	 *
	 * @param int                 $id Point ID.
	 * @param array<string,mixed> $manifest Bounded root.
	 * @param array<string,mixed> $ref Root locator.
	 * @throws \RuntimeException When the bounded operation cannot continue safely.
	 */
	public function complete_packed( int $id, array $manifest, array $ref ): void {
		$wpdb    = $this->wpdb;
		$pending = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snapshot_type = %s AND owner_id = %d AND status <> %s LIMIT 1', $this->table, 'restore_pack', $id, 'sealed' ) );
		if ( '' !== $wpdb->last_error || null !== $pending ) {
			throw new \RuntimeException( 'Restore packs are not completely published.' );
		}
		$bytes = $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(size_bytes),0) FROM %i WHERE snapshot_type = %s AND owner_id = %d AND status = %s', $this->table, 'restore_pack', $id, 'sealed' ) );
		\StageBridge\Storage\Packs\Format::check( is_numeric( $bytes ) );
		$summary = array(
			'format'     => 2,
			'root_pack'  => $ref['pack'],
			'sha256'     => $ref['sha256'],
			'label'      => $manifest['label'],
			'parts'      => $manifest['parts'],
			'versions'   => $manifest['versions'],
			'activation' => $manifest['activation'],
			'files'      => $manifest['file_count'],
			'tables'     => $manifest['table_count'],
			'new_bytes'  => (int) $bytes,
			'database'   => (int) $manifest['database_size'],
			'part_sizes' => (array) ( $manifest['part_sizes'] ?? array() ),
		);
		\StageBridge\Storage\Packs\Format::check( false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, storage_ref = %s, manifest = %s, size_bytes = %d WHERE snapshot_type = %s AND id = %d', $this->table, self::STATUS_COMPLETE, $ref['id'], Packed\Catalogue::encode( $summary ), $manifest['size'], self::SNAPSHOT_TYPE, $id ) ) );
	}

	/**
	 * Mark a restore point failed. It is never offered and clean up removes it.
	 *
	 * @param int $id Row ID.
	 */
	public function fail( int $id ): void {
		$this->wpdb->update( $this->table, array( 'status' => self::STATUS_FAILED ), array( 'id' => $id ) );
	}

	/**
	 * The verified manifest of a complete restore point.
	 *
	 * @param int $id Row ID.
	 * @return array<string, mixed>
	 * @throws CorruptRecoveryCopy When the bounded operation cannot continue safely.
	 * @throws Packed\DatabaseUnavailable When its row or index cannot be read; nothing is marked damaged then.
	 */
	public function manifest( int $id ): array {
		$row = $this->get( $id );
		if ( null === $row && '' !== $this->wpdb->last_error ) {
			throw new Packed\DatabaseUnavailable( 'The restore point row could not be read.' );
		}
		if ( null === $row || self::STATUS_COMPLETE !== $row['status'] ) {
			throw new CorruptRecoveryCopy( 'The restore point is not complete.' );
		}
		if ( 2 !== ( $row['summary']['format'] ?? null ) ) {
			throw new CorruptRecoveryCopy( __( 'This full backup uses the old storage format. Make a new backup.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Reported through authenticated application responses.
		}
		if ( ! empty( $row['summary']['damage'] ) ) {
			throw new CorruptRecoveryCopy( 'The restore point has recorded damage.' );
		}
		$this->packed()->bind_point( $id );
		$cache_key = $id . ':' . $row['storage_ref'] . ':' . $row['summary']['sha256'];
		if ( isset( $this->roots[ $cache_key ] ) ) {
			return $this->roots[ $cache_key ];
		}
		$manifest = array();
		foreach ( $this->packed()->json(
			array(
				'id'     => (string) $row['storage_ref'],
				'pack'   => (string) $row['summary']['root_pack'],
				'sha256' => (string) $row['summary']['sha256'],
			),
			4
		) as $key => $value ) {
			$manifest[ (string) $key ] = $value;
		}
		$valid = 2 === ( $manifest['format'] ?? null ) && is_array( $manifest['parts'] ?? null ) && is_array( $manifest['catalogue'] ?? null ) && is_array( $manifest['files'] ?? null );
		foreach ( array( 'file_count', 'table_count', 'size', 'database_size' ) as $field ) {
			$valid = $valid && is_int( $manifest[ $field ] ?? null ) && $manifest[ $field ] >= 0;
		}
		if ( ! $valid ) {
			$this->packed()->report_point();
			throw new CorruptRecoveryCopy( 'The restore root metadata is inconsistent.' );
		}

		if ( count( $this->roots ) >= 3 ) {
			array_shift( $this->roots );
		}
		$this->roots[ $cache_key ] = $manifest;
		return $manifest;
	}

	/**
	 * Shared authenticated iterator for linked catalogue or file pages.
	 *
	 * @param array<string,mixed> $manifest Bounded root.
	 * @param string              $domain catalogue or files.
	 */
	public function iterator( array $manifest, string $domain ): Packed\Catalogue {
		$kind = 'files' === $domain ? 3 : 7;
		$key  = $kind . ':' . Packed\Catalogue::encode( $manifest[ $domain ] );
		if ( ! isset( $this->iterators[ $key ] ) ) {
			if ( count( $this->iterators ) >= 2 ) {
				array_shift( $this->iterators );
			}
			$this->iterators[ $key ] = new Packed\Catalogue(
				function ( array $ref ) use ( $kind ): array {
					return $this->packed()->json( $ref, $kind );
				},
				function (): void {
					$this->packed()->report_point(); }
			);
		}
		return $this->iterators[ $key ];
	}
	/**
	 * Entries.
	 *
	 * @param array<string,mixed> $manifest Bounded root.
	 * @param string              $domain catalogue or files.
	 * @return \Generator<int,array<string,mixed>>
	 */
	public function entries( array $manifest, string $domain ): \Generator {
		$iterator = $this->iterator( $manifest, $domain );
		$position = array();
		$entry    = $iterator->next( $manifest[ $domain ], $position );
		while ( null !== $entry ) {
			yield $entry;
			$entry = $iterator->next( $manifest[ $domain ], $position );
		}
	}
	/**
	 * Validate table/chunk ordering and reject excluded rows without rewriting bytes.
	 *
	 * @param array<string,mixed> $manifest Root.
	 * @return \Generator<int,array<string,mixed>>
	 * @throws \RuntimeException When integrity, ownership or the bounded operation fails.
	 */
	public function catalogue( array $manifest ): \Generator {
		$table   = '';
		$ordinal = 0;
		$count   = 0;
		foreach ( $this->entries( $manifest, 'catalogue' ) as $entry ) {
			if ( 'table' === ( $entry['type'] ?? '' ) ) {
				\StageBridge\Storage\Packs\Format::check( is_string( $entry['table'] ?? null ) && strcmp( $entry['table'], $table ) > 0 && is_string( $entry['create'] ?? null ) );
				$table   = $entry['table'];
				$ordinal = 0;
				++$count;
			} else {
				\StageBridge\Storage\Packs\Format::check( 'chunk' === ( $entry['type'] ?? '' ) && '' !== $table && $entry['table'] === $table && $entry['ordinal'] === $ordinal );
				++$ordinal;
			}
			yield $entry;
		}
		\StageBridge\Storage\Packs\Format::check( $count === $manifest['table_count'] );
	}
	/**
	 * Database chunk.
	 *
	 * @param array<string,mixed> $entry Catalogue chunk.
	 * @param string              $prefix Exact registered source prefix.
	 * @return array<string,mixed>
	 * @throws CorruptRecoveryCopy When the bounded operation cannot continue safely.
	 */
	public function database_chunk( array $entry, string $prefix ): array {
		$data = $this->packed()->json( $entry, 2 );
		if ( ( $data['table'] ?? null ) !== $entry['table'] || ! is_array( $data['rows'] ?? null ) || count( $data['rows'] ) !== $entry['rows'] ) {
			$this->packed()->report_damage( $entry );
			throw new CorruptRecoveryCopy( 'A database chunk is inconsistent or contains excluded options. Make a fresh backup.' );
		}
		// Only StageBridge's own excluded options mean damage: no backup of this format stored them. Options
		// another plugin keeps out of backups may be held by a backup made before they were named.
		$rows = LocalDatabase::exportable_rows( $entry['table'], $prefix, $data['rows'], null );
		if ( $rows !== $data['rows'] ) {
			$this->packed()->report_damage( $entry );
			throw new CorruptRecoveryCopy( 'A database chunk contains excluded options. Make a fresh backup.' );
		}
		return $data;
	}

	/**
	 * Every file of a restore point by kind: manifests, lists, database chunks and blobs.
	 *
	 * Chunks, lists and blobs may be shared with other restore points.
	 *
	 * @param int $id Row ID.
	 * @return array{manifests: list<string>, lists: list<string>, database: list<string>, blobs: list<string>}
	 * @throws CorruptRecoveryCopy When the restore point cannot be read.
	 */
	public function files( int $id ): array {
		$manifest = $this->manifest( $id );
		$row      = $this->get( $id );
		$files    = array(
			'manifests' => array( $row['summary']['root_pack'] . ':' . $row['storage_ref'] ),
			'lists'     => array(),
			'database'  => array(),
			'blobs'     => array(),
		);
		foreach ( $this->catalogue( $manifest ) as $entry ) {
			if ( 'chunk' === $entry['type'] ) {
				$files['database'][] = $entry['name'];
			}
		}
		$ref = $manifest['files']['first'];
		for ( $i = 0; $i < $manifest['files']['pages']; ++$i ) {
			\StageBridge\Storage\Packs\Format::check( is_array( $ref ) );
			$files['lists'][] = $ref['name'];
			$page             = $this->packed()->json( $ref, 3 );
			foreach ( $page['entries'] as $entry ) {
				$files['blobs'][] = $entry['name'];
			}
			$ref = $page['next'];
		}
		return $files;
	}

	/**
	 * Delete a point once nothing holds it, releasing its references. reclaim() removes unused packs.
	 *
	 * @param int $id Row ID.
	 * @throws \StageBridge\Deploy\Refusal When a live download pin holds it.
	 */
	public function delete( int $id ): void {
		if ( ! $this->delete_unless_held( $id ) ) {
			throw new \StageBridge\Deploy\Refusal( __( 'This full backup is being downloaded. Wait until the download has finished, then delete it.', 'stagebridge' ), \StageBridge\Deploy\Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated response.
		}
	}

	/**
	 * Delete a point unless a live download pin holds it, deciding under catalogue admission.
	 *
	 * A pin and a deletion never interleave: a pinned point stays until its pin is released or
	 * its lease expires, and a point being deleted cannot be pinned. Retention uses this to skip
	 * pinned points instead of failing.
	 *
	 * @param int $id Row ID.
	 * @return bool False when a live pin holds the point.
	 */
	public function delete_unless_held( int $id ): bool {
		return $this->admit(
			function () use ( $id ): bool {
				if ( in_array( $id, $this->active_downloads(), true ) ) {
					return false;
				}
				$this->delete_admitted( $id );
				return true;
			}
		);
	}

	/**
	 * Remove the admitted point publication.
	 *
	 * @param int $id Owner to make unavailable and release.
	 */
	private function delete_admitted( int $id ): void {
		$row = $this->get( $id );
		if ( null === $row ) {
			return;
		}
		if ( ! in_array( $row['status'], array( self::STATUS_COMPLETE, self::STATUS_DELETING ), true ) && ! $this->cleanup_abandoned( $row ) ) {
			return;
		}
		$wpdb = $this->wpdb;
		if ( self::STATUS_DELETING !== $row['status'] ) {
			// Unavailable to every reader from now on; the row is the durable deletion receipt.
			\StageBridge\Storage\Packs\Format::check( false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE id = %d AND snapshot_type = %s', $this->table, self::STATUS_DELETING, $id, self::SNAPSHOT_TYPE ) ) );
		}
		// Release this point's references from their rows alone, never from its root or pages.
		// Packs stay until reclaim() proves nothing uses them any more.
		$until = microtime( true ) + self::RELEASE_SECONDS;
		try {
			while ( ! $this->references()->release( $id ) ) {
				if ( microtime( true ) > $until ) {
					return;
				}
			}
		} catch ( Packed\DatabaseUnavailable $e ) {
			// The point stays deleting and unavailable; a later cleanup finishes releasing it.
			return;
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND snapshot_type = %s AND status = %s', $this->table, $id, self::SNAPSHOT_TYPE, self::STATUS_DELETING ) );
	}

	/**
	 * Remove whole packs that no restore point uses any more.
	 *
	 * Finishes interrupted point deletions first. Then it authenticates the root
	 * and the catalogue and file list pages of every retained point; when one
	 * cannot be read, nothing is removed and that point is reported, so damaged
	 * storage is inspected before anything else goes. Shared packs stay while any
	 * reference row or their creating point remains.
	 *
	 * @return array{files: int, unreadable_point: int} Pack files removed and the point that blocked cleanup, or zero.
	 */
	public function reclaim(): array {
		try {
			return $this->reclaim_admitted();
		} finally {
			// Leave no root or page read for this check in the request caches.
			$this->roots     = array();
			$this->iterators = array();
		}
	}

	/**
	 * The body of reclaim(), under catalogue admission.
	 *
	 * Reference rows and creating point rows are the proof that a pack may go,
	 * so no retained manifest is walked to decide a deletion. Damage is
	 * inspected separately: each call continues a bounded walk of retained
	 * points' roots and pages from saved progress, and while a retained point
	 * is known to be unreadable nothing is removed, so the person inspects the
	 * storage first. A pack that cannot be removed is counted as deferred and
	 * the next one is tried.
	 *
	 * @return array{files: int, unreadable_point: int}
	 */
	private function reclaim_admitted(): array {
		return $this->admit(
			function (): array {
				$result = array(
					'files'            => 0,
					'unreadable_point' => 0,
				);
				$saved  = get_option( self::CLEANUP_OPTION, array() );
				$saved  = is_array( $saved ) ? $saved : array();
				$until  = microtime( true ) + self::RECLAIM_SECONDS;
				foreach ( $this->all( self::STATUS_DELETING ) as $row ) {
					$this->delete_admitted( (int) $row['id'] );
				}
				$inspect                    = is_array( $saved['inspect'] ?? null ) ? $saved['inspect'] : array();
				$result['unreadable_point'] = $this->inspect( $inspect, $until );
				$deferred                   = 0;
				if ( 0 === $result['unreadable_point'] ) {
					try {
						$reclaimed       = $this->references()->reclaim(
							static function () use ( $until ): bool {
								return microtime( true ) <= $until;
							}
						);
						$result['files'] = $reclaimed['files'];
						$deferred        = $reclaimed['deferred'];
					} catch ( Packed\DatabaseUnavailable $e ) {
						// Nothing is decided on a failed read; the next cleanup continues.
						$deferred = 1;
					}
				}
				update_option(
					self::CLEANUP_OPTION,
					$result + array(
						'inspect'  => $inspect,
						'deferred' => $deferred,
					),
					false
				);
				return $result;
			}
		);
	}

	/**
	 * Continue the bounded damage inspection of retained points.
	 *
	 * Reads at most INSPECT_ENTRIES catalogue and file list entries and stops at
	 * the time limit, saving the point, domain and page position reached.
	 *
	 * @param array<string,mixed> $inspect Saved progress, updated in place.
	 * @param float               $until Time limit.
	 * @return int The retained point found unreadable, or zero.
	 */
	private function inspect( array &$inspect, float $until ): int {
		$wpdb    = $this->wpdb;
		$budget  = self::INSPECT_ENTRIES;
		$wrapped = false;
		// Read stored bytes now, not roots or pages cached earlier in this request.
		$this->roots     = array();
		$this->iterators = array();
		while ( $budget > 0 && microtime( true ) <= $until ) {
			$from = (int) ( $inspect['point'] ?? 0 );
			$id   = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snapshot_type = %s AND status = %s AND id >= %d ORDER BY id LIMIT 1', $this->table, self::SNAPSHOT_TYPE, self::STATUS_COMPLETE, $from ) );
			if ( '' !== $wpdb->last_error ) {
				return 0;
			}
			if ( null === $id ) {
				if ( $wrapped || 0 === $from ) {
					$inspect = array();
					return 0;
				}
				// A full pass ended: start the next one from the oldest point.
				$inspect = array();
				$wrapped = true;
				continue;
			}
			$id = (int) $id;
			if ( $id !== $from ) {
				$inspect = array(
					'point'    => $id,
					'domain'   => 'catalogue',
					'position' => array(),
				);
			}
			$row = $this->get( $id );
			if ( null === $row ) {
				$inspect = array(
					'point'    => $id + 1,
					'domain'   => 'catalogue',
					'position' => array(),
				);
				continue;
			}
			// Cleanup runs only after the storage reset, so a complete row without a format 2
			// summary is a packed point whose summary is damaged: reported until it is deleted.
			if ( 2 !== ( $row['summary']['format'] ?? null ) || ! empty( $row['summary']['damage'] ) ) {
				return $id;
			}
			try {
				$manifest = $this->manifest( $id );
				foreach ( array( 'catalogue', 'files' ) as $domain ) {
					if ( 'files' === ( $inspect['domain'] ?? 'catalogue' ) && 'catalogue' === $domain ) {
						continue;
					}
					$position = is_array( $inspect['position'] ?? null ) ? $inspect['position'] : array();
					$iterator = $this->iterator( $manifest, $domain );
					do {
						if ( $budget <= 0 || microtime( true ) > $until ) {
							$inspect['domain']   = $domain;
							$inspect['position'] = $position;
							return 0;
						}
						--$budget;
						$entry = $iterator->next( $manifest[ $domain ], $position );
					} while ( null !== $entry );
					$inspect['domain']   = 'files';
					$inspect['position'] = array();
				}
			} catch ( Packed\DatabaseUnavailable $e ) {
				// Nothing is known about the point: inspect it again later.
				return 0;
			} catch ( \RuntimeException $e ) {
				// Keep the progress at this point, so the next cleanup reports it again until it is deleted.
				$inspect = array(
					'point'    => $id,
					'domain'   => 'catalogue',
					'position' => array(),
				);
				return $id;
			}
			$inspect = array(
				'point'    => $id + 1,
				'domain'   => 'catalogue',
				'position' => array(),
			);
		}
		return 0;
	}

	/**
	 * A terminal builder's abandoned staging rows drain before its point disappears.
	 *
	 * @param array<string,mixed> $row Point selected under catalogue admission.
	 * @return bool Whether all temporary work is gone.
	 */
	private function cleanup_abandoned( array $row ): bool {
		if ( null === $this->schema ) {
			return true;
		}
		$wpdb = $this->wpdb;
		$left = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE job_id = %d AND resource_type LIKE %s LIMIT 1', $this->schema->table( 'job_items' ), $row['job_id'], $wpdb->esc_like( 'rp_' ) . '%' ) );
		\StageBridge\Storage\Packs\Format::check( '' === $wpdb->last_error );
		if ( null === $left ) {
			return true;
		}
		$job = \StageBridge\Kernel\Storage\WpdbJobStore::for_schema( $this->wpdb, $this->schema )->find( (int) $row['job_id'] );
		\StageBridge\Storage\Packs\Format::check( '' === $this->wpdb->last_error );
		if ( null === $job ) {
			return true;
		}
		$attempt = new \StageBridge\Storage\Packs\WpdbAttemptStore( $this->wpdb, $this->schema, $job->id, $this->clock, 30, 'job:' . $job->id );
		$attempt->bind( $job );
		$guard = new \StageBridge\Storage\Packs\RequestGuard( new \StageBridge\Storage\Packs\PackIO( $this->storage ), $attempt, $job->operation_id );
		$guard->start();
		try {
			// FAILED is terminal too; Job::is_finished() leaves it out for rollback eligibility only.
			if ( in_array( $job->status, \StageBridge\Deploy\DeploymentService::OPEN, true ) ) {
				return false;
			}
			$work = $this->work( $job );
			$work->bind( $guard );
			return $work->cleanup();
		} finally {
			$guard->close();
		}
	}

	/**
	 * Restore points retention removes now: beyond the newest N, older than the age limit, and failed ones.
	 *
	 * @param RecoverySettings $settings Settings.
	 * @param int[]            $keep     Row IDs an open restore still uses.
	 * @return list<int>
	 */
	public function expired( RecoverySettings $settings, array $keep ): array {
		$now     = (int) $this->clock->now();
		$expired = array();
		$kept    = 0;
		foreach ( $this->all() as $row ) {
			$id = (int) $row['id'];
			if ( in_array( $id, $keep, true ) ) {
				++$kept;
				continue;
			}
			$too_old = $settings->restore_point_days() > 0 && (int) $row['created_at'] + $settings->restore_point_days() * 86400 <= $now;
			if ( $kept >= $settings->restore_points() || $too_old ) {
				$expired[] = $id;
				continue;
			}
			++$kept;
		}
		foreach ( $this->all( self::STATUS_FAILED ) as $row ) {
			$expired[] = (int) $row['id'];
		}
		return $expired;
	}

	/**
	 * Restore points left half made by a job that no longer runs.
	 *
	 * @param int[] $open Job IDs still open.
	 * @return list<int>
	 */
	public function abandoned( array $open ): array {
		$ids = array();
		foreach ( $this->all( self::STATUS_CREATING ) as $row ) {
			if ( ! in_array( (int) $row['job_id'], $open, true ) ) {
				$ids[] = (int) $row['id'];
			}
		}
		return $ids;
	}

	/**
	 * Database chunks of a manifest.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return list<array{table: string, name: string, sha256: string, rows: int}>
	 */
	public static function chunks( array $manifest ): array {
		$chunks = array();
		foreach ( (array) ( $manifest['tables'] ?? array() ) as $table => $info ) {
			foreach ( (array) ( $info['chunks'] ?? array() ) as $chunk ) {
				$chunks[] = array(
					'table'  => (string) $table,
					'name'   => (string) ( $chunk['name'] ?? '' ),
					'sha256' => (string) ( $chunk['sha256'] ?? '' ),
					'rows'   => (int) ( $chunk['rows'] ?? 0 ),
				);
			}
		}
		return $chunks;
	}

	/**
	 * File list pages of a manifest.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return list<array{location: string, name: string, sha256: string}>
	 */
	public static function lists( array $manifest ): array {
		$pages = array();
		foreach ( (array) ( $manifest['files'] ?? array() ) as $location => $list ) {
			foreach ( (array) $list as $page ) {
				$pages[] = array(
					'location' => (string) $location,
					'name'     => (string) ( $page['name'] ?? '' ),
					'sha256'   => (string) ( $page['sha256'] ?? '' ),
				);
			}
		}
		return $pages;
	}

	/**
	 * A row with its summary decoded and times as Unix times.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function decode( array $row ): array {
		$summary = json_decode( (string) $row['manifest'], true );
		return array(
			'id'          => (int) $row['id'],
			'uuid'        => (string) $row['snapshot_uuid'],
			'job_id'      => (int) $row['job_id'],
			'status'      => (string) $row['status'],
			'storage_ref' => (string) $row['storage_ref'],
			'size'        => (int) $row['size_bytes'],
			'created_at'  => (int) UtcDatetime::parse( (string) $row['created_at'] ),
			'summary'     => is_array( $summary ) ? $summary : array(),
		);
	}

	/**
	 * A row by UUID.
	 *
	 * @param string $uuid Snapshot UUID.
	 * @return array<string, mixed>|null
	 */
	private function find_by_uuid( string $uuid ): ?array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE snapshot_uuid = %s', $this->table, $uuid ), ARRAY_A );
		return is_array( $row ) ? self::decode( $row ) : null;
	}
}
