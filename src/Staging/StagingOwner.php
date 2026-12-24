<?php
/**
 * Whether a staging site belongs to the live site that is running.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Schema;
use StageBridge\Files\NativeFilesystem;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Uuid;
use StageBridge\Staging\Database\DatabaseHost;
use StageBridge\Staging\Database\DbError;
use StageBridge\WordPress\StoredOption;

defined( 'ABSPATH' ) || exit;

/**
 * A copy of a live site has the first site's pairs, so it would take the first site's staging for its own.
 *
 * Each pair and each job of a staging site carries the mark of the live site that made it (OwnerMark). One
 * from before the mark existed is marked the first time it is used, when what is there shows that this site
 * made it: the staging tables are in live's own database and no other live site there has the pair, or
 * staging's own record names this site's address. Everything else is for the person to say.
 */
final class StagingOwner {

	/**
	 * Live site.
	 *
	 * @var LiveEnvironment
	 */
	private $live;

	/**
	 * Live database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Live schema.
	 *
	 * @var Schema
	 */
	private $schema;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Credential box.
	 *
	 * @var SecretBox
	 */
	private $box;

	/**
	 * Live pairs.
	 *
	 * @var PairStore
	 */
	private $pairs;

	/**
	 * Constructor.
	 *
	 * @param LiveEnvironment $live   Live site.
	 * @param \wpdb           $wpdb   Live database.
	 * @param Schema          $schema Live schema.
	 * @param Clock           $clock  Clock.
	 * @param SecretBox       $box    Credential box.
	 * @param PairStore       $pairs  Live pairs.
	 */
	public function __construct( LiveEnvironment $live, \wpdb $wpdb, Schema $schema, Clock $clock, SecretBox $box, PairStore $pairs ) {
		$this->live   = $live;
		$this->wpdb   = $wpdb;
		$this->schema = $schema;
		$this->clock  = $clock;
		$this->box    = $box;
		$this->pairs  = $pairs;
	}

	/**
	 * Whether this live site made the staging site of a pair.
	 *
	 * @param Pair $pair Live pair. It gets its mark when it had none and belongs here.
	 * @throws \RuntimeException When that depends on the staging database and it cannot be read.
	 */
	public function owns( Pair $pair ): bool {
		$target = (array) ( $pair->security_meta['target'] ?? array() );
		if ( isset( $pair->security_meta['owner'] ) ) {
			return OwnerMark::fits( $pair->security_meta['owner'], $this->live, (string) ( $target['db_host'] ?? '' ) );
		}
		if ( ! $this->made_here( $target, 'pairs', $pair->pair_uuid ) ) {
			if ( ! self::may_be_here( $target, $this->live ) ) {
				return false;
			}
			$db = StagingTarget::from_array( $target, $this->box )->connect();
			try {
				if ( ! $this->named_by( $db, (string) ( $target['prefix'] ?? '' ), $pair->pair_uuid ) ) {
					return false;
				}
			} finally {
				$db->close();
			}
		}
		$this->mark( $pair );
		return true;
	}

	/**
	 * Whether this live site started the job that makes or removes a staging site.
	 *
	 * @param Job      $job       Job.
	 * @param Job|null $provision For a removal: the job that made the staging site, when it was never finished.
	 */
	public function owns_job( Job $job, ?Job $provision ): bool {
		$target = (array) ( $job->scope['target'] ?? array() );
		// The pair says it for its jobs, so a removal goes on after a person said that this site moved.
		$pair = isset( $target['pair_uuid'] ) && is_string( $target['pair_uuid'] ) ? $this->pairs->find_by_uuid( $target['pair_uuid'] ) : null;
		$pair = $pair ?? ( $job->pair_id > 0 ? $this->pairs->find( $job->pair_id ) : null );
		if ( null !== $pair && Pair::ROLE_LIVE === $pair->role ) {
			return $this->owns( $pair );
		}
		if ( isset( $job->scope['owner'] ) ) {
			return OwnerMark::fits( $job->scope['owner'], $this->live, (string) ( $target['db_host'] ?? '' ) );
		}
		// Begun before the mark existed: go by the creation that a clean up is about.
		if ( null !== $provision ) {
			return $this->owns_job( $provision, null );
		}
		return $this->made_here( $target, 'jobs', $job->operation_id );
	}

	/**
	 * Whether staging's own record of the pair names this live site's address.
	 *
	 * @param \wpdb  $db        Staging database.
	 * @param string $prefix    Staging table prefix.
	 * @param string $pair_uuid Pair UUID.
	 * @throws \RuntimeException When the database did not answer.
	 */
	public function named_by( \wpdb $db, string $prefix, string $pair_uuid ): bool {
		// A copy can still have the first site's address in a lasting object cache. The address alone decides here, and
		// a mark made now stays, so an older one says nothing. Compared with the one this request works with, which
		// stays the older one after the cache is right. The next request begins with the right one.
		StoredOption::read_again( 'home' );
		if ( (string) StoredOption::get( 'home' ) !== $this->live->stored_home() ) {
			return false;
		}
		$mirror = $this->mirror( $db, $prefix, $pair_uuid );
		return null !== $mirror && '' !== $mirror->peer_url && OwnerMark::address( $mirror->peer_url ) === OwnerMark::address( $this->live->home() );
	}

	/**
	 * Mark a pair as made by the live site that is running. Changes nothing when the row changed meanwhile.
	 *
	 * @param Pair $pair Live pair, changed in place.
	 */
	public function mark( Pair $pair ): void {
		$meta          = $pair->security_meta;
		$meta['owner'] = OwnerMark::of( $this->live, $pair->local_site_uuid );
		if ( ( $pair->security_meta['owner'] ?? null ) !== $meta['owner'] && $this->pairs->save_meta( $pair, $meta ) ) {
			$pair->security_meta = $meta;
		}
	}

	/**
	 * Remember on both sites that this live site worked with the staging site, and where this live site is now.
	 *
	 * The same random token goes to both. A copy made before has an older one, so it cannot be taken for a
	 * site that only moved.
	 *
	 * @param Pair $pair Live pair, changed in place.
	 */
	public function note_use( Pair $pair ): void {
		$meta          = $pair->security_meta;
		$last          = (array) ( $meta['used'] ?? array() );
		$token         = Uuid::v4();
		$meta['owner'] = OwnerMark::of( $this->live, $pair->local_site_uuid );
		$meta['used']  = array_values( array_filter( array( $token, $last[0] ?? null ) ) );
		if ( ! $this->pairs->save_meta( $pair, $meta ) ) {
			return;
		}
		$pair->security_meta = $meta;
		$target              = StagingTarget::from_array( (array) $meta['target'], $this->box );
		$db                  = $target->connect();
		try {
			$mirror = $this->mirror( $db, $target->prefix(), $pair->pair_uuid );
			if ( null !== $mirror ) {
				( new PairStore( $db, new Schema( $target->prefix(), '' ), $this->clock ) )->save_meta( $mirror, array( 'used' => $token ) + $mirror->security_meta );
			}
		} finally {
			$db->close();
		}
	}

	/**
	 * Whether something shows that another live site uses the staging site of a pair.
	 *
	 * Looks for this pair in the tables of other live sites, in every database that the two connections can
	 * see, and for work on staging that this site has no record of.
	 *
	 * @param Pair   $pair   Live pair.
	 * @param \wpdb  $db     Staging database.
	 * @param string $host   Database host of staging.
	 * @param string $prefix Staging table prefix.
	 * @throws StagingFailure When a database does not answer.
	 */
	public function used_elsewhere( Pair $pair, \wpdb $db, string $host, string $prefix ): bool {
		$mirror = $this->mirror( $db, $prefix, $pair->pair_uuid );
		$used   = null === $mirror ? null : ( $mirror->security_meta['used'] ?? null );
		if ( is_string( $used ) && ! in_array( $used, (array) ( $pair->security_meta['used'] ?? array() ), true ) ) {
			return true;
		}
		$own    = $this->own_tables( 'pairs' );
		$failed = __( 'StageBridge could not look for another site that uses this staging site. Try again.', 'stagebridge' );
		foreach ( array( array( $this->wpdb, true ), array( $db, DatabaseHost::same( $host, $this->live->db_host() ) ) ) as list( $connection, $is_live_server ) ) {
			$tables = $connection->get_results( $connection->prepare( 'SELECT TABLE_SCHEMA AS s, TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_NAME LIKE %s', '%' . $connection->esc_like( 'stagebridge_pairs' ) ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks for other live sites.
			if ( ! is_array( $tables ) || '' !== DbError::of( $connection ) ) {
				throw new StagingFailure( $failed ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			}
			foreach ( $tables as list( $database, $table ) ) {
				$at = array_search( strtolower( $database . '.' . $table ), $own, true );
				// The first is live's own table, which another server can have by the same name.
				if ( false !== $at && ( $at > 0 || $is_live_server ) ) {
					continue;
				}
				$found = $connection->get_var( $connection->prepare( 'SELECT 1 FROM %i.%i WHERE pair_uuid = %s AND role = %s LIMIT 1', $database, $table, $pair->pair_uuid, Pair::ROLE_LIVE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Other live sites' own state.
				if ( '' !== DbError::of( $connection ) ) {
					throw new StagingFailure( $failed ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
				}
				if ( null !== $found ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Database and name, in lower case, of a StageBridge table of this live site, first, and of its staging sites.
	 *
	 * @param string $table Table without its prefix.
	 * @return list<string>
	 */
	private function own_tables( string $table ): array {
		$names = array( strtolower( $this->live->db_name() . '.' . $this->schema->table( $table ) ) );
		foreach ( $this->pairs->all() as $pair ) {
			$target  = (array) ( $pair->security_meta['target'] ?? array() );
			$names[] = strtolower( (string) ( $target['db_name'] ?? '' ) . '.' . ( new Schema( (string) ( $target['prefix'] ?? '' ), '' ) )->table( $table ) );
		}
		return $names;
	}

	/**
	 * Staging's own record of a pair.
	 *
	 * @param \wpdb  $db        Staging database.
	 * @param string $prefix    Staging table prefix.
	 * @param string $pair_uuid Pair UUID.
	 */
	private function mirror( \wpdb $db, string $prefix, string $pair_uuid ): ?Pair {
		$hidden = $db->suppress_errors( true );
		$mirror = ( new PairStore( $db, new Schema( $prefix, '' ), $this->clock ) )->find_by_uuid( $pair_uuid );
		$db->suppress_errors( $hidden );
		return null !== $mirror && Pair::ROLE_STAGING === $mirror->role ? $mirror : null;
	}

	/**
	 * Whether the stored place of an unmarked staging site can be this live site's: a subfolder in live's own
	 * folder, and tables beside live's own in live's own database. A folder and a database that staging has
	 * for itself say nothing.
	 *
	 * @param array<string, mixed> $target Stored target.
	 * @param LiveEnvironment      $live   Live site.
	 */
	private static function may_be_here( array $target, LiveEnvironment $live ): bool {
		if ( Topology::SUBFOLDER === ( $target['topology'] ?? '' ) ) {
			if ( ! self::same_folder( dirname( (string) ( $target['root'] ?? '' ) ), $live->root() ) ) {
				return false;
			}
		}
		return Topology::DATABASE_PREFIX !== ( $target['database'] ?? '' ) || self::in_live_database( $target, $live );
	}

	/**
	 * Whether live was copied to another folder and the record still names the staging folder in the old one,
	 * while staging's copy lies in live's own folder. Files would go to and come from the folder nobody sees.
	 *
	 * @param Pair $pair Live pair.
	 */
	public function left_behind( Pair $pair ): bool {
		$target = (array) ( $pair->security_meta['target'] ?? array() );
		$root   = (string) ( $target['root'] ?? '' );
		if ( Topology::SUBFOLDER !== ( $target['topology'] ?? '' ) || '' === $root || ! is_dir( $root ) || self::same_folder( dirname( $root ), $this->live->root() ) ) {
			return false;
		}
		$here = $this->live->root() . '/' . basename( $root );
		if ( ! is_dir( $here ) || self::same_folder( $root, $here ) ) {
			return false;
		}
		$marker = ( new StagingFolder( $here, $this->live, new NativeFilesystem() ) )->marker();
		return null !== $marker && $marker['pair_uuid'] === $pair->pair_uuid;
	}

	/**
	 * Whether two paths lead to one folder, also through a mount that realpath() does not see.
	 *
	 * @param string $one Absolute folder.
	 * @param string $two Absolute folder.
	 */
	private static function same_folder( string $one, string $two ): bool {
		$real = realpath( $one );
		if ( ( false === $real ? $one : $real ) === $two ) {
			return true;
		}
		$first  = is_dir( $one ) ? stat( $one ) : false;
		$second = is_dir( $two ) ? stat( $two ) : false;
		return false !== $first && false !== $second && 0 !== $first['ino'] && $first['ino'] === $second['ino'] && $first['dev'] === $second['dev'];
	}

	/**
	 * Whether the staging tables are in live's own database.
	 *
	 * @param array<string, mixed> $target Stored target.
	 * @param LiveEnvironment      $live   Live site.
	 */
	private static function in_live_database( array $target, LiveEnvironment $live ): bool {
		return strtolower( (string) ( $target['db_name'] ?? '' ) ) === strtolower( $live->db_name() ) && DatabaseHost::same( (string) ( $target['db_host'] ?? '' ), $live->db_host() );
	}

	/**
	 * Whether live's own database shows that this live site made an unmarked staging site: its tables are
	 * there, and no other live site there has the same record.
	 *
	 * @param array<string, mixed> $target Stored target.
	 * @param string               $table  StageBridge table that holds the record: pairs or jobs.
	 * @param string               $key    Pair UUID or operation ID.
	 */
	private function made_here( array $target, string $table, string $key ): bool {
		return self::may_be_here( $target, $this->live ) && self::in_live_database( $target, $this->live ) && ! $this->elsewhere_here( $table, $key );
	}

	/**
	 * Whether another live site in live's own database has the same record, or that cannot be read.
	 *
	 * @param string $table StageBridge table that holds the record: pairs or jobs.
	 * @param string $key   Pair UUID or operation ID.
	 */
	private function elsewhere_here( string $table, string $key ): bool {
		$own    = $this->own_tables( $table );
		$wpdb   = $this->wpdb;
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', '%' . $wpdb->esc_like( 'stagebridge_' . $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks for other live sites.
		if ( '' !== DbError::of( $wpdb ) ) {
			return true;
		}
		foreach ( $tables as $name ) {
			if ( in_array( strtolower( $this->live->db_name() . '.' . $name ), $own, true ) ) {
				continue;
			}
			$found = 'pairs' === $table
				? $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE pair_uuid = %s AND role = %s LIMIT 1', $name, $key, Pair::ROLE_LIVE ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Other live sites' own state.
				: $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE operation_id = %s LIMIT 1', $name, $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Other live sites' own state.
			if ( null !== $found || '' !== DbError::of( $wpdb ) ) {
				return true;
			}
		}
		return false;
	}
}
