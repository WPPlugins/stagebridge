<?php
/**
 * Leases in the stagebridge_leases table.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Storage;

use StageBridge\Database\Schema;
use StageBridge\Kernel\Contracts\LeaseStore;

defined( 'ABSPATH' ) || exit;

/**
 * Each method is one conditional SQL statement, so two requests cannot both win a lease.
 *
 * The unique lease_key index makes insert atomic. Take over is an UPDATE
 * guarded by the expiry, so only one request can match the expired row.
 */
final class WpdbLeaseStore implements LeaseStore {

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Leases table name.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Constructor.
	 *
	 * @param \wpdb  $wpdb  Database.
	 * @param string $table Leases table name.
	 */
	public function __construct( \wpdb $wpdb, string $table ) {
		$this->wpdb  = $wpdb;
		$this->table = $table;
	}

	/**
	 * Store for a schema.
	 *
	 * @param \wpdb  $wpdb   Database.
	 * @param Schema $schema Schema.
	 */
	public static function for_schema( \wpdb $wpdb, Schema $schema ): self {
		return new self( $wpdb, $schema->table( 'leases' ) );
	}

	/**
	 * Create a lease when none exists.
	 *
	 * @param string $key        Lease key.
	 * @param string $owner      Owner token.
	 * @param int    $job_id     Related job.
	 * @param int    $expires_at Expiry time.
	 */
	public function insert( string $key, string $owner, int $job_id, int $expires_at ): bool {
		$wpdb = $this->wpdb;

		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Leases must never be cached.
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (lease_key, owner_token, job_id, expires_at, created_at) VALUES (%s, %s, %d, %s, %s)',
				$this->table,
				$key,
				$owner,
				$job_id,
				UtcDatetime::format( $expires_at ),
				UtcDatetime::format( time() )
			)
		);

		return 1 === $result;
	}

	/**
	 * Move the expiry of a lease the owner holds.
	 *
	 * MySQL reports zero affected rows when the new expiry equals the old one,
	 * so a zero result is confirmed with a read.
	 *
	 * @param string $key        Lease key.
	 * @param string $owner      Owner token.
	 * @param int    $expires_at New expiry time.
	 */
	public function extend( string $key, string $owner, int $expires_at ): bool {
		$wpdb = $this->wpdb;

		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Leases must never be cached.
			$wpdb->prepare(
				'UPDATE %i SET expires_at = %s WHERE lease_key = %s AND owner_token = %s',
				$this->table,
				UtcDatetime::format( $expires_at ),
				$key,
				$owner
			)
		);

		if ( is_int( $result ) && $result > 0 ) {
			return true;
		}

		$holder = $this->holder( $key );
		return null !== $holder && $holder['owner'] === $owner && $holder['expires_at'] === $expires_at;
	}

	/**
	 * Take an expired lease.
	 *
	 * @param string $key        Lease key.
	 * @param string $owner      New owner token.
	 * @param int    $job_id     Related job.
	 * @param int    $expires_at New expiry time.
	 * @param int    $now        Current time.
	 */
	public function take_over_expired( string $key, string $owner, int $job_id, int $expires_at, int $now ): bool {
		$wpdb = $this->wpdb;

		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Leases must never be cached.
			$wpdb->prepare(
				'UPDATE %i SET owner_token = %s, job_id = %d, expires_at = %s, created_at = %s WHERE lease_key = %s AND expires_at <= %s',
				$this->table,
				$owner,
				$job_id,
				UtcDatetime::format( $expires_at ),
				UtcDatetime::format( $now ),
				$key,
				UtcDatetime::format( $now )
			)
		);

		return 1 === $result;
	}

	/**
	 * Take a lease whose holder is known to be gone, whether or not it has expired.
	 *
	 * Conditional on the holder the caller saw, so a lease another request took in between stays with it.
	 *
	 * @param string $key        Lease key.
	 * @param string $owner      New owner token.
	 * @param int    $job_id     Related job.
	 * @param int    $expires_at New expiry time.
	 * @param int    $now        Current time.
	 * @param string $previous   Owner token the caller saw.
	 */
	public function take_over_orphan( string $key, string $owner, int $job_id, int $expires_at, int $now, string $previous ): bool {
		$wpdb = $this->wpdb;

		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Leases must never be cached.
			$wpdb->prepare(
				'UPDATE %i SET owner_token = %s, job_id = %d, expires_at = %s, created_at = %s WHERE lease_key = %s AND owner_token = %s',
				$this->table,
				$owner,
				$job_id,
				UtcDatetime::format( $expires_at ),
				UtcDatetime::format( $now ),
				$key,
				$previous
			)
		);

		return 1 === $result;
	}

	/**
	 * Delete a lease held by the owner.
	 *
	 * @param string $key   Lease key.
	 * @param string $owner Owner token.
	 */
	public function delete( string $key, string $owner ): bool {
		$wpdb = $this->wpdb;

		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Leases must never be cached.
			$wpdb->prepare( 'DELETE FROM %i WHERE lease_key = %s AND owner_token = %s', $this->table, $key, $owner )
		);

		return 1 === $result;
	}

	/**
	 * Current holder of a lease.
	 *
	 * @param string $key Lease key.
	 * @return array{owner: string, expires_at: int}|null
	 */
	public function holder( string $key ): ?array {
		$wpdb = $this->wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Leases must never be cached.
			$wpdb->prepare( 'SELECT owner_token, expires_at FROM %i WHERE lease_key = %s', $this->table, $key ),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'owner'      => (string) $row['owner_token'],
			'expires_at' => (int) UtcDatetime::parse( (string) $row['expires_at'] ),
		);
	}
}
