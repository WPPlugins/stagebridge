<?php
/** Durable bounded restore work in job_items.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Database\Schema;
use StageBridge\Kernel\Uuid;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Storage\Packs\Format;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Prepared, uncached durable work rows.

/** No recovery payload is used to choose a database or a storage root. */
class WorkRows {
	/**
	 * Largest batched INSERT, in bytes of escaped SQL, well below MySQL 5.5's default 1 MiB max_allowed_packet.
	 * A single tuple larger than this is sent alone.
	 */
	const STATEMENT_BYTES = 262144;
	/**
	 * Largest INSERT that holds a single tuple, in bytes of escaped SQL as sent: 1 MiB minus 32 KiB,
	 * below MySQL 5.5's default 1 MiB max_allowed_packet. put_many refuses a longer one.
	 */
	const TUPLE_BYTES = 1015808;
	/**
	 * Escaped bytes a staged database row may take inside its tuple. The remaining 8 KiB covers the
	 * INSERT clause, the identity, the ordinal wrapper and the other columns. Row admission bounds a
	 * row by this value, counting seven bytes per input byte: a control byte is \u0001 in JSON and
	 * \\u0001 once escaped for SQL, and a % is staged as \u0025, \\u0025 once escaped. A row over
	 * it is saved in parts (see LocalDatabase::large_plan()), never staged.
	 */
	const ROW_BYTES = 1007616;
	/**
	 * Most rows one batched UPDATE, or one deferred buffer, holds.
	 */
	const BATCH_ROWS = 100;
	/**
	 * Deferred list entries and done marks, in the order they were made.
	 *
	 * Every other mutation flushes them first, so the durable writes keep their
	 * program order and are only coalesced. A read that could see them flushes
	 * first, or, for child(), leaves out the rows whose deferred mark moves them.
	 *
	 * @var list<array{0:string,1:string,2:array<string,mixed>}>
	 */
	private $deferred_puts = array();
	/**
	 * Deferred saves keyed by row ID.
	 *
	 * @var array<int,array{parent:int,from:string,status:string,data:array<string,mixed>}>
	 */
	private $deferred_saves = array();
	/**
	 * Encoded bytes held in the deferred buffer.
	 *
	 * @var int
	 */
	private $deferred_bytes = 0;
	/**
	 * Files of one folder read ahead for child(), in name order, and whether they are the last of it.
	 *
	 * Only the request that holds the job writes these rows, and each write below keeps the list true: a row
	 * that gets another state leaves it, and anything that could add or change one of its rows drops it.
	 *
	 * @var array{parent:int,rows:array<int,array<string,mixed>>,last:bool}|null
	 */
	private $ahead;
	/**
	 * Runs before deferred rows are written, so what they name is stored first.
	 *
	 * @var callable():void|null
	 */
	private $before_flush;
	/**
	 * Current request's mutation fence.
	 *
	 * @var \StageBridge\Storage\Packs\RequestGuard|null
	 */
	private $guard;
	/**
	 * Bind the current request mutation fence.
	 *
	 * @param \StageBridge\Storage\Packs\RequestGuard $guard Held attempt.
	 */
	public function bind( \StageBridge\Storage\Packs\RequestGuard $guard ): void {
		$this->guard = $guard;
	}
	/**
	 * Do something before every write of deferred rows.
	 *
	 * @param callable():void $work Stores what the rows name.
	 */
	public function before_flush( callable $work ): void {
		$this->before_flush = $work;
	}
	/** Recheck ownership immediately before a work-row mutation. */
	private function check(): void {
		if ( null !== $this->guard ) {
			$this->guard->check(); } }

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
	/** Job.
	 *
	 * @var int
	 */
	private $job;
	/** Operation.
	 *
	 * @var string
	 */
	private $operation;
	/**
	 * Bind the registered dependencies.
	 *
	 * @param \wpdb  $db Coordinator connection.
	 * @param Schema $schema Coordinator tables.
	 * @param int    $job Owning job.
	 * @param string $operation Job operation UUID.
	 */
	public function __construct( \wpdb $db, Schema $schema, int $job, string $operation ) {
		$this->db        = $db;
		$this->table     = $schema->table( 'job_items' );
		$this->job       = $job;
		$this->operation = $operation;
	}
	/**
	 * Idempotent insertion compares the full identity, including exact names.
	 *
	 * @param string              $kind Work domain.
	 * @param string              $key Complete immutable identity.
	 * @param array<string,mixed> $data Initial work receipt.
	 * @param int                 $parent_id Durable parent row.
	 * @param string              $name Binary child ordering key.
	 * @return array<string,mixed>
	 */
	public function put( string $kind, string $key, array $data, int $parent_id = 0, string $name = '' ): array {
		$this->flush();
		$this->check();
		Format::check( strlen( $kind ) <= 40 && strlen( $name ) <= 255 );
		$db   = $this->db;
		$uuid = Uuid::derive( $this->operation, 'restore-work-v2:' . $kind . ':' . $key );
		// Encoded exactly as put_many() stores it, so either one finds the other's identity.
		$identity = self::without_percent(
			Catalogue::encode(
				array(
					'key'    => $key,
					'parent' => $parent_id,
					'name'   => $name,
				)
			)
		);
		Format::check( false !== $db->query( $db->prepare( 'INSERT IGNORE INTO %i (job_id, operation_id, resource_uuid, resource_type, item_action, status, plan_data, result, work_parent, work_name, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s, %s)', $this->table, $this->job, $uuid, $uuid, 'rp_' . $kind, 'inventory', 'pending', $identity, self::without_percent( Catalogue::encode( $data ) ), $parent_id, $name, UtcDatetime::format( time() ), UtcDatetime::format( time() ) ) ) );
		$row = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE job_id = %d AND resource_type = %s AND operation_id = %s', $this->table, $this->job, 'rp_' . $kind, $uuid ), ARRAY_A );
		Format::check( '' === $db->last_error && is_array( $row ) && $row['plan_data'] === $identity );
		return $this->decode( $row );
	}
	/**
	 * Stage many new rows of one parent with few statements. Existing identities are kept.
	 *
	 * The caller reads them back by parent and verifies its own ordinals.
	 *
	 * @param string                     $kind Work domain.
	 * @param int                        $parent_id Durable parent row.
	 * @param array<string,array<mixed>> $rows Complete immutable key => bounded data.
	 * @param array<string,string>       $names Optional binary child ordering key per row key.
	 * @param bool                       $verify Read the identities back, as put() does, with one read per statement.
	 * @throws \RuntimeException When one tuple alone would exceed TUPLE_BYTES, before it is sent.
	 */
	public function put_many( string $kind, int $parent_id, array $rows, array $names = array(), bool $verify = false ): void {
		$this->flush();
		$this->insert_many( $kind, $parent_id, $rows, $names, $verify );
	}
	/**
	 * The statements of put_many(), without flushing the deferred buffer.
	 *
	 * @param string                     $kind Work domain.
	 * @param int                        $parent_id Durable parent row.
	 * @param array<string,array<mixed>> $rows Complete immutable key => bounded data.
	 * @param array<string,string>       $names Optional binary child ordering key per row key.
	 * @param bool                       $verify Read the identities back.
	 * @throws \RuntimeException When one tuple alone would exceed TUPLE_BYTES, before it is sent.
	 */
	private function insert_many( string $kind, int $parent_id, array $rows, array $names, bool $verify ): void {
		if ( array() === $rows ) {
			return;
		}
		$this->check();
		Format::check( strlen( $kind ) <= 40 );
		$db     = $this->db;
		$now    = UtcDatetime::format( time() );
		$prefix = $db->prepare( 'INSERT IGNORE INTO %i (job_id, operation_id, resource_uuid, resource_type, item_action, status, plan_data, result, work_parent, work_name, created_at, updated_at) VALUES ', $this->table );
		$values = array();
		$sent   = array();
		$bytes  = strlen( $prefix );
		foreach ( $rows as $key => $data ) {
			$name = (string) ( $names[ $key ] ?? '' );
			Format::check( strlen( $name ) <= 255 );
			$uuid     = Uuid::derive( $this->operation, 'restore-work-v2:' . $kind . ':' . $key );
			$identity = self::without_percent(
				Catalogue::encode(
					array(
						'key'    => (string) $key,
						'parent' => $parent_id,
						'name'   => $name,
					)
				)
			);
			// wpdb keeps a long placeholder escape in memory for every % until the query is sent, so
			// a row full of % would build a statement many times the bound. JSON never needs a raw %.
			$tuple = $db->prepare( '(%d, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s, %s)', $this->job, $uuid, $uuid, 'rp_' . $kind, 'inventory', 'pending', $identity, self::without_percent( Catalogue::encode( $data ) ), $parent_id, $name, $now, $now );
			// The tuple as held in memory is the tuple as sent: no % reached prepare(), so it holds no
			// placeholder escape. Count it with its separator. Flush first when it would cross the
			// bound, so a batched statement never exceeds STATEMENT_BYTES and a larger tuple goes
			// alone. A tuple that cannot fit even alone is refused: the server would reject it, or a
			// larger packet limit would hide the bug.
			$tuple_bytes = strlen( $tuple );
			if ( strlen( $prefix ) + $tuple_bytes > self::TUPLE_BYTES ) {
				throw new \RuntimeException( function_exists( '__' ) ? __( 'A staged database row is too large to save in one statement, so the backup stopped. Nothing was skipped.', 'stagebridge' ) : 'A staged database row is too large to save in one statement, so the backup stopped. Nothing was skipped.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
			}
			$length = $tuple_bytes + ( array() === $values ? 0 : 2 );
			if ( array() !== $values && $bytes + $length > self::STATEMENT_BYTES ) {
				$this->insert_values( $prefix, $values );
				$this->verify_identities( $kind, $verify ? $sent : array() );
				$values = array();
				$sent   = array();
				$bytes  = strlen( $prefix );
				$length = $tuple_bytes;
			}
			$values[]      = $tuple;
			$sent[ $uuid ] = $identity;
			$bytes        += $length;
		}
		// The rows are not empty, so the last statement always holds at least one tuple.
		$this->insert_values( $prefix, $values );
		$this->verify_identities( $kind, $verify ? $sent : array() );
	}
	/**
	 * Compare stored identities with the ones just inserted, in one read.
	 *
	 * @param string               $kind Work domain.
	 * @param array<string,string> $sent UUID => identity.
	 */
	private function verify_identities( string $kind, array $sent ): void {
		if ( array() === $sent ) {
			return;
		}
		$db     = $this->db;
		$sql    = 'SELECT operation_id, plan_data FROM %i WHERE job_id = %d AND resource_type = %s AND operation_id IN (' . implode( ', ', array_fill( 0, count( $sent ), '%s' ) ) . ')';
		$stored = $db->get_results( $db->prepare( $sql, $this->table, $this->job, 'rp_' . $kind, ...array_keys( $sent ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only fixed predicates and placeholders.
		Format::check( '' === $db->last_error && is_array( $stored ) && count( $stored ) === count( $sent ) );
		foreach ( $stored as $row ) {
			Format::check( isset( $sent[ $row['operation_id'] ] ) && $sent[ $row['operation_id'] ] === $row['plan_data'] );
		}
	}
	/**
	 * Defer one list entry insert, as put() with no parent and no name would make it.
	 *
	 * @param string              $kind Work domain.
	 * @param string              $key Complete immutable identity.
	 * @param array<string,mixed> $data Bounded data.
	 */
	public function defer_put( string $kind, string $key, array $data ): void {
		Format::check( strlen( $kind ) <= 40 );
		$this->deferred_puts[] = array( $kind, $key, $data );
		$this->deferred_bytes += strlen( $key ) + strlen( Catalogue::encode( $data ) );
		$this->bound();
	}
	/**
	 * Defer one status save of a directory child row read in this request.
	 *
	 * Only child rows are deferred, so only child reads need to see the buffer.
	 *
	 * @param array<string,mixed> $row Decoded child row.
	 * @param string              $status New status.
	 */
	public function defer_save( array $row, string $status ): void {
		$id = (int) $row['id'];
		Format::check( ! isset( $this->deferred_saves[ $id ] ) && (int) $row['parent'] > 0 && '' !== (string) $row['name'] );
		$this->moved( $id, $status );
		$this->deferred_saves[ $id ] = array(
			'parent' => (int) $row['parent'],
			'from'   => (string) $row['status'],
			'status' => $status,
			'data'   => $row['data'],
		);
		$this->deferred_bytes       += strlen( Catalogue::encode( $row['data'] ) );
		$this->bound();
	}
	/** Drop the deferred rows of a job that ends as failed: they may name bytes that were never stored. */
	public function forget_deferred(): void {
		$this->deferred_puts  = array();
		$this->deferred_saves = array();
		$this->deferred_bytes = 0;
		$this->ahead          = null;
	}
	/** Flush a deferred buffer that reached its row or byte bound. */
	private function bound(): void {
		if ( count( $this->deferred_puts ) + count( $this->deferred_saves ) >= self::BATCH_ROWS || $this->deferred_bytes >= intdiv( self::STATEMENT_BYTES, 2 ) ) {
			$this->flush();
		}
	}
	/**
	 * Write deferred entries, then deferred saves, as few bounded statements.
	 *
	 * Entries go before the marks that say they exist. A death between them leaves
	 * a listed entry whose row is not yet done; replay lists it again idempotently.
	 */
	public function flush(): void {
		if ( array() === $this->deferred_puts && array() === $this->deferred_saves ) {
			return;
		}
		if ( null !== $this->before_flush ) {
			( $this->before_flush )();
		}
		// The buffer is kept until every statement succeeded, so a failed flush is retried whole:
		// a cursor save after a failure never counts rows that were not written.
		$puts  = $this->deferred_puts;
		$saves = $this->deferred_saves;
		$run   = array();
		$kind  = '';
		foreach ( $puts as $put ) {
			if ( array() !== $run && $put[0] !== $kind ) {
				$this->insert_many( $kind, 0, $run, array(), false );
				$run = array();
			}
			$kind           = $put[0];
			$run[ $put[1] ] = $put[2];
		}
		if ( array() !== $run ) {
			$this->insert_many( $kind, 0, $run, array(), false );
		}
		$updates = array();
		foreach ( $saves as $id => $save ) {
			$updates[] = array( $id, $save['data'], $save['status'] );
		}
		$this->update_many( $updates );
		$this->deferred_puts  = array();
		$this->deferred_saves = array();
		$this->deferred_bytes = 0;
	}
	/**
	 * Save many rows with few statements.
	 *
	 * @param list<array{0:int,1:array<string,mixed>,2:string}> $updates Row ID, data and status.
	 */
	public function save_many( array $updates ): void {
		$this->flush();
		$this->update_many( $updates );
	}
	/**
	 * Bounded multi row UPDATE statements: CASE on the primary key, MySQL 5.5 safe.
	 *
	 * @param list<array{0:int,1:array<string,mixed>,2:string}> $updates Row ID, data and status.
	 */
	private function update_many( array $updates ): void {
		$chunk = array();
		$bytes = 0;
		foreach ( $updates as $update ) {
			$json = self::without_percent( Catalogue::encode( $update[1] ) );
			// Escaping at most doubles the JSON; the CASE arms and the ID list add the rest.
			$length = 2 * strlen( $json ) + 2 * strlen( $update[2] ) + 96;
			if ( array() !== $chunk && ( count( $chunk ) >= self::BATCH_ROWS || $bytes + $length > self::STATEMENT_BYTES ) ) {
				$this->update_chunk( $chunk );
				$chunk = array();
				$bytes = 0;
			}
			$chunk[] = array( $update[0], $json, $update[2] );
			$bytes  += $length;
		}
		if ( array() !== $chunk ) {
			$this->update_chunk( $chunk );
		}
	}
	/**
	 * One multi row UPDATE.
	 *
	 * @param list<array{0:int,1:string,2:string}> $chunk Row ID, encoded data and status.
	 */
	private function update_chunk( array $chunk ): void {
		$this->check();
		$db      = $this->db;
		$results = array();
		$states  = array();
		$ids     = array();
		foreach ( $chunk as $row ) {
			array_push( $results, $row[0], $row[1] );
			array_push( $states, $row[0], $row[2] );
			$ids[] = $row[0];
		}
		$arms = implode( ' ', array_fill( 0, count( $chunk ), 'WHEN %d THEN %s' ) );
		$sql  = 'UPDATE %i SET result = CASE id ' . $arms . ' END, status = CASE id ' . $arms . ' END WHERE job_id = %d AND resource_type LIKE %s AND id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')';
		$args = array_merge( array( $this->table ), $results, $states, array( $this->job, $db->esc_like( 'rp_' ) . '%' ), $ids );
		// As in save(): after a failure the next read asks the database.
		$ahead       = $this->ahead;
		$this->ahead = null;
		Format::check( false !== $db->query( $db->prepare( $sql, ...$args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only fixed predicates and placeholders.
		$this->ahead = $ahead;
		foreach ( $chunk as $row ) {
			$this->moved( $row[0], $row[2] );
		}
	}
	/**
	 * JSON with every % written as its \u0025 escape, which decodes to the same data.
	 *
	 * A % can only occur inside a JSON string. The escape is six bytes and seven once escaped
	 * for SQL, within the seven bytes per input byte that row admission allows.
	 *
	 * @param string $json Encoded JSON.
	 */
	public static function without_percent( string $json ): string {
		return str_replace( '%', '\\u0025', $json );
	}
	/**
	 * Insert prepared value tuples.
	 *
	 * @param string   $prefix Prepared INSERT clause.
	 * @param string[] $values Prepared tuples.
	 */
	private function insert_values( string $prefix, array $values ): void {
		Format::check( false !== $this->db->query( $prefix . implode( ', ', $values ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The clause and every tuple are prepared.
	}
	/**
	 * Read-only membership lookup, with full identity comparison on hash collisions.
	 *
	 * @param string $kind Work domain.
	 * @param string $key Exact identity.
	 * @return array<string,mixed>|null
	 */
	public function lookup( string $kind, string $key ): ?array {
		$this->flush_for( $kind );
		$db   = $this->db;
		$uuid = Uuid::derive( $this->operation, 'restore-work-v2:' . $kind . ':' . $key );
		$row  = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE job_id = %d AND resource_type = %s AND operation_id = %s', $this->table, $this->job, 'rp_' . $kind, $uuid ), ARRAY_A );
		Format::check( '' === $db->last_error );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$identity = json_decode( $row['plan_data'], true );
		Format::check( is_array( $identity ) && $identity['key'] === $key );
		return $this->decode( $row );
	}

	/**
	 * Get.
	 *
	 * @param int $id Work row ID.
	 * @return array<string,mixed>
	 */
	public function get( int $id ): array {
		if ( isset( $this->deferred_saves[ $id ] ) ) {
			$this->flush();
		}
		$db  = $this->db;
		$row = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE job_id = %d AND id = %d AND resource_type LIKE %s', $this->table, $this->job, $id, $db->esc_like( 'rp_' ) . '%' ), ARRAY_A );
		Format::check( '' === $db->last_error && is_array( $row ) );
		return $this->decode( $row );
	}
	/**
	 * The row put() or put_many() staged under an exact identity, or null.
	 *
	 * @param string $kind Work domain.
	 * @param string $key Complete immutable identity.
	 * @return array<string,mixed>|null
	 */
	public function find( string $kind, string $key ): ?array {
		$this->flush_for( $kind );
		$db   = $this->db;
		$uuid = Uuid::derive( $this->operation, 'restore-work-v2:' . $kind . ':' . $key );
		$row  = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE job_id = %d AND resource_type = %s AND operation_id = %s', $this->table, $this->job, 'rp_' . $kind, $uuid ), ARRAY_A );
		Format::check( '' === $db->last_error );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$found = $this->decode( $row );
		$plan  = json_decode( (string) $row['plan_data'], true );
		// Compare the full identity, never only its derived UUID.
		Format::check( is_array( $plan ) && ( $plan['key'] ?? null ) === $key );
		return $found;
	}
	/**
	 * The rows put() or put_many() staged under exact identities, with few statements.
	 *
	 * @param string   $kind Work domain.
	 * @param string[] $keys Complete immutable identities.
	 * @return array<string,array<string,mixed>> Decoded rows by key; a key nobody staged is missing.
	 */
	public function find_many( string $kind, array $keys ): array {
		$this->flush_for( $kind );
		$db    = $this->db;
		$found = array();
		foreach ( array_chunk( array_values( array_unique( $keys ) ), 100 ) as $chunk ) {
			$by_uuid = array();
			foreach ( $chunk as $key ) {
				$by_uuid[ Uuid::derive( $this->operation, 'restore-work-v2:' . $kind . ':' . $key ) ] = $key;
			}
			$marks = implode( ', ', array_fill( 0, count( $by_uuid ), '%s' ) );
			$rows  = $db->get_results( $db->prepare( 'SELECT * FROM %i WHERE job_id = %d AND resource_type = %s AND operation_id IN (' . $marks . ')', array_merge( array( $this->table, $this->job, 'rp_' . $kind ), array_keys( $by_uuid ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are built from the key count.
			Format::check( '' === $db->last_error && is_array( $rows ) );
			foreach ( $rows as $row ) {
				$plan = json_decode( (string) $row['plan_data'], true );
				$key  = $by_uuid[ (string) $row['operation_id'] ] ?? null;
				// Compare the full identity, never only its derived UUID.
				Format::check( null !== $key && is_array( $plan ) && ( $plan['key'] ?? null ) === $key );
				$found[ $key ] = $this->decode( $row );
			}
		}
		return $found;
	}
	/**
	 * Save.
	 *
	 * @param int                 $id Work row.
	 * @param array<string,mixed> $data New bounded receipt.
	 * @param string              $status Work phase.
	 */
	public function save( int $id, array $data, string $status = 'pending' ): void {
		$this->flush();
		$this->check();
		$db = $this->db;
		// A write that fails, or whose answer is lost, leaves no list: the next read asks the database.
		$ahead       = $this->ahead;
		$this->ahead = null;
		Format::check( false !== $db->query( $db->prepare( 'UPDATE %i SET result = %s, status = %s WHERE job_id = %d AND id = %d AND resource_type LIKE %s', $this->table, Catalogue::encode( $data ), $status, $this->job, $id, $db->esc_like( 'rp_' ) . '%' ) ) );
		$this->ahead = $ahead;
		$this->moved( $id, $status );
	}
	/**
	 * Indexed descriptor collection, forward or reverse, with a hard row ceiling.
	 *
	 * @param string   $kind Work domain.
	 * @param int      $after Exclusive ID; zero starts either direction.
	 * @param int      $limit Row ceiling.
	 * @param bool     $reverse Reverse page sealing.
	 * @param int|null $parent_id Optional durable parent.
	 * @return list<array<string,mixed>>
	 */
	public function batch( string $kind, int $after = 0, int $limit = 250, bool $reverse = false, ?int $parent_id = null ): array {
		$this->flush();
		$db   = $this->db;
		$sql  = 'SELECT * FROM %i WHERE job_id = %d AND resource_type = %s';
		$args = array( $this->table, $this->job, 'rp_' . $kind );
		if ( null !== $parent_id ) {
			$sql   .= ' AND work_parent = %d';
			$args[] = $parent_id;
		}
		if ( $after > 0 ) {
			$sql   .= $reverse ? ' AND id < %d' : ' AND id > %d';
			$args[] = $after;
		}
		$sql      .= $reverse ? ' ORDER BY id DESC LIMIT %d' : ' ORDER BY id LIMIT %d';
		$requested = min( Format::PACK_INDEX_BATCH, max( 1, $limit ) );
		$args[]    = $requested;
		// Bound buffered bytes as well as row count before fetching payloads.
		$maximum = $db->get_var( $db->prepare( 'SELECT COALESCE(MAX(OCTET_LENGTH(candidate.result)),0) FROM (' . $sql . ') AS candidate', ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The inner query contains only fixed predicates and placeholders.
		Format::check( is_numeric( $maximum ) && (int) $maximum <= Format::PACK_METADATA_PAGE_BYTES );
		$args[ count( $args ) - 1 ] = min( $requested, max( 1, intdiv( Format::PACK_METADATA_PAGE_BYTES, max( 1, (int) $maximum ) ) ) );
		$rows                       = $db->get_results( $db->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only fixed predicates and placeholders.
		Format::check( '' === $db->last_error && is_array( $rows ) );
		return array_map( array( $this, 'decode' ), $rows );
	}
	/**
	 * How many rows of a kind are stored.
	 *
	 * @param string $kind Work domain.
	 */
	public function count( string $kind ): int {
		$this->flush();
		$db    = $this->db;
		$count = $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM %i WHERE job_id = %d AND resource_type = %s', $this->table, $this->job, 'rp_' . $kind ) );
		Format::check( '' === $db->last_error && is_numeric( $count ) );
		return (int) $count;
	}
	/**
	 * One child in binary name order. No directory-wide PHP sort.
	 *
	 * @param int    $parent_id Parent directory row.
	 * @param string $status Classification phase.
	 * @param string $after Last consumed exact child name.
	 * @return array<string,mixed>|null
	 */
	public function child( int $parent_id, string $status, string $after = '' ): ?array {
		if ( 'file' === $status && '' === $after ) {
			return $this->next_file( $parent_id );
		}
		$rows = $this->children( $parent_id, $status, 1, $after );
		return array() === $rows ? null : $rows[0];
	}
	/**
	 * The first file of a folder nothing was done with yet, from a list read once for many files.
	 *
	 * @param int $parent_id Parent directory row.
	 * @return array<string,mixed>|null
	 */
	private function next_file( int $parent_id ): ?array {
		if ( null === $this->ahead || $this->ahead['parent'] !== $parent_id || ( array() === $this->ahead['rows'] && ! $this->ahead['last'] ) ) {
			$rows        = $this->children( $parent_id, 'file', self::BATCH_ROWS );
			$this->ahead = array(
				'parent' => $parent_id,
				'rows'   => array_column( $rows, null, 'id' ),
				'last'   => count( $rows ) < self::BATCH_ROWS,
			);
		}
		$row = reset( $this->ahead['rows'] );
		return false === $row ? null : $row;
	}
	/**
	 * The files read ahead, for a caller that wants to look something up for all of them at once.
	 *
	 * @return array<string,array<int,int>|null> What was seen of each file when its folder was listed, by path.
	 */
	public function files_ahead(): array {
		$files = array();
		foreach ( null === $this->ahead ? array() : $this->ahead['rows'] as $row ) {
			$files[ (string) $row['data']['path'] ] = $row['data']['signature'] ?? null;
		}
		return $files;
	}
	/**
	 * Keep the files read ahead true when a row gets a state.
	 *
	 * @param int    $id Row.
	 * @param string $status Its new state.
	 */
	private function moved( int $id, string $status ): void {
		if ( 'file' === $status ) {
			$this->ahead = null;
		} elseif ( null !== $this->ahead ) {
			unset( $this->ahead['rows'][ $id ] );
		}
	}
	/**
	 * Children in binary name order, as the database will hold them once deferred saves are flushed.
	 *
	 * @param int    $parent_id Parent directory row.
	 * @param string $status Classification phase.
	 * @param int    $limit Most rows, at most BATCH_ROWS.
	 * @param string $after Last consumed exact child name.
	 * @return list<array<string,mixed>>
	 */
	public function children( int $parent_id, string $status, int $limit, string $after = '' ): array {
		$skip = array();
		foreach ( $this->deferred_saves as $id => $save ) {
			if ( $save['parent'] !== $parent_id || $save['from'] === $save['status'] ) {
				continue;
			}
			if ( $save['status'] === $status ) {
				// A deferred save moves a row into this status: let the database say it.
				$this->flush();
				$skip = array();
				break;
			}
			if ( $save['from'] === $status ) {
				$skip[] = $id;
			}
		}
		$db   = $this->db;
		$sql  = 'SELECT * FROM %i WHERE job_id = %d AND resource_type = %s AND work_parent = %d AND status = %s AND work_name > %s';
		$args = array( $this->table, $this->job, 'rp_child', $parent_id, $status, $after );
		if ( array() !== $skip ) {
			$sql .= ' AND id NOT IN (' . implode( ', ', array_fill( 0, count( $skip ), '%d' ) ) . ')';
			$args = array_merge( $args, $skip );
		}
		$args[] = min( self::BATCH_ROWS, max( 1, $limit ) );
		$rows   = $db->get_results( $db->prepare( $sql . ' ORDER BY work_name LIMIT %d', ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only fixed predicates and placeholders.
		Format::check( '' === $db->last_error && is_array( $rows ) );
		return array_map( array( $this, 'decode' ), $rows );
	}
	/**
	 * Flush when a read of this kind could see a deferred write.
	 *
	 * @param string $kind Work domain.
	 */
	private function flush_for( string $kind ): void {
		if ( 'child' === $kind && array() !== $this->deferred_saves ) {
			$this->flush();
			return;
		}
		foreach ( $this->deferred_puts as $put ) {
			if ( $put[0] === $kind ) {
				$this->flush();
				return;
			}
		}
	}
	/**
	 * Remove one batch of temporary work only.
	 *
	 * @param string $kind Domain.
	 * @param int    $parent_id Parent, e.g. drained database batch.
	 */
	public function remove( string $kind, int $parent_id ): int {
		$this->ahead = null;
		$this->flush();
		$this->check();
		$db      = $this->db;
		$deleted = $db->query( $db->prepare( 'DELETE FROM %i WHERE job_id = %d AND resource_type = %s AND work_parent = %d ORDER BY id LIMIT %d', $this->table, $this->job, 'rp_' . $kind, $parent_id, Format::PACK_INDEX_BATCH ) );
		Format::check( false !== $deleted );
		return (int) $deleted;
	}
	/**
	 * Remove one temporary row of this job.
	 *
	 * @param int $id Work row.
	 */
	public function delete( int $id ): void {
		$this->ahead = null;
		$this->flush();
		$this->check();
		$db = $this->db;
		Format::check( false !== $db->query( $db->prepare( 'DELETE FROM %i WHERE job_id = %d AND id = %d AND resource_type LIKE %s', $this->table, $this->job, $id, $db->esc_like( 'rp_' ) . '%' ) ) );
	}
	/** Delete one bounded staging batch after publication or authorized abandonment. */
	public function cleanup(): bool {
		$this->ahead = null;
		$this->flush();
		$this->check();
		$db = $this->db;
		// Which rows, from the index alone and in no asked order, then exactly those. Asked for in the order of their
		// numbers, the server read and sorted every row that was left for each batch.
		$ids = $db->get_col( $db->prepare( 'SELECT id FROM %i WHERE job_id = %d AND resource_type LIKE %s LIMIT %d', $this->table, $this->job, $db->esc_like( 'rp_' ) . '%', Format::PACK_INDEX_BATCH ) );
		Format::check( '' === $db->last_error );
		$gone = 0;
		if ( array() !== $ids ) {
			$ids = array_map( 'intval', $ids );
			// By their numbers: job_id + 0 keeps the server from looking through every row of the job instead.
			$sql  = 'DELETE FROM %i WHERE job_id + 0 = %d AND id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$gone = $db->query( $db->prepare( $sql, $this->table, $this->job, ...$ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed clause with one %d placeholder per row.
			Format::check( false !== $gone );
		}
		// Not done while the server says that rows are left.
		return count( $ids ) < Format::PACK_INDEX_BATCH && count( $ids ) === $gone;
	}

	/**
	 * Decode.
	 *
	 * @param array<string,mixed> $row Stored bounded data.
	 * @return array<string,mixed>
	 */
	public function decode( array $row ): array {
		Format::check( strlen( (string) $row['result'] ) <= Format::PACK_METADATA_PAGE_BYTES );
		$data = json_decode( (string) $row['result'], true );
		Format::check( is_array( $data ) );
		return array(
			'id'     => (int) $row['id'],
			'parent' => (int) $row['work_parent'],
			'name'   => (string) $row['work_name'],
			'status' => (string) $row['status'],
			'data'   => $data,
		);
	}
}
