<?php
/**
 * Community table definitions.
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

defined( 'ABSPATH' ) || exit;

/**
 * The six Community tables, written in the format dbDelta expects.
 *
 * Pro and other extensions never fork this schema. Bump VERSION whenever a
 * statement changes so existing sites run dbDelta again.
 */
final class Schema {

	/**
	 * Schema version stored in the stagebridge_db_version option.
	 */
	public const VERSION = 10;

	/**
	 * Drop the unique index "resource_key" an early build put on (resource_type, local_key). An
	 * unmapped resource has the empty key, so the second one collided. dbDelta never drops indexes.
	 *
	 * @param \wpdb  $wpdb  Database.
	 * @param string $table Resources table.
	 */
	public static function drop_legacy_unique( \wpdb $wpdb, string $table ): void {
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'resource_key' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema maintenance.
		if ( array() === $rows ) {
			return;
		}
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index'];
			}
		);
		$columns = array_map(
			static function ( array $row ): string {
				return (string) $row['Column_name'];
			},
			$rows
		);
		foreach ( $rows as $row ) {
			if ( 0 !== (int) $row['Non_unique'] ) {
				return;
			}
		}
		if ( array( 'resource_type', 'local_key' ) !== $columns ) {
			// Not the early index: it is not ours to drop.
			return;
		}
		$previous = $wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX resource_key', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Schema maintenance.
		$gone = false !== stripos( $wpdb->last_error, 'Can\'t DROP' );
		$wpdb->suppress_errors( $previous );
		// 1091: another request dropped it first.
		if ( '' !== $wpdb->last_error && ! $gone ) {
			\StageBridge\DebugLog::write( 'StageBridge: could not drop the early resource_key index: ' . $wpdb->last_error );
		}
	}

	/**
	 * Whether the last query failed on a duplicate key (error 1062). Read from the message, as wpdb keeps no number.
	 *
	 * @param \wpdb $wpdb Database.
	 */
	public static function duplicate_key_error( \wpdb $wpdb ): bool {
		return false !== stripos( $wpdb->last_error, 'Duplicate entry' );
	}

	/**
	 * Table keys mapped to their unprefixed names.
	 */
	private const TABLES = array(
		'pairs'     => 'stagebridge_pairs',
		'resources' => 'stagebridge_resources',
		'jobs'      => 'stagebridge_jobs',
		'job_items' => 'stagebridge_job_items',
		'leases'    => 'stagebridge_leases',
		'snapshots' => 'stagebridge_snapshots',
	);

	/**
	 * Site table prefix, for example "wp_" or "wp_3_".
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Charset and collation clause from wpdb::get_charset_collate().
	 *
	 * @var string
	 */
	private $charset_collate;

	/**
	 * Constructor.
	 *
	 * @param string $prefix          Site table prefix.
	 * @param string $charset_collate Charset and collation clause.
	 */
	public function __construct( string $prefix, string $charset_collate ) {
		$this->prefix          = $prefix;
		$this->charset_collate = $charset_collate;
	}

	/**
	 * Site table prefix.
	 */
	public function prefix(): string {
		return $this->prefix;
	}

	/**
	 * Full table names keyed by table key.
	 *
	 * @return array<string, string>
	 */
	public function table_names(): array {
		$names = array();
		foreach ( self::TABLES as $key => $name ) {
			$names[ $key ] = $this->prefix . $name;
		}
		return $names;
	}

	/**
	 * Full name of one table.
	 *
	 * @param string $key Table key, for example "jobs".
	 * @throws \InvalidArgumentException When the key is unknown.
	 */
	public function table( string $key ): string {
		if ( ! isset( self::TABLES[ $key ] ) ) {
			throw new \InvalidArgumentException( sprintf( 'Unknown StageBridge table "%s".', $key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $this->prefix . self::TABLES[ $key ];
	}

	/**
	 * CREATE TABLE statements for dbDelta, keyed by table key.
	 *
	 * @return array<string, string>
	 */
	public function create_statements(): array {
		$statements = array();
		foreach ( $this->columns() as $key => $body ) {
			$statements[ $key ] = 'CREATE TABLE ' . $this->table( $key ) . " (\n" . $body . "\n) " . $this->charset_collate . ';';
		}
		return $statements;
	}

	/**
	 * Column and index definitions per table.
	 *
	 * UUIDs are char(36). Fingerprints are sha256 hex, char(64). Indexed varchar
	 * columns stay at 191 characters or less for utf8mb4 index limits. URLs are
	 * not indexed and use varchar(2048) so long staging URLs are never cut off.
	 *
	 * @return array<string, string>
	 */
	private function columns(): array {
		return array(
			// Pairing, identities, capabilities and security metadata.
			'pairs'     => implode(
				",\n",
				array(
					'  id bigint(20) unsigned NOT NULL AUTO_INCREMENT',
					'  pair_uuid char(36) NOT NULL',
					'  local_site_uuid char(36) NOT NULL',
					'  peer_site_uuid char(36) NOT NULL',
					"  label varchar(191) NOT NULL DEFAULT ''",
					"  role varchar(20) NOT NULL DEFAULT ''",
					"  topology varchar(32) NOT NULL DEFAULT ''",
					"  peer_url varchar(2048) NOT NULL DEFAULT ''",
					"  status varchar(20) NOT NULL DEFAULT 'pending'",
					'  same_host tinyint(1) unsigned NOT NULL DEFAULT 0',
					'  capabilities longtext NULL',
					'  security_meta longtext NULL',
					'  baseline_job_id bigint(20) unsigned NULL',
					'  baseline_at datetime NULL',
					'  created_at datetime NOT NULL',
					'  updated_at datetime NOT NULL',
					'  PRIMARY KEY  (id)',
					'  UNIQUE KEY pair_uuid (pair_uuid)',
					'  KEY status (status)',
				)
			),
			// Resource identities, mappings, fingerprints, state, tombstones and adapter information.
			'resources' => implode(
				",\n",
				array(
					'  id bigint(20) unsigned NOT NULL AUTO_INCREMENT',
					'  resource_uuid char(36) NOT NULL',
					'  pair_id bigint(20) unsigned NOT NULL DEFAULT 0',
					'  resource_type varchar(64) NOT NULL',
					"  local_key varchar(191) NOT NULL DEFAULT ''",
					"  adapter varchar(64) NOT NULL DEFAULT ''",
					"  state varchar(20) NOT NULL DEFAULT 'active'",
					'  baseline_fingerprint char(64) NULL',
					'  field_fingerprints longtext NULL',
					'  baseline_job_id bigint(20) unsigned NULL',
					'  tombstoned_at datetime NULL',
					'  tombstone_job_id bigint(20) unsigned NULL',
					'  created_at datetime NOT NULL',
					'  updated_at datetime NOT NULL',
					'  PRIMARY KEY  (id)',
					'  UNIQUE KEY pair_resource (pair_id,resource_uuid)',
					'  KEY resource_uuid (resource_uuid)',
					'  KEY local_lookup (resource_type,local_key)',
					'  KEY pair_state (pair_id,state)',
					'  KEY pair_type_id (pair_id,resource_type,id)',
				)
			),
			// Job state, direction, scope, phase, cursor and metrics.
			'jobs'      => implode(
				",\n",
				array(
					'  id bigint(20) unsigned NOT NULL AUTO_INCREMENT',
					'  operation_id char(36) NOT NULL',
					'  pair_id bigint(20) unsigned NOT NULL DEFAULT 0',
					'  job_type varchar(32) NOT NULL',
					"  direction varchar(16) NOT NULL DEFAULT ''",
					"  status varchar(20) NOT NULL DEFAULT 'queued'",
					"  phase varchar(20) NOT NULL DEFAULT 'discover'",
					'  scope longtext NULL',
					'  job_cursor longtext NULL',
					'  metrics longtext NULL',
					'  error_message text NULL',
					'  created_by bigint(20) unsigned NOT NULL DEFAULT 0',
					'  created_at datetime NOT NULL',
					'  updated_at datetime NOT NULL',
					'  started_at datetime NULL',
					'  finished_at datetime NULL',
					// A person's permission for the job to run in the background, as JSON. Only BackgroundJobs writes it.
					'  background longtext NULL',
					'  PRIMARY KEY  (id)',
					'  UNIQUE KEY operation_id (operation_id)',
					'  KEY pair_status (pair_id,status)',
					'  KEY type_status (job_type,status,id)',
					'  KEY pair_type_status (pair_id,job_type,status,id)',
					// One character is enough to find the few jobs that hold a grant without reading every job.
					'  KEY background (background(1))',
				)
			),
			// Planned resource operations, payload references, results, conflicts and errors.
			'job_items' => implode(
				",\n",
				array(
					'  id bigint(20) unsigned NOT NULL AUTO_INCREMENT',
					'  job_id bigint(20) unsigned NOT NULL',
					'  operation_id char(36) NOT NULL',
					'  resource_uuid char(36) NOT NULL',
					'  resource_type varchar(64) NOT NULL',
					'  item_action varchar(20) NOT NULL',
					"  status varchar(20) NOT NULL DEFAULT 'planned'",
					'  seq int(10) unsigned NOT NULL DEFAULT 0',
					"  payload_ref varchar(191) NOT NULL DEFAULT ''",
					'  plan_data longtext NULL',
					'  result longtext NULL',
					"  conflict_type varchar(32) NOT NULL DEFAULT ''",
					'  conflict_data longtext NULL',
					'  error_message text NULL',
					'  attempts smallint(5) unsigned NOT NULL DEFAULT 0',
					'  created_at datetime NOT NULL',
					'  updated_at datetime NOT NULL',
					'  work_parent bigint(20) unsigned NOT NULL DEFAULT 0',
					'  work_generation bigint(20) unsigned NOT NULL DEFAULT 0',
					"  work_name varbinary(255) NOT NULL DEFAULT ''",
					'  PRIMARY KEY  (id)',
					'  UNIQUE KEY operation_id (operation_id)',
					'  KEY work_children (job_id,resource_type,work_parent,status,work_name)',
					'  KEY work_collection (job_id,resource_type,id)',
					'  KEY job_status (job_id,status,seq)',
					'  KEY job_seq (job_id,seq,id)',
					'  KEY resource_uuid (resource_uuid)',
				)
			),
			// Short lived job and resource leases.
			'leases'    => implode(
				",\n",
				array(
					'  id bigint(20) unsigned NOT NULL AUTO_INCREMENT',
					'  lease_key varchar(191) NOT NULL',
					'  owner_token char(36) NOT NULL',
					'  job_id bigint(20) unsigned NOT NULL DEFAULT 0',
					'  expires_at datetime NOT NULL',
					'  created_at datetime NOT NULL',
					'  PRIMARY KEY  (id)',
					'  UNIQUE KEY lease_key (lease_key)',
					'  KEY expires_at (expires_at)',
				)
			),
			// Checkpoint and snapshot metadata. Payloads live in protected storage.
			'snapshots' => implode(
				",\n",
				array(
					'  id bigint(20) unsigned NOT NULL AUTO_INCREMENT',
					'  snapshot_uuid char(36) NOT NULL',
					'  pair_id bigint(20) unsigned NOT NULL DEFAULT 0',
					'  job_id bigint(20) unsigned NOT NULL DEFAULT 0',
					'  owner_id bigint(20) unsigned NOT NULL DEFAULT 0',
					'  pack_id bigint(20) unsigned NOT NULL DEFAULT 0',
					'  object_id bigint(20) unsigned NOT NULL DEFAULT 0',
					"  content_id char(64) NOT NULL DEFAULT ''",
					'  snapshot_type varchar(32) NOT NULL',
					"  status varchar(20) NOT NULL DEFAULT 'pending'",
					"  storage_ref varchar(191) NOT NULL DEFAULT ''",
					'  manifest longtext NULL',
					'  size_bytes bigint(20) unsigned NOT NULL DEFAULT 0',
					'  expires_at datetime NULL',
					'  created_at datetime NOT NULL',
					'  PRIMARY KEY  (id)',
					'  UNIQUE KEY snapshot_uuid (snapshot_uuid)',
					'  KEY job_id (job_id)',
					'  KEY type_owner (snapshot_type,owner_id,id)',
					'  KEY type_pack (snapshot_type,pack_id,id)',
					'  KEY pack_owner (snapshot_type,pack_id,owner_id)',
					'  KEY object_owner (snapshot_type,object_id,owner_id)',
					'  KEY type_content (snapshot_type,content_id,id)',
					'  KEY type_status (snapshot_type,status)',
					'  KEY expires_at (expires_at)',
				)
			),
		);
	}
}
