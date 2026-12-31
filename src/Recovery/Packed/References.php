<?php
/** Restore point sharing, copy forward decisions and whole pack deletion.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Database\Schema;
use StageBridge\Kernel\Uuid;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Storage\Packs\Format;
use StageBridge\Storage\Packs\PackIO;
use StageBridge\Storage\Packs\BlockDigest;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Prepared, typed and uncached reference rows in the snapshots table.

/**
 * A point that uses an entry of another point's pack records one
 * restore_entry_reference row for it and one restore_pack_reference row for
 * the pack, before any descriptor names it. A point never references its
 * own packs: the point row itself protects them while it exists.
 *
 * Whole pack deletion needs proof that the creating point is gone and that no
 * reference row names the pack. Reference registration and the deletion
 * decision are serialized on the pack row without a transaction: a builder
 * inserts its reference first and then increments the pack's reference
 * revision only while the pack is still sealed, and deletion marks the pack
 * deleting only if that revision is unchanged since its own existence check.
 * Whichever comes second sees the other, so a pack is never deleted under a
 * reference, and a builder whose increment fails removes its reference and
 * writes its own copy instead. A restore_pack row keeps that revision in
 * object_id, which pack rows do not otherwise use.
 */
final class References {
	/** Live share below which needed entries are copied into the new point's pack. */
	public const COPY_FORWARD_LIVE_RATIO = 0.5;
	/** Pack rows examined by one reclamation query. */
	private const RECLAIM_BATCH = 50;
	/** Db.
	 *
	 * @var \wpdb
	 */
	private $db;
	/** Snapshots table.
	 *
	 * @var string
	 */
	private $table;
	/** Io.
	 *
	 * @var PackIO
	 */
	private $io;
	/** Registered site identity.
	 *
	 * @var string
	 */
	private $site;
	/** Completed live share decisions of this request, by pack row and revision.
	 *
	 * @var array<string,bool>
	 */
	private $live = array();
	/** Pack references this request already holds, by point and pack row.
	 *
	 * @var array<string,bool>
	 */
	private $packs = array();
	/** Damage recording.
	 *
	 * @var Store|null
	 */
	private $store;
	/**
	 * Bind the registered dependencies.
	 *
	 * @param \wpdb            $db Coordinator connection.
	 * @param Schema           $schema Coordinator schema.
	 * @param ProtectedStorage $storage Registered local protected root.
	 * @param Store|null       $store Damage recording for the points that use an entry.
	 */
	public function __construct( \wpdb $db, Schema $schema, ProtectedStorage $storage, ?Store $store = null ) {
		$this->store = $store;
		$this->db    = $db;
		$this->table = $schema->table( 'snapshots' );
		$this->io    = new PackIO( $storage );
		$this->site  = hash( 'sha256', $storage->base() );
	}

	/** Sealed, undamaged entries with their pack and the point that made it. */
	private const FOUND = 'SELECT o.id AS object_row, o.snapshot_uuid AS object_uuid, o.content_id AS content, o.manifest AS object_manifest, p.id AS pack_row, p.snapshot_uuid AS pack_uuid, p.manifest AS pack_manifest, p.owner_id AS creator, p.job_id AS pack_job, p.object_id AS revision, c.status AS creator_status, c.snapshot_uuid AS creator_uuid, c.job_id AS creator_job FROM %i AS o INNER JOIN %i AS p ON p.id = o.pack_id AND p.snapshot_type = %s AND p.status = %s AND p.owner_id = o.owner_id AND p.job_id = o.job_id LEFT JOIN %i AS c ON c.id = p.owner_id AND c.snapshot_type = %s WHERE o.snapshot_type = %s AND o.status <> %s';
	/** Most entries looked up, or recorded as used, with one statement. */
	private const GROUP = 100;

	/**
	 * The newest sealed, undamaged instance of some content, or null.
	 *
	 * @param string      $id Full content ID.
	 * @param int         $kind Expected kind.
	 * @param int         $length Expected payload length.
	 * @param string|null $pack Required pack UUID, for an entry a previous list names.
	 * @return array<string,mixed>|null Pack descriptor, entry locator and binding rows.
	 * @throws DatabaseUnavailable When the index cannot be read.
	 */
	public function candidate( string $id, int $kind, int $length, ?string $pack = null ): ?array {
		Format::hex( $id );
		$db   = $this->db;
		$sql  = self::FOUND . ' AND o.content_id = %s';
		$args = array_merge( $this->found_args(), array( $id ) );
		if ( null !== $pack ) {
			$sql   .= ' AND p.snapshot_uuid = %s';
			$args[] = $pack;
		}
		$row = $db->get_row( $db->prepare( $sql . ' ORDER BY o.id DESC LIMIT 1', ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed predicates and placeholders only.
		if ( $this->failed() ) {
			throw new DatabaseUnavailable( 'The restore index could not be read.' );
		}
		return is_array( $row ) ? $this->checked( $row, $id, $kind, $length ) : null;
	}

	/**
	 * The candidate() of many entries earlier lists name, each in the pack its list names, with one query for each group.
	 *
	 * @param array<string,array{id:string,kind:int,length:int,pack:string}> $wanted What is wanted, by any key.
	 * @return array<string,array<string,mixed>> What was found, by the same keys.
	 * @throws DatabaseUnavailable When the index cannot be read.
	 */
	public function candidates( array $wanted ): array {
		$db    = $this->db;
		$found = array();
		foreach ( array_chunk( $wanted, self::GROUP, true ) as $group ) {
			$ids   = array_values( array_unique( array_column( $group, 'id' ) ) );
			$packs = array_values( array_unique( array_column( $group, 'pack' ) ) );
			array_map( array( Format::class, 'hex' ), $ids );
			$sql  = self::FOUND . ' AND o.content_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%s' ) ) . ') AND p.snapshot_uuid IN (' . implode( ', ', array_fill( 0, count( $packs ), '%s' ) ) . ') ORDER BY o.id DESC';
			$rows = $db->get_results( $db->prepare( $sql, ...array_merge( $this->found_args(), $ids, $packs ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed predicates and placeholders only.
			if ( $this->failed() || ! is_array( $rows ) ) {
				throw new DatabaseUnavailable( 'The restore index could not be read.' );
			}
			$newest = array();
			foreach ( $rows as $row ) {
				$newest[ $row['content'] . ':' . $row['pack_uuid'] ] = $newest[ $row['content'] . ':' . $row['pack_uuid'] ] ?? $row;
			}
			foreach ( $group as $key => $one ) {
				$row   = $newest[ $one['id'] . ':' . $one['pack'] ] ?? null;
				$entry = null === $row ? null : $this->checked( $row, $one['id'], $one['kind'], $one['length'] );
				if ( null !== $entry ) {
					$found[ $key ] = $entry;
				}
			}
		}
		return $found;
	}

	/**
	 * Which of these contents some backup may hold. For the others candidate() has no answer either.
	 *
	 * @param string[] $ids Full content IDs.
	 * @return array<string,true>
	 * @throws DatabaseUnavailable When the index cannot be read.
	 */
	public function known( array $ids ): array {
		$db    = $this->db;
		$known = array();
		foreach ( array_chunk( array_values( $ids ), self::GROUP ) as $group ) {
			array_map( array( Format::class, 'hex' ), $group );
			$found = $db->get_col( $db->prepare( 'SELECT DISTINCT content_id FROM %i WHERE snapshot_type = %s AND content_id IN (' . implode( ', ', array_fill( 0, count( $group ), '%s' ) ) . ')', $this->table, 'restore_object', ...$group ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders only.
			if ( $this->failed() ) {
				throw new DatabaseUnavailable( 'The restore index could not be read.' );
			}
			$known += array_fill_keys( array_map( 'strval', $found ), true );
		}
		return $known;
	}

	/**
	 * Values of the placeholders of FOUND.
	 *
	 * @return list<string>
	 */
	private function found_args(): array {
		return array( $this->table, $this->table, 'restore_pack', 'sealed', $this->table, 'restore_point', 'restore_object', 'damaged' );
	}

	/**
	 * An index row as a candidate, or null when it does not hold together.
	 *
	 * @param array<string,mixed> $row    Row of FOUND.
	 * @param string              $id     Full content ID.
	 * @param int                 $kind   Expected kind.
	 * @param int                 $length Expected payload length.
	 * @return array<string,mixed>|null
	 */
	private function checked( array $row, string $id, int $kind, int $length ): ?array {
		$descriptor = json_decode( (string) $row['pack_manifest'], true );
		$object     = json_decode( (string) $row['object_manifest'], true );
		if ( ! is_array( $descriptor ) || ! is_array( $object ) || ! is_array( $object['entry'] ?? null ) ) {
			return null;
		}
		$entry = $object['entry'];
		$bound = 1 === ( $descriptor['family'] ?? null ) && ( $descriptor['site'] ?? null ) === $this->site && ( $descriptor['uuid'] ?? null ) === $row['pack_uuid'] && 'sealed' === ( $descriptor['phase'] ?? null )
			&& ( $entry['pack'] ?? null ) === $row['pack_uuid'] && ( $entry['id'] ?? null ) === $id && ( $entry['kind'] ?? null ) === $kind && ( $entry['length'] ?? null ) === $length
			&& ( $object['builder_job'] ?? null ) === (int) $row['pack_job']
			&& ( null === $row['creator_uuid'] || ( $row['creator_uuid'] === $descriptor['owner'] && (int) $row['creator_job'] === (int) $row['pack_job'] ) );
		if ( ! $bound || ! is_string( $entry['sha256'] ?? null ) || Format::restore_id( $kind, $entry['sha256'] ) !== $id ) {
			// An inconsistent index row is never chosen; the caller writes its own copy.
			return null;
		}
		return array(
			'pack'           => $descriptor,
			'entry'          => $entry,
			'object_row'     => (int) $row['object_row'],
			'object_uuid'    => (string) $row['object_uuid'],
			'pack_row'       => (int) $row['pack_row'],
			'revision'       => (int) $row['revision'],
			'creator'        => (int) $row['creator'],
			'creator_status' => null === $row['creator_status'] ? null : (string) $row['creator_status'],
		);
	}

	/**
	 * Whether the old pack is used densely enough to reference in place.
	 *
	 * Live bytes are 128 plus the payload length of each distinct entry some
	 * reference row names, over the pack's total entry bytes. Incomplete builds'
	 * references count as live. A complete creating point uses all of its pack.
	 * A query error supplies no ratio and stops the build step as retryable.
	 *
	 * @param array<string,mixed> $found A candidate().
	 * @throws DatabaseUnavailable When the reference rows cannot be read.
	 */
	public function dense( array $found ): bool {
		if ( 'complete' === $found['creator_status'] ) {
			return true;
		}
		$key = $found['pack_row'] . ':' . $found['revision'];
		if ( isset( $this->live[ $key ] ) ) {
			return $this->live[ $key ];
		}
		$total = $found['pack']['entry_bytes'] ?? null;
		Format::check( is_int( $total ) && $total > 0 );
		$db    = $this->db;
		$live  = 0;
		$after = 0;
		$seen  = 0;
		do {
			$row = $db->get_row( $db->prepare( 'SELECT COUNT(*) AS n, COALESCE(MAX(b.id), 0) AS last, COALESCE(SUM(CASE WHEN b.used = 1 THEN 128 + b.size_bytes ELSE 0 END), 0) AS bytes FROM (SELECT o.id, o.size_bytes, EXISTS (SELECT 1 FROM %i AS r WHERE r.snapshot_type = %s AND r.object_id = o.id) AS used FROM %i AS o WHERE o.snapshot_type = %s AND o.pack_id = %d AND o.id > %d ORDER BY o.id LIMIT %d) AS b', $this->table, 'restore_entry_reference', $this->table, 'restore_object', $found['pack_row'], $after, Format::PACK_INDEX_BATCH ), ARRAY_A );
			if ( $this->failed() || ! is_array( $row ) || ! is_numeric( $row['n'] ) ) {
				// Never read a failed query as zero live bytes.
				throw new DatabaseUnavailable( 'The restore references could not be read.' );
			}
			$count = (int) $row['n'];
			$live += (int) $row['bytes'];
			$after = (int) $row['last'];
			$seen += $count;
			Format::check( $seen <= Format::PACK_MAX_ENTRIES );
			$more = Format::PACK_INDEX_BATCH === $count;
		} while ( $more );
		$dense              = ! ( $live < self::COPY_FORWARD_LIVE_RATIO * $total );
		$this->live[ $key ] = $dense;
		return $dense;
	}

	/**
	 * Whether the file of a sealed pack is on disk with its full size.
	 *
	 * A pack that is not there is not recorded as damage: the backup only writes its own copy of the content.
	 *
	 * @param array<string,mixed> $pack The pack of a candidate().
	 */
	public function present( array $pack ): bool {
		try {
			return is_int( $pack['size'] ?? null ) && $this->io->size( $pack, true ) === $pack['size'];
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Record that a point uses an entry, before any descriptor names it.
	 *
	 * @param int                 $point Building point row.
	 * @param string              $uuid Building point UUID.
	 * @param array<string,mixed> $found A candidate().
	 * @return bool False when the pack is being deleted; the caller writes its own copy.
	 * @throws DatabaseUnavailable When a reference cannot be recorded or read back.
	 */
	public function register( int $point, string $uuid, array $found ): bool {
		if ( $found['creator'] === $point ) {
			// The building point's own sealed pack: its point row protects it.
			return true;
		}
		$pack_key = $point . ':' . $found['pack_row'];
		if ( isset( $this->packs[ $pack_key ] ) ) {
			// This point's pack reference, registered and confirmed under a sealed pack earlier in
			// this request, already makes every deletion decision on the pack see a reference.
			$this->insert( 'restore_entry_reference', Uuid::derive( $uuid, 'restore-entry-reference-v2:' . $found['object_uuid'] ), $point, $found['pack_row'], $found['object_row'], $found['entry']['id'] );
			return true;
		}
		$linked  = $this->insert( 'restore_pack_reference', Uuid::derive( $uuid, 'restore-pack-reference-v2:' . $found['pack']['uuid'] ), $point, $found['pack_row'], 0, '' );
		$created = $this->insert( 'restore_entry_reference', Uuid::derive( $uuid, 'restore-entry-reference-v2:' . $found['object_uuid'] ), $point, $found['pack_row'], $found['object_row'], $found['entry']['id'] );
		$db      = $this->db;
		// Inserted first, then the revision moves only while the pack is still sealed.
		$moved = $db->query( $db->prepare( 'UPDATE %i SET object_id = object_id + 1 WHERE snapshot_type = %s AND id = %d AND status = %s', $this->table, 'restore_pack', $found['pack_row'], 'sealed' ) );
		if ( false === $moved || $this->failed() ) {
			throw new DatabaseUnavailable( 'The restore reference could not be recorded.' );
		}
		if ( 1 !== $moved ) {
			// Deletion already decided on this pack. A reference this call created never protected it.
			$removed = array();
			if ( $created ) {
				$removed['restore_entry_reference'] = Uuid::derive( $uuid, 'restore-entry-reference-v2:' . $found['object_uuid'] );
			}
			if ( $linked ) {
				$removed['restore_pack_reference'] = Uuid::derive( $uuid, 'restore-pack-reference-v2:' . $found['pack']['uuid'] );
			}
			foreach ( $removed as $type => $row ) {
				$gone = $db->query( $db->prepare( 'DELETE FROM %i WHERE snapshot_type = %s AND snapshot_uuid = %s AND owner_id = %d', $this->table, $type, $row, $point ) );
				if ( false === $gone || $this->failed() ) {
					// A leftover row only protects the pack longer; the point's deletion removes it.
					throw new DatabaseUnavailable( 'The restore reference could not be removed.' );
				}
			}
			return false;
		}
		$this->packs[ $pack_key ] = true;
		return true;
	}

	/**
	 * The same as register() for many entries, with one statement for each group.
	 *
	 * The first entry of each pack goes through register(), which holds the pack against deletion or finds that it is
	 * being deleted. After that no deletion can decide on the pack, so the others only need their own rows.
	 *
	 * @param int                               $point Building point row.
	 * @param string                            $uuid Building point UUID.
	 * @param array<string,array<string,mixed>> $found candidates(), by any key.
	 * @return array<string,bool> Whether the entry may be used, by the same keys.
	 * @throws DatabaseUnavailable When a reference cannot be recorded or read back.
	 */
	public function register_many( int $point, string $uuid, array $found ): array {
		$used = array();
		$gone = array();
		$rows = array();
		foreach ( $found as $key => $one ) {
			$pack = $one['pack_row'];
			if ( isset( $gone[ $pack ] ) ) {
				$used[ $key ] = false;
				continue;
			}
			if ( $one['creator'] === $point || ! isset( $this->packs[ $point . ':' . $pack ] ) ) {
				$used[ $key ] = $this->register( $point, $uuid, $one );
				if ( ! $used[ $key ] ) {
					$gone[ $pack ] = true;
				}
				continue;
			}
			// Two files with the same bytes use one entry, so one row.
			$rows[ Uuid::derive( $uuid, 'restore-entry-reference-v2:' . $one['object_uuid'] ) ] = $one;
			$used[ $key ] = true;
		}
		foreach ( array_chunk( $rows, self::GROUP, true ) as $group ) {
			$this->insert_entries( $point, $group );
		}
		return $used;
	}

	/**
	 * Insert entry references, or authenticate those an earlier attempt inserted, as insert() does for one.
	 *
	 * @param int                               $point Using point row.
	 * @param array<string,array<string,mixed>> $rows  Candidates by reference UUID.
	 * @throws DatabaseUnavailable When a row cannot be written or read back.
	 */
	private function insert_entries( int $point, array $rows ): void {
		$db   = $this->db;
		$now  = UtcDatetime::format( time() );
		$args = array( $this->table );
		foreach ( $rows as $uuid => $one ) {
			array_push( $args, $uuid, 'restore_entry_reference', $point, $one['pack_row'], $one['object_row'], $one['entry']['id'], 'active', '{}', $now );
		}
		$result = $db->query( $db->prepare( 'INSERT IGNORE INTO %i (snapshot_uuid, snapshot_type, owner_id, pack_id, object_id, content_id, status, manifest, created_at) VALUES ' . implode( ', ', array_fill( 0, count( $rows ), '(%s, %s, %d, %d, %d, %s, %s, %s, %s)' ) ), ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- One fixed tuple of placeholders per row.
		if ( false === $result || $this->failed() ) {
			throw new DatabaseUnavailable( 'The restore reference could not be recorded.' );
		}
		if ( count( $rows ) === $result ) {
			return;
		}
		$stored = $db->get_results( $db->prepare( 'SELECT snapshot_uuid, snapshot_type, owner_id, pack_id, object_id, content_id FROM %i WHERE snapshot_uuid IN (' . implode( ', ', array_fill( 0, count( $rows ), '%s' ) ) . ')', $this->table, ...array_keys( $rows ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- One placeholder per row.
		if ( $this->failed() || ! is_array( $stored ) ) {
			throw new DatabaseUnavailable( 'The restore reference could not be read.' );
		}
		$stored = array_column( $stored, null, 'snapshot_uuid' );
		foreach ( $rows as $uuid => $one ) {
			// A derived UUID collision, or a row the server left out, fails closed.
			$row = $stored[ $uuid ] ?? null;
			Format::check( is_array( $row ) && 'restore_entry_reference' === $row['snapshot_type'] && (int) $row['owner_id'] === $point && (int) $row['pack_id'] === $one['pack_row'] && (int) $row['object_id'] === $one['object_row'] && $row['content_id'] === $one['entry']['id'] );
		}
	}

	/**
	 * Remove one bounded batch of a deleting point's references, entries before packs.
	 *
	 * Deletion reads only these rows, never the point's root or pages.
	 *
	 * @param int $point Point row being deleted.
	 * @return bool Whether no reference of the point remains.
	 * @throws DatabaseUnavailable When rows cannot be removed; the rest stay protective.
	 */
	public function release( int $point ): bool {
		$db = $this->db;
		foreach ( array( 'restore_entry_reference', 'restore_pack_reference' ) as $type ) {
			$deleted = $db->query( $db->prepare( 'DELETE FROM %i WHERE snapshot_type = %s AND owner_id = %d ORDER BY id LIMIT %d', $this->table, $type, $point, Format::PACK_INDEX_BATCH ) );
			if ( false === $deleted || $this->failed() ) {
				throw new DatabaseUnavailable( 'The restore references could not be removed.' );
			}
			if ( $deleted > 0 ) {
				return false;
			}
		}
		$left = $db->get_var( $db->prepare( 'SELECT id FROM %i WHERE snapshot_type IN (%s, %s) AND owner_id = %d LIMIT 1', $this->table, 'restore_entry_reference', 'restore_pack_reference', $point ) );
		if ( $this->failed() ) {
			throw new DatabaseUnavailable( 'The restore references could not be read.' );
		}
		return null === $left;
	}

	/**
	 * Authenticate an existing entry's bytes before a newly hashed source selects it.
	 *
	 * The saved state names the object and pack it belongs to. State left by
	 * another candidate is discarded and verification starts over. Damage is
	 * recorded, through Store::damage(), only when bytes were read and their
	 * entry header or payload digest does not match. A read that fails is
	 * treated as unavailable: the caller writes its own copy, nothing is marked.
	 *
	 * @param array<string,mixed>           $found A candidate().
	 * @param array<string,mixed>           $state Resumable hash state, saved by the caller between requests.
	 * @param \StageBridge\Files\WorkBudget $budget Request allowance.
	 * @return bool|null True when verified, null for a budget yield, false when damaged or unreadable.
	 */
	public function verify( array $found, array &$state, \StageBridge\Files\WorkBudget $budget ): ?bool {
		$pack  = $found['pack'];
		$entry = $found['entry'];
		if ( ( $state['object'] ?? null ) !== $found['object_row'] || ( $state['pack'] ?? null ) !== $pack['uuid'] || ! is_array( $state['hash'] ?? null ) ) {
			$state = array(
				'object' => $found['object_row'],
				'pack'   => $pack['uuid'],
				'hash'   => ( new BlockDigest( $entry['length'] ) )->state(),
			);
		}
		if ( $budget->charged() > 0 && $budget->exhausted() ) {
			return null;
		}
		$hash = new BlockDigest( $entry['length'], $state['hash'] );
		if ( 0 === $hash->offset() ) {
			$header = $this->range( $pack, $entry['offset'] - 128, 128 );
			if ( null === $header ) {
				return false;
			}
			try {
				$actual = Format::parse_entry( $header, $entry['offset'] - 128, (int) $pack['end'], 1 );
				$same   = true;
				foreach ( array( 'kind', 'id', 'offset', 'length', 'sha256' ) as $field ) {
					$same = $same && $actual[ $field ] === $entry[ $field ];
				}
			} catch ( \RuntimeException $e ) {
				$same = false;
			}
			if ( ! $same ) {
				$this->damaged( $found, true );
				return false;
			}
		}
		$worked = false;
		while ( ! $hash->done() ) {
			if ( $worked && $budget->exhausted() ) {
				return null;
			}
			$take  = $hash->take();
			$bytes = $this->range( $pack, Format::add( $entry['offset'], $hash->offset() ), $take );
			if ( null === $bytes ) {
				return false;
			}
			$hash->update( $bytes );
			$state['hash'] = $hash->state();
			$budget->charge( $take );
			$worked = true;
		}
		if ( ! hash_equals( $entry['sha256'], $hash->digest() ) ) {
			$this->damaged( $found, false );
			return false;
		}
		return true;
	}

	/**
	 * An exact range of a sealed pack, or null when it cannot be read.
	 *
	 * @param array<string,mixed> $pack Descriptor.
	 * @param int                 $offset Offset.
	 * @param int                 $length Length.
	 */
	private function range( array $pack, int $offset, int $length ): ?string {
		try {
			$bytes = $this->io->read( $pack, true, $offset, $length );
		} catch ( \RuntimeException $e ) {
			return null;
		}
		return strlen( $bytes ) === $length ? $bytes : null;
	}

	/**
	 * Record authenticated damage of a candidate for its entry and the points that use it.
	 *
	 * @param array<string,mixed> $found A candidate().
	 * @param bool                $framing Whether the entry header itself failed.
	 */
	private function damaged( array $found, bool $framing ): void {
		if ( null === $this->store ) {
			return;
		}
		$this->store->unbind_point();
		$this->store->report_damage(
			array(
				'pack' => $found['pack']['uuid'],
				'id'   => $found['entry']['id'],
			),
			$framing
		);
	}

	/**
	 * Delete whole packs that no point uses any more, in bounded batches.
	 *
	 * A pack is deleted only when its creating point row is gone and no
	 * reference row names it. The deleting status is the durable receipt that
	 * authorizes the unlink, so a crash after the unlink accepts the absence.
	 * Unknown files are never touched: only registered pack names are removed.
	 *
	 * @param callable():bool $more Whether this request may continue.
	 * @return array{files: int, done: bool, deferred: int} Pack files removed, whether nothing is left to examine and packs left for a later attempt.
	 * @throws DatabaseUnavailable When a query fails; everything not yet removed stays.
	 */
	public function reclaim( callable $more ): array {
		$db       = $this->db;
		$removed  = 0;
		$deferred = 0;
		$after    = 0;
		$this->release_orphans();
		do {
			$rows = $db->get_results( $db->prepare( 'SELECT p.id, p.snapshot_uuid, p.status, p.object_id AS revision, p.manifest FROM %i AS p LEFT JOIN %i AS c ON c.id = p.owner_id AND c.snapshot_type = %s WHERE p.snapshot_type = %s AND p.id > %d AND c.id IS NULL ORDER BY p.id LIMIT %d', $this->table, $this->table, 'restore_point', 'restore_pack', $after, self::RECLAIM_BATCH ), ARRAY_A );
			if ( $this->failed() || ! is_array( $rows ) ) {
				throw new DatabaseUnavailable( 'The restore packs could not be read.' );
			}
			foreach ( $rows as $row ) {
				if ( ! $more() ) {
					return array(
						'files'    => $removed,
						'done'     => false,
						'deferred' => $deferred,
					);
				}
				$after = (int) $row['id'];
				try {
					$removed += $this->reclaim_pack( $row );
				} catch ( \RuntimeException $e ) {
					// This pack stays, deleting or not, for a later cleanup. The others continue.
					++$deferred;
				}
			}
			$full = self::RECLAIM_BATCH === count( $rows );
		} while ( $full );
		return array(
			'files'    => $removed,
			'done'     => true,
			'deferred' => $deferred,
		);
	}

	/**
	 * Remove one bounded batch of references whose point row no longer exists.
	 *
	 * A point row is created before its builder registers any reference, and point
	 * deletion releases references before the row goes, so such rows are left only
	 * when something else removed a point row, as the one time storage reset does.
	 * They protect nothing that any point can read.
	 *
	 * @throws DatabaseUnavailable When the rows cannot be read or removed.
	 */
	private function release_orphans(): void {
		$db = $this->db;
		// The points are few and their references many. The point IDs bound the index ranges read below, so
		// only references outside every point are visited, instead of every reference of every point.
		$points = array_map( 'intval', $db->get_col( $db->prepare( 'SELECT id FROM %i WHERE snapshot_type = %s', $this->table, 'restore_point' ) ) );
		if ( $this->failed() ) {
			throw new DatabaseUnavailable( 'The restore references could not be read.' );
		}
		$outside = array() === $points ? '' : ' AND r.owner_id NOT IN (' . implode( ', ', array_fill( 0, count( $points ), '%d' ) ) . ')';
		// The anti join stays: a point created after the IDs above were read keeps its references.
		$ids = $db->get_col( $db->prepare( 'SELECT r.id FROM %i AS r LEFT JOIN %i AS p ON p.id = r.owner_id AND p.snapshot_type = %s WHERE r.snapshot_type IN (%s, %s)' . $outside . ' AND p.id IS NULL LIMIT %d', ...array_merge( array( $this->table, $this->table, 'restore_point', 'restore_entry_reference', 'restore_pack_reference' ), $points, array( Format::PACK_INDEX_BATCH ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed clause with one %d placeholder per ID.
		if ( $this->failed() ) {
			throw new DatabaseUnavailable( 'The restore references could not be read.' );
		}
		if ( array() === $ids ) {
			return;
		}
		$ids  = array_map( 'intval', $ids );
		$sql  = 'DELETE FROM %i WHERE snapshot_type IN (%s, %s) AND id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')';
		$gone = $db->query( $db->prepare( $sql, $this->table, 'restore_entry_reference', 'restore_pack_reference', ...$ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed clause with one %d placeholder per ID.
		if ( false === $gone || $this->failed() ) {
			throw new DatabaseUnavailable( 'The restore references could not be removed.' );
		}
	}

	/**
	 * Decide and continue the deletion of one creatorless pack.
	 *
	 * @param array<string,mixed> $row Pack row.
	 * @return int Files removed.
	 * @throws DatabaseUnavailable When a query fails.
	 */
	private function reclaim_pack( array $row ): int {
		$db   = $this->db;
		$pack = (int) $row['id'];
		if ( 'deleting' !== $row['status'] ) {
			$used = $db->get_var( $db->prepare( 'SELECT id FROM %i WHERE snapshot_type IN (%s, %s) AND pack_id = %d LIMIT 1', $this->table, 'restore_pack_reference', 'restore_entry_reference', $pack ) );
			if ( $this->failed() ) {
				throw new DatabaseUnavailable( 'The restore references could not be read.' );
			}
			if ( null !== $used ) {
				// Any retained reference preserves the whole pack, unused entries included.
				return 0;
			}
			$marked = $db->query( $db->prepare( 'UPDATE %i SET status = %s WHERE snapshot_type = %s AND id = %d AND status = %s AND object_id = %d', $this->table, 'deleting', 'restore_pack', $pack, $row['status'], (int) $row['revision'] ) );
			if ( false === $marked || $this->failed() ) {
				throw new DatabaseUnavailable( 'The restore pack could not be marked for deletion.' );
			}
			if ( 1 !== $marked ) {
				// A builder registered a reference meanwhile: keep the pack.
				return 0;
			}
		}
		$descriptor = json_decode( (string) $row['manifest'], true );
		$removed    = 0;
		if ( is_array( $descriptor ) && 1 === ( $descriptor['family'] ?? null ) && ( $descriptor['uuid'] ?? null ) === $row['snapshot_uuid'] && ( $descriptor['site'] ?? null ) === $this->site ) {
			foreach ( array( true, false ) as $sealed ) {
				if ( null !== $this->io->size( $descriptor, $sealed ) ) {
					$this->io->discard( $descriptor, $sealed );
					++$removed;
				}
			}
		} else {
			// Never follow an unreadable or foreign descriptor to a file: keep the row for inspection.
			return 0;
		}
		// References left by a builder whose revision increment failed never protected this pack.
		foreach ( array( 'restore_object', 'restore_pending_object', 'restore_entry_reference', 'restore_pack_reference' ) as $type ) {
			do {
				$deleted = $db->query( $db->prepare( 'DELETE FROM %i WHERE snapshot_type = %s AND pack_id = %d ORDER BY id LIMIT %d', $this->table, $type, $pack, Format::PACK_INDEX_BATCH ) );
				if ( false === $deleted || $this->failed() ) {
					throw new DatabaseUnavailable( 'The restore pack index could not be removed.' );
				}
			} while ( Format::PACK_INDEX_BATCH === $deleted );
		}
		$db->query( $db->prepare( 'DELETE FROM %i WHERE snapshot_type = %s AND id = %d AND status = %s', $this->table, 'restore_pack', $pack, 'deleting' ) );
		if ( $this->failed() ) {
			throw new DatabaseUnavailable( 'The restore pack row could not be removed.' );
		}
		return $removed;
	}

	/**
	 * Whether the last statement on the coordinator connection failed.
	 *
	 * @phpstan-impure
	 */
	private function failed(): bool {
		$this->error = (string) $this->db->last_error;
		return '' !== $this->error;
	}
	/** Last statement error read by failed().
	 *
	 * @var string
	 */
	private $error = '';

	/**
	 * Insert a reference row, or authenticate the one an earlier attempt inserted.
	 *
	 * @param string $type Reference type.
	 * @param string $uuid Deterministic reference UUID.
	 * @param int    $point Using point row.
	 * @param int    $pack Pack row.
	 * @param int    $entry Object row, or zero for a pack reference.
	 * @param string $content Full content ID, or empty for a pack reference.
	 * @return bool Whether this call created the row.
	 * @throws DatabaseUnavailable When the row cannot be written or does not match.
	 */
	private function insert( string $type, string $uuid, int $point, int $pack, int $entry, string $content ): bool {
		$db     = $this->db;
		$result = $db->query( $db->prepare( 'INSERT IGNORE INTO %i (snapshot_uuid, snapshot_type, owner_id, pack_id, object_id, content_id, status, manifest, created_at) VALUES (%s, %s, %d, %d, %d, %s, %s, %s, %s)', $this->table, $uuid, $type, $point, $pack, $entry, $content, 'active', '{}', UtcDatetime::format( time() ) ) );
		if ( false === $result || $this->failed() ) {
			throw new DatabaseUnavailable( 'The restore reference could not be recorded.' );
		}
		if ( 1 === $result ) {
			return true;
		}
		$row = $db->get_row( $db->prepare( 'SELECT snapshot_type, owner_id, pack_id, object_id, content_id FROM %i WHERE snapshot_uuid = %s', $this->table, $uuid ), ARRAY_A );
		if ( $this->failed() ) {
			throw new DatabaseUnavailable( 'The restore reference could not be read.' );
		}
		// A derived UUID collision fails closed instead of aliasing two references.
		Format::check( is_array( $row ) && $row['snapshot_type'] === $type && (int) $row['owner_id'] === $point && (int) $row['pack_id'] === $pack && (int) $row['object_id'] === $entry && $row['content_id'] === $content );
		return false;
	}
}
