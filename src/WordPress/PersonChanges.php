<?php
/**
 * Which options a person changed on this site, and to what.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\SureOption;
use StageBridge\Kernel\Uuid;
use StageBridge\Kernel\Fingerprint;
use StageBridge\WordPress\Adapters\PluginSettingAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * Changes a plugin or theme makes by itself are not changes (Daniel,
 * 2026-10-19, docs/internal-changes.md). On staging and on live this notes
 * each option that changes during a request in which a signed in person
 * saves something: the time, and the state the person left (a hash of the
 * stored value, or DELETED). A side then counts as changed by a person only
 * while the option is still in that state, so a plugin changing it again
 * afterwards makes the change internal again.
 *
 * A person's save is a POST (or a REST PUT, PATCH or DELETE) by a logged in
 * user that is not WP-Cron, not the Heartbeat, not an autosave, not one of
 * StageBridge's own REST requests, not Action Scheduler's async queue
 * runner, not the rest of a request once Action Scheduler starts a
 * scheduled action in it, and not a write StageBridge itself
 * makes (pause() and resume() wrap those, whatever the entry point). On a GET
 * request, or any other method, nothing is hooked at all. Transients and
 * options that never belong to a plugin are not noted.
 *
 * The record is one option, not autoloaded, written at most once per
 * request at shutdown with a compare and swap, so saves of two requests at
 * once are merged. It keeps the newest LIMIT names; when older names have
 * to go, overflowed_at keeps the time of the newest one dropped, and a name
 * without an entry that may have been dropped counts as a person's change.
 * It also keeps when recording started on this site (rule 4). It is
 * started lazily on an admin or REST request, never on a visitor's.
 */
final class PersonChanges {

	public const OPTION = 'stagebridge_person_changes';

	/**
	 * State of an option a person deleted.
	 */
	public const DELETED = 'deleted';

	/**
	 * State of a value that cannot be fingerprinted, such as an object
	 * inside an array. It matches only another unfingerprintable value.
	 */
	public const UNKNOWN = 'unknown';

	/**
	 * Most names kept. The oldest go first.
	 */
	public const LIMIT = 2000;

	/**
	 * Attempts of the compare and swap. When all fail, the request's
	 * changes are not stored and UNCERTAIN_OPTION moves to now instead.
	 */
	private const ATTEMPTS = 6;

	/**
	 * Time up to which entries may be missing because a save could not be
	 * merged. Only ever raised, so no request can lose another's value.
	 */
	public const UNCERTAIN_OPTION = 'stagebridge_person_uncertain';

	/**
	 * Start of the names of in-progress markers: one per request whose
	 * person's changes are not stored yet.
	 */
	public const SAVING_PREFIX = 'stagebridge_saving_';

	/**
	 * Seconds an in-progress marker counts. Older ones belong to requests that died.
	 */
	public const SAVING_TTL = 300;

	/**
	 * Seconds after which a request that is still saving writes its marker again. Well inside SAVING_TTL.
	 */
	private const MARKER_REFRESH = 60;

	/**
	 * How many StageBridge writes are running now. Nothing is noted while above zero.
	 *
	 * @var int
	 */
	private static $paused = 0;

	/**
	 * Every recorder, of options or of an adapter's fields, watches for scheduled actions.
	 */
	public function __construct() {
		self::watch();
	}

	/**
	 * Options changed this request: name to time and state.
	 *
	 * @var array<string, array{t: int, s: string}>
	 */
	private $found = array();

	/**
	 * Fresh semantic state readers registered by a supported catalog save hook.
	 *
	 * @var array<string, callable(): string>
	 */
	private $field_readers = array();

	/**
	 * Mark a supported semantic field before the plugin writes it.
	 * The adapter supplies catalog-route eligibility and excludes generated
	 * values even when the plugin writes them during the same editor save.
	 *
	 * @param string             $uuid Resource UUID.
	 * @param string             $field Semantic field.
	 * @param callable(): string $read Fresh final normalized hash, or DELETED.
	 * @param bool               $catalog_save Explicitly supported editor route.
	 * @param bool               $generated Bookkeeping is always local.
	 */
	public function before_field( string $uuid, string $field, callable $read, bool $catalog_save, bool $generated = false ): void {
		if ( ! $catalog_save || $generated || ! Uuid::is_valid( $uuid ) || ! $this->is_person() || ContentPolicy::is_bookkeeping_name( $field ) ) {
			return;
		}
		$name                         = $uuid . ':' . $field;
		$this->field_readers[ $name ] = $read;
		$this->before( $name );
	}

	/**
	 * Note the normalized state after a supported plugin save completes.
	 *
	 * @param string $uuid Resource UUID.
	 * @param string $field Semantic field.
	 */
	public function after_field( string $uuid, string $field ): void {
		$name = $uuid . ':' . $field;
		if ( isset( $this->field_readers[ $name ] ) && $this->is_person() ) {
			$this->note( $name, ( $this->field_readers[ $name ] )() );
		}
	}

	/**
	 * Options about to be deleted while empty: name to true.
	 *
	 * @var array<string, bool>
	 */
	private $emptied = array();

	/**
	 * Writes that started and did not report back yet: name to the value on its way, or no value for a deletion.
	 *
	 * @var array<string, array{0?: mixed}>
	 */
	private $unfinished = array();

	/**
	 * Whether the shutdown save is queued.
	 *
	 * @var bool
	 */
	private $queued = false;

	/**
	 * Whether this request is not a person's save, whatever else is true.
	 *
	 * @var bool
	 */
	private $ignored = false;

	/**
	 * This request's in-progress marker, once it has one.
	 *
	 * @var string
	 */
	private $marker = '';

	/**
	 * When the marker row was last written, a Unix time.
	 *
	 * @var int
	 */
	private $marker_time = 0;

	/**
	 * Listen on this request, and start the record on an admin or REST request.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'ensure_for_person' ) );
		add_action( 'rest_api_init', array( self::class, 'ensure_for_person' ) );
		self::watch();
		self::listen();
	}

	/**
	 * Start the record when a signed in person uses the admin or REST. Public for the hooks only.
	 */
	public static function ensure_for_person(): void {
		if ( is_user_logged_in() ) {
			self::ensure();
		}
	}

	/**
	 * Start the record on this site if it has none.
	 */
	public static function ensure(): void {
		global $wpdb;
		// Whether the row exists, without reading or unserializing a record of up to LIMIT names.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence only, read fresh.
		if ( null === $exists ) {
			add_option( self::OPTION, self::fresh( time() ), '', false );
		}
	}

	/**
	 * Stop noting while StageBridge itself writes. Pair with resume() in a finally block.
	 */
	public static function pause(): void {
		++self::$paused;
	}

	/**
	 * Note again after pause().
	 */
	public static function resume(): void {
		self::$paused = max( 0, self::$paused - 1 );
	}

	/**
	 * Whether StageBridge itself is writing now, between pause() and resume().
	 */
	public static function paused(): bool {
		return self::$paused > 0;
	}

	/**
	 * A recorder listening on this request, or null on a request that cannot be a person's save.
	 */
	public static function listen(): ?self {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared against a fixed list.
		if ( ! in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) || wp_doing_cron() ) {
			return null;
		}
		$recorder = new self();
		// Before the write: the in-progress marker, cheap checks only.
		foreach ( array( 'add_option', 'update_option', 'delete_option' ) as $hook ) {
			add_action( $hook, array( $recorder, 'starting' ), 10, 3 );
		}
		// After the write: the state the person left.
		add_action( 'added_option', array( $recorder, 'added' ), 10, 2 );
		add_action( 'updated_option', array( $recorder, 'updated' ), 10, 3 );
		add_action( 'deleted_option', array( $recorder, 'deleted' ) );
		add_filter( 'rest_pre_dispatch', array( $recorder, 'rest' ), 10, 3 );
		return $recorder;
	}

	/**
	 * Forget this request's shared state. For tests, which run many requests in one process.
	 */
	public static function forget_request(): void {
		BackgroundRequest::forget_request();
	}

	/**
	 * Stop listening. For tests.
	 */
	public function stop(): void {
		foreach ( array( 'add_option', 'update_option', 'delete_option' ) as $hook ) {
			remove_action( $hook, array( $this, 'starting' ) );
		}
		remove_action( 'added_option', array( $this, 'added' ), 10 );
		remove_action( 'updated_option', array( $this, 'updated' ), 10 );
		remove_action( 'deleted_option', array( $this, 'deleted' ) );
		remove_filter( 'rest_pre_dispatch', array( $this, 'rest' ), 10 );
		remove_action( 'shutdown', array( $this, 'save' ) );
	}

	/**
	 * Action Scheduler starts a scheduled action in this request: from here
	 * on the request is a queue runner's, not a person's save, for every
	 * recorder (options and adapter fields), whatever sent it. Changes noted
	 * before stay noted. Public for the hook only.
	 */
	public static function scheduled(): void {
		BackgroundRequest::scheduled();
	}

	/**
	 * Follow scheduled actions once per request, for whichever recorder comes
	 * first. The rule lives in BackgroundRequest, shared with the staging
	 * change signal.
	 */
	private static function watch(): void {
		if ( function_exists( 'has_action' ) ) {
			BackgroundRequest::listen();
			BackgroundRequest::listen_upgrader();
		}
	}

	/**
	 * A REST request: StageBridge's own routes and autosaves are not a person's save.
	 *
	 * @param mixed $result  Result so far, passed on unchanged.
	 * @param mixed $server  Server.
	 * @param mixed $request Request, as WordPress passes it.
	 * @return mixed
	 */
	public function rest( $result, $server, $request ) {
		if ( $request instanceof \WP_REST_Request ) {
			$route = (string) $request->get_route();
			if ( 0 === strpos( $route, '/stagebridge/' ) || 1 === preg_match( '#/autosaves(?:/|$)#', $route ) ) {
				$this->ignored = true;
			}
		}
		return $result;
	}

	/**
	 * WordPress is about to add, update or delete an option: keep what it writes until it says that it did (save()).
	 *
	 * @param mixed $name   Option name.
	 * @param mixed $second Value to add, or the value before an update.
	 * @param mixed $third  Value to update to.
	 */
	public function starting( $name, $second = null, $third = null ): void {
		$name = (string) $name;
		if ( ! $this->recordable( $name ) ) {
			return;
		}
		if ( 'update_option' === current_action() && self::same_text( $second, $third ) ) {
			// Such as true over a stored "1": the database changes nothing, so WordPress never says that it did.
			$this->before( $name );
			return;
		}
		$writes                    = array(
			'add_option'    => array( $second ),
			'update_option' => array( $third ),
		);
		$this->unfinished[ $name ] = $writes[ (string) current_action() ] ?? array();
		$this->before( $name );
	}

	/**
	 * Whether two values are the same text in the database.
	 *
	 * @param mixed $one   Value.
	 * @param mixed $other Value.
	 */
	private static function same_text( $one, $other ): bool {
		$one   = maybe_serialize( $one );
		$other = maybe_serialize( $other );
		return ( is_scalar( $one ) || null === $one ) && ( is_scalar( $other ) || null === $other ) && (string) $one === (string) $other;
	}

	/**
	 * An option is about to be added, updated or deleted: mark this
	 * request's save as in progress before anyone can read the new value.
	 * Cheap checks only; nothing is hashed here.
	 *
	 * @param mixed $name Option name.
	 */
	public function before( $name ): void {
		if ( ! $this->recordable( (string) $name ) ) {
			return;
		}
		if ( 'delete_option' === current_action() ) {
			// Deleting an empty option changes nothing (state()); deleted_option no longer has the value.
			$this->emptied[ (string) $name ] = self::DELETED === self::state( (string) $name, get_option( (string) $name ) );
		}
		$now = time();
		if ( '' === $this->marker ) {
			global $wpdb;
			$this->marker = self::SAVING_PREFIX . substr( md5( uniqid( '', true ) . wp_rand() ), 0, 12 );
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $this->marker, (string) $now, self::autoload_off() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A marker row, written without option hooks.
			$this->marker_time = $now;
		} elseif ( $now - $this->marker_time >= self::MARKER_REFRESH ) {
			// Only a request that runs for minutes needs it: the marker counts for SAVING_TTL seconds.
			global $wpdb;
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s', $wpdb->options, (string) $now, $this->marker ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Refresh this request's marker without option hooks.
			$this->marker_time = $now;
		}
		if ( ! $this->queued ) {
			$this->queued = true;
			add_action( 'shutdown', array( $this, 'save' ) );
		}
	}

	/**
	 * An option was added.
	 *
	 * @param mixed $name  Option name.
	 * @param mixed $value Value.
	 */
	public function added( $name, $value = null ): void {
		$name = (string) $name;
		unset( $this->unfinished[ $name ] );
		if ( ! $this->recordable( $name ) ) {
			return;
		}
		$state = self::state( $name, $value );
		// An empty option added where there was none: the same value as before, not a change.
		if ( self::DELETED !== $state ) {
			$this->note( $name, $state );
			self::announce( $name );
		}
	}

	/**
	 * An option was updated.
	 *
	 * @param mixed $name      Option name.
	 * @param mixed $old_value Value before.
	 * @param mixed $value     Value now.
	 */
	public function updated( $name, $old_value = null, $value = null ): void {
		$name = (string) $name;
		unset( $this->unfinished[ $name ] );
		if ( ! $this->recordable( $name ) ) {
			return;
		}
		$state = self::state( $name, $value );
		// Empty saved over empty in another form ("" as an empty array) is not a change.
		if ( self::DELETED !== $state || self::DELETED !== self::state( $name, $old_value ) ) {
			$this->note( $name, $state );
			self::announce( $name );
		}
	}

	/**
	 * An option was deleted.
	 *
	 * @param mixed $name Option name.
	 */
	public function deleted( $name ): void {
		$name    = (string) $name;
		$emptied = ! empty( $this->emptied[ $name ] );
		unset( $this->emptied[ $name ], $this->unfinished[ $name ] );
		if ( ! $emptied && $this->recordable( $name ) ) {
			$this->note( $name, self::DELETED );
			self::announce( $name );
		}
	}

	/**
	 * What this request noted so far. For tests.
	 *
	 * @return array<string, array{t: int, s: string}>
	 */
	public function found(): array {
		return $this->found;
	}

	/**
	 * Merge what this request noted into the stored record. Public for the shutdown hook only.
	 *
	 * Only changes whose state is still the option's stored state are kept:
	 * when another request wrote the option later, that request records its
	 * own state, and this one never replaces it. The stored record is read
	 * again and written back only if nobody wrote it meanwhile (compare and
	 * swap); a missing record is only ever inserted. When every attempt
	 * loses, nothing is overwritten: UNCERTAIN_OPTION moves to now, so
	 * changes that may be missing show in the review instead of counting as
	 * internal. The in-progress marker goes last.
	 */
	public function save(): void {
		global $wpdb;
		$found        = $this->found;
		$this->found  = array();
		$this->queued = false;
		try {
			// A request can end between the write and WordPress's word of it, for example when a lasting object cache does
			// not answer: the value is in the database then, and it is this person's.
			foreach ( $this->unfinished as $name => $value ) {
				$state  = array() === $value ? self::DELETED : self::state( (string) $name, $value[0] );
				$stored = self::stored_state( (string) $name );
				if ( null === $stored ) {
					// Whether the write arrived is not known: it may be missing.
					self::uncertain( time() );
				} elseif ( $stored === $state ) {
					$found[ $name ] = array(
						't' => time(),
						's' => $state,
					);
				}
			}
			$this->unfinished = array();
			for ( $attempt = 0; $attempt < self::ATTEMPTS; $attempt++ ) {
				// Again on every attempt: another request may have written an option since.
				foreach ( $found as $name => $entry ) {
					$stored = isset( $this->field_readers[ $name ] ) ? ( $this->field_readers[ $name ] )() : self::stored_state( $name );
					if ( $stored !== $entry['s'] ) {
						unset( $found[ $name ] );
						if ( null === $stored ) {
							self::uncertain( time() );
						}
					}
				}
				if ( array() === $found ) {
					return;
				}
				$row    = $wpdb->get_row( $wpdb->prepare( 'SELECT option_value, MD5(option_value) AS guard FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read fresh for the compare and swap.
				$raw    = is_array( $row ) ? (string) $row['option_value'] : null;
				$record = self::merge( self::read( null === $raw ? null : StagingValues::read( $raw ) ), $found );
				if ( null !== $raw && maybe_serialize( $record ) === $raw ) {
					// Another request noted the same in this second: the database would change no row.
					return;
				}
				if ( null === $raw ) {
					$done = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::OPTION, maybe_serialize( $record ), self::autoload_off() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert only: another request's record is never replaced.
				} else {
					// The guard is the database's own hash of the value just read, 32 characters instead of the whole record sent back.
					$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND MD5(option_value) = %s', $wpdb->options, maybe_serialize( $record ), self::OPTION, (string) $row['guard'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare and swap of one option.
				}
				wp_cache_delete( self::OPTION, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				if ( 1 === $done ) {
					return;
				}
			}
			self::uncertain( time() );
		} finally {
			$this->clear_marker();
		}
	}

	/**
	 * The record of this site, with any uncertainty from saves that could not be merged.
	 *
	 * Read past what WordPress remembers: with an older copy, what a person saved last would look like a change the
	 * plugin made by itself, and would be written over without a question.
	 *
	 * @return array{started: int, overflowed_at: int, changes: array<string, array{t: int, s: string}>}
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function load(): array {
		global $wpdb;
		$stored                  = SureOption::read( $wpdb, $wpdb->options, self::OPTION );
		$record                  = self::read( null === $stored ? null : StagingValues::read( $stored ) );
		$record['overflowed_at'] = max( $record['overflowed_at'], (int) SureOption::read( $wpdb, $wpdb->options, self::UNCERTAIN_OPTION ) );
		return $record;
	}

	/**
	 * Whether a person's save on this site has started and is not stored yet.
	 */
	public static function saving_now(): bool {
		global $wpdb;
		self::expire_markers();
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) >= %d', $wpdb->options, $wpdb->esc_like( self::SAVING_PREFIX ) . '%', time() - self::SAVING_TTL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- In-progress markers, read fresh.
		return (int) $count > 0;
	}

	/**
	 * Raise the time up to which entries may be missing. Never lowers it.
	 *
	 * @param int $time Unix time.
	 */
	private static function uncertain( int $time ): void {
		global $wpdb;
		$raise = $wpdb->prepare( 'UPDATE %i SET option_value = GREATEST(CAST(option_value AS UNSIGNED), %d) WHERE option_name = %s', $wpdb->options, $time, self::UNCERTAIN_OPTION );
		if ( 0 === $wpdb->query( $raise ) && null === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::UNCERTAIN_OPTION ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::UNCERTAIN_OPTION, (string) $time, self::autoload_off() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert only.
			$wpdb->query( $raise ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		}
		wp_cache_delete( self::UNCERTAIN_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * The stored state of an option now, read from the database, or null when it did not answer: that is never "deleted".
	 *
	 * @param string $name Option name.
	 */
	private static function stored_state( string $name ): ?string {
		global $wpdb;
		try {
			$raw = SureOption::read( $wpdb, $wpdb->options, $name );
		} catch ( \RuntimeException $e ) {
			return null;
		}
		return null === $raw ? self::DELETED : self::state( $name, StagingValues::read( $raw ) );
	}

	/**
	 * Remove this request's in-progress marker, and markers of requests that died long ago.
	 */
	private function clear_marker(): void {
		global $wpdb;
		if ( '' === $this->marker ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, $this->marker ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This request's own marker.
		$this->marker      = '';
		$this->marker_time = 0;
		self::expire_markers();
	}

	/**
	 * Turn markers of requests that died (older than SAVING_TTL) into
	 * uncertainty, then remove them: what such a request may have changed
	 * counts as a person's change, never as internal.
	 */
	private static function expire_markers(): void {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d', $wpdb->options, $wpdb->esc_like( self::SAVING_PREFIX ) . '%', time() - self::SAVING_TTL ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Expired markers, read fresh.
		foreach ( (array) $rows as $row ) {
			$row = (array) $row;
			self::uncertain( time() );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, (string) $row['option_name'], (string) $row['option_value'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One expired marker.
			wp_cache_delete( (string) $row['option_name'], 'options' );
		}
	}

	/**
	 * Autoload value WordPress uses for "never autoload".
	 */
	private static function autoload_off(): string {
		return function_exists( 'wp_determine_option_autoload_value' ) ? 'off' : 'no';
	}

	/**
	 * A new, empty record that starts at a time.
	 *
	 * @param int $now Unix time. 0 covers every change on the site.
	 * @return array{started: int, overflowed_at: int, changes: array<string, array{t: int, s: string}>}
	 */
	public static function fresh( int $now ): array {
		return array(
			'started'       => $now,
			'overflowed_at' => 0,
			'changes'       => array(),
		);
	}

	/**
	 * State of an option value: the canonical fingerprint the plugin
	 * setting adapter compares, so the same configuration with keys in
	 * another order is the same state for the recorder and the planner.
	 * An empty value ("" or an empty array) is DELETED, the state of no
	 * option, so a save between empty forms leaves the state unchanged.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Option value.
	 */
	public static function state( string $name, $value ): string {
		try {
			if ( PluginSettingAdapter::is_empty( $name, $value ) ) {
				// "", an empty array and no option are one value (PluginSettingAdapter::is_empty()).
				return self::DELETED;
			}
			return Fingerprint::of( PluginSettingAdapter::canonical( $name, $value ) );
		} catch ( \Throwable $e ) {
			// An object inside an array, invalid UTF-8 and the like: never an error in another plugin's save.
			return self::UNKNOWN;
		}
	}

	/**
	 * A stored record, cleaned. A site without one started recording never, read as "after any baseline".
	 *
	 * @param mixed $value Stored value.
	 * @return array{started: int, overflowed_at: int, changes: array<string, array{t: int, s: string}>}
	 */
	public static function read( $value ): array {
		$value   = is_array( $value ) ? $value : array();
		$changes = array();
		foreach ( (array) ( $value['changes'] ?? array() ) as $name => $entry ) {
			if ( is_array( $entry ) && isset( $entry['t'] ) && is_numeric( $entry['t'] ) ) {
				$changes[ (string) $name ] = array(
					't' => (int) $entry['t'],
					's' => (string) ( $entry['s'] ?? '' ),
				);
			}
		}
		return array(
			'started'       => isset( $value['started'] ) && is_numeric( $value['started'] ) ? (int) $value['started'] : PHP_INT_MAX,
			'overflowed_at' => isset( $value['overflowed_at'] ) && is_numeric( $value['overflowed_at'] ) ? (int) $value['overflowed_at'] : 0,
			'changes'       => $changes,
		);
	}

	/**
	 * Whether a state is exactly what a person last saved, whenever that was.
	 *
	 * @param array{started: int, overflowed_at: int, changes: array<string, array{t: int, s: string}>} $record  Record of the site.
	 * @param string                                                                                    $name    Option name.
	 * @param string                                                                                    $current Current state: state() of the value, or DELETED.
	 * @param string[]                                                                                  $empty_states States older records gave an empty value, now DELETED.
	 */
	public static function is_last_saved( array $record, string $name, string $current, array $empty_states = array() ): bool {
		$entry = $record['changes'][ $name ] ?? null;
		if ( null === $entry || ContentPolicy::is_bookkeeping_name( $name ) ) {
			return false;
		}
		$saved = in_array( $entry['s'], $empty_states, true ) ? self::DELETED : $entry['s'];
		return $saved === $current;
	}

	/**
	 * Whether an option's current state on a site counts as a person's change since a baseline.
	 *
	 * - Bookkeeping names never count, including before recording started
	 *   and when history is uncertain (ContentPolicy::is_bookkeeping_name()).
	 * - A person left exactly this state at or after the baseline: yes.
	 * - A person changed it at or after the baseline, but it is in another
	 *   state now: no, the plugin changed it again by itself.
	 * - No entry, but entries as recent as the baseline were dropped from a
	 *   full record: yes, it may have been a person (never hidden as internal).
	 * - The record started after the baseline (rule 4): names decide. A name
	 *   that looks internal (ContentPolicy::is_internal_name()) is the
	 *   plugin's own, anything else a person's.
	 * - Otherwise the record covers the whole time and nobody saved it: no.
	 *
	 * @param array{started: int, overflowed_at: int, changes: array<string, array{t: int, s: string}>} $record  Record of the site.
	 * @param string                                                                                    $name    Option name.
	 * @param string                                                                                    $current Current state: state() of the value, or DELETED.
	 * @param int                                                                                       $since   Baseline time.
	 * @param string[]                                                                                  $empty_states States older records gave an empty value, now DELETED (the caller's forms of "nothing set").
	 */
	public static function is_person_change( array $record, string $name, string $current, int $since, array $empty_states = array() ): bool {
		if ( ContentPolicy::is_bookkeeping_name( $name ) ) {
			return false;
		}
		$entry = $record['changes'][ $name ] ?? null;
		if ( null !== $entry && in_array( $entry['s'], $empty_states, true ) ) {
			// Recorded before empty values were one state (2026-11-02): the person left it empty.
			$entry['s'] = self::DELETED;
		}
		if ( null !== $entry && $entry['t'] >= $since && $entry['s'] === $current ) {
			return true;
		}
		if ( $record['overflowed_at'] > 0 && $record['overflowed_at'] >= $since ) {
			// A person's save since the baseline may be missing from the record.
			return true;
		}
		if ( null !== $entry && $entry['t'] >= $since ) {
			// A person left another state, and the plugin changed it since.
			return false;
		}
		if ( $record['started'] > $since ) {
			return ! ContentPolicy::is_internal_name( $name );
		}
		return false;
	}

	/**
	 * Note one change, when this request is a person's save.
	 *
	 * @param string $name  Option name.
	 * @param string $state State left.
	 */
	private function note( string $name, string $state ): void {
		$this->before( $name );
		unset( $this->found[ $name ] );
		$this->found[ $name ] = array(
			't' => time(),
			's' => $state,
		);
	}

	/**
	 * Tell listeners, such as staging's change signal, that a person changed a plugin setting.
	 *
	 * @param string $name Option name.
	 */
	private static function announce( string $name ): void {
		/**
		 * A person's save changed an option that may be a plugin's setting.
		 *
		 * @param string $name Option name.
		 */
		do_action( 'stagebridge_person_changed_option', $name );
	}

	/**
	 * Whether a change of this option in this request is noted: not one of
	 * the names that never belong to a plugin, and a person's save.
	 *
	 * @param string $name Option name.
	 */
	private function recordable( string $name ): bool {
		if ( self::OPTION === $name || 0 === strpos( $name, '_transient' ) || 0 === strpos( $name, '_site_transient' ) || ContentPolicy::is_plugin_option_excluded( $name ) || ContentPolicy::is_bookkeeping_name( $name ) ) {
			return false;
		}
		return $this->is_person();
	}

	/**
	 * A record with this request's changes merged in, newest LIMIT names kept.
	 *
	 * @param array{started: int, overflowed_at: int, changes: array<string, array{t: int, s: string}>} $record Stored record.
	 * @param array<string, array{t: int, s: string}>                                                   $found  This request's changes.
	 * @return array{started: int, overflowed_at: int, changes: array<string, array{t: int, s: string}>}
	 */
	private static function merge( array $record, array $found ): array {
		if ( PHP_INT_MAX === $record['started'] ) {
			$record['started'] = time();
		}
		foreach ( $found as $name => $entry ) {
			unset( $record['changes'][ $name ] );
			$record['changes'][ $name ] = $entry;
		}
		uasort(
			$record['changes'],
			static function ( array $a, array $b ): int {
				return $a['t'] <=> $b['t'];
			}
		);
		$drop = count( $record['changes'] ) - self::LIMIT;
		if ( $drop > 0 ) {
			foreach ( array_slice( $record['changes'], 0, $drop, true ) as $entry ) {
				$record['overflowed_at'] = max( $record['overflowed_at'], $entry['t'] );
			}
			$record['changes'] = array_slice( $record['changes'], $drop, null, true );
		}
		return $record;
	}

	/**
	 * Whether the current request is a person saving something.
	 */
	private function is_person(): bool {
		if ( $this->ignored || self::$paused > 0 || ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() || wp_doing_cron() ) {
			return false;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return false;
		}
		// Heartbeat, post lock release, Action Scheduler's async runner, and
		// the rest of any request in which a scheduled action started. Also
		// what a plugin or theme writes while WordPress's upgrader installs it.
		return ! BackgroundRequest::now() && ! BackgroundRequest::updating();
	}
}
