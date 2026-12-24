<?php
/**
 * Resumable preparation of complete plugin and theme packages.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Compare\ConflictType;
use StageBridge\Kernel\Jobs\FailureDetails;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\RecoveryStore;
use StageBridge\Kernel\Executor;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\IncompleteWork;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Recovery\CheckpointEntry;
use StageBridge\Kernel\Recovery\KeptInUse;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Kernel\SyncContext;
use StageBridge\Storage\ProtectedStorage;
use StageBridge\WordPress\Adapters\PluginSettingAdapter;
use StageBridge\WordPress\Adapters\PluginStateAdapter;
use StageBridge\WordPress\Adapters\ThemeStateAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * Before the ordinary executor runs, build and verify every changed package.
 * Only selected file writes/deletions enter this transaction. Destination
 * only files are copied unchanged; deletions are omissions from the build.
 *
 * @phpstan-import-type Rename from PackageJournal
 * @phpstan-type Entry array{payload:array<string,mixed>,local:bool}
 * @phpstan-type State array{phase:string,late_files?:bool,written_over?:list<string>,built_until?:int,map?:string,job_id?:int,journal?:string,expires_at?:int,chunk_bytes?:int,hash_path?:string,renames:list<Rename>,files:array<string,Entry>,built:array<string,mixed>,verified:array<string,mixed>,hashes:list<string>,offset:int,before:array<string,array<string,mixed>>,captured:array<string,mixed>,error:string,pending:list<string>,deleted:list<string>,directories:list<string>,made:array<string,mixed>}
 */
final class PackageChanges {

	/**
	 * Job metric set once planning found no plugin or theme change. Items never gain package changes after
	 * approval, so the answer holds for every later step and retry.
	 */
	private const NO_PACKAGES = 'packages_none';

	/**
	 * Builds the REST response before switching.
	 *
	 * @var (callable():array<string,mixed>)|null
	 */
	private static $response_factory = null;

	/**
	 * REST response prepared before the first rename.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $response = null;

	/**
	 * REST prepares its complete response before the switch, including all queries.
	 *
	 * @param callable|null $factory Builds the response before renames, or clears the request.
	 * @phpstan-param (callable():array<string,mixed>)|null $factory
	 */
	public static function response_factory( ?callable $factory ): void {
		self::$response_factory = $factory;
		self::$response         = null;
	}

	/**
	 * Prepared response, or null when no switch ran.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function response(): ?array {
		return self::$response;
	}


	/**
	 * Destination file configuration.
	 *
	 * @var FileSite
	 */
	private $site;
	/**
	 * Destination file adapter.
	 *
	 * @var FileAdapter
	 */
	private $adapter;
	/**
	 * Bounded byte copier.
	 *
	 * @var ChunkCopier
	 */
	private $copier;
	/**
	 * Work remaining in this request.
	 *
	 * @var WorkBudget
	 */
	private $budget;
	/**
	 * Transfer chunk policy.
	 *
	 * @var TransferPolicy
	 */
	private $policy;
	/**
	 * Protected preparation state path.
	 *
	 * @var string
	 */
	private $file = '';

	/**
	 * Protected switch journal path.
	 *
	 * @var string
	 */
	private $journal = '';

	/** Final validation under the journal lock.
	 *
	 * @var (callable():void)|null
	 */
	private $recheck = null;

	/**
	 * What the final recheck found of each checked file, by portable path, for moved_aside().
	 *
	 * @var array<string, array{int, int, int, int}>
	 */
	private $rechecked = array();

	/**
	 * Constructor.
	 *
	 * @param FileSite       $site Site.
	 * @param FileAdapter    $adapter Destination adapter.
	 * @param ChunkCopier    $copier Copier.
	 * @param WorkBudget     $budget Request budget.
	 * @param TransferPolicy $policy Chunk policy.
	 */
	public function __construct( FileSite $site, FileAdapter $adapter, ChunkCopier $copier, WorkBudget $budget, TransferPolicy $policy ) {
		$this->site    = $site;
		$this->adapter = $adapter;
		$this->copier  = $copier;
		$this->budget  = $budget;
		$this->policy  = $policy;
	}

	/**
	 * Prepare one request. Returns ready, waiting, or done.
	 *
	 * @param Job           $job Job.
	 * @param JobStore      $jobs Items.
	 * @param RecoveryStore $recovery Recovery payloads.
	 * @param SyncContext   $context Source and destination.
	 * @throws \RuntimeException When storage or cleanup fails.
	 * @throws SourceChanged When verification fails.
	 */
	public function prepare( Job $job, JobStore $jobs, RecoveryStore $recovery, SyncContext $context ): string {
		if ( ! empty( $job->metrics[ self::NO_PACKAGES ] ) ) {
			return 'done';
		}
		$this->file    = $this->site->storage()->path( ProtectedStorage::AREA_JOBS, $this->site->storage()->name( ProtectedStorage::AREA_JOBS, 'packages:' . $job->operation_id, 'json' ) );
		$this->journal = $this->site->storage()->path( ProtectedStorage::AREA_JOBS, $this->site->storage()->name( ProtectedStorage::AREA_JOBS, 'switch:' . $job->operation_id, 'json' ) );
		$receipt       = $this->site->storage()->read_json( $this->journal );
		if ( ( null === $receipt && null !== $this->site->fs()->stat( $this->journal ) ) || ( null !== $receipt && ! PackageJournal::valid_state( $receipt ) ) ) {
			throw new \RuntimeException( 'The package switch journal is unreadable and needs attention.' );
		}

		/**
		 * State read from protected storage.
		 *
		 * @var State|null $state
		 */
		$state = $this->site->storage()->read_json( $this->file );
		if ( null !== $state && isset( $state['map'] ) ) {
			/**
			 * Expanded immutable inventory.
			 *
			 * @var State $state
			 */
			$state = PackageCleanup::expand( $this->site, $state );
		}
		if ( null !== $state ) {
			// Done paths are kept as keys, so a check costs nothing however many files a package has.
			foreach ( array( 'built', 'verified', 'captured', 'made' ) as $set ) {
				$state[ $set ] = self::as_set( (array) $state[ $set ] );
			}
		}
		try {
			if ( null === $state ) {
				try {
					$state = $this->plan( $job, $jobs, $recovery, $context );
				} catch ( IncompleteWork $pause ) {
					// Planning hashes resume independently before an inventory exists.
					return 'waiting';
				}
				$state['job_id'] = $job->id;
				if ( array() === $state['renames'] ) {
					// Remembered on the job: later steps skip the plan and its two reads of every item.
					$job->metrics[ self::NO_PACKAGES ] = true;
					$jobs->save( $job );
					return 'done';
				}
				$this->save( $state );
			}

			if ( 'inventory' === $state['phase'] ) {
				$this->inventory( $state );
				$this->preflight( $state );
				$state['phase'] = 'capturing';
				$this->save( $state );
			}
			if ( 'capturing' === $state['phase'] ) {
				$this->capture( $state, $job, $jobs, $recovery );
				$state['phase'] = 'building';
				$this->save( $state );
			}

			/**
			 * State read from protected storage.
			 *
			 * @var array{phase:string,renames:list<Rename>}|null $receipt
			 */
			$receipt = $this->site->storage()->read_json( $this->journal );
			if ( null !== $receipt ) {
				if ( in_array( $receipt['phase'], array( 'switching', 'rollback' ), true ) ) {
					$this->site->announce_switch( $this->journal );
					( new PackageJournal( $this->site, $this->journal ) )->recover( $receipt );
					return 'waiting';
				}
				self::name_set_aside( $receipt, $job );
				if ( 'rolled_back' === $receipt['phase'] ) {
					throw new \RuntimeException( 'The package switch failed and was rolled back.' );
				}
				if ( 'switched' === $receipt['phase'] && 'done' !== $state['phase'] ) {
					$state['phase'] = 'switched';
				}
			}
			if ( 'aborted' === $state['phase'] ) {
				throw new \RuntimeException( $state['error'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Protected diagnostic, never shown to people.
			}
			if ( 'rolled_back' === $state['phase'] ) {
				throw new \RuntimeException( 'The package switch failed and was rolled back.' );
			}
			if ( 'done' === $state['phase'] ) {
				return 'done';
			}
			if ( 'switched' === $state['phase'] ) {
				// Remembered for the job before the old folders are cleaned up, which may fail and leave the job to go on:
				// an undo counts the files of these folders as put back, and the executor takes a create in them as
				// written by the switch, not as found already there (Executor::file_at_create()).
				$job->metrics['switched_packages'] = array_column( $state['renames'], 'target' );
				$jobs->save( $job );
				foreach ( $state['renames'] as $rename ) {
					$this->remove_old_tree( $rename['old'], $rename['target'], $state );
					$storage = $this->site->storage();
					$storage->delete( $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'sibling:' . $rename['build'], 'json' ) ) );
					if ( ! empty( $state['late_files'] ) ) {
						$job->metrics['package_late_files'] = 'Late package files were preserved in protected storage.';
					}
					$jobs->save( $job );
				}
				$this->name_written_over( $state, $job );
				$jobs->save( $job );
				$state['phase'] = 'done';
				$this->save( $state );
				return 'done';
			}
			if ( 'verified' === $state['phase'] ) {
				$this->recheck = function () use ( $state, $job, $jobs, $recovery, $context ): void {
					try {
						$this->recheck( $state, $job, $jobs, $recovery, $context );
					} catch ( SourceChanged $error ) {
						$state['phase'] = 'aborted';
						$state['error'] = FailureDetails::clean( $error->getMessage() );
						$this->save( $state );
						throw $error;
					}
				};
				return 'ready';
			}
			foreach ( $state['renames'] as $rename ) {
				if ( $rename['install'] && null === $this->site->fs()->stat( $this->absolute( $rename['build'] ) ) ) {
					$storage = $this->site->storage();
					$marker  = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'sibling:' . $rename['build'], 'json' ) );
					$storage->write_json( $marker, array( 'created_at' => (int) $this->site->fs_clock()->now() ) );
				}
			}
			foreach ( $state['directories'] as $path ) {
				if ( isset( $state['made'][ $path ] ) ) {
					continue;
				}
				foreach ( $state['renames'] as $rename ) {
					if ( Packages::of( $path ) !== $rename['target'] || ! $rename['install'] ) {
						continue;
					}
					$this->pause();
					$this->site->fs()->mkdir_p( $this->build_path( $path, $state ) );
					$folder = FileRights::with_group( $this->absolute( $path ) );
					if ( null !== $folder ) {
						// The new folder is as open as the one it replaces, and PHP can always work in it.
						FileRights::place( $this->build_path( $path, $state ), '', $folder[0] | 0700, $folder[1] );
					}
					$state['made'][ $path ] = true;
					$this->budget->charge( 1 );
				}
			}
			foreach ( $state['files'] as $path => $entry ) {
				if ( isset( $state['built'][ $path ] ) ) {
					continue;
				}
				$this->pause();
				$target = $this->build_path( $path, $state );
				$fs     = $this->site->fs();
				$fs->mkdir_p( dirname( $target ) );
				$payload = $entry['payload'];
				$size    = (int) $payload['size'];
				$source  = $entry['local'] ? $this->absolute( $path ) : '';
				$adapter = $this->adapter;
				if ( $entry['local'] && '' === $payload['hash'] ) {
					while ( $state['offset'] < $size ) {
						$this->pause();
						$bytes = $fs->read( $source, $state['offset'], min( $this->policy->chunk_bytes(), $size - $state['offset'] ) );
						$fs->write_at( $target, $state['offset'], $bytes );
						$state['offset'] += strlen( $bytes );
						$this->budget->charge( max( 1, strlen( $bytes ) ) );
					}
					$fs->truncate( $target, $size );
					$state['offset'] = 0;
				} elseif ( $size <= $this->policy->chunk_bytes() ) {
					// One chunk or less: copied whole with no state file, a retry simply starts the file again.
					$hash = $this->copier->copy_single_chunk(
						static function ( int $offset, int $length ) use ( $entry, $source, $fs, $adapter, $payload ): string {
							return $entry['local'] ? $fs->read( $source, $offset, $length ) : $adapter->package_bytes( $payload, $offset, $length );
						},
						$size,
						$target
					);
					if ( $hash !== $payload['hash'] ) {
						throw new SourceChanged( 'A package file changed during preparation.' );
					}
				} else {
					$hash = $this->copier->copy_bounded(
						static function ( int $offset, int $length ) use ( $entry, $source, $fs, $adapter, $payload ): string {
							return $entry['local'] ? $fs->read( $source, $offset, $length ) : $adapter->package_bytes( $payload, $offset, $length );
						},
						$size,
						$target,
						'package:' . $job->operation_id . ':' . $path
					);
					if ( $hash !== $payload['hash'] ) {
						throw new SourceChanged( 'A package file changed during preparation.' );
					}
				}
				FileRights::settle_copy( $target, $this->absolute( $path ), $entry['local'] ? null : $adapter->original_rights( $payload ) );
				$state['built'][ $path ] = true;
				$this->budget->charge( 1 );
			}
			// An independent, resumable read of every completed file before any rename.
			foreach ( $state['files'] as $path => $entry ) {
				if ( isset( $state['verified'][ $path ] ) ) {
					continue;
				}
				$target = $this->build_path( $path, $state );
				$size   = (int) $entry['payload']['size'];
				$stat   = $this->site->fs()->stat( $target );
				if ( null === $stat || ! $stat->is_file() || $stat->size() !== $size ) {
					throw new SourceChanged( 'A completed package file is missing or has changed size.' );
				}
				$state['built_until'] = max( $state['built_until'] ?? 0, $stat->changed_at() );
				if ( $entry['local'] && '' === $entry['payload']['hash'] ) {
					$state['verified'][ $path ] = true;
					continue;
				}
				while ( array() === $state['hashes'] || $state['offset'] < $size ) {
					$this->pause();
					$length            = min( $this->policy->chunk_bytes(), $size - $state['offset'] );
					$bytes             = $this->site->fs()->read( $target, $state['offset'], $length );
					$state['hashes'][] = ContentHash::chunk( $bytes );
					$state['offset']  += $length;
					$this->budget->charge( max( 1, $length ) );
				}
				if ( ContentHash::of_chunks( $state['hashes'] ) !== $entry['payload']['hash'] ) {
					throw new SourceChanged( 'A completed package file failed verification.' );
				}
				$state['hashes']            = array();
				$state['offset']            = 0;
				$state['verified'][ $path ] = true;
			}
			$state['phase'] = 'verified';
			$this->save( $state );
			// Never switch in a request that also built or verified bytes.
			return 'waiting';
		} catch ( IncompleteWork $e ) {
			$this->save( $state );
			return 'waiting';
		} catch ( \Exception $e ) {
			if ( null !== $state && 'switched' === $state['phase'] ) {
				$this->name_written_over( $state, $job );
				$job->metrics['package_cleanup_retry_admin'] = FailureDetails::clean( $e->getMessage() );
				$jobs->save( $job );
				return 'done';
			}
			$resumed = false;
			try {
				( new PackageJournal( $this->site, $this->journal ) )->locked(
					function () use ( &$state, &$resumed, $e ): void {
						$pending = $this->site->storage()->read_json( $this->journal );
						if ( null !== $pending && in_array( $pending['phase'] ?? '', array( 'switching', 'rollback' ), true ) ) {
							throw $e;
						}
						if ( null !== $pending && 'switched' === ( $pending['phase'] ?? '' ) && null !== $state && 'switched' !== $state['phase'] ) {
							$resumed        = true;
							$state['phase'] = 'switched';
							$this->save( $state );
							return;
						}
						if ( null !== $state && 'switched' !== $state['phase'] ) {
							$state['phase'] = 'aborted';
							$state['error'] = FailureDetails::clean( $e->getMessage() );
							$this->save( $state );
							foreach ( $state['renames'] as $rename ) {
								$this->remove_tree( $rename['build'] );
							}
						}
					}
				);
			} catch ( IncompleteWork $pause ) {
				return 'waiting';
			}
			if ( $resumed ) {
				return 'waiting';
			}
			$job->error = 'package_preparation_failed';
			FailureDetails::record( $job, $e, ( function_exists( '__' ) ? __( 'The plugin or theme changes could not be prepared. Please try again.', 'stagebridge' ) : 'The plugin or theme changes could not be prepared. Please try again.' ), $e instanceof \StageBridge\Recovery\DatabaseFailure ? $e->detail() : '' );
			foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, ItemStatus::RUNNABLE ) as $item ) {
				if ( ! in_array( $item->type, array( FileAdapter::TYPE, 'plugin_state', 'theme_state' ), true ) ) {
					continue;
				}
				if ( FileAdapter::TYPE === $item->type ) {
					$key  = $item->plan_string( 'destination_key' ) ?? $item->plan_string( 'source_key' );
					$path = null === $key ? null : $this->adapter->path_of( $key );
					if ( null === $path || ! in_array( Packages::kind( Packages::of( $path ) ), array( Packages::PLUGIN, Packages::THEME ), true ) || ( null !== $state && ! in_array( Packages::of( $path ), array_column( $state['renames'], 'target' ), true ) ) ) {
						continue;
					}
				}
				// Hold activation too: no package is activated after a failed build/switch.
				$item->status                  = ItemStatus::FAILED;
				$item->error                   = 'package_preparation_failed';
				$item->result['error_message'] = FailureDetails::for_person( $job );
				$item->result['user_facing']   = true;
				$jobs->save_item( $item );
			}
			return 'done';
		}
	}

	/**
	 * Name the files a switch set aside in the result of the job, once (PackageJournal::take_in()).
	 *
	 * @param array<string,mixed> $receipt Ended switch journal.
	 * @param Job                 $job     Job.
	 */
	private static function name_set_aside( array $receipt, Job $job ): void {
		$files = PackageJournal::files_set_aside( $receipt );
		if ( array() === $files ) {
			return;
		}
		$text = function_exists( '__' )
			/* translators: %s: list of files, such as "plugins/shop/data.json, plugins/shop/log.txt". */
			? __( 'While StageBridge replaced plugin or theme folders, something wrote these files again at the same moment: %s. StageBridge put the files that belong there back, and what was written in that moment is not on the site. If someone was editing one of them, please make that change again.', 'stagebridge' )
			: 'While StageBridge replaced plugin or theme folders, something wrote these files again at the same moment: %s. StageBridge put the files that belong there back, and what was written in that moment is not on the site. If someone was editing one of them, please make that change again.';
		self::warn( $job, sprintf( $text, implode( ', ', $files ) ) );
	}

	/**
	 * Name the files of the site that something wrote over right after the switch (written_over()).
	 *
	 * @param array<string,mixed> $state Transaction.
	 * @param Job                 $job   Job.
	 */
	private function name_written_over( array $state, Job $job ): void {
		$files = array_map( 'strval', (array) ( $state['written_over'] ?? array() ) );
		if ( array() === $files ) {
			return;
		}
		$text = function_exists( '__' )
			/* translators: %s: list of files, such as "plugins/shop/data.json, plugins/shop/log.txt". */
			? __( 'Something changed these files right after StageBridge replaced their plugin or theme folder: %s. Please check that nothing is missing in them. StageBridge keeps the copies from before for a while in its private folder on the server.', 'stagebridge' )
			: 'Something changed these files right after StageBridge replaced their plugin or theme folder: %s. Please check that nothing is missing in them. StageBridge keeps the copies from before for a while in its private folder on the server.';
		self::warn( $job, sprintf( $text, implode( ', ', array_map( array( PackageJournal::class, 'readable' ), $files ) ) ) );
	}

	/**
	 * Add a text to the result of the job, once.
	 *
	 * @param Job    $job  Job.
	 * @param string $text Text.
	 */
	private static function warn( Job $job, string $text ): void {
		$job->metrics['warnings'] = array_values( array_unique( array_merge( array_map( 'strval', (array) ( $job->metrics['warnings'] ?? array() ) ), array( $text ) ) ) );
	}

	/**
	 * Done paths as a keyed set. A list saved by an earlier version is accepted so a resume across an upgrade works.
	 *
	 * @param array<int|string,mixed> $paths Keyed set or old list.
	 * @return array<string,mixed>
	 */
	private static function as_set( array $paths ): array {
		if ( array() === $paths || array_keys( $paths ) !== range( 0, count( $paths ) - 1 ) ) {
			return $paths;
		}
		return array_fill_keys( array_map( 'strval', $paths ), true );
	}

	/**
	 * Last operation in a step request. Its caller must return immediately.
	 *
	 * @throws \RuntimeException When a switch cannot complete or roll back.
	 */
	public function switch_packages(): void {
		/**
		 * State read from protected storage.
		 *
		 * @var State $state
		 */
		$state = $this->site->storage()->read_json( $this->file );
		/** Expanded immutable inventory.
		 *
		 * @var State $state
		 */
		$state = PackageCleanup::expand( $this->site, $state );
		if ( null !== self::$response_factory ) {
			self::$response = ( self::$response_factory )();
		}
		try {
			$moved = null === $this->recheck ? null : function () use ( $state ): void {
				$this->moved_aside( $state );
			};
			( new PackageJournal( $this->site, $this->journal ) )->start( $state['renames'], $this->recheck, $moved );
		} catch ( IncompleteWork $e ) {
			// Final destination carries are resumable before the first rename.
			return;
		} catch ( \RuntimeException $e ) {
			$receipt = $this->site->storage()->read_json( $this->journal );
			if ( null === $receipt && $e instanceof SourceChanged ) {
				return;
			}
			if ( null === $receipt ) {
				throw $e;
			}
			if ( 'rolled_back' !== ( $receipt['phase'] ?? '' ) ) {
				throw $e;
			}
			// Return immediately. The next step records the failed job from this receipt.
		}
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- Adapter hashing can also pause planning with IncompleteWork.
	/**
	 * Snapshot desired files and capture replaced bytes before building.
	 *
	 * @param Job           $job Job.
	 * @param JobStore      $jobs Items.
	 * @param RecoveryStore $recovery Recovery payloads.
	 * @param SyncContext   $context Sites.
	 * @return State
	 * @throws UnsafePath When a package path is unsafe.
	 * @throws SourceChanged When reviewed bytes changed.
	 * @throws IncompleteWork When a planned file hash needs another request.
	 */
	private function plan( Job $job, JobStore $jobs, RecoveryStore $recovery, SyncContext $context ): array {
		// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
		$state   = array(
			'phase'       => 'inventory',
			'renames'     => array(),
			'files'       => array(),
			'built'       => array(),
			'verified'    => array(),
			'hashes'      => array(),
			'offset'      => 0,
			'before'      => array(),
			'captured'    => array(),
			'error'       => '',
			'pending'     => array(),
			'deleted'     => array(),
			'directories' => array(),
			'made'        => array(),
		);
		$changes = array();
		$changed = array();
		$undo    = Rollback::JOB_TYPE === $job->job_type;
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, ItemStatus::RUNNABLE ) as $item ) {
			if ( FileAdapter::TYPE !== $item->type || ! in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::DELETE ), true ) ) {
				continue;
			}
			$key  = $item->plan_string( 'destination_key' ) ?? $item->plan_string( 'source_key' );
			$path = null === $key ? null : $this->adapter->path_of( $key );
			if ( null === $path ) {
				continue;
			}
			$package = Packages::of( $path );
			if ( ! in_array( Packages::kind( $package ), array( Packages::PLUGIN, Packages::THEME ), true ) ) {
				continue;
			}
			if ( null !== $this->site->exclusions()->reason( $path, false ) ) {
				throw new UnsafePath( 'An excluded package cannot be switched.' );
			}
			$current  = $this->adapter->fingerprint( FileAdapter::key_for( $path ) );
			$expected = $item->plan_string( $undo ? 'current_fingerprint' : 'destination_fingerprint' );
			if ( $current !== $expected && $undo ) {
				throw new SourceChanged( 'The destination package changed after review.' );
			}
			if ( isset( $item->result[ CheckpointEntry::ALREADY_SAME ] ) ) {
				// Marked by a planning pass that paused: decided again from what the destination holds now.
				unset( $item->result[ CheckpointEntry::ALREADY_SAME ] );
				$jobs->save_item( $item );
			}
			if ( $current !== $expected ) {
				// Changed on the destination since the check, by an outside updater for example.
				if ( $current === $item->plan_string( 'source_fingerprint' ) ) {
					// Already the reviewed source version: left out of the build, and the
					// executor commits it as already the same, writing nothing. Marked so
					// Undo never touches it: StageBridge did not put it there (CheckpointEntry::of()).
					$item->result[ CheckpointEntry::ALREADY_SAME ] = true;
					$jobs->save_item( $item );
					continue;
				}
				// Something else: never written over. The item and the rest of its package wait for a person.
				$changed[ $package ][] = array( $item, $expected, $current );
				continue;
			}
			$payload = null;
			$target  = $item->plan_string( $undo ? 'checkpoint_fingerprint' : 'source_fingerprint' );
			if ( null !== $target ) {
				if ( $undo ) {
					$copy    = $recovery->load( (string) $item->plan_string( 'checkpoint_ref' ) );
					$payload = $copy['payload'];
					$plain   = $payload;
					unset( $plain[ Executor::RECOVERY_MATERIAL ] );
					if ( $copy['uuid'] !== $item->uuid || Fingerprint::of( $plain ) !== $target ) {
						throw new SourceChanged( 'The package checkpoint failed verification.' );
					}
				} else {
					$source  = $context->source()->adapter( FileAdapter::TYPE );
					$payload = $source->export( (string) $item->plan_string( 'source_key' ) );
					if ( Fingerprint::of( $payload ) !== $target ) {
						throw new SourceChanged( 'The source package changed after review.' );
					}
				}
			}
			$changes[ $package ][ $path ] = array(
				'item'    => $item,
				'payload' => $payload,
			);
		}
		foreach ( $changed as $package => $found ) {
			foreach ( $found as list( $item, $expected, $current ) ) {
				// The executor's rules for a destination changed after the check (Executor::write(), Executor::delete()).
				$type                = Action::DELETE === $item->action && empty( $item->plan['forced'] ) ? ConflictType::DELETE_VS_MODIFY : ConflictType::DESTINATION_CHANGED_AFTER_REVIEW;
				$item->status        = ItemStatus::CONFLICT;
				$item->conflict_type = $type;
				$item->conflict_data = array(
					'late'     => true,
					'expected' => $expected,
					'found'    => $current,
				);
				$jobs->save_item( $item );
			}
			// A package is never switched partially: its other changes are held with it, as the planner holds a group.
			foreach ( $changes[ $package ] ?? array() as $change ) {
				self::hold( $change['item'], $package );
				$jobs->save_item( $change['item'] );
			}
			unset( $changes[ $package ] );
		}
		if ( array() !== $changed ) {
			// Its activation or theme switch is held too: no version nobody reviewed is switched on.
			$states = array();
			foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, ItemStatus::RUNNABLE, array( PluginStateAdapter::TYPE, ThemeStateAdapter::TYPE ) ) as $item ) {
				$package = self::state_package( $item );
				if ( '' !== $package && in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ), true ) ) {
					$states[] = array( $item, $package );
				}
			}
			// A child theme of a held theme, or a plugin that requires a held plugin, is held the same way,
			// so live never runs a new child theme or add-on against the old version it needs.
			$held  = self::held_with( array_fill_keys( array_keys( $changed ), '' ), array_merge( array_keys( $changes ), array_column( $states, 1 ) ), $context );
			$names = array();
			foreach ( $held as $package => $needed ) {
				if ( '' === $needed || ! isset( $changes[ $package ] ) ) {
					continue;
				}
				$names[ $needed ] = $names[ $needed ] ?? $this->package_name( $needed, $context );
				foreach ( $changes[ $package ] as $change ) {
					self::hold( $change['item'], $package, $needed, $names[ $needed ] );
					$jobs->save_item( $change['item'] );
				}
				unset( $changes[ $package ] );
			}
			foreach ( $states as list( $item, $package ) ) {
				if ( ! isset( $held[ $package ] ) ) {
					continue;
				}
				$needed = $held[ $package ];
				if ( '' !== $needed ) {
					$names[ $needed ] = $names[ $needed ] ?? $this->package_name( $needed, $context );
				}
				self::hold( $item, $package, $needed, '' === $needed ? '' : $names[ $needed ] );
				$jobs->save_item( $item );
			}
			// Its settings wait with it, secret looking ones a person ticked included, so live never gets new
			// settings for the old version it keeps. Nothing of them is written, so Undo has nothing to put back.
			foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, ItemStatus::RUNNABLE, array( PluginSettingAdapter::TYPE ) ) as $item ) {
				$package = self::setting_package( $item );
				if ( '' === $package || ! isset( $held[ $package ] ) || ! in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ), true ) ) {
					continue;
				}
				$needed = $held[ $package ];
				if ( '' !== $needed ) {
					$names[ $needed ] = $names[ $needed ] ?? $this->package_name( $needed, $context );
				}
				self::hold( $item, $package, $needed, '' === $needed ? '' : $names[ $needed ] );
				$jobs->save_item( $item );
			}
		}
		if ( $undo ) {
			$changes = $this->without_used( $changes, $job, $jobs, $recovery, $context );
		}
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id ) as $item ) {
			if ( FileAdapter::TYPE !== $item->type || ! in_array( $item->status, array( ItemStatus::CONFLICT, ItemStatus::FAILED, ItemStatus::SKIPPED ), true ) ) {
				continue;
			}
			$key  = $item->plan_string( 'destination_key' ) ?? $item->plan_string( 'source_key' );
			$path = null === $key ? null : $this->adapter->path_of( $key );
			if ( null !== $path && isset( $changes[ Packages::of( $path ) ] ) && ( ItemStatus::SKIPPED !== $item->status || Rollback::SKIP === $item->plan_string( 'resolution' ) ) ) {
				throw new SourceChanged( 'A package has unresolved or skipped changes and cannot be switched partially.' );
			}
		}
		foreach ( $changes as $package => $files ) {
			$state['pending'][] = $package;
			foreach ( $files as $path => $change ) {
				if ( null === $change['payload'] ) {
					$state['deleted'][] = $path;
				} else {
					$state['files'][ $path ] = array(
						'payload' => $change['payload'],
						'local'   => false,
					);
				}
			}
			$id                 = substr( hash( 'sha256', $job->operation_id . ':' . $package ), 0, 32 );
			$state['renames'][] = array(
				'target'  => $package,
				'build'   => dirname( $package ) . '/.sb-build-' . $id,
				'old'     => dirname( $package ) . '/.sb-old-' . $id,
				'existed' => null !== $this->site->fs()->stat( $this->absolute( $package ) ),
				'install' => count(
					array_filter(
						array_keys( $state['files'] ),
						static function ( string $path ) use ( $package ): bool {
							return Packages::of( $path ) === $package; }
					)
				) > 0,
			);
		}
		return $state;
	}

	/**
	 * What an Undo changes without the new themes and plugins the site uses by now: those it would remove stay
	 * whole, with the settings that came with them, and say so (KeptInUse).
	 *
	 * @param array<string, array<string, array{item: JobItem, payload: array<string, mixed>|null}>> $changes Changes by package and path.
	 * @param Job                                                                                    $job     The Undo.
	 * @param JobStore                                                                               $jobs    Items.
	 * @param RecoveryStore                                                                          $recovery Kept copies.
	 * @param SyncContext                                                                            $context Sites.
	 * @return array<string, array<string, array{item: JobItem, payload: array<string, mixed>|null}>>
	 */
	private function without_used( array $changes, Job $job, JobStore $jobs, RecoveryStore $recovery, SyncContext $context ): array {
		$removed = array();
		$changed = array();
		foreach ( $changes as $package => $files ) {
			foreach ( $files as $path => $change ) {
				if ( null === $change['payload'] ) {
					$removed[ $package ][] = $path;
				} else {
					$changed[ $package ] = true;
				}
			}
		}
		if ( array() === $removed ) {
			return $changes;
		}
		$used = KeptInUse::used( KeptInUse::brought( $removed, $changed ), $context, $jobs, $recovery, $job );
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, array( ItemStatus::SKIPPED ), array( FileAdapter::TYPE ) ) as $item ) {
			$package = $item->plan_string( KeptInUse::PLAN );
			if ( null !== $package && isset( $changes[ $package ] ) ) {
				// Part of it was found in use while the Undo was planned: never removed in part.
				$used[ $package ] = true;
			}
		}
		if ( array() === $used ) {
			return $changes;
		}
		// Its settings first: a request that dies in between finds the files again and goes on.
		self::hold_settings( $used, $job, $jobs );
		foreach ( array_keys( $used ) as $package ) {
			foreach ( $changes[ $package ] as $change ) {
				KeptInUse::hold( $change['item'], $package );
				$jobs->save_item( $change['item'] );
			}
			unset( $changes[ $package ] );
		}
		return $changes;
	}

	/**
	 * Leave the settings a pull or push brought with themes and plugins that stay because the site uses them.
	 *
	 * @param array<string, true> $used Packages that stay.
	 * @param Job                 $job  The Undo.
	 * @param JobStore            $jobs Items.
	 */
	private static function hold_settings( array $used, Job $job, JobStore $jobs ): void {
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, ItemStatus::RUNNABLE, array( PluginSettingAdapter::TYPE ) ) as $item ) {
			if ( Rollback::REMOVE !== $item->plan_string( 'rollback' ) ) {
				continue;
			}
			$deployed = $jobs->find_item( (int) ( $job->scope['deployment'] ?? 0 ), $item->uuid );
			$package  = null === $deployed ? '' : KeptInUse::setting_package( $deployed );
			if ( isset( $used[ $package ] ) ) {
				KeptInUse::hold( $item, $package );
				$jobs->save_item( $item );
			}
		}
	}

	/**
	 * Hold a change of a package for a person's decision, as the planner holds a group (Planner::apply_hold()).
	 *
	 * Nothing of it is written, removed or switched on, so Undo has nothing of it to put back.
	 *
	 * @param JobItem $item    Runnable change.
	 * @param string  $package Plugin or theme it belongs to.
	 * @param string  $needed  Held plugin or theme it needs, empty when its own package is held.
	 * @param string  $name    Name of that plugin or theme, for the review.
	 */
	private static function hold( JobItem $item, string $package, string $needed = '', string $name = '' ): void {
		$item->conflict_data = array(
			'group'       => $package,
			'held_action' => $item->action,
			'late'        => true,
		);
		if ( '' !== $needed ) {
			$item->conflict_data['held_by']      = $needed;
			$item->conflict_data['held_by_name'] = $name;
		}
		$item->action        = Action::CONFLICT;
		$item->status        = ItemStatus::CONFLICT;
		$item->conflict_type = ConflictType::GROUP_HELD;
	}

	/**
	 * Held packages, with every package of the job that needs one of them, along a chain.
	 *
	 * A package needs the parent theme its Template header names, or the
	 * plugins its Requires Plugins header names (FileAdapter::package_requires()),
	 * as the source has it, or as the destination has it when the source
	 * removed it. Headers are read only here, when something is held: late
	 * (plan()) or while planning, for a folder that keeps changing
	 * (DeploymentService::held_packages()).
	 *
	 * @param array<string, string> $held     Held packages, each valued by the held package it needs, empty when held for its own files.
	 * @param string[]              $packages Packages the job changes or switches.
	 * @param SyncContext           $context  Sites.
	 * @return array<string, string>
	 */
	public static function held_with( array $held, array $packages, SyncContext $context ): array {
		$source      = $context->source()->adapters()->get( FileAdapter::TYPE );
		$destination = $context->destination()->adapters()->get( FileAdapter::TYPE );
		$needs       = array();
		foreach ( array_unique( $packages ) as $package ) {
			if ( isset( $held[ $package ] ) ) {
				continue;
			}
			if ( $source instanceof FileAdapter && $source->has_package( $package ) ) {
				$needs[ $package ] = $source->package_requires( $package );
			} elseif ( $destination instanceof FileAdapter ) {
				$needs[ $package ] = $destination->package_requires( $package );
			}
		}
		do {
			$found = false;
			foreach ( $needs as $package => $required ) {
				foreach ( $required as $needed ) {
					if ( isset( $held[ $needed ] ) ) {
						$held[ $package ] = $needed;
						unset( $needs[ $package ] );
						$found = true;
						continue 2;
					}
				}
			}
		} while ( $found );
		return $held;
	}

	/**
	 * Name of a plugin or theme from its header, the source's first, else its folder.
	 *
	 * @param string      $package Package.
	 * @param SyncContext $context Sites.
	 */
	private function package_name( string $package, SyncContext $context ): string {
		$source = $context->source()->adapter( FileAdapter::TYPE );
		$name   = $source instanceof FileAdapter ? $source->package_header( $package )['name'] : '';
		if ( '' === $name ) {
			$name = $this->adapter->package_header( $package )['name'];
		}
		return '' !== $name ? $name : basename( $package, '.php' );
	}

	/**
	 * Plugin or theme folder a plugin activation or theme switch belongs to, empty when none.
	 *
	 * @param JobItem $item Plugin or theme state item.
	 */
	private static function state_package( JobItem $item ): string {
		if ( PluginStateAdapter::TYPE === $item->type ) {
			$plugin = (string) ( $item->plan_string( 'source_key' ) ?? $item->plan_string( 'destination_key' ) ?? '' );
			return PluginStateAdapter::valid( $plugin ) ? PluginStateAdapter::package( $plugin ) : '';
		}
		// The theme that becomes active, set when planning finished.
		return (string) $item->plan_string( 'package' );
	}

	/**
	 * Plugin or theme folder a setting belongs to, empty when none.
	 *
	 * The owner staging recorded, kept on the item when planning finished
	 * (DeploymentService::summarize()), for a secret looking setting too.
	 *
	 * @param JobItem $item Plugin setting item.
	 */
	private static function setting_package( JobItem $item ): string {
		return (string) ( $item->plan_string( 'label_package' ) ?? $item->plan_string( 'package' ) ?? '' );
	}

	/**
	 * Enumerate and fingerprint the old package one entry at a time. The queue
	 * survives a request ending while a large file is still being hashed.
	 *
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 * @throws UnsafePath When a package contains excluded or special files.
	 */
	private function inventory( array &$state ): void {
		$fs = $this->site->fs();
		while ( array() !== $state['pending'] ) {
			$this->pause();
			$path     = $state['pending'][ count( $state['pending'] ) - 1 ];
			$absolute = $this->absolute( $path );
			$stat     = $fs->stat( $absolute );
			if ( null !== $stat && $stat->is_file() ) {
				$payload                  = null !== $this->site->exclusions()->reason( $path, false ) ? $this->local_payload( $path, $state ) : $this->adapter->export( FileAdapter::key_for( $path ) );
				$state['before'][ $path ] = $payload + array( 'retire_signature' => $stat->signature() );
				if ( ! isset( $state['files'][ $path ] ) && ! in_array( $path, $state['deleted'], true ) ) {
					$state['files'][ $path ] = array(
						'payload' => $payload,
						'local'   => true,
					);
				}
			} elseif ( null !== $stat && ! $stat->is_dir() ) {
				throw new UnsafePath( 'A package contains a non-regular file.' );
			}
			array_pop( $state['pending'] );
			if ( null !== $stat && $stat->is_dir() ) {
				$state['directories'][] = $path;
				foreach ( $fs->list_dir( $absolute ) as $name ) {
					$state['pending'][] = PathGuard::normalize( $path . '/' . $name );
				}
			}
			$this->budget->charge( 1 );
		}
		foreach ( $state['renames'] as &$rename ) {
			$rename['install'] = false;
			foreach ( array_keys( $state['files'] ) as $path ) {
				if ( Packages::of( $path ) === $rename['target'] ) {
					$rename['install'] = true;
					break;
				}
			}
		}
		unset( $rename );
	}

	/**
	 * Hash excluded destination data locally without exposing it to sync adapters.
	 *
	 * @param string              $path Destination path.
	 * @param array<string,mixed> $state Resumable hash cursor.
	 * @return array<string,mixed>
	 * @phpstan-param State $state
	 * @throws SourceChanged When destination data disappears.
	 */
	private function local_payload( string $path, array &$state ): array {
		$stat = $this->site->fs()->stat( $this->absolute( $path ) );
		if ( null === $stat || ! $stat->is_file() ) {
			throw new SourceChanged( 'Destination data disappeared during preparation.' );
		}
		$payload         = array(
			'path'      => $path,
			'size'      => $stat->size(),
			'hash'      => '',
			'package'   => Packages::of( $path ),
			'signature' => $stat->signature(),
		);
		$state['hashes'] = array();
		$state['offset'] = 0;
		unset( $state['hash_path'] );
		return $payload;
	}

	/**
	 * Refuse before any build or recovery bytes are written.
	 *
	 * @param array<string,mixed> $state Complete inventory.
	 * @phpstan-param State $state
	 * @throws PackageFailure When there is insufficient disk space.
	 */
	private function preflight( array $state ): void {
		$needed = 0;
		foreach ( $state['files'] as $entry ) {
			$needed += (int) $entry['payload']['size'];
		}
		$recovery_bytes = 0;
		foreach ( $state['before'] as $path => $payload ) {
			if ( isset( $state['files'][ $path ] ) && $state['files'][ $path ]['local'] ) {
				continue;
			}
			$needed         += (int) $payload['size'];
			$recovery_bytes += (int) $payload['size'];
		}
		foreach ( $state['renames'] as $rename ) {
			$free = $this->site->fs()->free_space( dirname( $this->absolute( $rename['target'] ) ) );
			if ( null !== $free && $free < $needed + ProtectedStorage::DISK_MARGIN ) {
				throw new PackageFailure( function_exists( '__' ) ? __( 'Not enough free disk space to build the complete packages and keep their recovery copies.', 'stagebridge' ) : 'Not enough free disk space to build the complete packages and keep their recovery copies.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped by the caller.
			}
		}
		$free  = $this->site->fs()->free_space( $this->site->storage()->base() );
		$quota = $this->site->storage()->quota();
		if ( ( null !== $free && $free < $needed + ProtectedStorage::DISK_MARGIN ) || ( $quota > 0 && $this->site->storage()->used() + $recovery_bytes > $quota ) ) {
			throw new PackageFailure( function_exists( '__' ) ? __( 'Not enough free disk space to build the complete packages and keep their recovery copies.', 'stagebridge' ) : 'Not enough free disk space to build the complete packages and keep their recovery copies.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the caller.
		}
	}

	/**
	 * Capture all old bytes within the same resumable request budget as builds.
	 *
	 * @param array<string,mixed> $state Saved state.
	 * @phpstan-param State $state
	 * @param Job                 $job Job.
	 * @param JobStore            $jobs Items.
	 * @param RecoveryStore       $recovery Recovery payloads.
	 */
	private function capture( array &$state, Job $job, JobStore $jobs, RecoveryStore $recovery ): void {
		$items = array();
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, ItemStatus::RUNNABLE ) as $item ) {
			if ( FileAdapter::TYPE === $item->type ) {
				$key  = $item->plan_string( 'destination_key' ) ?? $item->plan_string( 'source_key' );
				$path = null === $key ? null : $this->adapter->path_of( $key );
				if ( null !== $path ) {
					$items[ $path ] = $item;
				}
			}
		}
		foreach ( $state['before'] as $path => $payload ) {
			unset( $payload['retire_signature'] );
			if ( ( isset( $state['files'][ $path ] ) && $state['files'][ $path ]['local'] ) || isset( $state['captured'][ $path ] ) ) {
				continue;
			}
			$this->pause();
			$item                                   = $items[ $path ] ?? null;
			$operation                              = null === $item ? $job->operation_id : $item->operation_id;
			$payload[ Executor::RECOVERY_MATERIAL ] = $this->adapter->preserve( FileAdapter::key_for( $path ), $operation, true );
			if ( null !== $item && ! isset( $item->result['recovery_ref'] ) ) {
				$item->result['recovery_ref'] = $recovery->capture( $operation, $item->type, $item->uuid, $payload );
				$jobs->save_item( $item );
			}
			$state['captured'][ $path ] = true;
			$this->budget->charge( 1 );
		}
	}

	/**
	 * Recheck reviewed sources and the full destination snapshot before switching.
	 *
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 * @param Job                 $job Job.
	 * @param JobStore            $jobs Items.
	 * @param RecoveryStore       $recovery Kept copies.
	 * @param SyncContext         $context Sites.
	 * @throws SourceChanged When reviewed material changed during preparation.
	 */
	private function recheck( array $state, Job $job, JobStore $jobs, RecoveryStore $recovery, SyncContext $context ): void {
		$this->rechecked = array();
		foreach ( $state['renames'] as $rename ) {
			$actual   = $this->check_tree( $rename['target'] );
			$expected = array_values(
				array_filter(
					array_keys( $state['before'] ),
					static function ( string $path ) use ( $rename ): bool {
						return Packages::of( $path ) === $rename['target'];
					}
				)
			);
			foreach ( $expected as $path ) {
				if ( Exclusions::SECRET === Exclusions::defaults()->reason( $path, false ) && null === $this->site->fs()->stat( $this->absolute( $path ) ) ) {
					$build = $this->build_path( $path, $state );
					if ( null !== $this->site->fs()->stat( $build ) ) {
						$this->site->fs()->delete( $build );
					}
				}
			}
			foreach ( $actual as $path ) {
				if ( Exclusions::SECRET !== Exclusions::defaults()->reason( $path, false ) ) {
					continue;
				}
				$fs     = $this->site->fs();
				$source = $this->absolute( $path );
				$stat   = $fs->stat( $source );
				if ( null === $stat ) {
					throw new SourceChanged( 'Destination secret disappeared during preparation.' );
				}
				$build   = $this->build_path( $path, $state );
				$storage = $this->site->storage();
				$marker  = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'carried:' . basename( $this->journal ) . ':' . $path, 'json' ) );
				$carried = $storage->read_json( $marker );
				$built   = $fs->stat( $build );
				if ( null !== $built && ( $carried['source_signature'] ?? null ) === $stat->signature() && ( $carried['signature'] ?? null ) === $built->signature() ) {
					continue;
				}
				$fs->mkdir_p( dirname( $build ) );
				$this->copier->copy_bounded(
					static function ( int $offset, int $length ) use ( $fs, $source ): string {
						return $fs->read( $source, $offset, $length );
					},
					$stat->size(),
					$build,
					'secret:' . $job->operation_id . ':' . $path . ':' . hash( 'sha256', implode( ':', $stat->signature() ) )
				);
				if ( null === $fs->stat( $source ) || $fs->stat( $source )->signature() !== $stat->signature() ) {
					throw new SourceChanged( 'Destination secret changed while being carried.' );
				}
				FileRights::settle_copy( $build, $source, null );
				$storage->write_json(
					$marker,
					array(
						'signature'        => $fs->stat( $build )->signature(),
						'source_signature' => $stat->signature(),
					)
				);
				$storage->expire_after( $marker, $this->site->retention() );
			}
			$nonsecret = static function ( string $path ): bool {
				return Exclusions::SECRET !== Exclusions::defaults()->reason( $path, false );
			};
			$actual    = array_values( array_filter( $actual, $nonsecret ) );
			$expected  = array_values( array_filter( $expected, $nonsecret ) );
			sort( $actual );
			sort( $expected );
			if ( $actual !== $expected ) {
				throw new SourceChanged( 'Files were added or removed from the destination package during preparation.' );
			}
		}
		foreach ( $state['before'] as $path => $payload ) {
			unset( $payload['retire_signature'] );
			if ( null !== $this->site->exclusions()->reason( $path, false ) ) {
				continue;
			}
			$stat    = $this->site->fs()->stat( $this->absolute( $path ) );
			$changed = isset( $payload['signature'] ) ? null === $stat || $stat->signature() !== $payload['signature'] : $this->adapter->fingerprint( FileAdapter::key_for( $path ) ) !== Fingerprint::of( $payload );
			if ( $changed ) {
				throw new SourceChanged( 'The destination package changed during preparation.' );
			}
			if ( null === $stat ) {
				throw new SourceChanged( 'The destination package changed during preparation.' );
			}
			$this->rechecked[ $path ] = $stat->signature();
		}
		$undo = Rollback::JOB_TYPE === $job->job_type;
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, ItemStatus::RUNNABLE ) as $item ) {
			if ( FileAdapter::TYPE !== $item->type ) {
				continue;
			}
			$key  = $item->plan_string( 'destination_key' ) ?? $item->plan_string( 'source_key' );
			$path = null === $key ? null : $this->adapter->path_of( $key );
			if ( null === $path || ! in_array( Packages::of( $path ), array_column( $state['renames'], 'target' ), true ) ) {
				continue;
			}
			$now = $this->adapter->fingerprint( FileAdapter::key_for( $path ) );
			// A file plan() found already at the reviewed source version stays runnable for the executor to commit as the same.
			if ( $now !== $item->plan_string( $undo ? 'current_fingerprint' : 'destination_fingerprint' ) && ( $undo || $now !== $item->plan_string( 'source_fingerprint' ) ) ) {
				throw new SourceChanged( 'The destination package changed after review.' );
			}
		}
		if ( $undo ) {
			$removed = array();
			$changed = array();
			foreach ( $state['deleted'] as $path ) {
				$removed[ Packages::of( $path ) ][] = $path;
			}
			foreach ( $state['files'] as $path => $entry ) {
				if ( ! $entry['local'] ) {
					$changed[ Packages::of( $path ) ] = true;
				}
			}
			$brought = KeptInUse::brought( $removed, $changed );
			if ( array() !== $brought && function_exists( 'wp_cache_delete' ) ) {
				// Read from the database, not from what this request read before it hashed the folders.
				foreach ( array( 'alloptions', 'active_plugins', 'stylesheet', 'template' ) as $name ) {
					wp_cache_delete( $name, 'options' );
				}
			}
			$used = KeptInUse::used( $brought, $context, $jobs, $recovery, $job );
			if ( array() !== $used ) {
				// Someone switched to it while the folders were prepared. Nothing is moved, and its settings stay too.
				self::hold_settings( $used, $job, $jobs );
				throw new SourceChanged( 'A theme or plugin this undo removes is in use now.' );
			}
			return;
		}
		$source = $context->source()->adapter( FileAdapter::TYPE );
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, ItemStatus::RUNNABLE ) as $item ) {
			if ( FileAdapter::TYPE !== $item->type ) {
				continue;
			}
			$key = $item->plan_string( 'source_key' ) ?? $context->source()->identities()->local_key_for( $item->uuid );
			$now = null === $key ? null : $source->fingerprint( $key );
			if ( $now !== $item->plan_string( 'source_fingerprint' ) ) {
				throw new SourceChanged( 'The source package changed during preparation.' );
			}
		}
	}

	/**
	 * Check the old folders once all are moved aside, before anything new is put in place.
	 *
	 * The final recheck() reads each file just before the switch, but a person who saves a file of the folder after that read
	 * and before the move saves it into the folder the switch moves aside. Left there, the save would only be kept
	 * in protected storage (PackageCleanup::retire()) while live gets the folder without it, and Undo would put back
	 * the state from before the save. So the moved aside folders must hold exactly the files recheck() read, each
	 * unchanged (only_moved() for a plugin of one file), or the switch is rolled back and the save stays on live. Excluded files are left out as in
	 * recheck(): logs grow all the time, and secrets are carried by PackageCleanup::retire(). A non-regular file in an
	 * old folder throws UnsafePath (check_tree()), which rolls back too.
	 *
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 * @throws SourceChanged When a file of an old folder was added, removed or changed since recheck().
	 */
	private function moved_aside( array $state ): void {
		$nonsecret = static function ( string $path ): bool {
			return Exclusions::SECRET !== Exclusions::defaults()->reason( $path, false );
		};
		foreach ( $state['renames'] as $rename ) {
			if ( ! $rename['existed'] ) {
				continue;
			}
			$target = $rename['target'];
			$actual = array();
			foreach ( $this->check_tree( $rename['old'] ) as $path ) {
				$actual[] = $target . substr( $path, strlen( $rename['old'] ) );
			}
			$expected = array_filter(
				array_keys( $state['before'] ),
				static function ( string $path ) use ( $target ): bool {
					return Packages::of( $path ) === $target;
				}
			);
			$actual   = array_values( array_filter( $actual, $nonsecret ) );
			$expected = array_values( array_filter( $expected, $nonsecret ) );
			sort( $actual );
			sort( $expected );
			if ( $actual !== $expected ) {
				throw new SourceChanged( 'Files were added to or removed from the destination package while it was switched.' );
			}
			foreach ( $this->rechecked as $path => $signature ) {
				if ( Packages::of( $path ) !== $target ) {
					continue;
				}
				$stat = $this->site->fs()->stat( $this->absolute( $rename['old'] . substr( $path, strlen( $target ) ) ) );
				if ( null === $stat || ( $stat->signature() !== $signature && ! ( $path === $target && $this->only_moved( $rename['old'], $signature, (string) ( $state['before'][ $path ]['hash'] ?? '' ) ) ) ) ) {
					throw new SourceChanged( 'The destination package changed while it was switched.' );
				}
			}
		}
	}

	/**
	 * Whether a moved aside plugin of one file differs from what recheck() read only by its change time.
	 *
	 * The move renames the file itself, which sets its change time. In a folder only the folder is renamed, and its
	 * files keep theirs. A save can leave size and modification time as they were, so the content decides.
	 *
	 * @param string                    $old       Portable path the file was moved to.
	 * @param array{int, int, int, int} $signature Signature recheck() read.
	 * @param string                    $hash      Content hash of the reviewed file, empty when unknown.
	 */
	private function only_moved( string $old, array $signature, string $hash ): bool {
		$fs       = $this->site->fs();
		$absolute = $this->absolute( $old );
		$stat     = $fs->stat( $absolute );
		if ( null === $stat || ! $stat->is_file() ) {
			return false;
		}
		$moved = $stat->signature();
		if ( array( $moved[0], $moved[1], $moved[3] ) !== array( $signature[0], $signature[1], $signature[3] ) ) {
			return false;
		}
		$chunk  = $this->policy->chunk_bytes();
		$hashes = array();
		$total  = ContentHash::chunk_count( $stat->size(), $chunk );
		for ( $index = 0; $index < $total; $index++ ) {
			$hashes[] = ContentHash::chunk( $fs->read( $absolute, $index * $chunk, min( $chunk, $stat->size() - $index * $chunk ) ) );
		}
		$after = $fs->stat( $absolute );
		return ContentHash::of_chunks( $hashes ) === $hash && null !== $after && $after->signature() === $moved;
	}

	/**
	 * Refuse a replacement that would implicitly remove excluded local material.
	 *
	 * @param string $path Package path.
	 * @return list<string> Files actually present, including destination only arrivals.
	 * @throws UnsafePath When a package contains excluded or unsafe material.
	 */
	private function check_tree( string $path ): array {
		$absolute = $this->absolute( $path );
		$stat     = $this->site->fs()->stat( $absolute );
		if ( null === $stat ) {
			return array();
		}
		$files = array();
		if ( $stat->is_dir() ) {
			foreach ( $this->site->fs()->list_dir( $absolute ) as $name ) {
				$files = array_merge( $files, $this->check_tree( $path . '/' . $name ) );
			}
		} elseif ( $stat->is_file() ) {
			$files[] = $path;
		} else {
			throw new UnsafePath( 'A package contains a non-regular file.' );
		}
		return $files;
	}

	/**
	 * Resolve a file in its hidden build.
	 *
	 * @param string              $path Portable path.
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 * @throws UnsafePath When a file has no package build.
	 */
	private function build_path( string $path, array $state ): string {
		foreach ( $state['renames'] as $rename ) {
			if ( Packages::of( $path ) === $rename['target'] ) {
				return $this->absolute( $rename['build'] . substr( $path, strlen( $rename['target'] ) ) );
			}
		}
		throw new UnsafePath( 'A file has no package build.' );
	}

	/**
	 * Containment on every read, write, rename and deletion.
	 *
	 * @param string $path Portable path.
	 */
	private function absolute( string $path ): string {
		return $this->site->locations()->absolute( PathGuard::normalize( $path ), $this->site->fs() );
	}

	/**
	 * Refuse to delete data that arrived or changed after the final recheck.
	 *
	 * @param string              $path Old path.
	 * @param string              $target Original destination path.
	 * @param array<string,mixed> $state Preparation inventory and hash cursor.
	 * @phpstan-param State $state
	 * @throws IncompleteWork When the budget is spent.
	 * @throws UnsafePath When retired material is not regular.
	 * @throws SourceChanged When a directory receives another late arrival.
	 */
	private function remove_old_tree( string $path, string $target, array &$state ): void {
		$this->pause();
		$fs       = $this->site->fs();
		$absolute = $this->absolute( $path );
		$stat     = $fs->stat( $absolute );
		if ( null === $stat ) {
			return;
		}
		if ( $stat->is_dir() ) {
			foreach ( $fs->list_dir( $absolute ) as $name ) {
				$this->remove_old_tree( $path . '/' . $name, $target . '/' . $name, $state );
			}
			if ( ! $fs->remove_empty_dir( $absolute ) ) {
				throw new SourceChanged( 'New destination data remains in the old package folder; keep it for recovery.' );
			}
		} elseif ( $stat->is_file() ) {
			$noted = in_array( $target, $state['written_over'] ?? array(), true );
			$over  = $noted || $this->written_over( $absolute, $stat, $target, $state );
			if ( $over && ! $noted ) {
				// Noted first, so a request that dies here still names it.
				$state['written_over'][] = $target;
				$this->save( $state );
			}
			try {
				$kept = PackageCleanup::retire(
					$this->site,
					$path,
					$target,
					$this->journal,
					// A file that is not known is kept, whatever is in it.
					$over ? array() : $state['before'],
					function ( int $bytes ): void {
						$this->pause();
						$this->budget->charge( $bytes );
					},
					$this->policy->chunk_bytes()
				);
			} catch ( IncompleteWork $e ) {
				throw $e;
			} catch ( \Exception $e ) {
				if ( $over ) {
					// Not kept, so the result does not say it is.
					$state['written_over'] = array_values( array_diff( $state['written_over'] ?? array(), array( $target ) ) );
					try {
						$this->save( $state );
					} catch ( \RuntimeException $full ) {
						unset( $full ); // The first problem is the one to tell.
					}
				}
				throw $e;
			}
			if ( $kept ) {
				$state['late_files'] = true;
				$this->save( $state );
			}
		} else {
			throw new UnsafePath( 'A retired package contains a non-regular file.' );
		}
		$this->budget->charge( 1 );
	}

	/**
	 * Whether something wrote over a file of the site since the switch put it back.
	 *
	 * A request that looks for a plugin's data file while the folder is away, and starts it again only when the folder
	 * is back, replaces the real one. The old folder has the last copy of it. Only files the switch took over from the
	 * site are asked: the job looks after the others itself. A stat finds those nothing touched since they were built.
	 * Of the rest the first and the last part of the old file decide, so a large file costs no more than a small one:
	 * a log that only grew holds both where they were. A file that is gone was removed on purpose.
	 *
	 * @param string              $absolute Old file.
	 * @param FileStat            $old      Its state.
	 * @param string              $target   Its portable path on the site.
	 * @param array<string,mixed> $state    Transaction.
	 * @phpstan-param State $state
	 */
	private function written_over( string $absolute, FileStat $old, string $target, array $state ): bool {
		if ( empty( $state['files'][ $target ]['local'] ) || 0 === $old->size() || Exclusions::SECRET === Exclusions::defaults()->reason( $target, false ) ) {
			return false; // A secret is looked after in PackageCleanup::retire().
		}
		$fs = $this->site->fs();
		try {
			$live = $this->absolute( $target );
			$new  = $fs->stat( $live );
			if ( null === $new || $new->changed_at() < ( $state['built_until'] ?? 0 ) ) {
				return false;
			}
			if ( ! $new->is_file() || $new->size() < $old->size() ) {
				return true;
			}
			if ( $new->size() === $old->size() && ( $state['built_until'] ?? 0 ) === $new->changed_at() && '' === $state['files'][ $target ]['payload']['hash'] ) {
				return false; // As it was built, within that second. Excluded files are not read for a guess.
			}
			$length = min( $this->policy->chunk_bytes(), $old->size() );
			foreach ( array_unique( array( 0, $old->size() - $length ) ) as $offset ) {
				$this->budget->charge( 2 * $length );
				if ( $fs->read( $absolute, $offset, $length ) !== $fs->read( $live, $offset, $length ) ) {
					return true;
				}
			}
			return false;
		} catch ( \RuntimeException $e ) {
			return true; // A link, or a file PHP cannot read: the old copy is kept.
		}
	}

	/**
	 * Budgeted old folder removal; no symlinks are traversed.
	 *
	 * @param string $path Portable path.
	 * @throws \RuntimeException When the old directory cannot be removed.
	 */
	private function remove_tree( string $path ): void {
		$this->pause();
		$absolute = $this->absolute( $path );
		$fs       = $this->site->fs();
		$stat     = $fs->stat( $absolute );
		if ( null === $stat ) {
			return;
		}
		if ( $stat->is_dir() ) {
			foreach ( $fs->list_dir( $absolute ) as $name ) {
				$this->remove_tree( $path . '/' . $name );
			}
			if ( ! $fs->remove_empty_dir( $absolute ) ) {
				throw new \RuntimeException( 'Cannot remove the old package directory.' );
			}
		} else {
			$fs->delete( $absolute );
		}
		$this->budget->charge( 1 );
	}

	/**
	 * Stop before the next unit of work, allowing progress on every request.
	 *
	 * @throws IncompleteWork When the budget is spent.
	 */
	private function pause(): void {
		if ( $this->budget->charged() > 0 && $this->budget->exhausted() ) {
			throw new IncompleteWork( 'package', array() );
		}
	}

	/**
	 * Persist progress before returning or doing another unit of work.
	 *
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 */
	private function save( array $state ): void {
		$storage              = $this->site->storage();
		$state['journal']     = basename( $this->journal );
		$state['chunk_bytes'] = $this->policy->chunk_bytes();
		$state['expires_at']  = (int) $this->site->fs_clock()->now() + 86400;
		if ( 'inventory' !== $state['phase'] ) {
			$map  = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'package-map:' . basename( $this->file ), 'json' ) );
			$keys = array( 'files', 'before', 'directories', 'renames', 'deleted' );
			if ( null === $storage->size( $map ) ) {
				$storage->write_json( $map, array_intersect_key( $state, array_flip( $keys ) ) );
			}
			$state        = array_diff_key( $state, array_flip( $keys ) );
			$state['map'] = basename( $map );
		}
		$storage->write_json( $this->file, $state );
	}
}
