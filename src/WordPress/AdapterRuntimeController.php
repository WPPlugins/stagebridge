<?php
/**
 * Destination-owned plugin writes for adapter modules. The Community kernel still owns every job.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Admin\Access;
use StageBridge\Database\Schema;
use StageBridge\Files\IncomingPackageStore;
use StageBridge\Kernel\Contracts\DestinationRuntime;
use StageBridge\Kernel\Contracts\InvalidatesCaches;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\RestoresSelectedFields;
use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Kernel\DestinationChanged;
use StageBridge\Kernel\FieldSelection;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\RecoveryMaterial;
use StageBridge\Kernel\Storage\WpdbResourceTable;
use StageBridge\Kernel\SystemClock;
use StageBridge\Kernel\Uuid;
use StageBridge\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * POST /stagebridge/v1/adapter-runtime, registered by Community core.
 *
 * Some plugins can only save their data correctly inside their own
 * WordPress request: their save code uses loaded stores, hooks, caches and
 * globals. When the destination is the staging site of a same host pair, the
 * coordinator (live) hands one approved adapter call to staging through this
 * route, with AdapterRuntimeClient.
 *
 * The HTTP body carries only a random 256-bit single-use nonce. The ticket
 * it names lives in staging's own options table as a non-autoloaded option
 * named PREFIX plus the nonce's SHA-256 hash, written there by the
 * authenticated coordinator. The ticket holds the adapter type, the method,
 * the approved arguments, the pair, the delegated administrator and a
 * 60 second expiry. No payload, user identity, local key, mask, type or
 * method ever comes from HTTP input.
 *
 * Checks, in order: request shape and nonce format (no SQL and no sweep for
 * anything else); one prepared lookup by hashed name; atomic single-use
 * claim; expiry; method allowlist and adapter type; the active staging pair
 * and the administrator's ID, login and both capabilities. execute() sets
 * that user, checks manage_options and unfiltered_html again, resolves only
 * the ticket's module adapter and checks the method's contract and the
 * expected fingerprint before any write. The previous user is restored in
 * finally. Expired tickets are swept by the authenticated client only.
 */
final class AdapterRuntimeController {

	public const ROUTE = '/adapter-runtime';

	/**
	 * Option name prefix of tickets.
	 */
	public const PREFIX = 'stagebridge_runtime_nonce_';

	/**
	 * Option holding the time of the last cleanup, claimed atomically once per TTL across requests.
	 */
	public const SWEEP_CLOCK = 'stagebridge_runtime_sweep_at';

	/**
	 * Ticket lifetime in seconds.
	 */
	public const TTL = 60;

	/**
	 * Methods a ticket may name. Each has its own adapter contract.
	 */
	public const METHODS = array( 'runtime', 'apply', 'verify', 'regenerate', 'restore', 'remove', 'pending', self::SAVE_EVENTS, self::PACKAGE_HEALTH, self::BEFORE_REMOVAL );

	/**
	 * Method that fires WordPress's save events for posts a job changed on
	 * this site (SaveEvents), in this site's own request, with its own
	 * plugins and its staging safety profile loaded. Needs no module adapter.
	 */
	public const SAVE_EVENTS = 'save_events';

	/**
	 * Method that reports whether an installed plugin or theme runs in this
	 * site's own request (PackageHealth). Needs no module adapter and changes nothing.
	 */
	public const PACKAGE_HEALTH = 'package_health';

	/**
	 * Method that tells this staging site it is about to be removed (Remover): it fires
	 * stagebridge_staging_before_removal, so a plugin can let go of what it holds outside staging,
	 * such as a site on a licence. Needs no module adapter, takes no arguments and removes nothing.
	 */
	public const BEFORE_REMOVAL = 'before_removal';

	/**
	 * Ticket type of a call about the staging site as a whole, such as BEFORE_REMOVAL.
	 */
	public const STAGING = 'staging';

	/**
	 * Most posts one save events call may name.
	 */
	public const SAVE_EVENTS_MAX = 20;

	/**
	 * Generic error codes.
	 */
	public const ERROR_FORBIDDEN   = 'stagebridge_runtime_forbidden';
	public const ERROR_CHANGED     = 'stagebridge_runtime_changed';
	public const ERROR_UNAVAILABLE = 'stagebridge_runtime_unavailable';
	public const ERROR_FAILED      = 'stagebridge_runtime_failed';

	/**
	 * Claimed ticket, between the permission check and execution.
	 *
	 * @var array<string,mixed>
	 */
	private $record = array();

	/**
	 * Finds the module adapter of a type for the running site.
	 *
	 * @var callable(string, LocalSite): ?ResourceAdapter
	 */
	private $resolver;

	/**
	 * Constructor.
	 *
	 * @param callable|null $resolver Adapter of a type for the running site; Community's module registry when null.
	 * @phpstan-param (callable(string, LocalSite): ?ResourceAdapter)|null $resolver
	 */
	public function __construct( ?callable $resolver = null ) {
		$this->resolver = $resolver ?? static function ( string $type, LocalSite $site ): ?ResourceAdapter {
			$plugin = Plugin::instance();
			return null === $plugin ? null : $plugin->modules()->runtime_adapter( $type, $site );
		};
	}

	/**
	 * Register the route. Every call requires a destination ticket.
	 */
	public static function register(): void {
		$controller = new self();
		register_rest_route(
			'stagebridge/v1',
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $controller, 'permission' ),
				'callback'            => array( $controller, 'execute' ),
			)
		);
	}

	/**
	 * Option name of the ticket a nonce names.
	 *
	 * @param string $nonce Nonce.
	 */
	public static function ticket_name( string $nonce ): string {
		return self::PREFIX . hash( 'sha256', $nonce );
	}

	/**
	 * Stored option value of a ticket: a fixed-width expiry, so expired tickets
	 * can be swept without reading their payloads, then the JSON record.
	 *
	 * @param array<string,mixed> $record Ticket record with "expires".
	 */
	public static function ticket_value( array $record ): string {
		return sprintf( '%010d', (int) $record['expires'] ) . ':' . (string) wp_json_encode( $record );
	}

	/**
	 * Claim a single-use ticket, bind the pair and the matching user, and
	 * require both capabilities. Separate from cookie nonces: staging has
	 * different salts.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string,mixed>> $request
	 * @return true|\WP_Error
	 */
	public function permission( \WP_REST_Request $request ) {
		$this->record = array();
		$params       = $request->get_params();
		unset( $params['rest_route'] ); // WordPress's plain-permalink routing parameter.
		$nonce = $request->get_param( 'nonce' );
		if ( 'POST' !== $request->get_method() || array( 'nonce' ) !== array_keys( $params ) || ! is_string( $nonce ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $nonce ) ) {
			return self::refused();
		}

		global $wpdb;
		$name = self::ticket_name( $nonce );
		$raw  = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Never trust cached authorization material.
		if ( ! is_string( $raw ) ) {
			return self::refused();
		}
		$claimed = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $name, $raw ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic single-use claim, also against simultaneous callers.
		// Expired, or claiming to live longer than any ticket the client writes.
		if ( 1 !== $claimed || 1 !== preg_match( '/^(\d{10}):/', $raw, $match ) || (int) $match[1] <= time() || (int) $match[1] > time() + self::TTL ) {
			return self::refused();
		}
		$record = json_decode( substr( $raw, 11 ), true );
		if ( ! is_array( $record ) || (int) ( $record['expires'] ?? 0 ) !== (int) $match[1]
			|| ! in_array( $record['method'] ?? '', self::METHODS, true )
			|| ! is_string( $record['type'] ?? null ) || 1 !== preg_match( '/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/D', $record['type'] ) || strlen( $record['type'] ) > 64 ) {
			return self::refused();
		}

		$pair = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d AND role = %s AND status = %s AND pair_uuid = %s', $wpdb->prefix . 'stagebridge_pairs', (int) ( $record['pair_id'] ?? 0 ), 'staging', 'active', (string) ( $record['pair_uuid'] ?? '' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Tickets belong only to a ready staging pair on this database.
		$user = get_user_by( 'id', (int) ( $record['user_id'] ?? 0 ) );
		if ( null === $pair || ! $user instanceof \WP_User || ! hash_equals( $user->user_login, (string) ( $record['user_login'] ?? '' ) ) || ! user_can( $user, 'manage_options' ) || ! user_can( $user, 'unfiltered_html' ) ) {
			return self::refused();
		}

		$this->record = $record;
		return true;
	}

	/**
	 * Run one adapter call as the delegated administrator.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function execute() {
		$record       = $this->record;
		$this->record = array();
		if ( array() === $record || (int) $record['expires'] <= time() ) {
			return self::refused();
		}

		$original = get_current_user_id();
		wp_set_current_user( (int) $record['user_id'] );
		// A pull or push writes here as the delegated administrator. These are StageBridge's own writes,
		// never a person's change, so they must not move staging's change signal (ChangeSignal).
		PersonChanges::pause();
		try {
			if ( ! Access::can_manage() ) {
				return self::refused();
			}
			if ( self::SAVE_EVENTS === $record['method'] ) {
				return self::save_events( (string) $record['type'], (array) ( $record['args'] ?? array() ) );
			}
			if ( self::PACKAGE_HEALTH === $record['method'] ) {
				return self::package_health( (string) $record['type'], (array) ( $record['args'] ?? array() ) );
			}
			if ( self::BEFORE_REMOVAL === $record['method'] ) {
				return self::before_removal( (string) $record['type'], (array) ( $record['args'] ?? array() ) );
			}
			global $wpdb;
			$identities = WpdbResourceTable::for_schema( $wpdb, new Schema( $wpdb->prefix, '' ), (int) $record['pair_id'], new SystemClock() );
			$adapter    = ( $this->resolver )( (string) $record['type'], new LocalSite( $identities, self::partner_urls( $record['partner'] ?? null ) ) );
			if ( ! $adapter instanceof DestinationRuntime || $adapter->get_type() !== $record['type'] ) {
				return self::refused();
			}
			$response = null;
			// This request writes for the pull or push, which cannot reach its statements from live.
			ExactFields::during(
				function () use ( $adapter, $record, &$response ): void {
					$response = $this->dispatch( $adapter, (string) $record['method'], (array) ( $record['args'] ?? array() ) );
				}
			);
			return $response;
		} catch ( DestinationChanged $error ) {
			return self::changed();
		} catch ( \Exception $error ) {
			// The adapter's own text stays on the destination; the caller gets a generic message.
			return new \WP_Error( self::ERROR_FAILED, __( 'The plugin on the staging site could not finish this item. Nothing more was changed; check the item there and try again.', 'stagebridge' ), array( 'status' => 409 ) );
		} finally {
			PersonChanges::resume();
			wp_set_current_user( $original );
		}
	}

	/**
	 * Check the method's contract and the expected fingerprint, then call the adapter.
	 *
	 * @param DestinationRuntime&ResourceAdapter $adapter Module adapter of the ticket's type.
	 * @param string                             $method  Allowed method.
	 * @param array<mixed>                       $args    Approved arguments.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function dispatch( $adapter, string $method, array $args ) {
		$requirement = $adapter->runtime_requirement();
		if ( 'runtime' === $method ) {
			return self::result( $requirement );
		}
		if ( null !== $requirement ) {
			return new \WP_Error( self::ERROR_UNAVAILABLE, $requirement, array( 'status' => 409 ) );
		}

		$key      = isset( $args['key'] ) && is_string( $args['key'] ) && '' !== $args['key'] ? $args['key'] : null;
		$fields   = array_values( array_map( 'strval', (array) ( $args['fields'] ?? array() ) ) );
		$payload  = (array) ( $args['payload'] ?? array() );
		$expected = isset( $args['expected'] ) && is_string( $args['expected'] ) ? $args['expected'] : null;
		$uuid     = (string) ( $args['uuid'] ?? '' );
		$op       = (string) ( $args['operation'] ?? '' );

		// Each method needs its own contract, checked here and never assumed from the type.
		$contract = array(
			'apply'      => $adapter instanceof SelectedFields && Uuid::is_valid( $uuid ) && Uuid::is_valid( $op ),
			'verify'     => $adapter instanceof SelectedFields && null !== $key,
			'regenerate' => $adapter instanceof SelectedFields,
			'restore'    => $adapter instanceof RestoresSelectedFields && Uuid::is_valid( $uuid ) && Uuid::is_valid( $op ),
			'remove'     => $adapter instanceof OverlayAdapter && null !== $key && Uuid::is_valid( $op ),
			'pending'    => $adapter instanceof RewritesPending && null !== $key,
		);
		if ( empty( $contract[ $method ] ) ) {
			return self::refused();
		}

		if ( null !== $key && $adapter instanceof InvalidatesCaches ) {
			$adapter->invalidate( $key );
		}

		// Every mutating method names the destination state the coordinator reviewed.
		if ( in_array( $method, array( 'apply', 'restore' ), true ) ) {
			$current = null === $key ? null : Fingerprint::of( FieldSelection::values( $adapter->export( $key ), $fields ) );
			if ( ! self::same( $expected, $current ) ) {
				return self::changed();
			}
		} elseif ( in_array( $method, array( 'remove', 'pending' ), true ) && ! self::same( $expected, $adapter->fingerprint( (string) $key ) ) ) {
			return self::changed();
		}

		if ( 'apply' === $method && $adapter instanceof SelectedFields ) {
			return self::result( $adapter->apply_fields( $uuid, $key, $payload, $fields, $op ) );
		}
		if ( 'verify' === $method && $adapter instanceof SelectedFields ) {
			return self::result( $adapter->verify_fields( (string) $key, $payload, $fields ) );
		}
		if ( 'regenerate' === $method && $adapter instanceof SelectedFields ) {
			$adapter->regenerate( array_values( array_map( 'strval', (array) ( $args['keys'] ?? array() ) ) ) );
			return self::result( null );
		}
		if ( 'restore' === $method && $adapter instanceof RestoresSelectedFields ) {
			try {
				$material = RecoveryMaterial::check( (array) ( $args['material'] ?? array() ), $fields, isset( $args['material_hash'] ) && is_string( $args['material_hash'] ) ? $args['material_hash'] : null );
			} catch ( \UnexpectedValueException $error ) {
				return new \WP_Error( self::ERROR_FAILED, __( 'The recovery copy of these fields is incomplete or changed. Nothing was restored.', 'stagebridge' ), array( 'status' => 409 ) );
			}
			return self::result( $adapter->restore_fields( $uuid, $key, $payload, $fields, $material, $op ) );
		}
		if ( 'remove' === $method ) {
			$adapter->remove( (string) $key, $op );
			return self::result( null );
		}
		if ( 'pending' === $method && $adapter instanceof RewritesPending ) {
			return self::result( $adapter->rewrite_pending( (string) $key ) );
		}
		return self::refused();
	}

	/**
	 * Fire the save events for a few posts, named by numeric ID only.
	 *
	 * @param string       $type Ticket type; only posts.
	 * @param array<mixed> $args Approved arguments: "keys".
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function save_events( string $type, array $args ) {
		$keys = array_values( (array) ( $args['keys'] ?? array() ) );
		if ( References::TYPE_POST !== $type || array() === $keys || count( $keys ) > self::SAVE_EVENTS_MAX ) {
			return self::refused();
		}
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $key ) ) {
				return self::refused();
			}
		}
		return self::result( ( new SaveEvents() )->rebuild( $keys ) );
	}

	/**
	 * Report a plugin or theme, named by kind and folder name only.
	 *
	 * @param string       $type Ticket type; the kind of package.
	 * @param array<mixed> $args Approved arguments: exactly "kind" and "slug".
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function package_health( string $type, array $args ) {
		$kind = $args['kind'] ?? null;
		$slug = $args['slug'] ?? null;
		if ( array( 'kind', 'slug' ) !== array_keys( $args ) || ! in_array( $kind, array( 'plugin', 'theme' ), true ) || $kind !== $type
			|| ! is_string( $slug ) || ! IncomingPackageStore::valid_slug( $kind, $slug ) ) {
			return self::refused();
		}
		return self::result( PackageHealth::report( $kind, $slug ) );
	}

	/**
	 * Let this staging site's plugins prepare for its removal.
	 *
	 * @param string       $type Ticket type; only STAGING.
	 * @param array<mixed> $args Approved arguments: none.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function before_removal( string $type, array $args ) {
		if ( self::STAGING !== $type || array() !== $args ) {
			return self::refused();
		}
		/**
		 * Fires on a staging site that live is about to remove, before anything of it is deleted.
		 *
		 * Runs once, in staging's own request, as the administrator who removes it, with person changes
		 * paused. Best effort: live waits for it at most AdapterRuntimeClient::TIMEOUT seconds, and
		 * removes staging whatever happens here.
		 */
		do_action( 'stagebridge_staging_before_removal' );
		return self::result( true );
	}

	/**
	 * Remove expired tickets, a bounded number at a time, without reading payloads.
	 *
	 * Called by the authenticated client only. One caller per TTL claims the
	 * cleanup through an atomic update of SWEEP_CLOCK, across requests. The
	 * DELETE compares the fixed-width expiry prefix, so it only ever touches
	 * expired tickets and needs no cursor: live tickets never fill a batch.
	 *
	 * @param \wpdb $db    Destination database.
	 * @param int   $limit Most tickets removed per call.
	 */
	public static function sweep( \wpdb $db, int $limit = 20 ): void {
		$now     = time();
		$options = $db->prefix . 'options';
		$db->query( $db->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $options, self::SWEEP_CLOCK, '0', 'no' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Destination-local cleanup clock, never autoloaded.
		$claimed = $db->query( $db->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d', $options, (string) $now, self::SWEEP_CLOCK, $now - self::TTL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic interval claim across concurrent authenticated callers.
		if ( 1 !== $claimed ) {
			return;
		}
		$db->query( $db->prepare( 'DELETE FROM %i WHERE option_name LIKE %s AND option_value < %s LIMIT %d', $options, $db->esc_like( self::PREFIX ) . '%', sprintf( '%010d:', $now + 1 ), max( 1, $limit ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded removal of expired single-use tickets; the fixed-width expiry prefix keeps payloads unread.
	}

	/**
	 * The other site's URLs from the ticket, or none.
	 *
	 * @param mixed $urls Ticket value.
	 * @return array<string,string>
	 */
	private static function partner_urls( $urls ): array {
		$partner = array();
		foreach ( array( 'home', 'siteurl' ) as $name ) {
			$url = is_array( $urls ) ? ( $urls[ $name ] ?? null ) : null;
			if ( is_string( $url ) && 1 === preg_match( '#^https?://[^\s]+$#Di', $url ) ) {
				$partner[ $name ] = $url;
			}
		}
		return $partner;
	}

	/**
	 * Whether two fingerprints are both absent or equal.
	 *
	 * @param string|null $expected Reviewed.
	 * @param string|null $current  Current.
	 */
	private static function same( ?string $expected, ?string $current ): bool {
		return null === $expected || null === $current ? $expected === $current : hash_equals( $expected, $current );
	}

	/**
	 * Successful response.
	 *
	 * @param mixed $result Adapter result.
	 */
	private static function result( $result ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'result' => $result ) );
	}

	/**
	 * The destination changed after the coordinator checked it.
	 */
	private static function changed(): \WP_Error {
		return new \WP_Error( self::ERROR_CHANGED, __( 'This item changed on the destination before its plugin could save it. Check again.', 'stagebridge' ), array( 'status' => 409 ) );
	}

	/**
	 * A generic refusal reveals no ticket or approved data.
	 */
	private static function refused(): \WP_Error {
		return new \WP_Error( self::ERROR_FORBIDDEN, __( 'Plugin data work requires a valid single-use destination ticket and an administrator with manage_options and unfiltered_html on both sites.', 'stagebridge' ), array( 'status' => 403 ) );
	}
}
