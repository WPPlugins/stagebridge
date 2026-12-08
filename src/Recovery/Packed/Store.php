<?php
/** Restore-only ownership and logical ranges over the shared pack primitives.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Database\Schema;
use StageBridge\Files\WorkBudget;
use StageBridge\Kernel\Recovery\CorruptRecoveryCopy;
use StageBridge\Kernel\SystemClock;
use StageBridge\Storage\Packs\Format;
use StageBridge\Storage\Packs\PackIO;
use StageBridge\Storage\Packs\PackReader;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Prepared, typed indexed lookups.

/** A reference chooses exactly one pack; no redirection or legacy reader. */
final class Store {
	/**
	 * Expected point row, selected by the authenticated application reader.
	 *
	 * @var int
	 */
	private $point = 0;
	/** Shared caller budget.
	 *
	 * @var WorkBudget|null
	 */
	private $budget;
	/**
	 * Charge authenticated JSON reads to the consuming request.
	 *
	 * @param WorkBudget $budget Shared caller allowance.
	 */
	public function bind_reads( WorkBudget $budget ): void {
		$this->budget = $budget;
	}
	/** Request-local callbacks must never outlive the consuming guard. */
	public function clear_reads(): void {
		$this->budget = null;
	}
	/**
	 * Bind a selected point independently of its untrusted logical references.
	 *
	 * @param int $point Selected point ID.
	 */
	public function bind_point( int $point ): void {
		Format::check( $point > 0 );
		$this->point = $point;
	}
	/** Read and record damage for no particular point, as a builder choosing shared content does. */
	public function unbind_point(): void {
		$this->point = 0;
	}

	/** Read check.
	 *
	 * @var (callable():void)|null
	 */
	private $read_check;
	/**
	 * Before read.
	 *
	 * @param (callable():void)|null $check Download pin renewal, cleared after streaming.
	 */
	public function before_read( ?callable $check ): void {
		$this->read_check = $check;
	}
	/** Verify the request still owns its pin before touching another range. */
	private function check_read(): void {
		if ( null !== $this->read_check ) {
			( $this->read_check )(); } }
	/** Db.
	 *
	 * @var \wpdb
	 */
	private $db;
	/** Table.
	 *
	 * @var string
	 */
	private $table;
	/** Io.
	 *
	 * @var PackIO
	 */
	private $io;
	/** Site.
	 *
	 * @var string
	 */
	private $site;
	/** Readers.
	 *
	 * @var array<string,PackReader>
	 */
	private $readers = array();
	/**
	 * Bind the registered dependencies.
	 *
	 * @param \wpdb            $db Coordinator connection.
	 * @param Schema           $schema Coordinator schema.
	 * @param ProtectedStorage $storage Registered local protected root.
	 * @throws \RuntimeException When integrity, ownership or the bounded operation fails.
	 */
	public function __construct( \wpdb $db, Schema $schema, ProtectedStorage $storage ) {
		$this->db    = $db;
		$this->table = $schema->table( 'snapshots' );
		$this->io    = new PackIO( $storage );
		$this->site  = hash( 'sha256', $storage->base() );
	}
	/**
	 * Authenticate an exact sealed object and its point ownership.
	 *
	 * @param array<string,mixed> $ref Chosen ID and pack UUID.
	 * @param int                 $kind Expected kind.
	 * @return array{pack: array<string,mixed>, entry: array<string,mixed>}
	 * @throws CorruptRecoveryCopy When the pack or its indexed entry is missing or damaged.
	 * @throws DatabaseUnavailable When the index cannot be read; nothing is marked damaged then.
	 */
	public function resolve( array $ref, int $kind ): array {
		$this->check_read();
		$trusted = false;
		try {
			Format::hex( $ref['id'] ?? '' );
			Format::check( \StageBridge\Kernel\Uuid::is_valid( $ref['pack'] ?? '' ) );
			$db = $this->db;
			// The creating point may read its own sealed entries; any other point reads a shared
			// entry only through its own reference row. Either point must be complete, and when
			// a point is bound it must be that point. A creator that is gone binds nothing.
			$row = $db->get_row( $db->prepare( 'SELECT p.manifest AS pack_manifest, o.manifest AS object_manifest, p.owner_id, p.job_id, c.snapshot_uuid AS creator_uuid, c.job_id AS creator_job FROM %i AS p INNER JOIN %i AS o ON o.pack_id = p.id AND o.snapshot_type = %s AND o.owner_id = p.owner_id AND o.job_id = p.job_id LEFT JOIN %i AS c ON c.id = p.owner_id AND c.snapshot_type = %s WHERE p.snapshot_type = %s AND p.snapshot_uuid = %s AND p.status = %s AND o.content_id = %s AND o.status <> %s AND ( ( c.status = %s AND (%d = 0 OR c.id = %d) ) OR EXISTS ( SELECT 1 FROM %i AS e INNER JOIN %i AS u ON u.id = e.owner_id AND u.snapshot_type = %s AND u.status = %s WHERE e.snapshot_type = %s AND e.object_id = o.id AND e.pack_id = p.id AND (%d = 0 OR e.owner_id = %d) ) ) LIMIT 1', $this->table, $this->table, 'restore_object', $this->table, 'restore_point', 'restore_pack', $ref['pack'], 'sealed', $ref['id'], 'damaged', 'complete', $this->point, $this->point, $this->table, $this->table, 'restore_point', 'complete', 'restore_entry_reference', $this->point, $this->point ), ARRAY_A );
			if ( '' !== $db->last_error ) {
				// A failed read says nothing about the stored point: retryable, never damage.
				throw new DatabaseUnavailable( 'The restore index could not be read.' );
			}
			Format::check( is_array( $row ) );
			$pack   = json_decode( $row['pack_manifest'], true );
			$object = json_decode( $row['object_manifest'], true );
			Format::check( is_array( $pack ) && is_array( $object ) && is_array( $object['entry'] ?? null ) );
			$entry = $object['entry'];
			Format::check( 1 === $pack['family'] && $pack['site'] === $this->site && ( null === $row['creator_uuid'] || ( $pack['owner'] === $row['creator_uuid'] && (int) $row['creator_job'] === (int) $row['job_id'] ) ) && $pack['uuid'] === $ref['pack'] && $entry['pack'] === $ref['pack'] && $entry['id'] === $ref['id'] && $entry['kind'] === $kind && $object['builder_job'] === (int) $row['job_id'] );
			if ( isset( $ref['sha256'] ) ) {
				Format::check( $ref['sha256'] === $entry['sha256'] );
			}
			if ( isset( $ref['size'] ) ) {
				Format::check( $ref['size'] === $entry['length'] );
			}
			$trusted = true;
			$this->reader( $pack )->validate( $pack );
			$header = Format::parse_entry( $this->io->read( $pack, true, $entry['offset'] - 128, 128 ), $entry['offset'] - 128, $pack['end'], 1 );
			foreach ( array( 'kind', 'id', 'offset', 'length', 'sha256' ) as $field ) {
				Format::check( $entry[ $field ] === $header[ $field ] );
			}
			return array(
				'pack'  => $pack,
				'entry' => $entry,
			);
		} catch ( DatabaseUnavailable $error ) {
			throw $error;
		} catch ( \RuntimeException $error ) {
			$this->report_point();
			if ( $trusted ) {
				$this->report_damage( $ref, true );
			}
			throw new CorruptRecoveryCopy( 'A restore pack or its indexed entry is missing, damaged or unavailable.', 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail, escaped by its consumer.
		}
	}
	/**
	 * Exact authenticated range for a persistent, independently verified copy.
	 *
	 * @param array{pack:array<string,mixed>,entry:array<string,mixed>} $resolved Bound locator.
	 * @param int                                                       $offset Payload-relative offset.
	 * @param int                                                       $length Bounded range length.
	 * @throws CorruptRecoveryCopy When the selected range is unavailable.
	 */
	public function range( array $resolved, int $offset, int $length ): string {
		$this->check_read();
		Format::check( Format::add( $offset, $length ) <= $resolved['entry']['length'] );
		try {
			$bytes = $this->io->read( $resolved['pack'], true, Format::add( $resolved['entry']['offset'], $offset ), $length );
			Format::check( strlen( $bytes ) === $length );
			return $bytes;
		} catch ( \RuntimeException $error ) {
			$this->report_damage( $resolved['entry'], true );
			throw new CorruptRecoveryCopy( 'A restore entry range is unavailable.', 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail.
		}
	}

	/**
	 * Json.
	 *
	 * @param array<string,mixed> $ref Chosen reference.
	 * @param int                 $kind JSON domain.
	 * @return array<string,mixed>
	 * @throws CorruptRecoveryCopy When the bounded operation cannot continue safely.
	 */
	public function json( array $ref, int $kind ): array {
		$resolved = $this->resolve( $ref, $kind );
		$limit    = 2 === $kind ? Format::PACK_DATABASE_CHUNK_BYTES : Format::PACK_METADATA_PAGE_BYTES;
		if ( $resolved['entry']['length'] > $limit ) {
			$this->report_damage( $ref );
			throw new CorruptRecoveryCopy( 'A restore JSON entry exceeds its byte limit.' );
		}
		// A JSON entry is at most one content block: one native hash, no staged partial reads.
		// The read belongs to the caller's bounded unit; the caller yields between units.
		$raw   = '';
		$state = array();
		$done  = $this->consume(
			$resolved,
			$state,
			new WorkBudget( new SystemClock() ),
			static function ( string $bytes ) use ( &$raw ): void {
				$raw .= $bytes;
			}
		);
		Format::check( $done );
		if ( null !== $this->budget ) {
			$this->budget->charge( strlen( $raw ) );
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			$this->report_damage( $ref );
			throw new CorruptRecoveryCopy( 'A restore JSON entry cannot be decoded.' );
		}
		return $data;
	}
	/**
	 * Consume.
	 *
	 * @param array{pack:array<string,mixed>,entry:array<string,mixed>} $resolved Authenticated index result.
	 * @param array<string,mixed>                                       $state Persistent range digest.
	 * @param WorkBudget                                                $budget Request allowance.
	 * @param callable(string):void                                     $write Bounded unpublished sink.
	 * @throws CorruptRecoveryCopy When the bounded operation cannot continue safely.
	 * @throws ReadFailure Internally wraps consumer errors before their original cause is rethrown.
	 */
	public function consume( array $resolved, array &$state, WorkBudget $budget, callable $write ): bool {
		try {
			return $this->reader( $resolved['pack'] )->consume(
				$resolved['pack'],
				$resolved['entry'],
				$state,
				$budget,
				function ( string $bytes ) use ( $write ): void {
					try {
						$this->check_read();
						$write( $bytes );
					} catch ( \RuntimeException $error ) {
						throw new ReadFailure( $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal wrapper, escaped by the authenticated consumer.
					}
				}
			);
		} catch ( ReadFailure $failure ) {
			throw $failure->cause();
		} catch ( \RuntimeException $error ) {
			$this->report_damage( $resolved['entry'] );
			throw new CorruptRecoveryCopy( 'A restore entry failed range or checksum verification.', 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail, escaped by its consumer.
		}
	}

	/** Persist semantic catalogue/root damage without trusting a payload locator. */
	public function mark_point(): void {
		if ( $this->point > 0 ) {
			$this->flag_point( $this->point );
		}
	}

	/**
	 * Record damage while a corruption error is already being reported.
	 *
	 * Best effort: a failed write never replaces the caller's CorruptRecoveryCopy, and the
	 * next read of the same entry detects the damage again.
	 *
	 * @param array<string,mixed> $ref Selected authenticated locator.
	 * @param bool                $pack Whether pack framing or range availability failed.
	 */
	public function report_damage( array $ref, bool $pack = false ): void {
		try {
			$this->damage( $ref, $pack );
		} catch ( \RuntimeException $ignored ) {
			unset( $ignored );
		}
	}

	/** Best effort point damage for paths already reporting corruption. */
	public function report_point(): void {
		try {
			$this->mark_point();
		} catch ( \RuntimeException $ignored ) {
			unset( $ignored );
		}
	}

	/**
	 * Mark the selected indexed entry, its creating point and the bound point that reached it.
	 *
	 * A bound point reaches an entry of its own pack or one its reference row names.
	 * Other points sharing the entry find the damage marker on their next read.
	 *
	 * @param array<string,mixed> $ref Selected authenticated locator.
	 * @param bool                $pack Whether pack framing or range availability failed.
	 * @throws \RuntimeException When the damage cannot be recorded.
	 */
	public function damage( array $ref, bool $pack = false ): void {
		$db = $this->db;
		// Find the entry first, so no UPDATE reads the table it changes (MySQL error 1093).
		$object = $db->get_var( $db->prepare( 'SELECT o.id FROM %i AS o INNER JOIN %i AS p ON p.id = o.pack_id AND p.snapshot_type = %s WHERE o.snapshot_type = %s AND p.snapshot_uuid = %s AND o.content_id = %s AND (%d = 0 OR p.owner_id = %d OR EXISTS (SELECT 1 FROM %i AS e WHERE e.snapshot_type = %s AND e.object_id = o.id AND e.owner_id = %d)) LIMIT 1', $this->table, $this->table, 'restore_pack', 'restore_object', (string) ( $ref['pack'] ?? '' ), (string) ( $ref['id'] ?? '' ), $this->point, $this->point, $this->table, 'restore_entry_reference', $this->point ) );
		Format::check( '' === $db->last_error );
		if ( ! is_numeric( $object ) ) {
			return;
		}
		Format::check( false !== $db->query( $db->prepare( 'UPDATE %i SET status = %s WHERE snapshot_type = %s AND id = %d', $this->table, 'damaged', 'restore_object', (int) $object ) ) );
		if ( $pack ) {
			// The entry found above belongs to this pack, so the bound point reaches it.
			Format::check( false !== $db->query( $db->prepare( 'UPDATE %i SET status = %s WHERE snapshot_type = %s AND snapshot_uuid = %s AND status = %s', $this->table, 'damaged', 'restore_pack', (string) $ref['pack'], 'sealed' ) ) );
		}
		// The creating point, when it still exists, and the bound point that reached the entry.
		$owner = $db->get_var( $db->prepare( 'SELECT owner_id FROM %i WHERE snapshot_type = %s AND snapshot_uuid = %s LIMIT 1', $this->table, 'restore_pack', (string) $ref['pack'] ) );
		Format::check( '' === $db->last_error );
		if ( is_numeric( $owner ) ) {
			$this->flag_point( (int) $owner );
		}
		if ( $this->point > 0 && (string) $this->point !== (string) $owner ) {
			$this->flag_point( $this->point );
		}
		if ( 0 === $this->point ) {
			// Found while building another point: flag the points that reference the entry, a bounded few.
			$users = $db->get_col( $db->prepare( 'SELECT owner_id FROM %i WHERE snapshot_type = %s AND object_id = %d ORDER BY id LIMIT %d', $this->table, 'restore_entry_reference', (int) $object, Format::PACK_INDEX_BATCH ) );
			Format::check( '' === $db->last_error );
			foreach ( $users as $user ) {
				$this->flag_point( (int) $user );
			}
		}
	}

	/**
	 * Set the point summary's damage flag with a read and a conditional update, portable to MySQL 5.5.
	 *
	 * @param int $id Restore point row.
	 * @throws \RuntimeException When the summary cannot be read or saved.
	 */
	private function flag_point( int $id ): void {
		$db = $this->db;
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$old = $db->get_var( $db->prepare( 'SELECT manifest FROM %i WHERE snapshot_type = %s AND id = %d', $this->table, 'restore_point', $id ) );
			Format::check( '' === $db->last_error );
			if ( null === $old ) {
				return;
			}
			$summary = json_decode( (string) $old, true );
			if ( ! is_array( $summary ) ) {
				// Never replace a summary this code cannot read; the object and pack rows carry the damage.
				return;
			}
			if ( true === ( $summary['damage'] ?? null ) ) {
				return;
			}
			$summary['damage'] = true;
			$changed           = $db->query( $db->prepare( 'UPDATE %i SET manifest = %s WHERE snapshot_type = %s AND id = %d AND manifest = %s', $this->table, Catalogue::encode( $summary ), 'restore_point', $id, (string) $old ) );
			Format::check( false !== $changed );
			if ( $changed > 0 ) {
				return;
			}
		}
		throw new \RuntimeException( function_exists( '__' ) ? __( 'The damage to the full backup could not be recorded.', 'stagebridge' ) : 'The damage to the full backup could not be recorded.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail, escaped by its consumer.
	}
	/**
	 * Reader.
	 *
	 * @param array<string,mixed> $pack Indexed descriptor.
	 */
	private function reader( array $pack ): PackReader {
		$key = $pack['owner'];
		if ( ! isset( $this->readers[ $key ] ) ) {
			$this->readers[ $key ] = new PackReader( $this->io, 1, $this->site, $key );
		}
		return $this->readers[ $key ];
	}
	/**
	 * Convert the old name/sha256 call shape to a full logical reference.
	 *
	 * @param string $name UUID:content ID, never a path.
	 * @param string $sha256 Expected raw digest.
	 * @return array<string,mixed>
	 */
	public static function reference( string $name, string $sha256 ): array {
		$parts = explode( ':', $name );
		Format::check( 2 === count( $parts ) );
		return array(
			'pack'   => $parts[0],
			'id'     => $parts[1],
			'sha256' => $sha256,
		);
	}
	/**
	 * Resolve the bounded restore metadata.
	 *
	 * @param array<string,mixed> $entry Verified writer locator.
	 * @return array<string,mixed>
	 */
	public static function locator( array $entry ): array {
		return array(
			'name'   => $entry['pack'] . ':' . $entry['id'],
			'pack'   => $entry['pack'],
			'id'     => $entry['id'],
			'sha256' => $entry['sha256'],
			'size'   => $entry['length'],
		);
	}
}
