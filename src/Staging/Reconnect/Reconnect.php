<?php
/**
 * Reconnect a same host staging site after the site moved to another server.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Reconnect;

use StageBridge\Database\Schema;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Deploy\Refusal;
use StageBridge\Files\NativeFilesystem;
use StageBridge\Files\UnsafePath;
use StageBridge\Kernel\SystemClock;
use StageBridge\Kernel\Uuid;
use StageBridge\Staging\Database\DatabaseHost;
use StageBridge\Staging\Database\StagingDb;
use StageBridge\Staging\Pair;
use StageBridge\Staging\PairStore;
use StageBridge\Staging\Preflight\SystemHost;
use StageBridge\Staging\StagingFailure;
use StageBridge\Staging\StagingFolder;
use StageBridge\Staging\StagingLocation;
use StageBridge\Staging\StagingService;
use StageBridge\Staging\Topology;

defined( 'ABSPATH' ) || exit;

/**
 * Points live's pair at a staging site that moved with the rest of the site.
 *
 * Two steps. Check: find the staging folder, read its wp-config.php as text,
 * and prove that what it points at is this pair's staging site. Save: the same
 * proof again, then only the pair's stored target changes. The baseline, the
 * resources, the tombstones and the history stay as they are.
 *
 * The proof, made before anything is saved:
 * - the folder exists, holds wp-config.php and wp-load.php, is not live's own folder
 *   and passes the containment rules staging creation uses;
 * - the database accepts the details and has the prefixed tables;
 * - staging's own StageBridge pairs table holds this pair, with this live site as its peer;
 * - the staging site's address is the stored address (changing it is out of scope).
 *
 * This class checks no capabilities. Its routes require manage_options and
 * unfiltered_html and a nonce on every request.
 */
final class Reconnect {

	/**
	 * Staging service.
	 *
	 * @var StagingService
	 */
	private $staging;

	/**
	 * Deployment service, for the open jobs.
	 *
	 * @var DeploymentService
	 */
	private $deployments;

	/**
	 * Constructor.
	 *
	 * @param StagingService    $staging     Staging service.
	 * @param DeploymentService $deployments Deployment service.
	 */
	public function __construct( StagingService $staging, DeploymentService $deployments ) {
		$this->staging     = $staging;
		$this->deployments = $deployments;
	}

	/**
	 * Find the staging site, read its settings and prove that it is this pair's staging site.
	 *
	 * Saves nothing. Returns what the person needs next: a folder to enter ("folder"), values the
	 * wp-config.php did not give as plain text ("values"), or what would change ("ready").
	 *
	 * @param int                  $pair_id Live pair ID.
	 * @param array<string, mixed> $input   Folder and values the person entered, none for the first request.
	 * @return array<string, mixed>
	 * @throws Refusal When it cannot be reconnected, with the reason.
	 */
	public function inspect( int $pair_id, array $input = array() ): array {
		$pair = $this->pair( $pair_id );
		$this->require_idle( $pair );
		$result = $this->prove( $pair, $input );
		// What the person sees: never the password, in any form.
		unset( $result['new_password'], $result['new'], $result['mark'] );
		return $result;
	}

	/**
	 * Save the details after proving them again.
	 *
	 * @param int                  $pair_id Live pair ID.
	 * @param array<string, mixed> $input   Folder and values, as for inspect().
	 * @return array<string, mixed> What was saved: the changes, and how many open checks were dropped.
	 * @throws Refusal When it cannot be reconnected, with the reason.
	 */
	public function save( int $pair_id, array $input = array() ): array {
		$pair = $this->pair( $pair_id );
		$this->require_idle( $pair );
		$proof = $this->prove( $pair, $input );
		if ( 'ready' !== $proof['step'] ) {
			throw new Refusal( __( 'Check the details first. StageBridge saves nothing until it has proven that this is the staging site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( $proof['ask'] && empty( $input['same_site'] ) ) {
			throw new Refusal( StagingService::not_own_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		// Rewriting the pair: nothing starts or is approved meanwhile, and the row is read again inside the lease.
		$owner = Uuid::v4();
		if ( ! $this->staging->hold_reconnect( $pair, $owner ) ) {
			throw new Refusal( __( 'Staging is already being reconnected. Try again in a minute.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$notes = array();
		try {
			// Something may have been approved while the proof ran.
			$this->require_idle( $pair );
			$fresh = $this->staging->pair( $pair_id );
			if ( null === $fresh || ! isset( $fresh->security_meta['target'] ) ) {
				throw new Refusal( __( 'This staging site does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			$box      = $this->staging->secret_box();
			$target   = (array) $fresh->security_meta['target'];
			$new      = $proof['new'];
			$old_kind = (string) ( $target['database'] ?? '' );

			$target['root']        = $proof['folder'];
			$target['db_host']     = $new['db_host'];
			$target['db_name']     = $new['db_name'];
			$target['db_user']     = $new['db_user'];
			$target['prefix']      = $new['table_prefix'];
			$target['database']    = $proof['database'];
			$target['db_create']   = '';
			$target['db_password'] = $box->seal( $proof['new_password'] );
			// The HTTP password protection password is sealed with the same site keys: after they changed it cannot be opened.
			if ( null === $box->open( (string) ( $target['http_auth_password'] ?? '' ) ) ) {
				$target['http_auth_password'] = '';
				$notes[]                      = 'http_auth_cleared';
			}

			$fresh->security_meta['target'] = $target;
			if ( $old_kind !== $proof['database'] ) {
				$fresh->topology = Topology::code( (string) ( $target['topology'] ?? '' ), $proof['database'] );
			}
			$this->staging->forget_problem( $pair );
			$this->staging->save_pair( $fresh );
			$this->staging->reuse_sites( false );
			if ( $proof['mark'] ) {
				// Its hidden mark got lost, for example in a move without hidden files. Without it nothing writes there.
				( new StagingFolder( $proof['folder'], $this->staging->live_environment(), new NativeFilesystem() ) )->write_marker( $fresh->pair_uuid, false );
			}

			// The target is saved. What follows must not undo that, whatever it meets.
			try {
				$saved = $this->staging->pair( $pair_id ) ?? $fresh;
				// A new link secret, sealed with the current site keys, is made and written to staging, so signed requests
				// work and any old secret (leaked, or held by a staging site that is no longer trusted) stops signing.
				$this->staging->ensure_pair_link( $saved, true );
			} catch ( \Exception $e ) {
				$notes[] = 'link_not_written';
			}
			try {
				$saved = $this->staging->pair( $pair_id ) ?? $fresh;
				$this->staging->reconnected( $saved );
				StagingLocation::remember( $this->staging->target_of( $saved ) );
			} catch ( \Exception $e ) {
				\StageBridge\DebugLog::write( sprintf( 'StageBridge could not note the reconnected staging site %d (%s).', $pair_id, get_class( $e ) ) );
			}
			// With a new secret on live no further signed update can start. End the ones that were already open,
			// keeping each whole backup as an Undo. Staging's own folders are not touched.
			$ended = $this->deployments->end_open_staging_updates( $pair_id );
			$this->staging->forget_problem( $fresh );
		} finally {
			$this->staging->release_reconnect( $pair, $owner );
		}

		$changed = array();
		foreach ( $proof['changes'] as $change ) {
			if ( $change['changed'] ) {
				$changed[] = $change['key'];
			}
		}
		if ( 'changed' === $proof['password'] ) {
			$changed[] = 'db_password';
		}
		ReconnectLog::record( $pair_id, $changed );

		return array(
			'reconnected' => true,
			'changes'     => $proof['changes'],
			'password'    => $proof['password'],
			'dropped'     => $this->deployments->drop_planned_for_reconnect( $pair_id ),
			'ended'       => $ended,
			'notes'       => $notes,
		);
	}

	/**
	 * The live pair of a same host staging site, or a refusal.
	 *
	 * @param int $pair_id Live pair ID.
	 * @throws Refusal When there is none.
	 */
	private function pair( int $pair_id ): Pair {
		$pair = $this->staging->pair( $pair_id );
		if ( null === $pair || Pair::ROLE_LIVE !== $pair->role || ! $pair->same_host || ! isset( $pair->security_meta['target'] ) || $this->staging->live_environment()->is_staging() ) {
			throw new Refusal( __( 'This staging site does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $pair;
	}

	/**
	 * Refuse while a pull, push, rollback or restore is approved or running, or the staging site is being made or removed.
	 *
	 * @param Pair $pair Live pair.
	 * @throws Refusal When something is in progress.
	 */
	private function require_idle( Pair $pair ): void {
		if ( $this->staging->removal_blocks( $pair->id ) ) {
			throw new Refusal( __( 'This staging site is being removed, so it cannot be reconnected any more. StageBridge Home shows how far the removal is, or why it stopped.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$state = $this->deployments->reconnect_state( $pair->id );
		if ( null !== $state['blocking'] ) {
			throw new Refusal( __( 'A pull, push, update, undo, backup or restore is in progress. Wait until it has finished, or cancel it, then reconnect staging.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Find, read and prove.
	 *
	 * @param Pair                 $pair  Live pair.
	 * @param array<string, mixed> $input Entered folder and values.
	 * @return array<string, mixed>
	 * @throws Refusal When the details are not this pair's staging site.
	 */
	private function prove( Pair $pair, array $input ): array {
		if ( '' === $this->staging->live_table_prefix() ) {
			throw new Refusal( __( 'Your site\'s database tables have no prefix. StageBridge needs a table prefix (for example wp_) to keep staging apart from your live site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$stored  = (array) $pair->security_meta['target'];
		$old_dir = (string) ( $stored['root'] ?? '' );
		$given   = isset( $input['path'] ) && is_string( $input['path'] ) ? trim( $input['path'] ) : '';
		$kind    = (string) ( $stored['topology'] ?? '' );

		// Find: the stored folder, unless the person entered another one.
		$candidate = '' !== $given ? $given : $old_dir;
		if ( '' === $given && ( ! self::is_folder( $old_dir ) || $this->staging->left_behind( $pair ) ) ) {
			return array(
				'step'      => 'folder',
				'reason'    => 'missing',
				'stored'    => $old_dir,
				'suggested' => $this->suggested_folder( $kind, $old_dir ),
			);
		}
		$folder = $this->folder( $pair, $candidate, $kind, (string) ( $stored['url'] ?? '' ) );

		// Read: wp-config.php as text, never run.
		$config = WpConfigReader::read( self::config_text( $folder ) );
		$values = $config['values'];
		$manual = array();
		foreach ( $config['manual'] as $key ) {
			$entered = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? $input[ $key ] : '';
			// Only the password may be entered as empty: some databases have none, and a wrong one is refused by the proof.
			if ( '' !== $entered || ( 'db_password' === $key && isset( $input[ $key ] ) && is_string( $input[ $key ] ) ) ) {
				$values[ $key ] = $entered;
			} else {
				$manual[] = $key;
			}
		}
		if ( array() !== $manual ) {
			return array(
				'step'       => 'values',
				'folder'     => $folder,
				'fields'     => $manual,
				'unreadable' => $config['unreadable'],
			);
		}
		$values = $this->valid_values( $values );
		if ( in_array( 'db_host', $config['manual'], true ) && ! in_array( 'db_password', $config['manual'], true ) ) {
			// The host was typed and the password comes from staging's wp-config.php: live's own password stays on live's own server.
			$live = $this->staging->live_environment();
			if ( '' !== $live->db_password() && hash_equals( $live->db_password(), $values['db_password'] ) && ! DatabaseHost::same( $values['db_host'], $live->db_host() ) ) {
				/* translators: %s: database host of the live site, such as localhost. */
				throw new Refusal( sprintf( __( 'This staging site uses the live database password, which is only used on the live site\'s own database server (%s). If staging\'s database is on another server, write that server as plain text for DB_HOST in staging\'s wp-config.php and try again.', 'stagebridge' ), $live->db_host() ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
		}

		// Prove: it is this pair's staging site, before anything is saved.
		$said  = ! empty( $input['same_site'] );
		$proof = $this->proof( $pair, $stored, $values, $said );

		// Confirm: what changes, old against new. The password is never shown.
		$box      = $this->staging->secret_box();
		$old_pass = $box->open( (string) ( $stored['db_password'] ?? '' ) );
		$changes  = array();
		$labels   = array(
			'db_host'      => __( 'Database host', 'stagebridge' ),
			'db_name'      => __( 'Database name', 'stagebridge' ),
			'db_user'      => __( 'Database user', 'stagebridge' ),
			'table_prefix' => __( 'Table prefix', 'stagebridge' ),
		);
		$old      = array(
			'db_host'      => (string) ( $stored['db_host'] ?? '' ),
			'db_name'      => (string) ( $stored['db_name'] ?? '' ),
			'db_user'      => (string) ( $stored['db_user'] ?? '' ),
			'table_prefix' => (string) ( $stored['prefix'] ?? '' ),
		);
		foreach ( $labels as $key => $label ) {
			$changes[] = array(
				'key'     => $key,
				'label'   => $label,
				'old'     => $old[ $key ],
				'new'     => $values[ $key ],
				'changed' => $old[ $key ] !== $values[ $key ],
			);
		}
		$changes[] = array(
			'key'     => 'root',
			'label'   => __( 'Staging folder', 'stagebridge' ),
			'old'     => $old_dir,
			'new'     => $folder,
			'changed' => $old_dir !== $folder,
		);

		$state = $this->deployments->reconnect_state( $pair->id );
		return array(
			'step'         => 'ready',
			'folder'       => $folder,
			'url'          => StagingLocation::without_userinfo( (string) ( $stored['url'] ?? '' ) ),
			'changes'      => $changes,
			'password'     => null !== $old_pass && hash_equals( $old_pass, $values['db_password'] ) ? 'unchanged' : 'changed',
			'database'     => $proof['database'],
			'ask'          => $proof['ask'],
			// Only when wp-config.php itself names the database and prefix that were proven, not a person who typed them.
			'mark'         => array() === array_intersect( array( 'db_name', 'table_prefix' ), $config['manual'] ) && null === ( new StagingFolder( $folder, $this->staging->live_environment(), new NativeFilesystem() ) )->marker(),
			'will_drop'    => count( $state['droppable'] ),
			'will_end'     => count( $state['endable'] ),
			'new'          => $values,
			'new_password' => $values['db_password'],
		);
	}

	/**
	 * The folder to offer when the stored one is gone: where staging creation would have put a subfolder site now.
	 *
	 * @param string $topology Stored topology.
	 * @param string $old_dir  Stored folder.
	 */
	private function suggested_folder( string $topology, string $old_dir ): string {
		if ( Topology::SUBFOLDER !== $topology || '' === $old_dir ) {
			return '';
		}
		$candidate = rtrim( $this->staging->live_environment()->root(), '/' ) . '/' . basename( $old_dir );
		return self::is_folder( $candidate ) ? $candidate : '';
	}

	/**
	 * Whether a path is a folder PHP can see.
	 *
	 * @param string $path Path.
	 */
	private static function is_folder( string $path ): bool {
		return '' !== $path && false !== realpath( $path ) && is_dir( $path );
	}

	/**
	 * Validate a folder the way staging creation does, and return its real path.
	 *
	 * @param Pair   $pair     Live pair.
	 * @param string $path     Entered or stored folder.
	 * @param string $topology Stored topology, subfolder or subdomain.
	 * @param string $url      Stored staging address.
	 * @throws Refusal When it is not a safe staging folder of this pair.
	 */
	private function folder( Pair $pair, string $path, string $topology, string $url ): string {
		if ( '' === $path || '/' !== $path[0] || strlen( $path ) > 4096 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $path ) ) {
			throw new Refusal( __( 'Enter the full path of the staging folder, starting with a slash.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$real = realpath( $path );
		if ( false === $real || ! is_dir( $real ) ) {
			throw new Refusal( __( 'There is no folder at that path, or the host does not let PHP reach it.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$real = rtrim( $real, '/' );
		$live = $this->staging->live_environment();
		$own  = realpath( $live->root() );
		if ( false !== $own && rtrim( $own, '/' ) === $real ) {
			throw new Refusal( __( 'That is the folder of this live site, not the staging site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		foreach ( array( 'wp-config.php', 'wp-load.php' ) as $file ) {
			$full = $real . '/' . $file;
			$at   = is_file( $full ) ? realpath( $full ) : false;
			// A file that leads out of the folder is not the staging site's own.
			if ( false === $at || 0 !== strpos( $at, $real . '/' ) ) {
				/* translators: %s: file name. */
				throw new Refusal( sprintf( __( 'That folder has no %s of its own, so it is not a WordPress site.', 'stagebridge' ), $file ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
		}
		try {
			// The rules staging creation applies: never live's own folder or one around it, never inside or around its WordPress folders.
			$guard = new StagingFolder( $real, $live, new NativeFilesystem() );
		} catch ( UnsafePath $e ) {
			throw new Refusal( $e->getMessage(), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( Topology::SUBFOLDER === $topology ) {
			// A subfolder site is served from a folder of the live site, named like the end of its address.
			$slug = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
			if ( false !== $own && ( rtrim( $own, '/' ) !== dirname( $real ) || '' === $slug || basename( $real ) !== $slug ) ) {
				/* translators: %s: folder name. */
				throw new Refusal( sprintf( __( 'This staging site is a subfolder of the live site. Its folder must be a folder named %s directly inside the live site folder.', 'stagebridge' ), $slug ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
		}
		foreach ( $this->staging->pairs() as $other ) {
			$other_root = isset( $other->security_meta['target']['root'] ) ? (string) $other->security_meta['target']['root'] : '';
			if ( $other->id !== $pair->id && '' !== $other_root && rtrim( $other_root, '/' ) === $real ) {
				throw new Refusal( __( 'Another staging site already uses that folder.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
		}
		$marker = $guard->marker();
		if ( null !== $marker && $marker['pair_uuid'] !== $pair->pair_uuid ) {
			throw new Refusal( __( 'That folder belongs to another staging site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( null === $marker && Topology::SUBFOLDER !== $topology ) {
			// A separate folder is anywhere on the server, so it must say whose it is. Provisioning always writes the marker;
			// a staging site made before that is accepted only at the folder StageBridge saved for it.
			$saved = realpath( (string) ( $pair->security_meta['target']['root'] ?? '' ) );
			if ( false === $saved || rtrim( $saved, '/' ) !== $real ) {
				throw new Refusal( __( 'That folder has no StageBridge marker for this pair, so it is not trusted as its staging site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
		}
		if ( ! ( new SystemHost() )->is_writable( $real ) ) {
			throw new Refusal( __( 'PHP cannot write to that folder, so StageBridge could not push to it or pull from it. On the new server, give PHP\'s user write access to the staging folder first.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $real;
	}

	/**
	 * Text of the staging site's wp-config.php, empty when it cannot be read.
	 *
	 * @param string $folder Real path of the staging folder.
	 */
	private static function config_text( string $folder ): string {
		$file = $folder . '/wp-config.php';
		$size = filesize( $file );
		if ( false === $size || $size > WpConfigReader::MAX_BYTES ) {
			return '';
		}
		$text = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a file inside the validated staging folder, as text.
		return is_string( $text ) ? $text : '';
	}

	/**
	 * Check the shape of the five values.
	 *
	 * @param array<string, string> $values Values.
	 * @return array<string, string>
	 * @throws Refusal When one is empty or unsafe.
	 */
	private function valid_values( array $values ): array {
		foreach ( array( 'db_host', 'db_name', 'db_user' ) as $key ) {
			$value = $values[ $key ] ?? '';
			if ( '' === trim( $value ) || strlen( $value ) > 255 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				throw new Refusal( __( 'The database host, name and user must be filled in, with no control characters.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
		}
		if ( strlen( $values['db_name'] ) > 64 ) {
			throw new Refusal( __( 'The database name is too long.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_]{0,31}$/D', $values['table_prefix'] ?? '' ) ) {
			throw new Refusal( __( 'The table prefix must be 1 to 32 letters, digits or underscores and start with a letter.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( ! isset( $values['db_password'] ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $values['db_password'] ) ) {
			throw new Refusal( __( 'The database password is missing or has characters that are not allowed.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $values;
	}

	/**
	 * Prove that the database holds this pair's staging site.
	 *
	 * @param Pair                  $pair   Live pair.
	 * @param array<string, mixed>  $stored Stored target.
	 * @param array<string, string> $values New values.
	 * @param bool                  $said   Whether the person said that this is the site that made it.
	 * @return array{database: string, ask: bool} Ask: another live site may have made it, so the person must say.
	 * @throws Refusal When it does not.
	 */
	private function proof( Pair $pair, array $stored, array $values, bool $said ): array {
		// A host that does not answer fails within a few seconds, with the same refusal as a wrong password.
		$db = StagingDb::reachable( $values['db_host'], $values['db_name'], $values['db_user'], $values['db_password'], 5 )
			? StagingDb::connect( $values['db_host'], $values['db_name'], $values['db_user'], $values['db_password'] )
			: null;
		if ( null === $db ) {
			throw new Refusal( __( 'This folder is not this pair\'s staging site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		try {
			$prefix     = $values['table_prefix'];
			$live_db    = $this->staging->live_db();
			$live       = $this->staging->live_table_prefix();
			$identity   = StagingDb::identity_of( $db );
			$shares     = '' !== $identity && StagingDb::identity_of( $live_db ) === $identity;
			$collides   = '' === $live || 0 === strpos( $prefix, $live ) || 0 === strpos( $live, $prefix );
			$wp_schema  = new Schema( $prefix, '' );
			$pairs_name = $wp_schema->table( 'pairs' );
			if ( $shares && $collides ) {
				throw new Refusal( __( 'Those tables belong to the live site, not to a staging site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			foreach ( array( $prefix . 'options', $prefix . 'posts', $pairs_name ) as $table ) {
				if ( null === $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks for the staging tables in the staging database.
					throw new Refusal( __( 'This folder is not this pair\'s staging site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
			}

			// Staging's own StageBridge pairs table names this pair, with this live site as its peer.
			$mirror = ( new PairStore( $db, $wp_schema, new SystemClock() ) )->find_by_uuid( $pair->pair_uuid );
			if ( null === $mirror || Pair::ROLE_STAGING !== $mirror->role || $mirror->peer_site_uuid !== $pair->local_site_uuid || $mirror->local_site_uuid !== $pair->peer_site_uuid ) {
				throw new Refusal( __( 'This folder is not this pair\'s staging site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}

			// Changing the address of staging is out of scope: the same address, or no reconnect.
			$stored_url = (string) ( $stored['url'] ?? '' );
			foreach ( array( 'home', 'siteurl' ) as $option ) {
				$address = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $prefix . 'options', $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the staging site's own address.
				if ( ! is_string( $address ) || ! self::same_address( $address, $stored_url ) ) {
					throw new Refusal(
						sprintf(
							/* translators: 1: address the staging site has now, 2: address StageBridge has stored. */
							__( 'The staging site there has the address %1$s, but StageBridge has stored %2$s. Changing the address of staging is not part of Reconnect.', 'stagebridge' ),
							is_string( $address ) ? StagingLocation::without_userinfo( $address ) : '',
							StagingLocation::without_userinfo( $stored_url )
						),
						Refusal::CONFLICT
					);
				}
			}
			$ask = $this->staging->reconnect_asks( $pair, $db, $prefix );
			if ( $ask && $said ) {
				$this->staging->refuse_used_elsewhere( $pair, $db, $values['db_host'], $prefix );
			}
		} catch ( StagingFailure $e ) {
			throw new Refusal( $e->getMessage(), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} finally {
			$db->close();
		}
		return array(
			'database' => $shares ? Topology::DATABASE_PREFIX : Topology::DATABASE_SEPARATE,
			'ask'      => $ask,
		);
	}

	/**
	 * Whether two addresses are the same one, ignoring case in the host and a trailing slash.
	 *
	 * @param string $one Address.
	 * @param string $two Address.
	 */
	private static function same_address( string $one, string $two ): bool {
		$a = wp_parse_url( $one );
		$b = wp_parse_url( $two );
		if ( ! is_array( $a ) || ! is_array( $b ) || ! isset( $a['host'], $b['host'] ) ) {
			return false;
		}
		$norm = static function ( array $parts ): string {
			return strtolower( ( $parts['scheme'] ?? '' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) ) . rtrim( $parts['path'] ?? '', '/' );
		};
		return $norm( $a ) === $norm( $b );
	}
}
