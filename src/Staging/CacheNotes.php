<?php
/**
 * Notes for staging's own object cache about what live wrote into staging's database.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\SureOption;

defined( 'ABSPATH' ) || exit;

/**
 * A push, and the Undo of a push, write staging's database from live's request. When a person switched on a
 * lasting object cache on staging (Redis, Memcached), that cache hears nothing of it and goes on giving the old
 * menu titles and settings, and a person who then saves such a form writes the old value back.
 *
 * WordPress and the plugins drop the same cache entries here as they would on staging, only in the private cache
 * of the scope. Their names go into a row of staging's options table, and staging's must use plugin
 * (stagebridge-staging.php) drops them from its own cache at its next request. Live never opens staging's cache, and
 * nothing is ever flushed: a flush can empty a whole server that other sites use too.
 *
 * The row is there before the first write of a run, marked as open, and gets the full list after the last one.
 * So a request that dies in between leaves the entries it had read, which are most of those it was about to change.
 *
 * A person can give staging the cache names of live by hand. Both sites then share every entry, and an entry staging
 * drops would come back with staging's values for live's visitors. So live leaves one entry of its own in its cache
 * and names it in the row: a staging site that finds it in its cache leaves the cache alone.
 */
final class CacheNotes {

	/**
	 * Start of the option names. The time follows, so old ones are found by name.
	 */
	public const PREFIX = 'stagebridge_stale_';

	/**
	 * Cache group of the entry by which staging knows live's cache.
	 */
	public const LIVE_GROUP = 'stagebridge_live_cache';

	/**
	 * Entries in one row. The last row is written again with every item, so it stays small.
	 */
	private const ROW_KEYS = 250;

	/**
	 * Seconds a row stays when no request of staging takes it, as when the cache was switched off meanwhile.
	 */
	public const KEEP = 2592000;

	/**
	 * Staging connection.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Leaves the entry in live's cache and returns its key, empty when live has no lasting cache.
	 *
	 * @var callable(): string
	 */
	private $mark_live;

	/**
	 * Key of that entry.
	 *
	 * @var string
	 */
	private $live = '';

	/**
	 * Name of the row this request writes to, empty before the first.
	 *
	 * @var string
	 */
	private $name = '';

	/**
	 * Entries of the row, by group and key.
	 *
	 * @var array<string, array<int|string, true>>
	 */
	private $entries = array();

	/**
	 * Times the row was written, so no two versions of it are alike.
	 *
	 * @var int
	 */
	private $serial = 0;

	/**
	 * Cache of the run that is open.
	 *
	 * @var IsolatedObjectCache|null
	 */
	private $cache = null;

	/**
	 * Whether this run wrote to staging.
	 *
	 * @var bool
	 */
	private $wrote = false;

	/**
	 * Constructor.
	 *
	 * @param \wpdb              $db        Staging connection with the staging prefix set.
	 * @param callable(): string $mark_live Leaves an entry in live's lasting cache and returns its key, empty without one.
	 */
	public function __construct( \wpdb $db, callable $mark_live ) {
		$this->db        = $db;
		$this->mark_live = $mark_live;
	}

	/**
	 * A run of the scope begins.
	 *
	 * @param IsolatedObjectCache $cache Its cache.
	 */
	public function begin( IsolatedObjectCache $cache ): void {
		$this->cache = $cache;
		$this->wrote = false;
		$cache->remember_names();
	}

	/**
	 * A statement is about to go to staging's database.
	 *
	 * @param string $sql Statement.
	 * @throws \StageBridge\Recovery\DatabaseFailure When the note cannot be stored. Nothing of the run was written then.
	 */
	public function before( string $sql ): void {
		if ( null === $this->cache ) {
			return;
		}
		// With a lasting cache staging keeps transients there, and live without one looks for them in the table.
		if ( false !== strpos( $sql, '_transient_' ) && 0 < (int) preg_match_all( "/'(_site)?_transient_(?!timeout_)([^'\\\\]+)'/", $sql, $found, PREG_SET_ORDER ) ) {
			foreach ( $found as $one ) {
				$this->cache->remember( $one[2], '' === $one[1] ? 'transient' : 'site-transient' );
			}
		}
		if ( $this->wrote || 1 !== preg_match( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b(?:\s+(?:IGNORE|LOW_PRIORITY|INTO|FROM)\b)*\s+`?([^`\s(]+)/i', $sql, $into ) || 0 === strpos( $into[1], $this->db->prefix . 'stagebridge_' ) ) {
			return;
		}
		$this->wrote = true;
		$this->cache->keep_names();
		if ( '' === $this->name ) {
			$this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE option_name > %s AND option_name < %s', $this->db->options, self::PREFIX, self::PREFIX . sprintf( '%011d', time() - self::KEEP ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging's own rows.
			$this->live = ( $this->mark_live )();
			$this->name = self::new_name();
		}
		$this->take();
		if ( ! $this->store( $this->name, $this->entries, true ) ) {
			$this->wrote = false;
			$failure     = SureOption::failure( $this->db );
			throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}

	/**
	 * The run ended, also by a failure: the note gets every entry it touched.
	 *
	 * When that cannot be stored the row stays open, with what it held before.
	 */
	public function end(): void {
		if ( null === $this->cache ) {
			return;
		}
		if ( $this->wrote ) {
			$this->take();
			$rows  = $this->rows();
			$first = array_shift( $rows );
			$whole = true;
			foreach ( $rows as $entries ) {
				$whole = $this->store( self::new_name(), $entries, false ) && $whole;
			}
			if ( $whole ) {
				$this->store( $this->name, $first, false );
			}
			if ( array() !== $rows ) {
				$this->name    = self::new_name();
				$this->entries = array();
			}
		}
		$this->cache = null;
	}

	/**
	 * Add what the open run touched so far.
	 */
	private function take(): void {
		foreach ( null === $this->cache ? array() : $this->cache->remembered() as $group => $keys ) {
			// StageBridge's own groups live for one request.
			if ( 0 !== strpos( (string) $group, 'stagebridge_' ) ) {
				$this->entries[ $group ] = ( $this->entries[ $group ] ?? array() ) + $keys;
			}
		}
	}

	/**
	 * The entries, in portions of one row.
	 *
	 * @return non-empty-list<array<string, array<int|string, true>>>
	 */
	private function rows(): array {
		$rows  = array( array() );
		$count = 0;
		foreach ( $this->entries as $group => $keys ) {
			foreach ( $keys as $key => $true ) {
				if ( $count >= self::ROW_KEYS ) {
					$rows[] = array();
					$count  = 0;
				}
				$rows[ count( $rows ) - 1 ][ $group ][ $key ] = $true;
				++$count;
			}
		}
		return $rows;
	}

	/**
	 * Write a row.
	 *
	 * @param string                                 $name    Option name.
	 * @param array<string, array<int|string, true>> $entries Entries.
	 * @param bool                                   $open    Whether a write may still follow.
	 */
	private function store( string $name, array $entries, bool $open ): bool {
		$keys = array();
		foreach ( $entries as $group => $names ) {
			$keys[] = array( (string) $group, array_map( 'strval', array_keys( $names ) ) );
		}
		$value = wp_json_encode(
			array(
				'open' => $open,
				'at'   => time(),
				'n'    => ++$this->serial,
				'live' => $this->live,
				'keys' => $keys,
			)
		);
		// Staging removes a row it has dealt with, so it may be gone since the last time. The name is set again as
		// WordPress does it: in a table that lost its automatic numbers the row found may be another setting's.
		return is_string( $value ) && false !== $this->db->query( $this->db->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_name = VALUES(option_name), option_value = VALUES(option_value)', $this->db->options, $name, $value, 'no' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read past every cache by staging.
	}

	/**
	 * Name of a new row.
	 */
	private static function new_name(): string {
		return self::PREFIX . sprintf( '%011d', time() ) . '_' . bin2hex( random_bytes( 6 ) );
	}
}
