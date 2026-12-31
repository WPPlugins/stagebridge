<?php
/**
 * Identities and baseline in the stagebridge_resources table.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Storage;

use StageBridge\Database\Answered;
use StageBridge\Database\Schema;
use StageBridge\Kernel\Contracts\BaselineStore;
use StageBridge\Kernel\Contracts\ChecksRowIds;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Contracts\CommitsBaselines;
use StageBridge\Kernel\Contracts\CountsRefused;
use StageBridge\Kernel\Contracts\IdentityMap;
use StageBridge\Kernel\Contracts\MapsIdentitiesInBulk;
use StageBridge\Kernel\Contracts\PrimesIdentities;
use StageBridge\Kernel\Contracts\ReadsSiblingIdentities;
use StageBridge\Kernel\IdSpaces;
use StageBridge\Kernel\Resources\BaselineEntry;
use StageBridge\Kernel\Uuid;

defined( 'ABSPATH' ) || exit;

/**
 * One row per resource per pair: its UUID, local key, and the latest baseline or tombstone.
 *
 * Every site keeps its own UUID to local key mappings in its own table. The
 * site that coordinates a pair also keeps the baseline in the same rows.
 * A row with a UUID and local key but no baseline fingerprint is identity only.
 */
final class WpdbResourceTable implements IdentityMap, PrimesIdentities, ReadsSiblingIdentities, \StageBridge\Kernel\Contracts\ReadsKeysTogether, MapsIdentitiesInBulk, BaselineStore, CommitsBaselines, \StageBridge\Kernel\Contracts\PagesBaseline, \StageBridge\Kernel\Contracts\ReadsAhead, ChecksRowIds, CountsRefused {

	/**
	 * Name of the resources table without the site prefix.
	 */
	private const OWN_TABLE = 'stagebridge_resources';

	/**
	 * Most identities kept in each request local cache before it starts again.
	 */
	public const IDENTITY_CACHE_LIMIT = 5000;

	/**
	 * Most entries commit_many() writes with one statement.
	 */
	private const COMMIT_ROWS = 200;

	/**
	 * About the most value bytes commit_many() writes with one statement.
	 */
	private const COMMIT_BYTES = 262144;

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Resources table name.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Pair ID.
	 *
	 * @var int
	 */
	private $pair_id;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Rows per page when listing baselines.
	 *
	 * @var int
	 */
	private $page_size;

	/** Mapping generations shared by stores for the same site and pair.
	 *
	 * @var array<string,int> */
	private static $generations = array();
	/** This store's last observed mapping generation.
	 *
	 * @var int */
	private $generation = 0;

	/** Invalidate reads when another store in this request changed a mapping. */
	private function refresh_identity_cache(): void {
		$generation = self::$generations[ $this->table . ':' . $this->pair_id ] ?? 0;
		// The cache only saves queries: a request that reads every identity of a large site starts it again
		// instead of holding all of them.
		if ( $this->generation !== $generation || count( $this->key_cache ) >= self::IDENTITY_CACHE_LIMIT || count( $this->uuid_cache ) >= self::IDENTITY_CACHE_LIMIT || count( $this->type_cache ) >= self::IDENTITY_CACHE_LIMIT ) {
			$this->uuid_cache = array();
			$this->key_cache  = array();
			$this->type_cache = array();
			$this->generation = $generation;
		}
	}

	/** Broadcast a mapping mutation without discarding this store's primed page. */
	private function changed_identity(): void {
		++$this->generation;
		self::$generations[ $this->table . ':' . $this->pair_id ] = $this->generation;
	}

	/**
	 * Constructor.
	 *
	 * @param \wpdb  $wpdb      Database.
	 * @param string $table     Resources table name.
	 * @param int    $pair_id   Pair ID.
	 * @param Clock  $clock     Clock.
	 * @param int    $page_size Rows per page when listing baselines.
	 */
	public function __construct( \wpdb $wpdb, string $table, int $pair_id, Clock $clock, int $page_size = 500 ) {
		$this->wpdb      = $wpdb;
		$this->table     = $table;
		$this->pair_id   = $pair_id;
		$this->clock     = $clock;
		$this->page_size = max( 1, $page_size );
	}

	/**
	 * Store for a schema.
	 *
	 * @param \wpdb  $wpdb      Database.
	 * @param Schema $schema    Schema.
	 * @param int    $pair_id   Pair ID.
	 * @param Clock  $clock     Clock.
	 * @param int    $page_size Rows per page when listing baselines.
	 */
	public static function for_schema( \wpdb $wpdb, Schema $schema, int $pair_id, Clock $clock, int $page_size = 500 ): self {
		return new self( $wpdb, $schema->table( 'resources' ), $pair_id, $clock, $page_size );
	}

	/**
	 * The pair whose identities this table holds.
	 */
	public function pair_id(): int {
		return $this->pair_id;
	}

	/** Request-local identity reads, invalidated by mapping writes.
	 *
	 * @var array<string,string|null> */
	private $uuid_cache = array();
	/** Reverse request cache.
	 *
	 * @var array<string,string|null> */
	private $key_cache = array();

	/**
	 * Rows read ahead by UUID (null for a UUID with no row), or null when nothing is read ahead.
	 *
	 * @var array<string, array<string, mixed>|null>|null
	 */
	private $ahead = null;

	/**
	 * Resource type per UUID, read for this request.
	 *
	 * @var array<string, string|null>
	 */
	private $type_cache = array();

	/** Prime a bounded page of identities without creating any rows.
	 *
	 * Only found identities are cached for the request; misses are returned to
	 * the caller, because another request may map them at any time. Keys found
	 * earlier in the request are answered from that cache, as uuid_for() does.
	 *
	 * @param array<string,list<string>> $keys Keys grouped by resource type.
	 * @return array<string,string|null> Page results by "type:key", misses included.
	 */
	public function prime_identities( array $keys ): array {
		$page = array();
		$this->refresh_identity_cache();
		$wpdb = $this->wpdb;
		foreach ( $keys as $type => $locals ) {
			$locals = array_values( array_unique( $locals ) );
			if ( ! $locals ) {
				continue;
			}
			$unread = array();
			foreach ( $locals as $key ) {
				// A found identity read earlier in this request answers as uuid_for() would answer it.
				$cached                     = $this->uuid_cache[ $type . ':' . $key ] ?? null;
				$page[ $type . ':' . $key ] = $cached;
				if ( null === $cached ) {
					$unread[] = $key;
				}
			}
			$locals = $unread;
			if ( array() === $locals ) {
				continue;
			}
			// The plain IN keeps the index, the BINARY IN keeps only the exact keys (see uuid_for()). A key that two
			// requests once gave an identity each answers with the first one written, as settle_many() and uuid_for() do.
			$placeholders = implode( ',', array_fill( 0, count( $locals ), '%s' ) );
			$query        = $wpdb->prepare( 'SELECT resource_uuid, local_key FROM %i WHERE pair_id = %d AND resource_type = %s AND local_key IN (' . $placeholders . ') AND BINARY local_key IN (' . $placeholders . ') ORDER BY id DESC', array_merge( array( $this->table, $this->pair_id, $type ), $locals, $locals ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are concatenated.
			$rows         = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Bounded request-local identity cache.
			$this->count_refused();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$page[ $type . ':' . $row['local_key'] ]             = $row['resource_uuid'];
				$this->uuid_cache[ $type . ':' . $row['local_key'] ] = $row['resource_uuid'];
				$this->key_cache[ $row['resource_uuid'] ]            = $row['local_key'];
			}
		}
		return $page;
	}

	/**
	 * Read the local keys of resources in one query for each 500, as local_key_for() reads and keeps them.
	 *
	 * @param string[] $uuids Resource UUIDs.
	 */
	public function prime_keys( array $uuids ): void {
		$this->refresh_identity_cache();
		$wpdb = $this->wpdb;
		foreach ( array_chunk( array_values( array_unique( array_diff( $uuids, array_map( 'strval', array_keys( $this->key_cache ) ) ) ) ), 500 ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT resource_uuid, resource_type, local_key FROM %i WHERE pair_id = %d AND local_key <> '' AND resource_uuid IN (" . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')', ...array_merge( array( $this->table, $this->pair_id ), $chunk ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Request-local identity cache, only generated placeholders are concatenated.
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				// Only what is found is kept, as with one: another request may map a missing one at any time.
				$this->key_cache[ $row['resource_uuid'] ]                            = (string) $row['local_key'];
				$this->uuid_cache[ $row['resource_type'] . ':' . $row['local_key'] ] = (string) $row['resource_uuid'];
			}
		}
	}

	/**
	 * Read the local keys and baselines of resources ahead, one query for each 500.
	 *
	 * @param string[] $uuids Resource UUIDs.
	 */
	public function read_ahead( array $uuids ): void {
		$wpdb        = $this->wpdb;
		$this->ahead = $this->ahead ?? array();
		foreach ( array_chunk( array_values( array_diff( array_unique( $uuids ), array_keys( $this->ahead ) ) ), 500 ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT resource_uuid, resource_type, local_key, state, baseline_fingerprint, field_fingerprints, baseline_job_id, tombstone_job_id FROM %i WHERE pair_id = %d AND resource_uuid IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')', ...array_merge( array( $this->table, $this->pair_id ), $chunk ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Request-local read ahead, only generated placeholders are concatenated.
			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				continue;
			}
			foreach ( $chunk as $uuid ) {
				$this->ahead[ $uuid ] = null;
			}
			foreach ( $rows as $row ) {
				$this->ahead[ (string) $row['resource_uuid'] ] = $row;
			}
		}
	}

	/**
	 * Answer from the database again.
	 */
	public function forget_read_ahead(): void {
		$this->ahead = null;
	}

	/**
	 * UUID of a local resource.
	 *
	 * @param string $type      Resource type.
	 * @param string $local_key Local key.
	 */
	public function uuid_for( string $type, string $local_key ): ?string {
		$this->refresh_identity_cache();
		$wpdb = $this->wpdb;

		if ( '' === $local_key ) {
			return null;
		}

		$cache_key = $type . ':' . $local_key;
		if ( array_key_exists( $cache_key, $this->uuid_cache ) ) {
			return $this->uuid_cache[ $cache_key ];
		}
		// Keys compare exactly. The site's collation takes Photo.JPG and photo.jpg, an accent
		// written two ways, or a name with a trailing space as one key, while the disk and every
		// other site keep them apart: the plain comparison keeps the index, BINARY keeps the exact key.
		$uuid = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
			$wpdb->prepare(
				'SELECT resource_uuid FROM %i WHERE pair_id = %d AND resource_type = %s AND local_key = %s AND BINARY local_key = %s LIMIT 1',
				$this->table,
				$this->pair_id,
				$type,
				$local_key,
				$local_key
			)
		);

		if ( ! is_string( $uuid ) ) {
			Answered::check( $wpdb );
			return null;
		}
		$this->uuid_cache[ $cache_key ] = $uuid;
		return $uuid;
	}

	/**
	 * UUIDs that a local key has under the given types, in one query for the types not read yet.
	 *
	 * Found identities stay cached for the request, misses are not cached (see prime_identities()).
	 *
	 * @param string[] $types     Resource types.
	 * @param string   $local_key Local key.
	 * @return array<string, string>
	 */
	public function uuids_for_key( array $types, string $local_key ): array {
		$this->refresh_identity_cache();
		if ( '' === $local_key ) {
			return array();
		}
		$found = array();
		$ask   = array();
		foreach ( array_unique( $types ) as $type ) {
			$type = (string) $type;
			if ( isset( $this->uuid_cache[ $type . ':' . $local_key ] ) ) {
				$found[ $type ] = (string) $this->uuid_cache[ $type . ':' . $local_key ];
			} else {
				$ask[] = $type;
			}
		}
		if ( array() === $ask ) {
			return $found;
		}
		$wpdb = $this->wpdb;
		// The plain comparison keeps the index, BINARY keeps only the exact key (see uuid_for()).
		$placeholders = implode( ',', array_fill( 0, count( $ask ), '%s' ) );
		$query        = $wpdb->prepare( 'SELECT resource_type, resource_uuid FROM %i WHERE pair_id = %d AND resource_type IN (' . $placeholders . ') AND local_key = %s AND BINARY local_key = %s', array_merge( array( $this->table, $this->pair_id ), $ask, array( $local_key, $local_key ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are concatenated.
		$rows         = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Live sync state, request-local cache.
		Answered::check( $wpdb );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$type = (string) $row['resource_type'];
			if ( isset( $found[ $type ] ) || ! in_array( $type, $ask, true ) ) {
				continue;
			}
			$found[ $type ]                               = (string) $row['resource_uuid'];
			$this->uuid_cache[ $type . ':' . $local_key ] = (string) $row['resource_uuid'];
		}
		return $found;
	}

	/**
	 * UUIDs that local keys have under the given types, one query for each 500 keys (ReadsKeysTogether).
	 *
	 * @param string[] $types      Resource types.
	 * @param string[] $local_keys Local keys.
	 * @return array<int|string, array<string, string>>
	 */
	public function uuids_for_keys( array $types, array $local_keys ): array {
		$wpdb  = $this->wpdb;
		$types = array_values( array_unique( $types ) );
		$found = array();
		foreach ( array() === $types ? array() : array_chunk( array_values( array_unique( array_map( 'strval', $local_keys ) ) ), 500 ) as $chunk ) {
			$keys = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			// As uuids_for_key(). A key that two requests gave an identity each answers with the first one written.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT resource_type, resource_uuid, local_key FROM %i WHERE pair_id = %d AND resource_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND local_key IN (' . $keys . ') AND BINARY local_key IN (' . $keys . ') ORDER BY id DESC', array_merge( array( $this->table, $this->pair_id ), $types, $chunk, $chunk ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live sync state, only generated placeholders are concatenated.
			Answered::check( $wpdb );
			foreach ( (array) $rows as $row ) {
				if ( '' !== (string) $row['local_key'] ) {
					$found[ (string) $row['local_key'] ][ (string) $row['resource_type'] ] = (string) $row['resource_uuid'];
				}
			}
		}
		return $found;
	}

	/**
	 * Local keys of UUIDs, one query for each 500 (ReadsKeysTogether).
	 *
	 * @param string[] $uuids Resource UUIDs.
	 * @return array<string, string>
	 */
	public function local_keys_for( array $uuids ): array {
		$wpdb  = $this->wpdb;
		$found = array();
		foreach ( array_chunk( array_values( array_unique( $uuids ) ), 500 ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT resource_uuid, local_key FROM %i WHERE pair_id = %d AND local_key <> '' AND resource_uuid IN (" . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( $this->table, $this->pair_id ), $chunk ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live sync state, only generated placeholders are concatenated.
			Answered::check( $wpdb );
			foreach ( (array) $rows as $row ) {
				$found[ (string) $row['resource_uuid'] ] = (string) $row['local_key'];
			}
		}
		return $found;
	}

	/**
	 * Local key of a UUID.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function local_key_for( string $uuid ): ?string {
		$this->refresh_identity_cache();
		$wpdb = $this->wpdb;

		if ( array_key_exists( $uuid, $this->key_cache ) ) {
			return $this->key_cache[ $uuid ];
		}
		if ( null !== $this->ahead && array_key_exists( $uuid, $this->ahead ) ) {
			$ahead = $this->ahead[ $uuid ];
			return null === $ahead || '' === (string) $ahead['local_key'] ? null : (string) $ahead['local_key'];
		}
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Request-local forward and reverse identity cache.
			$wpdb->prepare( "SELECT local_key, resource_type FROM %i WHERE pair_id = %d AND resource_uuid = %s AND local_key <> ''", $this->table, $this->pair_id, $uuid ),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			Answered::check( $wpdb );
			return null;
		}
		$this->key_cache[ $uuid ] = (string) $row['local_key'];
		$this->uuid_cache[ $row['resource_type'] . ':' . $row['local_key'] ] = $uuid;
		return (string) $row['local_key'];
	}

	/**
	 * The resource type recorded with a UUID's identity, or null when it has none here.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function type_for( string $uuid ): ?string {
		$this->refresh_identity_cache();
		if ( array_key_exists( $uuid, $this->type_cache ) ) {
			return $this->type_cache[ $uuid ];
		}
		$wpdb                      = $this->wpdb;
		$type                      = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Request-local identity cache.
			$wpdb->prepare( "SELECT resource_type FROM %i WHERE pair_id = %d AND resource_uuid = %s AND local_key <> ''", $this->table, $this->pair_id, $uuid )
		);
		$this->type_cache[ $uuid ] = is_string( $type ) ? $type : null;
		return $this->type_cache[ $uuid ];
	}

	/**
	 * Record or replace the local key of a UUID. Baseline columns are untouched.
	 *
	 * @param string $uuid      Resource UUID.
	 * @param string $type      Resource type.
	 * @param string $local_key Local key.
	 * @throws \RuntimeException When the local resource already has another identity.
	 */
	public function map( string $uuid, string $type, string $local_key ): void {
		$existing = $this->uuid_for( $type, $local_key );
		if ( null !== $existing && $existing !== $uuid ) {
			// One local resource never gets a second identity.
			throw new \RuntimeException( 'This local resource already has another StageBridge identity.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$this->refresh_identity_cache();
		if ( $existing === $uuid && ( $this->key_cache[ $uuid ] ?? null ) === $local_key ) {
			// This request already wrote or read exactly this mapping (both directions), and no
			// store changed a mapping since: the row holds this UUID, type and key, so writing it
			// again would change nothing but its updated_at.
			return;
		}
		$this->changed_identity();
		foreach ( $this->uuid_cache as $key => $cached ) {
			if ( $cached === $uuid || $key === $type . ':' . $local_key ) {
				unset( $this->uuid_cache[ $key ] );
			}
		}
		foreach ( $this->key_cache as $identity => $key ) {
			if ( $identity === $uuid || $key === $local_key ) {
				unset( $this->key_cache[ $identity ] );
			}
		}
		$wpdb = $this->wpdb;

		$now = UtcDatetime::format( (int) $this->clock->now() );

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
			$wpdb->prepare(
				'INSERT INTO %i (resource_uuid, pair_id, resource_type, local_key, created_at, updated_at) VALUES (%s, %d, %s, %s, %s, %s)
				ON DUPLICATE KEY UPDATE resource_type = %s, local_key = %s, updated_at = %s',
				$this->table,
				$uuid,
				$this->pair_id,
				$type,
				$local_key,
				$now,
				$now,
				$type,
				$local_key,
				$now
			)
		);
		if ( '' === $wpdb->last_error ) {
			$this->uuid_cache[ $type . ':' . $local_key ] = $uuid;
			$this->key_cache[ $uuid ]                     = $local_key;
		}
		$this->count_refused();
	}

	/**
	 * Identities and baselines this request read or wrote that the database refused.
	 *
	 * @var int
	 */
	private $refused = 0;

	/**
	 * How many identities (map(), prime_identities()) and baselines (get(), entries_of(), type_page(), for_type(),
	 * commit(), commit_many()) the database refused so far. Most callers go on after a refused write: the next check
	 * finds the difference. Who writes the first baseline of a pair looks here, and so does a check for what it read.
	 */
	public function refused(): int {
		return $this->refused;
	}

	/**
	 * Count a read or write the database refused.
	 */
	private function count_refused(): void {
		$this->refused += '' === (string) $this->wpdb->last_error ? 0 : 1;
	}

	/**
	 * Rows per INSERT when identities are written a page at a time.
	 */
	private const BULK_ROWS = 100;

	/**
	 * UUID of each local key, giving a new UUID to each key that has none.
	 * One query reads the page, one INSERT per 100 new keys writes, and one
	 * query reads back who won. When another request gave a key a UUID at the
	 * same time, the row written first (lowest id) is kept by both requests
	 * and this request unmaps its own, so the key keeps one identity.
	 *
	 * @param string   $type Resource type.
	 * @param string[] $keys Local keys, empty keys are ignored.
	 * @return array<int|string, string> UUID by local key, in the order given (PHP keeps numeric keys as integers).
	 * @throws \RuntimeException When the identities cannot be written or read back.
	 */
	public function claim_many( string $type, array $keys ): array {
		$keys = self::bulk_keys( $keys );
		if ( array() === $keys ) {
			return array();
		}
		$known = $this->prime_identities( array( $type => $keys ) );
		$fresh = array();
		foreach ( $keys as $key ) {
			if ( null === ( $known[ $type . ':' . $key ] ?? null ) ) {
				$fresh[] = array( Uuid::v4(), $type, $key );
			}
		}
		$won = array();
		if ( array() !== $fresh ) {
			$this->insert_many( $fresh, false );
			$won = $this->settle_many( $fresh );
		}

		$uuids = array();
		foreach ( $keys as $key ) {
			$uuid = $won[ $type . ':' . $key ] ?? $known[ $type . ':' . $key ] ?? '';
			if ( '' === $uuid ) {
				// Never an empty identity: every resource given one would be taken for the same resource.
				throw new \RuntimeException( 'StageBridge could not read back a resource identity.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
			$uuids[ $key ] = (string) $uuid;
		}
		return $uuids;
	}

	/**
	 * Record many mappings, as map() would one after the other: a key that
	 * already has another UUID is refused, and a UUID that moves leaves its
	 * old key. One query per type reads the page, one INSERT per 100 rows
	 * writes and one query reads back who won, so a key another request
	 * mapped at the same time keeps one identity and this request is refused.
	 *
	 * @param list<array{0: string, 1: string, 2: string}> $mappings UUID, resource type and local key of each.
	 * @throws \RuntimeException When a local resource already has, or was just given, another identity.
	 */
	public function map_many( array $mappings ): void {
		$wanted = array();
		foreach ( $mappings as $mapping ) {
			list( $uuid, $type, $key ) = array( (string) $mapping[0], (string) $mapping[1], (string) $mapping[2] );
			$slot                      = $type . ':' . $key;
			if ( isset( $wanted[ $slot ] ) && $wanted[ $slot ] !== $uuid ) {
				throw new \RuntimeException( 'This local resource already has another StageBridge identity.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
			$wanted[ $slot ] = $uuid;
		}
		if ( array() === $wanted ) {
			return;
		}
		$known = array();
		foreach ( array_chunk( array_keys( $wanted ), self::BULK_ROWS * 2 ) as $page ) {
			$group = array();
			foreach ( $page as $slot ) {
				list( $type, $key ) = explode( ':', $slot, 2 );
				$group[ $type ][]   = $key;
			}
			$known = array_merge( $known, $this->prime_identities( $group ) );
		}

		$write = array();
		foreach ( $mappings as $mapping ) {
			list( $uuid, $type, $key ) = array( (string) $mapping[0], (string) $mapping[1], (string) $mapping[2] );
			$existing                  = $known[ $type . ':' . $key ] ?? null;
			if ( null !== $existing && $existing !== $uuid ) {
				// One local resource never gets a second identity.
				throw new \RuntimeException( 'This local resource already has another StageBridge identity.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
			if ( null === $existing ) {
				// A key already mapped to this UUID is left as it is, as map() leaves it.
				$write[ $uuid ] = array( $uuid, $type, $key );
			}
		}
		if ( array() === $write ) {
			return;
		}
		// The last mapping of a UUID wins, as when map() is called in order.
		$write = array_values( $write );
		$this->insert_many( $write, true );
		$won = $this->settle_many( $write );
		foreach ( $write as $row ) {
			if ( ( $won[ $row[1] . ':' . $row[2] ] ?? null ) !== $row[0] ) {
				throw new \RuntimeException( 'This local resource already has another StageBridge identity.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
		}
	}

	/**
	 * Every local key of a type that has an identity here, read a page at a time.
	 *
	 * @param string $type Resource type.
	 * @return \Generator<string, string> Local key by UUID.
	 * @throws \RuntimeException When the table cannot be read.
	 */
	public function mapped( string $type ): iterable {
		$wpdb = $this->wpdb;
		$last = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, resource_uuid, local_key FROM %i WHERE pair_id = %d AND resource_type = %s AND local_key <> '' AND id > %d ORDER BY id LIMIT %d", $this->table, $this->pair_id, $type, $last, $this->page_size ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live sync state, read a page at a time.
			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'StageBridge could not read resource identities.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
			$count = count( $rows );
			foreach ( $rows as $row ) {
				$last = (int) $row['id'];
				yield (string) $row['resource_uuid'] => (string) $row['local_key'];
			}
		} while ( $count === $this->page_size );
	}

	/**
	 * Distinct non-empty keys, in order.
	 *
	 * @param string[] $keys Keys.
	 * @return list<string>
	 */
	private static function bulk_keys( array $keys ): array {
		$unique = array();
		foreach ( $keys as $key ) {
			$key = (string) $key;
			if ( '' !== $key ) {
				$unique[ $key ] = true;
			}
		}
		return array_map( 'strval', array_keys( $unique ) );
	}

	/**
	 * Write identity rows, 100 per statement.
	 *
	 * @param list<array{0: string, 1: string, 2: string}> $rows   UUID, type and key.
	 * @param bool                                         $update Whether a UUID that has a row moves to the new key.
	 * @throws \RuntimeException When a row cannot be written.
	 */
	private function insert_many( array $rows, bool $update ): void {
		$this->refresh_identity_cache();
		$this->changed_identity();
		$this->uuid_cache = array();
		$this->key_cache  = array();
		$this->type_cache = array();

		$wpdb = $this->wpdb;
		$now  = UtcDatetime::format( (int) $this->clock->now() );
		foreach ( array_chunk( $rows, self::BULK_ROWS ) as $chunk ) {
			$values = array();
			$args   = array( $this->table );
			foreach ( $chunk as $row ) {
				$values[] = '(%s, %d, %s, %s, %s, %s)';
				array_push( $args, $row[0], $this->pair_id, $row[1], $row[2], $now, $now );
			}
			$sql = 'INSERT INTO %i (resource_uuid, pair_id, resource_type, local_key, created_at, updated_at) VALUES ' . implode( ', ', $values )
				. ( $update ? ' ON DUPLICATE KEY UPDATE resource_type = VALUES(resource_type), local_key = VALUES(local_key), updated_at = VALUES(updated_at)' : '' );
			$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only generated placeholders are concatenated; live sync state, never cached.
			if ( '' !== $wpdb->last_error ) {
				throw new \RuntimeException( 'StageBridge could not record resource identities.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
		}
	}

	/**
	 * Read back the identity of each key just written. The row with the
	 * lowest id holds the key; any other row this request wrote for that key
	 * lost a race and is unmapped, so every request settles on the same
	 * identity and a key never keeps two.
	 *
	 * @param list<array{0: string, 1: string, 2: string}> $rows UUID, type and key just written.
	 * @return array<string, string> Winning UUID by "type:key".
	 * @throws \RuntimeException When they cannot be read back.
	 */
	private function settle_many( array $rows ): array {
		$wpdb    = $this->wpdb;
		$by_type = array();
		$ours    = array();
		foreach ( $rows as $row ) {
			$by_type[ $row[1] ][]              = $row[2];
			$ours[ $row[1] . ':' . $row[2] ][] = $row[0];
		}

		$won  = array();
		$lost = array();
		foreach ( $by_type as $type => $keys ) {
			foreach ( array_chunk( array_values( array_unique( $keys ) ), self::BULK_ROWS * 2 ) as $page ) {
				// Exact keys only (see uuid_for()): a name that only looks equal is another key with its own winner.
				$placeholders = implode( ',', array_fill( 0, count( $page ), '%s' ) );
				$query        = $wpdb->prepare( 'SELECT resource_uuid, local_key FROM %i WHERE pair_id = %d AND resource_type = %s AND local_key IN (' . $placeholders . ') AND BINARY local_key IN (' . $placeholders . ') ORDER BY id ASC', array_merge( array( $this->table, $this->pair_id, (string) $type ), $page, $page ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are concatenated.
				$read         = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Live sync state, never cached.
				if ( '' !== $wpdb->last_error || ! is_array( $read ) ) {
					// Who holds each key is not known: the rows stay, and the next try reads them.
					throw new \RuntimeException( 'StageBridge could not read back resource identities.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
				}
				foreach ( $read as $found ) {
					$slot = $type . ':' . $found['local_key'];
					if ( ! isset( $won[ $slot ] ) ) {
						$won[ $slot ] = (string) $found['resource_uuid'];
					} elseif ( in_array( $found['resource_uuid'], $ours[ $slot ] ?? array(), true ) ) {
						$lost[] = (string) $found['resource_uuid'];
					}
				}
			}
		}
		if ( array() !== $lost ) {
			// The row stays, so nothing that names it is lost; it only no longer names this key.
			$placeholders = implode( ',', array_fill( 0, count( $lost ), '%s' ) );
			$this->quiet_unmap( $wpdb->prepare( "UPDATE %i SET local_key = '' WHERE pair_id = %d AND resource_uuid IN (" . $placeholders . ')', array_merge( array( $this->table, $this->pair_id ), $lost ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are concatenated.
			$this->changed_identity();
		}

		foreach ( $won as $slot => $uuid ) {
			$this->uuid_cache[ $slot ] = $uuid;
			$this->key_cache[ $uuid ]  = (string) substr( $slot, strpos( $slot, ':' ) + 1 );
		}
		return $won;
	}

	/**
	 * Run an UPDATE that sets the empty key without printing a database error. A site with the
	 * early unique index "resource_key" refuses a second empty key; the index is dropped and the
	 * UPDATE runs once more, so an unmapped resource never collides and no error reaches the log.
	 *
	 * @param string $query Prepared UPDATE.
	 * @throws \RuntimeException When the UPDATE fails for a reason other than the early index.
	 */
	private function quiet_unmap( string $query ): void {
		$wpdb     = $this->wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			$wpdb->query( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live sync state, already prepared by the only caller.
			if ( '' !== $wpdb->last_error && Schema::duplicate_key_error( $wpdb ) ) {
				// Only a duplicate key means the early unique index: drop it and run the UPDATE once more.
				Schema::drop_legacy_unique( $wpdb, $this->table );
				$wpdb->last_error = '';
				$wpdb->query( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live sync state, already prepared by the only caller.
			}
			$error = $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		if ( '' !== $error ) {
			// Never cached as unmapped: the row still holds its key.
			\StageBridge\DebugLog::write( 'StageBridge: could not unmap a resource: ' . $error );
			throw new \RuntimeException( 'A resource could not be unmapped.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing.
		}
	}

	/**
	 * Tables of this site known to be there, in this request.
	 *
	 * @var array<string, true>
	 */
	private $tables_seen = array();

	/**
	 * Whether the table of a space holds a row with an ID, in this site's own database (ChecksRowIds).
	 *
	 * The table is the space's, with the prefix of this site's own tables, as a full restore settles it
	 * (Recovery\RestoredIdentities): on a staging site it is staging's table. Its name and ID column come from an
	 * adapter's declaration and are used only as IdSpaces::table() validates them, as identifiers of a prepared
	 * statement; the key only when it is a whole number. One row is read, and only its ID.
	 *
	 * @param string $space     Space, as KeyedByRowId::id_space() gives it.
	 * @param string $local_key Local key: the row's ID.
	 * @return bool|null Null when it cannot tell: the space or the key is not one, or the table is not on this site.
	 * @throws \RuntimeException When the table cannot be read.
	 */
	public function row_exists( string $space, string $local_key ): ?bool {
		$table = IdSpaces::table( $space );
		$own   = strlen( self::OWN_TABLE );
		if ( null === $table || 1 !== preg_match( '/^[1-9][0-9]{0,17}$/', $local_key ) || strlen( $this->table ) <= $own || self::OWN_TABLE !== substr( $this->table, -$own ) ) {
			return null;
		}
		$objects = substr( $this->table, 0, -$own ) . $table[0];
		$wpdb    = $this->wpdb;
		if ( ! isset( $this->tables_seen[ $objects ] ) ) {
			$listed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $objects ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Asked once per table and request, only before a write.
			if ( '' !== $wpdb->last_error ) {
				throw new \RuntimeException( 'A table of the site could not be listed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing.
			}
			// Without regard to case: with lower_case_table_names=1 MySQL lists WP_posts as wp_posts.
			if ( ! is_string( $listed ) || 0 !== strcasecmp( $objects, $listed ) ) {
				return null;
			}
			$this->tables_seen[ $objects ] = true;
		}
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i = %d LIMIT 1', $table[1], $objects, $table[1], (int) $local_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The row as it is now, right before a write.
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'A row of the site could not be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing.
		}
		return null !== $found;
	}

	/**
	 * Forget the local key of a UUID. The row stays so its baseline or tombstone survives.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function unmap( string $uuid ): void {
		$this->refresh_identity_cache();
		$this->changed_identity();
		$this->uuid_cache = array();
		$this->key_cache  = array();
		$this->type_cache = array();
		$wpdb             = $this->wpdb;

		$query = $wpdb->prepare(
			"UPDATE %i SET local_key = '', updated_at = %s WHERE pair_id = %d AND resource_uuid = %s",
			$this->table,
			UtcDatetime::format( (int) $this->clock->now() ),
			$this->pair_id,
			$uuid
		);
		$this->quiet_unmap( $query );
	}

	/**
	 * Baseline entry of a resource.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function get( string $uuid ): ?BaselineEntry {
		if ( null !== $this->ahead && array_key_exists( $uuid, $this->ahead ) ) {
			$ahead = $this->ahead[ $uuid ];
			return null === $ahead || null === $ahead['baseline_fingerprint'] ? null : $this->entry( $ahead );
		}
		$wpdb = $this->wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
			$wpdb->prepare(
				'SELECT resource_uuid, resource_type, state, baseline_fingerprint, field_fingerprints, baseline_job_id, tombstone_job_id
				FROM %i WHERE pair_id = %d AND resource_uuid = %s AND baseline_fingerprint IS NOT NULL',
				$this->table,
				$this->pair_id,
				$uuid
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			$this->count_refused();
			return null;
		}
		return $this->entry( $row );
	}

	/**
	 * Baseline entries of one type for some UUIDs, one query per page of them.
	 *
	 * @param string   $type  Resource type.
	 * @param string[] $uuids UUIDs.
	 * @return array<string, BaselineEntry>
	 */
	public function entries_of( string $type, array $uuids ): array {
		$wpdb    = $this->wpdb;
		$entries = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $uuids ) ) ), 250 ) as $chunk ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live sync state, read a page at a time.
				$wpdb->prepare(
					'SELECT resource_uuid, resource_type, state, baseline_fingerprint, field_fingerprints, baseline_job_id, tombstone_job_id
					FROM %i WHERE pair_id = %d AND resource_type = %s AND baseline_fingerprint IS NOT NULL AND resource_uuid IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only placeholders are added; arguments match them.
					array_merge( array( $this->table, $this->pair_id, $type ), $chunk )
				),
				ARRAY_A
			);
			$this->count_refused();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$entries[ (string) $row['resource_uuid'] ] = $this->entry( $row );
			}
		}
		return $entries;
	}

	/**
	 * A page of one type's baseline entries by row ID.
	 *
	 * @param string $type     Resource type.
	 * @param int    $after_id Only rows after this one.
	 * @param int    $limit    Most entries.
	 * @return array{entries: array<string, BaselineEntry>, last: int}
	 */
	public function type_page( string $type, int $after_id, int $limit ): array {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live sync state, read a page at a time.
			$wpdb->prepare(
				'SELECT id, resource_uuid, resource_type, state, baseline_fingerprint, field_fingerprints, baseline_job_id, tombstone_job_id
				FROM %i WHERE pair_id = %d AND resource_type = %s AND baseline_fingerprint IS NOT NULL AND id > %d
				ORDER BY id LIMIT %d',
				$this->table,
				$this->pair_id,
				$type,
				$after_id,
				max( 1, $limit )
			),
			ARRAY_A
		);
		$this->count_refused();
		$entries = array();
		$last    = $after_id;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$entries[ (string) $row['resource_uuid'] ] = $this->entry( $row );
			$last                                      = (int) $row['id'];
		}
		return array(
			'entries' => $entries,
			'last'    => $last,
		);
	}

	/**
	 * Every baseline entry of one type, read in pages so memory stays flat.
	 *
	 * @param string $type Resource type.
	 * @return \Generator<int, BaselineEntry>
	 */
	public function for_type( string $type ): iterable {
		$wpdb = $this->wpdb;

		$after = 0;
		do {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
				$wpdb->prepare(
					'SELECT id, resource_uuid, resource_type, state, baseline_fingerprint, field_fingerprints, baseline_job_id, tombstone_job_id
					FROM %i WHERE pair_id = %d AND resource_type = %s AND baseline_fingerprint IS NOT NULL AND id > %d
					ORDER BY id LIMIT %d',
					$this->table,
					$this->pair_id,
					$type,
					$after,
					$this->page_size
				),
				ARRAY_A
			);
			$this->count_refused();
			$rows    = is_array( $rows ) ? $rows : array();
			$fetched = count( $rows );

			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				yield $this->entry( $row );
			}
		} while ( $fetched === $this->page_size );
	}

	/**
	 * Store the latest baseline entry, replacing the previous one. The local key is untouched.
	 *
	 * @param BaselineEntry $entry Entry.
	 */
	public function commit( BaselineEntry $entry ): void {
		$wpdb = $this->wpdb;

		$now = UtcDatetime::format( (int) $this->clock->now() );

		if ( $entry->is_tombstoned() ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
				$wpdb->prepare(
					"INSERT INTO %i (resource_uuid, pair_id, resource_type, state, baseline_fingerprint, field_fingerprints, baseline_job_id, tombstoned_at, tombstone_job_id, created_at, updated_at)
					VALUES (%s, %d, %s, 'tombstoned', %s, NULL, NULL, %s, %d, %s, %s)
					ON DUPLICATE KEY UPDATE resource_type = %s, state = 'tombstoned', baseline_fingerprint = %s, field_fingerprints = NULL,
					tombstoned_at = %s, tombstone_job_id = %d, updated_at = %s",
					$this->table,
					$entry->uuid(),
					$this->pair_id,
					$entry->type(),
					$entry->fingerprint(),
					$now,
					$entry->job_id(),
					$now,
					$now,
					$entry->type(),
					$entry->fingerprint(),
					$now,
					$entry->job_id(),
					$now
				)
			);
			$this->count_refused();
			return;
		}

		$fields = (string) wp_json_encode( $entry->stored_fields() );

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
			$wpdb->prepare(
				"INSERT INTO %i (resource_uuid, pair_id, resource_type, state, baseline_fingerprint, field_fingerprints, baseline_job_id, tombstoned_at, tombstone_job_id, created_at, updated_at)
				VALUES (%s, %d, %s, 'active', %s, %s, %d, NULL, NULL, %s, %s)
				ON DUPLICATE KEY UPDATE resource_type = %s, state = 'active', baseline_fingerprint = %s, field_fingerprints = %s,
				baseline_job_id = %d, tombstoned_at = NULL, tombstone_job_id = NULL, updated_at = %s",
				$this->table,
				$entry->uuid(),
				$this->pair_id,
				$entry->type(),
				$entry->fingerprint(),
				$fields,
				$entry->job_id(),
				$now,
				$now,
				$entry->type(),
				$entry->fingerprint(),
				$fields,
				$entry->job_id(),
				$now
			)
		);
		$this->count_refused();
	}

	/**
	 * Store active entries with one statement per group, tombstones one by one.
	 *
	 * Each group holds at most COMMIT_ROWS entries and about COMMIT_BYTES of
	 * values, far below any max_allowed_packet. The statement is the same
	 * INSERT ... ON DUPLICATE KEY UPDATE as commit(), with VALUES() naming the
	 * row's own values, so a UUID listed twice ends as its last entry, as it
	 * would one statement at a time.
	 *
	 * @param BaselineEntry[] $entries Entries.
	 * @phpstan-param list<BaselineEntry> $entries
	 */
	public function commit_many( array $entries ): void {
		$now   = UtcDatetime::format( (int) $this->clock->now() );
		$group = array();
		$bytes = 0;
		foreach ( $entries as $entry ) {
			if ( $entry->is_tombstoned() ) {
				$this->commit_group( $group, $now );
				$group = array();
				$bytes = 0;
				$this->commit( $entry );
				continue;
			}
			$fields  = (string) wp_json_encode( $entry->stored_fields() );
			$group[] = array( $entry, $fields );
			$bytes  += strlen( $fields ) + strlen( $entry->fingerprint() ) + strlen( $entry->uuid() ) + strlen( $entry->type() ) + 100;
			if ( count( $group ) >= self::COMMIT_ROWS || $bytes >= self::COMMIT_BYTES ) {
				$this->commit_group( $group, $now );
				$group = array();
				$bytes = 0;
			}
		}
		$this->commit_group( $group, $now );
	}

	/**
	 * One statement for a group of active entries.
	 *
	 * @param list<array{0: BaselineEntry, 1: string}> $group Entries with their encoded field fingerprints.
	 * @param string                                   $now   Time stamp.
	 */
	private function commit_group( array $group, string $now ): void {
		if ( array() === $group ) {
			return;
		}
		$wpdb   = $this->wpdb;
		$values = array();
		foreach ( $group as $row ) {
			$values[] = $wpdb->prepare( "(%s, %d, %s, 'active', %s, %s, %d, NULL, NULL, %s, %s)", $row[0]->uuid(), $this->pair_id, $row[0]->type(), $row[0]->fingerprint(), $row[1], $row[0]->job_id(), $now, $now );
		}
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Live sync state, never cached. Every value list was prepared above.
			$wpdb->prepare(
				'INSERT INTO %i (resource_uuid, pair_id, resource_type, state, baseline_fingerprint, field_fingerprints, baseline_job_id, tombstoned_at, tombstone_job_id, created_at, updated_at) VALUES ',
				$this->table
			) . implode( ', ', $values ) . ' ON DUPLICATE KEY UPDATE resource_type = VALUES(resource_type), state = VALUES(state), baseline_fingerprint = VALUES(baseline_fingerprint), field_fingerprints = VALUES(field_fingerprints),
			baseline_job_id = VALUES(baseline_job_id), tombstoned_at = NULL, tombstone_job_id = NULL, updated_at = VALUES(updated_at)'
		);
		$this->count_refused();
	}

	/**
	 * Baseline entry from a row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private function entry( array $row ): BaselineEntry {
		$fields = json_decode( (string) $row['field_fingerprints'], true );
		$fields = is_array( $fields ) ? array_map( 'strval', $fields ) : array();

		if ( BaselineEntry::STATE_TOMBSTONED === $row['state'] ) {
			return BaselineEntry::tombstone( (string) $row['resource_uuid'], (string) $row['resource_type'], (string) $row['baseline_fingerprint'], (int) $row['tombstone_job_id'] );
		}

		return BaselineEntry::active( (string) $row['resource_uuid'], (string) $row['resource_type'], (string) $row['baseline_fingerprint'], $fields, (int) $row['baseline_job_id'] );
	}
}
