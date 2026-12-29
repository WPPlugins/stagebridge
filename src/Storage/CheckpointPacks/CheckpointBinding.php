<?php
/**
 * The checkpoint one job captures into, for one request.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\CheckpointPacks;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Stable metadata encoding, compared on idempotent inserts.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Uncached prepared receipts in snapshots.

use StageBridge\Database\Schema;
use StageBridge\Files\ContentHash;
use StageBridge\Files\FileRights;
use StageBridge\Files\FileSite;
use StageBridge\Files\SourceChanged;
use StageBridge\Files\VaultEntries;
use StageBridge\Files\WorkBudget;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\IncompleteWork;
use StageBridge\Kernel\Recovery\CorruptRecoveryCopy;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Uuid;
use StageBridge\Storage\Packs\BlockDigest;
use StageBridge\Storage\Packs\Format;
use StageBridge\Storage\Packs\PackIO;
use StageBridge\Storage\Packs\PackWriter;
use StageBridge\Storage\Packs\RequestGuard;
use StageBridge\Storage\Packs\WriterBusy;
use StageBridge\Storage\ProtectedStorage;

/**
 * Job scoped owner binding, created by orchestration after it authenticated
 * the job's checkpoint and took its writer guard. RecoveryCopies and the file
 * engine's vault capture only into this owner, never one guessed from job
 * history. Entry IDs depend only on the owner, the operation, the kind and
 * the portable path, so a retry finds its first capture without reading the
 * changed destination again.
 */
final class CheckpointBinding implements VaultEntries {

	public const FILE_TYPE = 'checkpoint_file';

	/**
	 * Cursor key of an unfinished vault capture, beside the writer's own.
	 */
	public const CAPTURE_KEY = '_checkpoint_capture';

	/**
	 * Coordinator database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Snapshots table.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Owner.
	 *
	 * @var CheckpointOwner
	 */
	private $owner;

	/**
	 * Destination storage.
	 *
	 * @var ProtectedStorage
	 */
	private $storage;

	/**
	 * Held request guard.
	 *
	 * @var RequestGuard
	 */
	private $guard;

	/**
	 * Shared request budget.
	 *
	 * @var WorkBudget
	 */
	private $budget;

	/**
	 * Reader.
	 *
	 * @var CheckpointReader
	 */
	private $reader;

	/**
	 * Pack index.
	 *
	 * @var CheckpointIndex
	 */
	private $index;

	/**
	 * Writer, created when capture first needs bytes.
	 *
	 * @var PackWriter|null
	 */
	private $writer;

	/**
	 * Writer limits for tests: target bytes, entry limit and write block.
	 *
	 * @var array{0: int, 1: int, 2: int}
	 */
	private $limits;

	/**
	 * Fault injection boundary.
	 *
	 * @var callable(string):void
	 */
	private $event;

	/**
	 * Clock for renewing the writer's attempt lease.
	 *
	 * @var Clock|null
	 */
	private $clock;

	/**
	 * When the attempt lease was claimed or last renewed.
	 *
	 * @var float
	 */
	private $renewed = 0.0;

	/**
	 * Constructor.
	 *
	 * @param \wpdb                      $wpdb    Coordinator.
	 * @param Schema                     $schema  Tables.
	 * @param CheckpointOwner            $owner   Authenticated owner.
	 * @param ProtectedStorage           $storage Destination storage, resolved from the owner's descriptor.
	 * @param RequestGuard               $guard   Started writer guard.
	 * @param WorkBudget                 $budget  Shared request budget.
	 * @param CheckpointReader           $reader  Reader.
	 * @param callable(string):void|null $event   Fault injection boundary.
	 * @param Clock|null                 $clock   Clock of the attempt lease, which is renewed once half its time has passed.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, CheckpointOwner $owner, ProtectedStorage $storage, RequestGuard $guard, WorkBudget $budget, CheckpointReader $reader, ?callable $event = null, ?Clock $clock = null ) {
		Format::check( CheckpointOwner::STATUS_DELETING !== $owner->status && hash_equals( $owner->site(), hash( 'sha256', $storage->base() ) ) );
		$this->wpdb    = $wpdb;
		$this->table   = $schema->table( 'snapshots' );
		$this->owner   = $owner;
		$this->storage = $storage;
		$this->guard   = $guard;
		$this->budget  = $budget;
		$this->reader  = $reader;
		$this->index   = new CheckpointIndex( $wpdb, $schema, $owner );
		$this->limits  = array( Format::PACK_TARGET_BYTES, Format::PACK_MAX_ENTRIES, Format::PACK_HASH_BLOCK_BYTES );
		$this->event   = $event ?? static function ( string $name ): void {
		};
		$this->clock   = $clock;
		$this->renewed = null === $clock ? 0.0 : (float) $clock->now();
	}

	/**
	 * Renew the writer's attempt lease once half its time has passed. Renewal
	 * never revives an expired attempt: the guard then stops this request.
	 */
	private function keep_alive(): void {
		if ( null === $this->clock ) {
			return;
		}
		$now = (float) $this->clock->now();
		if ( $now - $this->renewed >= WriterAttempts::TTL / 2 ) {
			$this->guard->renew();
			$this->renewed = $now;
		}
	}

	/**
	 * Smaller writer limits, for tests of rotation.
	 *
	 * @param int $target Target pack bytes.
	 * @param int $limit  Entries per pack.
	 * @param int $block  Write block.
	 */
	public function limit( int $target, int $limit, int $block ): void {
		Format::check( null === $this->writer );
		$this->limits = array( $target, $limit, $block );
	}

	/**
	 * Owner.
	 */
	public function owner(): CheckpointOwner {
		return $this->owner;
	}

	/**
	 * Reader shared with the recovery store.
	 */
	public function reader(): CheckpointReader {
		return $this->reader;
	}

	/**
	 * Run a job step whose recovery copies share one short storage lease (RequestGuard::share_space()).
	 *
	 * @template T
	 * @param callable():T $work Work.
	 * @return T
	 */
	public function share_space( callable $work ) {
		return $this->guard->share_space( $work );
	}

	/**
	 * Held guard.
	 */
	public function guard(): RequestGuard {
		return $this->guard;
	}

	/**
	 * Durable descriptor of the active pack, when one is open.
	 *
	 * @return array<string, mixed>|null
	 */
	public function active(): ?array {
		$pack = $this->guard->cursor()[ PackWriter::CURSOR_KEY ] ?? null;
		return is_array( $pack ) ? $pack : null;
	}

	/**
	 * Capture recovery JSON. A second call with the same bytes returns the first entry.
	 *
	 * @param string $operation_id Item operation ID.
	 * @param string $json         Encoded copy.
	 * @param string $sha          Content identity of the bytes.
	 * @return array<string, mixed> Locator with its pack row ID.
	 * @throws IncompleteWork When the request budget is spent, or another writer keeps the storage.
	 */
	public function json( string $operation_id, string $json, string $sha ): array {
		$this->keep_alive();
		$id = Format::checkpoint_id( $this->owner->uuid, $operation_id, 5, '' );
		try {
			$this->make_room( $id );
			$locator = $this->writer()->append(
				5,
				$id,
				strlen( $json ),
				'json:' . $sha,
				static function ( int $offset, int $length ) use ( $json ): string {
					return (string) substr( $json, $offset, $length );
				},
				static function (): bool {
					return true;
				},
				$this->budget,
				$sha
			);
		} catch ( WriterBusy $e ) {
			// Another writer keeps this storage: unsaved bytes are a tail the next request truncates.
			throw new IncompleteWork( 'recovery copy' );
		}
		if ( null === $locator ) {
			throw new IncompleteWork( 'recovery copy' );
		}
		return $this->published( $locator );
	}

	/**
	 * Keep the reviewed destination bytes of a file, verified against its
	 * file engine content hash, and record a raw SHA256 for pack verification.
	 *
	 * @param FileSite $site         Destination file site.
	 * @param string   $path         Portable path.
	 * @param int      $size         Reviewed size.
	 * @param string   $hash         Reviewed content hash.
	 * @param string   $operation_id Operation ID.
	 * @param int      $chunk_bytes  File engine chunk size.
	 * @return array<string, mixed>
	 * @throws IncompleteWork When the capture continues in the next request, also while another writer keeps the storage.
	 * @throws SourceChanged When the file is not the reviewed version.
	 */
	public function preserve( FileSite $site, string $path, int $size, string $hash, string $operation_id, int $chunk_bytes ): array {
		$this->keep_alive();
		Format::check( hash_equals( $this->owner->site(), hash( 'sha256', $site->storage()->base() ) ) && $size >= 0 && $chunk_bytes > 0 );
		$id       = Format::checkpoint_id( $this->owner->uuid, $operation_id, 6, $path );
		$existing = $this->file_row( $id );
		if ( null !== $existing ) {
			$manifest = CheckpointIndex::decode( (string) $existing['manifest'] );
			Format::check( (int) $existing['owner_id'] === $this->owner->id && ( $manifest['path'] ?? null ) === $path && ( $manifest['size'] ?? null ) === $size );
			if ( ( $manifest['hash'] ?? null ) !== $hash ) {
				throw new SourceChanged( 'A different version of this file was already kept for this operation.' );
			}
			return self::material( $this->owner, $manifest );
		}

		$fs     = $site->fs();
		$source = $site->locations()->absolute( $path, $fs );
		$cursor = $this->guard->cursor();
		$state  = $cursor[ self::CAPTURE_KEY ] ?? null;
		if ( ! is_array( $state ) || ( $state['id'] ?? null ) !== $id ) {
			$this->discard_capture();
			$stat = $fs->stat( $source );
			if ( null === $stat || ! $stat->is_file() || $stat->size() !== $size ) {
				throw new SourceChanged( 'The destination file changed while its recovery copy was made.' );
			}
			$state = array(
				'id'        => $id,
				'path'      => $path,
				'size'      => $size,
				'hash'      => $hash,
				'chunk'     => $chunk_bytes,
				'signature' => $stat->signature(),
				'rights'    => FileRights::record( $source, substr_count( $path, '/' ) - 1 ), // Up to the uploads, plugins or themes folder.
				'phase'     => 'hash',
				'digest'    => ( new BlockDigest( $size ) )->state(),
				'chunks'    => array(),
			);
			$this->save_capture( $state );
		}
		Format::check( $state['path'] === $path && $state['size'] === $size && $state['hash'] === $hash && $state['chunk'] === $chunk_bytes );
		$signature = $state['signature'];
		$unchanged = static function () use ( $fs, $source, $signature ): bool {
			$stat = $fs->stat( $source );
			return null !== $stat && $stat->is_file() && $stat->signature() === $signature;
		};
		if ( ! $unchanged() ) {
			$this->discard_capture();
			throw new SourceChanged( 'The destination file changed while its recovery copy was made.' );
		}

		if ( 'hash' === $state['phase'] ) {
			$state = $this->hash_source( $state, $fs, $source );
		}

		try {
			$this->make_room( $id );
			$locator = $this->writer()->append(
				6,
				$id,
				$size,
				'file:' . $path . "\n" . (string) json_encode( $signature ),
				static function ( int $offset, int $length ) use ( $fs, $source ): string {
					return $fs->read( $source, $offset, $length );
				},
				$unchanged,
				$this->budget,
				(string) $state['sha256']
			);
		} catch ( SourceChanged $e ) {
			$this->discard_capture();
			throw $e;
		} catch ( WriterBusy $e ) {
			// Another writer keeps this storage: the saved capture state resumes in the next request.
			// The source is already hashed, so the progress shown is the same as a budget yield's.
			throw new IncompleteWork( 'recovery copy', array( 'done' => $size, 'total' => $size ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.Arrays.ArrayDeclarationSpacing -- Progress data, never rendered.
		}
		if ( null === $locator ) {
			throw new IncompleteWork( 'recovery copy', array( 'done' => $size, 'total' => $size ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.Arrays.ArrayDeclarationSpacing -- Progress data, never rendered.
		}
		$locator  = $this->published( $locator );
		$manifest = array(
			'format'       => 2,
			'entry'        => $locator,
			'path'         => $path,
			'size'         => $size,
			'hash'         => $hash,
			'sha256'       => $locator['sha256'],
			'operation_id' => $operation_id,
		);
		if ( '' !== ( $state['rights'] ?? '' ) ) {
			$manifest['rights'] = (string) $state['rights'];
		}
		$this->insert_file( $id, $locator, $manifest );
		$this->discard_capture();
		return self::material( $this->owner, $manifest );
	}

	/**
	 * Exact range of a kept file, for undo, package undo and Bring back.
	 *
	 * The bound owner reads its own active pack through its durable cursor.
	 * Any other owner must be sealed undo material of a deployment.
	 *
	 * @param array<string, mixed> $material Locator.
	 * @param int                  $offset   Offset.
	 * @param int                  $length   Bytes.
	 * @throws CorruptRecoveryCopy When unavailable or damaged.
	 */
	public function read( array $material, int $offset, int $length ): string {
		try {
			list( $owner, $entry ) = $this->file_entry( $material );
			return $this->reader->range( $owner, $entry, $offset, $length, $owner->id === $this->owner->id ? $this->active() : null );
		} catch ( CorruptRecoveryCopy $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			throw new CorruptRecoveryCopy( 'The kept file is missing, damaged or no longer available.' );
		}
	}

	/**
	 * Versioned locators only.
	 *
	 * @param mixed $material Material.
	 */
	public function recognizes( $material ): bool {
		return is_array( $material ) && 2 === ( $material['format'] ?? null );
	}

	/**
	 * Seal the active pack and record the finalization receipt on the owner.
	 * False means more work is needed in another request.
	 */
	public function seal(): bool {
		$this->keep_alive();
		try {
			$active = $this->active();
			if ( null !== $active && isset( $active['entry'] ) ) {
				// An unfinished capture never published a locator. Drop its tail.
				$this->writer()->abandon( (string) $active['entry']['source'] );
				$active = $this->active();
			}
			$this->discard_capture();
			if ( null !== $active && 'sealed' !== ( $active['phase'] ?? null ) ) {
				if ( 0 === (int) ( $active['count'] ?? 0 ) ) {
					// An empty pack is never kept: remove its file and descriptor.
					$this->drop_empty( $active );
				} elseif ( null === $this->writer()->seal( $this->budget ) ) {
					return false;
				}
			}
		} catch ( WriterBusy $e ) {
			// Another writer keeps this storage: sealing continues in a later request.
			return false;
		}
		$this->guard->check();
		$wpdb = $this->wpdb;
		Format::check( false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE snapshot_type = %s AND id = %d AND status = %s', $this->table, CheckpointOwner::STATUS_SEALED, 'checkpoint', $this->owner->id, CheckpointOwner::STATUS_OPEN ) ) );
		$status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE snapshot_type = %s AND id = %d', $this->table, 'checkpoint', $this->owner->id ) );
		Format::check( '' === $wpdb->last_error && CheckpointOwner::STATUS_SEALED === $status );
		$this->owner->status = CheckpointOwner::STATUS_SEALED;
		( $this->event )( 'sealed' );
		return true;
	}

	/**
	 * Authenticated owner and file entry of a locator.
	 *
	 * @param array<string, mixed> $material Locator.
	 * @return array{0: CheckpointOwner, 1: array<string, mixed>}
	 * @throws CorruptRecoveryCopy When the locator is not readable by this binding.
	 */
	private function file_entry( array $material ): array {
		if ( ! $this->recognizes( $material ) || ! is_string( $material['owner'] ?? null ) || ! is_string( $material['entry'] ?? null ) ) {
			throw new CorruptRecoveryCopy( 'The kept file uses an older storage format and is unavailable.' );
		}
		$wpdb  = $this->wpdb;
		$owner = $material['owner'] === $this->owner->uuid ? $this->owner : null;
		if ( null === $owner ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE snapshot_type = %s AND snapshot_uuid = %s', $this->table, 'checkpoint', $material['owner'] ), ARRAY_A );
			Format::check( '' === $wpdb->last_error );
			if ( ! is_array( $row ) ) {
				throw new CorruptRecoveryCopy( 'The checkpoint that kept this file no longer exists.' );
			}
			$owner = CheckpointOwner::from_row( $row );
			if ( ! $owner->public_undo() || ! $owner->same_destination( $this->owner ) ) {
				throw new CorruptRecoveryCopy( 'The checkpoint that kept this file is not available here.' );
			}
		}
		Format::hex( $material['entry'] );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT owner_id, pack_id, content_id, manifest FROM %i WHERE snapshot_type = %s AND snapshot_uuid = %s', $this->table, self::FILE_TYPE, self::file_uuid( $owner->uuid, $material['entry'] ) ), ARRAY_A );
		Format::check( '' === $wpdb->last_error );
		if ( ! is_array( $row ) ) {
			throw new CorruptRecoveryCopy( 'The kept file is missing.' );
		}
		$manifest = CheckpointIndex::decode( (string) $row['manifest'] );
		$entry    = is_array( $manifest['entry'] ?? null ) ? $manifest['entry'] : array();
		Format::check( (int) $row['owner_id'] === $owner->id && $row['content_id'] === $material['entry'] && ( $entry['id'] ?? null ) === $material['entry'] && (int) ( $entry['kind'] ?? 0 ) === 6 );
		foreach ( array( 'path', 'size', 'hash', 'sha256' ) as $field ) {
			Format::check( ( $manifest[ $field ] ?? null ) === ( $material[ $field ] ?? null ) );
		}
		$entry['pack_id'] = (int) $row['pack_id'];
		return array( $owner, $entry );
	}

	/**
	 * Hash the destination once, in whole units, computing both the file engine
	 * content hash and the pack content identity. Progress resumes at a unit boundary.
	 *
	 * @param array<string, mixed>          $state  Capture state.
	 * @param \StageBridge\Files\Filesystem $fs     Destination filesystem.
	 * @param string                        $source Absolute source.
	 * @return array<string, mixed>
	 * @throws IncompleteWork When the budget is spent.
	 * @throws SourceChanged When the bytes are not the reviewed version.
	 */
	private function hash_source( array $state, $fs, string $source ): array {
		$size   = (int) $state['size'];
		$chunk  = (int) $state['chunk'];
		$block  = Format::PACK_CONTENT_BLOCK_BYTES;
		$digest = new BlockDigest( $size, $state['digest'] );
		Format::check( $size <= $block || 0 === $chunk % $block || 0 === $block % $chunk );
		$worked = false;
		while ( ! $digest->done() ) {
			if ( $worked && $this->budget->exhausted() ) {
				$this->save_capture( $state );
				throw new IncompleteWork( 'recovery copy', array( 'done' => $digest->offset(), 'total' => $size ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.Arrays.ArrayDeclarationSpacing -- Progress data, never rendered.
			}
			$offset = $digest->offset();
			$unit   = $size <= $block ? $size : min( max( $chunk, $block ), $size - $offset );
			$bytes  = $fs->read( $source, $offset, $unit );
			Format::check( strlen( $bytes ) === $unit );
			for ( $at = 0; $at < $unit; ) {
				$take = $digest->take();
				$digest->update( (string) substr( $bytes, $at, $take ) );
				$at += $take;
			}
			$piece = $size <= $block ? $chunk : min( $chunk, $unit );
			for ( $at = 0; $at < $unit; $at += $piece ) {
				$state['chunks'][] = ContentHash::chunk( (string) substr( $bytes, $at, $piece ) );
			}
			unset( $bytes );
			$state['digest'] = $digest->state();
			$this->budget->charge( $unit );
			$worked = true;
		}
		if ( 0 === $size ) {
			$state['chunks'] = array( ContentHash::chunk( '' ) );
		}
		if ( ! hash_equals( (string) $state['hash'], ContentHash::of_chunks( $state['chunks'] ) ) ) {
			$this->discard_capture();
			throw new SourceChanged( 'The destination file changed while its recovery copy was made.' );
		}
		$state['sha256'] = $digest->digest();
		$state['phase']  = 'write';
		$state['chunks'] = array();
		$this->save_capture( $state );
		return $state;
	}

	/**
	 * Add the pack row ID to a verified locator.
	 *
	 * @param array<string, mixed> $locator Locator.
	 * @return array<string, mixed>
	 */
	private function published( array $locator ): array {
		$locator['pack_id'] = $this->index->pack_id( (string) $locator['pack'] );
		return $locator;
	}

	/**
	 * Insert or compare a file receipt.
	 *
	 * @param string               $id       Entry ID.
	 * @param array<string, mixed> $locator  Locator with pack row ID.
	 * @param array<string, mixed> $manifest Metadata.
	 */
	private function insert_file( string $id, array $locator, array $manifest ): void {
		$this->guard->check();
		$wpdb = $this->wpdb;
		$json = CheckpointIndex::encode( $manifest );
		Format::check( false !== $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (snapshot_uuid, snapshot_type, pair_id, job_id, owner_id, pack_id, content_id, status, manifest, size_bytes, created_at) VALUES (%s, %s, %d, %d, %d, %d, %s, %s, %s, %d, %s)', $this->table, self::file_uuid( $this->owner->uuid, $id ), self::FILE_TYPE, $this->owner->pair_id, $this->owner->job_id, $this->owner->id, (int) $locator['pack_id'], $id, 'stored', $json, (int) $manifest['size'], UtcDatetime::format( time() ) ) ) );
		$row = $this->file_row( $id );
		Format::check( null !== $row && (int) $row['owner_id'] === $this->owner->id && (int) $row['pack_id'] === (int) $locator['pack_id'] && $row['content_id'] === $id && $row['manifest'] === $json );
	}

	/**
	 * File receipt of an entry of this owner.
	 *
	 * @param string $id Entry ID.
	 * @return array<string, mixed>|null
	 */
	private function file_row( string $id ): ?array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT owner_id, pack_id, content_id, manifest FROM %i WHERE snapshot_type = %s AND snapshot_uuid = %s', $this->table, self::FILE_TYPE, self::file_uuid( $this->owner->uuid, $id ) ), ARRAY_A );
		Format::check( '' === $wpdb->last_error );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Remove an empty active pack, which is never kept.
	 *
	 * @param array<string, mixed> $active Descriptor.
	 */
	private function drop_empty( array $active ): void {
		$io = new PackIO( $this->storage );
		$io->unlink( $active, false, $this->guard );
		$cursor = $this->guard->cursor();
		unset( $cursor[ PackWriter::CURSOR_KEY ] );
		$this->guard->save( $cursor );
		$this->guard->check();
		$wpdb = $this->wpdb;
		Format::check( false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE snapshot_type = %s AND snapshot_uuid = %s AND owner_id = %d', $this->table, CheckpointIndex::PACK_TYPE, (string) $active['uuid'], $this->owner->id ) ) );
	}

	/**
	 * Save capture progress beside the writer's cursor.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private function save_capture( array $state ): void {
		$cursor                      = $this->guard->cursor();
		$cursor[ self::CAPTURE_KEY ] = $state;
		$this->guard->save( $cursor );
	}

	/**
	 * Forget unfinished capture progress. It never published anything.
	 */
	private function discard_capture(): void {
		$cursor = $this->guard->cursor();
		if ( isset( $cursor[ self::CAPTURE_KEY ] ) ) {
			unset( $cursor[ self::CAPTURE_KEY ] );
			$this->guard->save( $cursor );
		}
	}

	/**
	 * Drop another operation's unfinished entry before appending. It never had a locator.
	 *
	 * @param string $id Entry about to be appended or resumed.
	 */
	private function make_room( string $id ): void {
		$active = $this->active();
		if ( null !== $active && isset( $active['entry'] ) && ( $active['entry']['id'] ?? null ) !== $id ) {
			$this->writer()->abandon( (string) $active['entry']['source'] );
		}
	}

	/**
	 * Writer, when capture first needs bytes.
	 */
	private function writer(): PackWriter {
		// A sealed or deleting owner never accepts another capture.
		Format::check( CheckpointOwner::STATUS_OPEN === $this->owner->status );
		if ( null === $this->writer ) {
			$this->writer = new PackWriter( new PackIO( $this->storage ), $this->guard, $this->index, 2, $this->owner->site(), $this->owner->uuid, $this->limits[0], $this->limits[1], $this->limits[2], $this->event );
		}
		return $this->writer;
	}

	/**
	 * Locator a recovery payload carries: owner, entry, size, digests and path, never an absolute path.
	 *
	 * @param CheckpointOwner      $owner    Owner.
	 * @param array<string, mixed> $manifest File receipt.
	 * @return array<string, mixed>
	 */
	private static function material( CheckpointOwner $owner, array $manifest ): array {
		$material = array(
			'format' => 2,
			'owner'  => $owner->uuid,
			'entry'  => (string) $manifest['entry']['id'],
			'path'   => (string) $manifest['path'],
			'size'   => (int) $manifest['size'],
			'hash'   => (string) $manifest['hash'],
			'sha256' => (string) $manifest['sha256'],
		);
		if ( isset( $manifest['rights'] ) ) {
			// A copy of an earlier version has none.
			$material['rights'] = (string) $manifest['rights'];
		}
		return $material;
	}

	/**
	 * File receipt UUID in its own derivation domain.
	 *
	 * @param string $owner Owner UUID.
	 * @param string $id    Entry ID.
	 */
	public static function file_uuid( string $owner, string $id ): string {
		return Uuid::derive( $owner, 'checkpoint-file-v2:' . $id );
	}
}
