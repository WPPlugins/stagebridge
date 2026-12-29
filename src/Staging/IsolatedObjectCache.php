<?php
/**
 * A private object cache for code running against the staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * In memory object cache with the method names WordPress and common object
 * cache drop ins call on $wp_object_cache.
 *
 * While code runs against the staging database the live cache is swapped
 * for this one, so staging never reads live's cached options or posts and
 * never writes into live's persistent cache (Redis, Memcached), and live's
 * cache is never flushed.
 */
final class IsolatedObjectCache {

	/**
	 * Values by group and key.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $cache = array();

	/**
	 * Names of the entries written or dropped, by group and key. Null when nobody asked for them.
	 *
	 * @var array<string, array<int|string, true>>|null
	 */
	private $names = null;

	/**
	 * How many names may still come before a write, null once there was one and every name counts.
	 *
	 * @var int|null
	 */
	private $room = self::READ_NAMES;

	/**
	 * Names kept while a run only reads: a check of a large site reads everything.
	 */
	private const READ_NAMES = 2000;

	/**
	 * Keep every name from now on: the run writes.
	 */
	public function keep_names(): void {
		$this->room = null;
	}

	/**
	 * Remember the name of every entry written or dropped from now on (CacheNotes). What a read finds in the database is
	 * written here too. Begins with an empty list.
	 */
	public function remember_names(): void {
		$this->names = array();
		$this->room  = self::READ_NAMES;
	}

	/**
	 * Remember a name.
	 *
	 * @param int|string $key   Key.
	 * @param string     $group Group.
	 */
	public function remember( $key, $group ): void {
		if ( null === $this->names ) {
			return;
		}
		if ( null !== $this->room && --$this->room < 0 ) {
			$this->names = array();
			$this->room  = self::READ_NAMES;
		}
		$this->names[ self::group( $group ) ][ (string) $key ] = true;
	}

	/**
	 * The names remembered.
	 *
	 * @return array<string, array<int|string, true>>
	 */
	public function remembered(): array {
		return $this->names ?? array();
	}

	/**
	 * Store a value if the key is free.
	 *
	 * @param int|string $key    Key.
	 * @param mixed      $data   Value.
	 * @param string     $group  Group.
	 * @param int        $expire Ignored.
	 */
	public function add( $key, $data, $group = 'default', $expire = 0 ): bool {
		if ( $this->exists( $key, $group ) ) {
			return false;
		}
		return $this->set( $key, $data, $group, $expire );
	}

	/**
	 * Store several values if their keys are free.
	 *
	 * @param array<int|string, mixed> $data   Values by key.
	 * @param string                   $group  Group.
	 * @param int                      $expire Ignored.
	 * @return array<int|string, bool>
	 */
	public function add_multiple( array $data, $group = '', $expire = 0 ): array {
		$results = array();
		foreach ( $data as $key => $value ) {
			$results[ $key ] = $this->add( $key, $value, $group, $expire );
		}
		return $results;
	}

	/**
	 * Replace a value that exists.
	 *
	 * @param int|string $key    Key.
	 * @param mixed      $data   Value.
	 * @param string     $group  Group.
	 * @param int        $expire Ignored.
	 */
	public function replace( $key, $data, $group = 'default', $expire = 0 ): bool {
		return $this->exists( $key, $group ) && $this->set( $key, $data, $group, $expire );
	}

	/**
	 * Store a value.
	 *
	 * @param int|string $key    Key.
	 * @param mixed      $data   Value.
	 * @param string     $group  Group.
	 * @param int        $expire Ignored.
	 */
	public function set( $key, $data, $group = 'default', $expire = 0 ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as WP_Object_Cache.
		$this->remember( $key, $group );
		$this->cache[ self::group( $group ) ][ (string) $key ] = is_object( $data ) ? clone $data : $data;
		return true;
	}

	/**
	 * Store several values.
	 *
	 * @param array<int|string, mixed> $data   Values by key.
	 * @param string                   $group  Group.
	 * @param int                      $expire Ignored.
	 * @return array<int|string, bool>
	 */
	public function set_multiple( array $data, $group = '', $expire = 0 ): array {
		$results = array();
		foreach ( $data as $key => $value ) {
			$results[ $key ] = $this->set( $key, $value, $group, $expire );
		}
		return $results;
	}

	/**
	 * Read a value.
	 *
	 * @param int|string $key   Key.
	 * @param string     $group Group.
	 * @param bool       $force Ignored.
	 * @param bool|null  $found Whether it was found.
	 * @param-out bool   $found
	 * @return mixed
	 */
	public function get( $key, $group = 'default', $force = false, &$found = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Same signature as WP_Object_Cache.
		if ( ! $this->exists( $key, $group ) ) {
			$found = false;
			return false;
		}
		$found = true;
		$value = $this->cache[ self::group( $group ) ][ (string) $key ];
		return is_object( $value ) ? clone $value : $value;
	}

	/**
	 * Read several values.
	 *
	 * @param array<int|string> $keys  Keys.
	 * @param string            $group Group.
	 * @param bool              $force Ignored.
	 * @return array<int|string, mixed>
	 */
	public function get_multiple( $keys, $group = 'default', $force = false ): array {
		$values = array();
		foreach ( $keys as $key ) {
			$values[ $key ] = $this->get( $key, $group, $force );
		}
		return $values;
	}

	/**
	 * Delete a value.
	 *
	 * @param int|string $key        Key.
	 * @param string     $group      Group.
	 * @param bool       $deprecated Ignored.
	 */
	public function delete( $key, $group = 'default', $deprecated = false ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as WP_Object_Cache.
		// Also when it is not here: staging's own cache may hold it.
		$this->remember( $key, $group );
		if ( ! $this->exists( $key, $group ) ) {
			return false;
		}
		unset( $this->cache[ self::group( $group ) ][ (string) $key ] );
		return true;
	}

	/**
	 * Delete several values.
	 *
	 * @param array<int|string> $keys  Keys.
	 * @param string            $group Group.
	 * @return array<int|string, bool>
	 */
	public function delete_multiple( array $keys, $group = '' ): array {
		$results = array();
		foreach ( $keys as $key ) {
			$results[ $key ] = $this->delete( $key, $group );
		}
		return $results;
	}

	/**
	 * Increase a number.
	 *
	 * @param int|string $key    Key.
	 * @param int        $offset Amount.
	 * @param string     $group  Group.
	 * @return int|false
	 */
	public function incr( $key, $offset = 1, $group = 'default' ) {
		$this->remember( $key, $group );
		if ( ! $this->exists( $key, $group ) ) {
			return false;
		}
		$value = max( 0, (int) $this->cache[ self::group( $group ) ][ (string) $key ] + (int) $offset );
		$this->cache[ self::group( $group ) ][ (string) $key ] = $value;
		return $value;
	}

	/**
	 * Decrease a number.
	 *
	 * @param int|string $key    Key.
	 * @param int        $offset Amount.
	 * @param string     $group  Group.
	 * @return int|false
	 */
	public function decr( $key, $offset = 1, $group = 'default' ) {
		return $this->incr( $key, -1 * (int) $offset, $group );
	}

	/**
	 * Empty the cache.
	 */
	public function flush(): bool {
		$this->cache = array();
		return true;
	}

	/**
	 * Empty one group.
	 *
	 * @param string $group Group.
	 */
	public function flush_group( $group ): bool {
		unset( $this->cache[ self::group( $group ) ] );
		return true;
	}

	/**
	 * Empty the in memory cache, which is all of it.
	 */
	public function flush_runtime(): bool {
		return $this->flush();
	}

	/**
	 * Global groups mean nothing here.
	 *
	 * @param string|string[] $groups Groups.
	 */
	public function add_global_groups( $groups ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Same signature as WP_Object_Cache.
	}

	/**
	 * Every group is non persistent here.
	 *
	 * @param string|string[] $groups Groups.
	 */
	public function add_non_persistent_groups( $groups ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Same signature as common drop ins.
	}

	/**
	 * Blogs mean nothing for a single site.
	 *
	 * @param int $blog_id Blog ID.
	 */
	public function switch_to_blog( $blog_id ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Same signature as WP_Object_Cache.
	}

	/**
	 * Nothing to close.
	 */
	public function close(): bool {
		return true;
	}

	/**
	 * Whether this cache supports a feature: it can flush its runtime copy, which is all it holds.
	 *
	 * @param string $feature Feature name.
	 */
	public function supports( $feature ): bool {
		return 'flush_runtime' === $feature;
	}

	/**
	 * Methods of other drop ins this cache does not know report failure.
	 *
	 * @param string       $name      Method.
	 * @param array<mixed> $arguments Arguments.
	 */
	public function __call( $name, $arguments ): bool {
		return false;
	}

	/**
	 * Whether a key is stored.
	 *
	 * @param int|string $key   Key.
	 * @param string     $group Group.
	 */
	private function exists( $key, $group ): bool {
		$group = self::group( $group );
		return isset( $this->cache[ $group ] ) && array_key_exists( (string) $key, $this->cache[ $group ] );
	}

	/**
	 * Group name, "default" for empty.
	 *
	 * @param mixed $group Group.
	 */
	private static function group( $group ): string {
		return '' === (string) $group ? 'default' : (string) $group;
	}
}
