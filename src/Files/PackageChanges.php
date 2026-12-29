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
use StageBridge\Kernel\SyncKernel;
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
 * @phpstan-type State array{phase:string,late_files?:bool,carried?:array<string,array<string,mixed>|null>,changed_file?:string,seen?:array<string,int>,shrunk?:array<string,int>,waits_since?:int,hashing?:array{string,array<int,int>},written_over?:list<string>,given_up?:array<string,array<string,mixed>|null>,replaced?:list<string>,read_again?:array<string,array<string,mixed>>,whole?:array<string,int>,settled?:array<string,bool>,cut_since?:array<string,int>,slow_since?:array<string,int>,same_since?:array<string,array{string,int}>,looked_since?:int,built_until?:int,map?:string,job_id?:int,journal?:string,expires_at?:int,chunk_bytes?:int,hash_path?:string,renames:list<Rename>,files:array<string,Entry>,built:array<string,mixed>,verified:array<string,mixed>,hashes:list<string>,offset:int,before:array<string,array<string,mixed>>,captured:array<string,mixed>,error:string,pending:list<string>,deleted:list<string>,directories:list<string>,undo_folders?:list<string>,made:array<string,mixed>}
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
	 * What the final recheck carried again (BusyFiles), by portable path, for moved_aside(). Null for a file that is gone.
	 *
	 * @var array<string, array<string,mixed>|null>
	 */
	private $carried = array();

	/**
	 * Files that did not hold still in the final recheck, as keys. Only moved_aside() can copy them.
	 *
	 * @var array<string, bool>
	 */
	private $restless = array();

	/**
	 * Files the final recheck found changed, by package and portable path, for carry_busy().
	 *
	 * @var array<string, array<string, bool>>
	 */
	private $busy = array();

	/**
	 * Size each carried file had when it last counted as whole, by portable path.
	 *
	 * @var array<string, int>
	 */
	private $seen = array();

	/**
	 * Files the job looks after itself, as keys. They never change unseen.
	 *
	 * @var array<string, bool>
	 */
	private $reviewed = array();

	/**
	 * File whose change stopped the preparation, or an empty string.
	 *
	 * @var string
	 */
	private $changed_file = '';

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
	 * @throws IncompleteWork When another request is needed.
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
				$this->inventory( $state, SyncKernel::DIRECTION_PUSH === $job->direction );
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
				self::name_set_aside( PackageJournal::files_set_aside( $receipt ), $job );
				if ( 'rolled_back' === $receipt['phase'] && ! PackageJournal::may_start_again( $receipt ) ) {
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
				$this->mark_placed( $state, $job, $jobs );
				// Before the old folders go, so the result names these files also when the clean up stops.
				$this->note_replaced( $state );
				$this->name_replaced( $state, $job );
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
				$this->name_replaced( $state, $job );
				$jobs->save( $job );
				$state['phase'] = 'done';
				$this->save( $state );
				return 'done';
			}
			if ( 'verified' === $state['phase'] ) {
				$this->recheck = function () use ( $state, $job, $jobs, $recovery, $context ): void {
					try {
						$this->recheck( $state, $job, $jobs, $recovery, $context );
						// Last, so as little time as possible passes until the folders move.
						$this->carry_busy( $state );
					} catch ( SourceChanged $error ) {
						$state['phase']        = 'aborted';
						$state['error']        = FailureDetails::clean( $error->getMessage() );
						$state['changed_file'] = $this->changed_file;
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
					$folder = FileRights::with_group( $this->absolute( $path ) );
					if ( null === $folder ) {
						$this->site->fs()->mkdir_p( $this->build_path( $path, $state ) );
					} else {
						// The new folder is as open as the one it replaces, and PHP can always work in it.
						FileRights::make_folder( $this->site->fs(), $this->build_path( $path, $state ), $folder[0] | 0700, $folder[1], FileRights::hands_on( $this->absolute( $path ) ) );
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
				$target  = $this->build_path( $path, $state );
				$fs      = $this->site->fs();
				$payload = $entry['payload'];
				$busy    = $entry['local'] && BusyFiles::may_change( $path, $state );
				$moving  = ! $entry['local'] && ! isset( $payload[ Executor::RECOVERY_MATERIAL ] ) && BusyFiles::is_data( $path );
				if ( $busy && $this->moved_on( $path, $state ) ) {
					$this->carry_later( $path, $target, $job, $state );
					continue;
				}
				$folders = $entry['local'] ? array() : FileAdapter::kept_rights( $payload )['folders'];
				FileRights::make_folders( $fs, dirname( $target ), $folders );
				if ( $moving && isset( $state['read_again'][ $path ] ) && ! isset( $state['settled'][ $path ] ) ) {
					// Not what the review saw: perhaps caught in the middle of a write.
					$payload = $this->copy_moving_source( $path, $target, $job, $context, $state );
				}
				$size    = (int) $payload['size'];
				$source  = $entry['local'] ? $this->absolute( $path ) : '';
				$adapter = $this->adapter;
				// Read first: the original may be gone when its copy is done, and a private one stays private.
				$rights = $entry['local'] ? FileRights::with_group( $source ) : $adapter->original_rights( $payload );
				try {
					if ( $entry['local'] && '' === $payload['hash'] ) {
						if ( 0 === $state['offset'] ) {
							// It may hold secrets, so nobody else reads it before it has the rights of the original. What another
							// account put at its name first would keep that account's rights, so it goes.
							$fs->delete( $target );
							$this->copier->start_private( $target );
						}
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
							if ( $busy ) {
								$this->carry_later( $path, $target, $job, $state );
								continue;
							}
							if ( $entry['local'] ) {
								$this->changed( $path, 'A package file changed during preparation.' );
							}
							if ( ! $moving ) {
								throw new SourceChanged( 'A package file changed during preparation.' );
							}
							$payload = $this->copy_moving_source( $path, $target, $job, $context, $state );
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
							if ( $busy ) {
								$this->carry_later( $path, $target, $job, $state );
								continue;
							}
							if ( $entry['local'] ) {
								$this->changed( $path, 'A package file changed during preparation.' );
							}
							if ( ! $moving ) {
								throw new SourceChanged( 'A package file changed during preparation.' );
							}
							$payload = $this->copy_moving_source( $path, $target, $job, $context, $state );
						}
					}
				} catch ( IncompleteWork $pause ) {
					throw $pause;
				} catch ( \RuntimeException $cut ) {
					if ( $moving && ! $cut instanceof SourceChanged ) {
						$payload = $this->copy_moving_source( $path, $target, $job, $context, $state ); // Emptied while it was read.
					} elseif ( ! $busy ) {
						throw $cut;
					} else {
						// Emptied or removed while it was read.
						$this->carry_later( $path, $target, $job, $state );
						continue;
					}
				}
				if ( ! $entry['local'] ) {
					// Asked again: the copy may hold what the file was before or after its rights changed, so the closer ones count.
					$rights = FileRights::closer( $rights, $adapter->original_rights( $payload ) );
				}
				FileRights::settle_copy( $target, $this->absolute( $path ), $rights );
				// A file without a hash is known by its state on the disk (PackageCleanup::discard()).
				$made                    = '' === $payload['hash'] ? $fs->stat( $target ) : null;
				$state['built'][ $path ] = null === $made ? true : $made->signature();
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
			$this->note_read_again( $state, $job, $jobs );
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
					function () use ( &$state, &$resumed, $e, $job, $jobs ): void {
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
								if ( null === $pending ) {
									$this->remove_tree( $rename['build'] );
								} else {
									$this->discard( $rename, $state, $job, $jobs );
								}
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
			FailureDetails::record( $job, $e, self::not_prepared( '' !== $this->changed_file ? $this->changed_file : (string) ( $state['changed_file'] ?? '' ) ), $e instanceof \StageBridge\Recovery\DatabaseFailure ? $e->detail() : '' );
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
	 * Name files that a switch set aside in the result of the job, all in one text (PackageJournal::take_in()).
	 *
	 * @param string[] $files Portable paths.
	 * @param Job      $job   Job.
	 */
	private static function name_set_aside( array $files, Job $job ): void {
		$known = array_map( 'strval', (array) ( $job->metrics['package_set_aside'] ?? array() ) );
		$all   = array_values( array_unique( array_merge( $known, $files ) ) );
		if ( $all === $known ) {
			return;
		}
		$text = function_exists( '__' )
			/* translators: %s: list of files, such as "plugins/shop/data.json, plugins/shop/log.txt". */
			? __( 'While StageBridge replaced plugin or theme folders, something wrote these files again at the same moment: %s. StageBridge put the files that belong there back, and what was written in that moment is not on the site. If someone was editing one of them, please make that change again.', 'stagebridge' )
			: 'While StageBridge replaced plugin or theme folders, something wrote these files again at the same moment: %s. StageBridge put the files that belong there back, and what was written in that moment is not on the site. If someone was editing one of them, please make that change again.';
		$say                               = static function ( array $paths ) use ( $text ): string {
			return sprintf( $text, self::names( $paths ) );
		};
		$job->metrics['package_set_aside'] = $all;
		$job->metrics['warnings']          = array_merge( array_values( array_diff( (array) ( $job->metrics['warnings'] ?? array() ), array( $say( $known ) ) ) ), array( $say( $all ) ) );
	}

	/**
	 * What a person reads when the preparation failed.
	 *
	 * @param string $file Portable path of the file whose change stopped it, or an empty string.
	 */
	private static function not_prepared( string $file ): string {
		if ( '' === $file ) {
			return function_exists( '__' ) ? __( 'The plugin or theme changes could not be prepared. Please try again.', 'stagebridge' ) : 'The plugin or theme changes could not be prepared. Please try again.';
		}
		$text = function_exists( '__' )
			/* translators: %s: file path inside wp-content, for example plugins/my-plugin/data.db. */
			? __( 'No plugin or theme was replaced, because this file changed while StageBridge prepared its folder: %s. If you or an update changed it, start again. If its plugin or theme changes it at every visit, start again when the site is quiet, or untick that plugin or theme in the review.', 'stagebridge' )
			: 'No plugin or theme was replaced, because this file changed while StageBridge prepared its folder: %s. If you or an update changed it, start again. If its plugin or theme changes it at every visit, start again when the site is quiet, or untick that plugin or theme in the review.';
		return sprintf( $text, self::names( array( $file ) ) );
	}

	/**
	 * Stop the preparation, with the file that changed remembered for the person.
	 *
	 * @param string $path    Portable path.
	 * @param string $message Protected diagnostic.
	 * @param int    $code    PackageJournal::TRY_AGAIN when the switch may start again after it went back.
	 * @return never
	 * @throws SourceChanged Always.
	 */
	private function changed( string $path, string $message, int $code = 0 ): void {
		$this->changed_file = $path;
		throw new SourceChanged( $message, $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Protected diagnostic, never shown to people.
	}

	/**
	 * Whether a file of the site is not as the inventory found it. An excluded file may grow, it is copied as long as
	 * it was.
	 *
	 * @param string              $path  Portable path.
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 */
	private function moved_on( string $path, array $state ): bool {
		$stat   = $this->site->fs()->stat( $this->absolute( $path ) );
		$before = $state['before'][ $path ] ?? array();
		if ( null === $stat || ! $stat->is_file() ) {
			return true;
		}
		if ( '' === ( $before['hash'] ?? '' ) ) {
			return $stat->size() < (int) ( $before['size'] ?? 0 );
		}
		return isset( $before['retire_signature'] ) && $before['retire_signature'] !== $stat->signature();
	}

	/**
	 * Leave a file that keeps changing out of the build for now. The last check finds it as a new one and carries it.
	 *
	 * @param string              $path   Portable path.
	 * @param string              $target Absolute file in the build.
	 * @param Job                 $job    Job.
	 * @param array<string,mixed> $state  Transaction.
	 * @phpstan-param State $state
	 */
	private function carry_later( string $path, string $target, Job $job, array &$state ): void {
		$this->copier->discard( $target, 'package:' . $job->operation_id . ':' . $path );
		$state['offset']           = 0;
		$state['carried'][ $path ] = null;
		$state['seen'][ $path ]    = (int) ( $state['before'][ $path ]['size'] ?? 0 );
		unset( $state['files'][ $path ], $state['before'][ $path ] );
		$this->budget->charge( 1 );
	}

	/**
	 * Put the newest state of files that keep changing into the build (BusyFiles).
	 *
	 * @param array<string,mixed> $state  Transaction.
	 * @phpstan-param State $state
	 * @param array<string,mixed> $rename Package.
	 * @phpstan-param Rename $rename
	 * @param string              $root   Portable folder the files are in now: the package, or its old folder.
	 * @param string[]            $paths  Portable paths on the site.
	 * @param bool                $last   Whether the old folder is moved aside, so this is the last chance to copy them.
	 * @return list<string> Those that are not as they were carried before.
	 * @throws SourceChanged When there is too much of them, or one is not whole at the last chance.
	 */
	private function carry( array &$state, array $rename, string $root, array $paths, bool $last ): array {
		$fs      = $this->site->fs();
		$storage = $this->site->storage();
		$room    = BusyFiles::MAX_BYTES;
		$fresh   = array();
		if ( array() === $paths ) {
			return $fresh;
		}
		// Written apart and moved in whole: a request that dies never leaves half a file in the build. What it leaves expires.
		$copy = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'busy:' . basename( $this->journal ), 'bin' ) );
		$storage->ensure();
		$storage->expire_after( $copy, $this->site->retention() );
		foreach ( array_values( $paths ) as $index => $path ) {
			if ( $index >= BusyFiles::MAX_FILES ) {
				$this->changed( $path, 'Too many files of the destination package changed during preparation.' );
			}
			$from   = $this->absolute( $root . substr( $path, strlen( $rename['target'] ) ) );
			$build  = $this->build_path( $path, $state );
			$rights = FileRights::with_group( $from );
			$file   = BusyFiles::copy( $this->site, $from, $copy, $room, $this->policy->chunk_bytes() );
			if ( false === $file ) {
				$fs->delete( $copy );
				$stat = $fs->stat( $from );
				if ( null !== $stat && $stat->size() > $room ) {
					$this->changed( $path, 'Too much of the destination package changed during preparation.' );
				}
				if ( $last ) {
					$this->changed( $path, 'A file of the destination package did not hold still.', PackageJournal::TRY_AGAIN );
				}
				$this->restless[ $path ] = true;
				continue;
			}
			$whole = $state['seen'][ $path ] ?? (int) ( $state['before'][ $path ]['size'] ?? 0 );
			if ( $last && null !== $file && $file['size'] < $whole ) {
				// Perhaps emptied to be written anew by a request that is still at it. Live gets its file back, and it is asked again.
				$this->changed( $path, 'A file of the destination package became smaller while it was switched.', PackageJournal::TRY_AGAIN );
			}
			$this->mark_shrunk( $path, null === $file ? null : $file['size'], $whole, $state );
			$built = $fs->stat( $build );
			if ( null !== $built ) {
				if ( ! $built->is_file() ) {
					$this->changed( $path, 'Something else is at the place of a file of the destination package.' );
				}
				if ( ! PackageCleanup::as_built( $this->site, $build, $built, $path, $this->journal, $state ) ) {
					// Changed while a switch that was rolled back had it live.
					PackageCleanup::store( $this->site, $build, $path, $this->journal );
					$state['late_files'] = true;
				} elseif ( null === $file ) {
					$fs->delete( $build );
				}
			}
			$payload = null;
			if ( null !== $file ) {
				$room -= $file['size'];
				$this->make_folders_like( dirname( $root . substr( $path, strlen( $rename['target'] ) ) ), dirname( $build ), $root );
				FileRights::settle_copy( $copy, $from, $rights );
				$fs->replace( $copy, $build );
				$payload = array(
					'path'    => $path,
					'size'    => $file['size'],
					'hash'    => $file['hash'],
					'package' => $rename['target'],
				);
			}
			if ( ! array_key_exists( $path, $state['carried'] ?? array() ) || $state['carried'][ $path ] !== $payload ) {
				$fresh[] = $path;
			}
			$state['carried'][ $path ] = $payload;
			$state                     = self::with_carried( $state );
			unset( $this->restless[ $path ], $this->rechecked[ $path ] );
		}
		$storage->delete( $copy );
		return $fresh;
	}

	/**
	 * Note since when a file is smaller than it was, or that it counts as whole.
	 *
	 * @param string              $path  Portable path.
	 * @param int|null            $size  Its size, or null when it is gone.
	 * @param int                 $whole Size it had when it last counted as whole.
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 */
	private function mark_shrunk( string $path, ?int $size, int $whole, array &$state ): void {
		$now   = (int) $this->site->fs_clock()->now();
		$since = $state['shrunk'][ $path ] ?? $now;
		if ( null !== $size && $now - $since < BusyFiles::patience( $size, $whole ) ) {
			$state['shrunk'][ $path ] = $since;
			$state['seen'][ $path ]   = $whole;
			return;
		}
		unset( $state['shrunk'][ $path ] );
		$state['seen'][ $path ] = (int) $size;
	}

	/**
	 * Copy what the final recheck found changed, while the site still serves its folders.
	 *
	 * A file that is smaller than before may have been emptied by a request that fills it again. The site loses nothing
	 * while the job waits for that, over several requests when needed.
	 *
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 * @throws IncompleteWork When a file may not be whole yet.
	 */
	private function carry_busy( array &$state ): void {
		$before = array( $state['carried'] ?? array(), $state['seen'] ?? array(), $state['shrunk'] ?? array() );
		foreach ( $state['renames'] as $rename ) {
			$paths = array_map( 'strval', array_keys( $this->busy[ $rename['target'] ] ?? array() ) );
			foreach ( $paths as $path ) {
				if ( isset( $this->reviewed[ $path ] ) ) {
					$this->changed( $path, 'The destination package changed after review.' );
				}
			}
			$this->carry( $state, $rename, $rename['target'], $paths, false );
		}
		$this->carried = $state['carried'] ?? array();
		$this->seen    = $state['seen'] ?? array();
		if ( array( $this->carried, $this->seen, $state['shrunk'] ?? array() ) !== $before ) {
			$this->save( $state );
		}
		$now = (int) $this->site->fs_clock()->now();
		if ( ! empty( $state['shrunk'] ) && $now - ( $state['waits_since'] ?? $now ) < BusyFiles::LONGEST_WAIT ) {
			if ( ! isset( $state['waits_since'] ) ) {
				$state['waits_since'] = $now;
				$this->save( $state );
			}
			BusyFiles::pause( BusyFiles::LOOK_AGAIN );
			throw new IncompleteWork( 'package', array() );
		}
	}

	/**
	 * Copy carried files once more as long as a request that had them open when their folder moved goes on writing.
	 *
	 * Nobody can open them by their path any more, so they come to rest. Many plugins empty a file and fill it again: a
	 * copy from in between would leave live with a cut file.
	 *
	 * @param array<string,mixed>    $state Transaction.
	 * @phpstan-param State $state
	 * @param array<string,string[]> $busy Portable paths of the carried files by package.
	 * @throws SourceChanged When they do not come to rest, so the old folders come back with them.
	 */
	private function finish_writes( array &$state, array $busy ): void {
		$busy = array_filter( $busy );
		for ( $round = 1; array() !== $busy; $round++ ) {
			BusyFiles::pause( BusyFiles::REST );
			$fresh = array();
			foreach ( $state['renames'] as $rename ) {
				$fresh = array_merge( $fresh, $this->carry( $state, $rename, $rename['old'], $busy[ $rename['target'] ] ?? array(), true ) );
			}
			if ( array() === $fresh ) {
				return;
			}
			if ( $round >= BusyFiles::ROUNDS ) {
				$this->changed( $fresh[0], 'A file of the destination package did not come to rest.', PackageJournal::TRY_AGAIN );
			}
		}
	}

	/**
	 * The transaction with what was carried since its inventory.
	 *
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 * @return array<string,mixed>
	 * @phpstan-return State
	 */
	private static function with_carried( array $state ): array {
		/**
		 * BusyFiles only changes two lists of it.
		 *
		 * @var State $with
		 */
		$with = BusyFiles::over( $state );
		return $with;
	}

	/**
	 * Make the folders of a build that its package got since the inventory, as open as those.
	 *
	 * @param string $like Portable folder of the package.
	 * @param string $dir  Absolute folder of the build.
	 * @param string $root Portable folder of the whole package.
	 */
	private function make_folders_like( string $like, string $dir, string $root ): void {
		if ( null !== $this->site->fs()->stat( $dir ) ) {
			return;
		}
		if ( strlen( $like ) > strlen( $root ) ) {
			$this->make_folders_like( dirname( $like ), dirname( $dir ), $root );
		}
		$absolute = $this->absolute( $like );
		$folder   = FileRights::with_group( $absolute );
		if ( null === $folder ) {
			$this->site->fs()->mkdir_p( $dir );
			return;
		}
		FileRights::make_folder( $this->site->fs(), $dir, $folder[0] | 0700, $folder[1], FileRights::hands_on( $absolute ) );
	}

	/**
	 * Name the files of the site that something wrote over right after the switch (PackageCleanup::written_over()).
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
		self::warn( $job, sprintf( $text, self::names( $files ) ) );
	}

	/**
	 * Say that the site's own version of files both sites wrote was kept, when it moved on after the review.
	 *
	 * @param array<string,mixed> $state Transaction.
	 * @param Job                 $job   Job.
	 */
	private function name_replaced( array $state, Job $job ): void {
		$files = array_values( array_unique( array_map( 'strval', (array) ( $state['replaced'] ?? array() ) ) ) );
		if ( array() === $files ) {
			return;
		}
		$text = function_exists( '__' )
			/* translators: %s: list of files, such as "plugins/shop/data.json, plugins/shop/log.txt". */
			? __( 'A plugin or theme went on writing these files after the review, and the version you chose took their place: %s. StageBridge keeps copies of the replaced ones for a while in its private folder on the server.', 'stagebridge' )
			: 'A plugin or theme went on writing these files after the review, and the version you chose took their place: %s. StageBridge keeps copies of the replaced ones for a while in its private folder on the server.';
		self::warn( $job, sprintf( $text, self::names( $files ) ) );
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
	 * Paths for a person to read.
	 *
	 * @param string[] $paths Portable paths.
	 */
	private static function names( array $paths ): string {
		return (string) preg_replace( '/\p{C}/u', '?', PortableName::shown( implode( ', ', $paths ) ) );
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
				$state['carried'] = $this->carried;
				$state['seen']    = $this->seen;
				$state            = self::with_carried( $state );
				$known            = $this->carried;
				try {
					$this->moved_aside( $state );
				} finally {
					if ( $state['carried'] !== $known || ( $state['changed_file'] ?? '' ) !== $this->changed_file ) {
						// Before anything new is in place: the clean up tells by it what is the site's own.
						$state['changed_file'] = $this->changed_file;
						$this->save( $state );
					}
				}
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
			if ( 'rolled_back' !== ( $receipt['phase'] ?? '' ) || ( PackageJournal::may_start_again( $receipt ) && ! $e instanceof SourceChanged ) ) {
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
		$folders = array();
		$made    = array();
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
			$given_up = null !== $current && BusyFiles::is_given_up( $item, $path, $undo ) && (int) $this->adapter->size_of( FileAdapter::key_for( $path ) ) <= BusyFiles::MAX_BYTES;
			if ( $given_up ) {
				$state['given_up'][ $path ] = null;
				$expected                   = $current;
			}
			if ( $current !== $expected && $undo ) {
				$this->changed( $path, 'The destination package changed after review.' );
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
						if ( ! BusyFiles::is_data( $path ) || $payload['size'] > BusyFiles::MAX_BYTES ) {
							throw new SourceChanged( 'The source package changed after review.' );
						}
						$this->at_rest( $path, $payload['hash'], $state );
						$state['read_again'][ $path ] = $payload; // Written on at every visit there. The build copies it whole.
					}
				}
			}
			if ( $undo && null === $target ) {
				// The folders the deployment made for this file go with it when nothing else is in them (inventory()).
				$made += array_fill_keys( array_slice( self::folders_above( $path, $package ), 0, (int) ( $item->plan[ CheckpointEntry::MADE_FOLDERS ] ?? 0 ) ), true );
			} elseif ( ! $undo && Action::CREATE === $item->action ) {
				$this->record_folders( $item, $path, $package, $folders, $jobs );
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
		if ( array() !== $made ) {
			$state['undo_folders'] = array_map( 'strval', array_keys( $made ) );
		}
		return $state;
	}

	/**
	 * Folders above a file inside its package, the nearest first and the package folder last.
	 *
	 * @param string $path    Portable path.
	 * @param string $package Its plugin or theme.
	 * @return list<string>
	 */
	private static function folders_above( string $path, string $package ): array {
		$folders = array();
		$folder  = dirname( $path );
		while ( $folder === $package || 0 === strpos( $folder, $package . '/' ) ) {
			$folders[] = $folder;
			$folder    = dirname( $folder );
		}
		return $folders;
	}

	/**
	 * Record on a file this job creates how many folders right above it the job makes, for Undo.
	 *
	 * Only the first file of a new folder carries the count, so an update that adds many files saves few items.
	 *
	 * @param JobItem             $item    Create item.
	 * @param string              $path    Portable path.
	 * @param string              $package Its plugin or theme.
	 * @param array<string, bool> $folders Folders looked at before: those the job makes, already carried by a file.
	 * @param JobStore            $jobs    Items.
	 */
	private function record_folders( JobItem $item, string $path, string $package, array &$folders, JobStore $jobs ): void {
		$count = 0;
		$new   = false;
		foreach ( self::folders_above( $path, $package ) as $folder ) {
			if ( ! isset( $folders[ $folder ] ) ) {
				if ( null !== $this->site->fs()->stat( $this->absolute( $folder ) ) ) {
					break;
				}
				$folders[ $folder ] = true;
				$new                = true;
			}
			++$count;
		}
		$count = $new ? $count : 0;
		if ( (int) ( $item->result[ CheckpointEntry::MADE_FOLDERS ] ?? 0 ) === $count ) {
			return;
		}
		unset( $item->result[ CheckpointEntry::MADE_FOLDERS ] );
		if ( $count > 0 ) {
			$item->result[ CheckpointEntry::MADE_FOLDERS ] = $count;
		}
		$jobs->save_item( $item );
	}

	/**
	 * Leave out of the build the folders the undone deployment made, when nothing is left in them.
	 *
	 * A folder that holds a file, or a folder the deployment did not make, stays.
	 *
	 * @param array<string,mixed> $state Complete inventory.
	 * @phpstan-param State $state
	 */
	private static function leave_out_made_folders( array &$state ): void {
		$made = array_fill_keys( $state['undo_folders'] ?? array(), true );
		unset( $state['undo_folders'] );
		if ( array() === $made ) {
			return;
		}
		$used = array();
		foreach ( array_merge( array_keys( $state['files'] ), array_diff( $state['directories'], array_keys( $made ) ) ) as $path ) {
			$path = (string) $path;
			foreach ( self::folders_above( $path, Packages::of( $path ) ) as $folder ) {
				if ( isset( $used[ $folder ] ) ) {
					break;
				}
				$used[ $folder ] = true;
			}
		}
		$state['directories'] = array_values(
			array_filter(
				$state['directories'],
				static function ( string $path ) use ( $made, $used ): bool {
					return ! isset( $made[ $path ] ) || isset( $used[ $path ] );
				}
			)
		);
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
	 * @param bool                $live  Whether the package is on live, not on staging.
	 * @phpstan-param State $state
	 * @throws PackageFailure When a file has a name StageBridge cannot keep.
	 * @throws UnsafePath When a package contains excluded or special files.
	 */
	private function inventory( array &$state, bool $live ): void {
		$fs = $this->site->fs();
		while ( array() !== $state['pending'] ) {
			$this->pause();
			$path     = $state['pending'][ count( $state['pending'] ) - 1 ];
			$absolute = $this->absolute( $path );
			$stat     = $fs->stat( $absolute );
			if ( null !== $stat && $stat->is_file() ) {
				// Nothing of a file given up in the review goes into the new folder: capture() reads it for its copy.
				$payload = array_key_exists( $path, $state['given_up'] ?? array() ) ? $this->local_payload( $path, $state ) : $this->inventoried( $path, $stat, $state );
				if ( null === $payload ) {
					// It keeps changing: the last check finds it as a new file and carries it.
					$state['carried'][ $path ] = null;
					$state['seen'][ $path ]    = $stat->size();
					array_pop( $state['pending'] );
					$this->budget->charge( 1 );
					continue;
				}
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
					$name = PortableName::encode( $name );
					try {
						$state['pending'][] = PathGuard::normalize( $path . '/' . $name );
					} catch ( UnsafePath $unsafe ) {
						if ( 1 !== preg_match( '/[\x00-\x1F\x7F\\\\]/', $name ) ) {
							throw $unsafe;
						}
						throw self::bad_name( $path . '/' . $name, $live ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
					}
				}
			}
			$this->budget->charge( 1 );
		}
		self::leave_out_made_folders( $state );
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
	 * Names the file whose name stopped the package, and says what to do about it.
	 *
	 * @param string $path Path with a name no portable path can hold, such as one with a backslash.
	 * @param bool   $live Whether the file is on live.
	 */
	private static function bad_name( string $path, bool $live ): PackageFailure {
		// A control character shows as "?", a backslash as itself.
		$shown = PortableName::shown( (string) preg_replace( '/[\x00-\x1F\x7F]/', '?', $path ) );
		if ( $live ) {
			/* translators: %s: file path inside wp-content, for example plugins/my-plugin/css\style.css. */
			$text = function_exists( '__' ) ? __( 'On live, the name of this file or folder has a character StageBridge cannot use, such as a backslash: %s. Rename or delete it there, then start again.', 'stagebridge' ) : 'On live, the name of this file or folder has a character StageBridge cannot use, such as a backslash: %s. Rename or delete it there, then start again.';
		} else {
			/* translators: %s: file path inside wp-content, for example plugins/my-plugin/css\style.css. */
			$text = function_exists( '__' ) ? __( 'On staging, the name of this file or folder has a character StageBridge cannot use, such as a backslash: %s. Rename or delete it there, then start again.', 'stagebridge' ) : 'On staging, the name of this file or folder has a character StageBridge cannot use, such as a backslash: %s. Rename or delete it there, then start again.';
		}
		return new PackageFailure( sprintf( $text, $shown ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
	}

	/**
	 * What the inventory notes of a file, or null for a data file that changes faster than it can be read.
	 *
	 * @param string              $path  Destination path.
	 * @param FileStat            $stat  Its state.
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 * @return array<string,mixed>|null
	 * @throws IncompleteWork When a large file needs another request.
	 * @throws \RuntimeException When a file that must hold still is gone.
	 */
	private function inventoried( string $path, FileStat $stat, array &$state ): ?array {
		if ( null !== $this->site->exclusions()->reason( $path, false ) ) {
			return $this->local_payload( $path, $state );
		}
		$busy = BusyFiles::may_change( $path, $state );
		if ( $busy && ( $state['hashing'][0] ?? null ) === $path && $stat->signature() !== $state['hashing'][1] ) {
			unset( $state['hashing'] );
			return null; // Changed between two requests that read it: it would be read from the start for ever.
		}
		try {
			$payload = $this->adapter->export( FileAdapter::key_for( $path ) );
		} catch ( IncompleteWork $pause ) {
			if ( $busy ) {
				$state['hashing'] = array( $path, $stat->signature() );
			}
			throw $pause;
		} catch ( \RuntimeException $gone ) {
			if ( $busy ) {
				return null; // Removed, or cut while it was read.
			}
			throw $gone;
		}
		unset( $state['hashing'] );
		return $payload;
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
			if ( array_key_exists( $path, $state['given_up'] ?? array() ) && isset( $items[ $path ] ) ) {
				$this->capture_given_up( $path, $items[ $path ], $job, $jobs, $recovery, $state );
				$state['captured'][ $path ] = true;
				$this->budget->charge( 1 );
				continue;
			}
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
	 * Keep a copy of a data file the review gave up, as it is now: its plugin goes on writing in it. Undo puts this
	 * copy back. What is written after it is kept when the old folder is removed (remove_old_tree()).
	 *
	 * @param string              $path     Portable path.
	 * @param JobItem             $item     Its item.
	 * @param Job                 $job      Job.
	 * @param JobStore            $jobs     Items.
	 * @param RecoveryStore       $recovery Recovery payloads.
	 * @param array<string,mixed> $state    Transaction.
	 * @phpstan-param State $state
	 * @throws IncompleteWork When another request is needed.
	 * @throws \RuntimeException When it cannot be read.
	 */
	private function capture_given_up( string $path, JobItem $item, Job $job, JobStore $jobs, RecoveryStore $recovery, array &$state ): void {
		$undo = Rollback::JOB_TYPE === $job->job_type;
		if ( isset( $item->result['recovery_ref'] ) ) {
			// Copied by a request that died before it noted so.
			$payload = $recovery->load( (string) $item->result['recovery_ref'] )['payload'];
		} else {
			$payload = array_diff_key( $state['before'][ $path ], array_flip( array( 'signature', 'retire_signature' ) ) );
			for ( $try = 1; ; $try++ ) {
				try {
					$material = $this->adapter->preserve( FileAdapter::key_for( $path ), $item->operation_id, true );
					break;
				} catch ( IncompleteWork $pause ) {
					$this->not_for_ever( $path, $state );
					throw $pause;
				} catch ( \RuntimeException $cut ) {
					if ( null === $this->adapter->size_of( FileAdapter::key_for( $path ) ) ) {
						throw $cut;
					}
					if ( $try >= 5 ) {
						// Written in so often that no copy could be made yet. The site goes on as it is meanwhile.
						$this->not_for_ever( $path, $state );
						BusyFiles::pause( BusyFiles::LOOK_AGAIN );
						throw new IncompleteWork( 'package', array() );
					}
				}
			}
			$payload['size']                        = $material['size'];
			$payload['hash']                        = $material['hash'];
			$payload[ Executor::RECOVERY_MATERIAL ] = $material;
			$item->result['recovery_ref']           = $recovery->capture( $item->operation_id, $item->type, $item->uuid, $payload );
			if ( ! $undo ) {
				$plain = $payload;
				unset( $plain[ Executor::RECOVERY_MATERIAL ] );
				$item->result['checkpoint_fingerprint'] = Fingerprint::of( $plain );
			}
			$jobs->save_item( $item );
		}
		unset( $payload[ Executor::RECOVERY_MATERIAL ] );
		$state['given_up'][ $path ] = $payload;
		$state['before'][ $path ]   = $payload;
		if ( Fingerprint::of( $payload ) !== $item->plan_string( $undo ? 'current_fingerprint' : 'destination_fingerprint' ) ) {
			$state['replaced'][] = $path;
		}
	}

	/**
	 * End a job that a file which never holds still would keep waiting for ever.
	 *
	 * @param string              $path  Portable path.
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 */
	private function not_for_ever( string $path, array &$state ): void {
		$now                          = (int) $this->site->fs_clock()->now();
		$state['slow_since'][ $path ] = $state['slow_since'][ $path ] ?? $now;
		if ( $now - $state['slow_since'][ $path ] >= BusyFiles::LONGEST_WAIT ) {
			$this->changed( $path, 'A package file did not hold still.' );
		}
	}

	/**
	 * Whether a file of the other site stayed as it is for a moment, so it is not half of one still being written. One that
	 * is written at every visit there never does: then it is taken as it is after a while.
	 *
	 * @param string              $path  Portable path.
	 * @param string              $hash  What it holds now.
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 */
	private function at_rest( string $path, string $hash, array &$state ): bool {
		$now = (int) $this->site->fs_clock()->now();
		if ( ( $state['same_since'][ $path ][0] ?? null ) !== $hash ) {
			$state['same_since'][ $path ] = array( $hash, $now );
		}
		if ( $now - $state['same_since'][ $path ][1] >= BusyFiles::SETTLED ) {
			return true;
		}
		$state['looked_since'] = $state['looked_since'] ?? $now;
		return $now - $state['looked_since'] >= BusyFiles::LONG_LOOK;
	}

	/**
	 * Refuse a package that got another version on the other site after the review. Its data files are taken in their newest
	 * state, so they would arrive beside the code of the version before. An update always changes a file with a header.
	 *
	 * @param array<string,mixed> $state   Transaction.
	 * @phpstan-param State $state
	 * @param Job                 $job     Job.
	 * @param JobStore            $jobs    Items.
	 * @param SyncContext         $context Sites.
	 * @throws SourceChanged When it did.
	 */
	private function same_version( array $state, Job $job, JobStore $jobs, SyncContext $context ): void {
		$packages = array();
		foreach ( array_keys( $state['read_again'] ?? array() ) as $path ) {
			$packages[ Packages::of( (string) $path ) ] = true;
		}
		$heads = array();
		foreach ( $state['files'] as $path => $entry ) {
			$package = Packages::of( $path );
			if ( isset( $packages[ $package ] ) && $entry['local'] && dirname( $path ) === $package && ( '.php' === substr( $path, -4 ) || 'style.css' === basename( $path ) ) ) {
				$heads[ $path ] = true;
			}
		}
		if ( array() === $heads ) {
			return;
		}
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, array(), array( FileAdapter::TYPE ) ) as $item ) {
			// Different at the review already: the person saw it.
			$key = $item->plan_string( 'destination_key' ) ?? $item->plan_string( 'source_key' );
			unset( $heads[ null === $key ? '' : (string) $this->adapter->path_of( $key ) ] );
		}
		$source = $context->source()->adapter( FileAdapter::TYPE );
		foreach ( array_keys( $heads ) as $path ) {
			$there = $source->fingerprint( FileAdapter::key_for( $path ) );
			if ( null !== $there && $there !== $this->adapter->fingerprint( FileAdapter::key_for( $path ) ) ) {
				throw new SourceChanged( 'The source package changed after review.' );
			}
		}
	}

	/**
	 * Copy a data file its plugin keeps writing on the other site into the build, as it is at one moment there.
	 *
	 * Each try reads its hash first and then its bytes. When both agree the copy is whole. A file that is smaller than it
	 * was may be emptied to be written anew by a request that is still at it, so it is given time as the site's own ones are.
	 *
	 * @param string              $path    Portable path.
	 * @param string              $target  Absolute file in the build.
	 * @param Job                 $job     Job.
	 * @param SyncContext         $context Sites.
	 * @param array<string,mixed> $state   Transaction.
	 * @phpstan-param State $state
	 * @return array<string,mixed> What the build has now.
	 * @throws IncompleteWork When another request is needed.
	 * @throws SourceChanged When the file is gone there, too large, or never holds still.
	 */
	private function copy_moving_source( string $path, string $target, Job $job, SyncContext $context, array &$state ): array {
		$this->copier->discard( $target, 'package:' . $job->operation_id . ':' . $path );
		$source  = $context->source()->adapter( FileAdapter::TYPE );
		$adapter = $this->adapter;
		$now     = (int) $this->site->fs_clock()->now();
		$entry   = $state['files'][ $path ];
		$size    = 0;
		for ( $try = 0; $try < 5; $try++ ) {
			try {
				$payload = $source->export( FileAdapter::key_for( $path ) );
				$size    = (int) $payload['size'];
				if ( $size > BusyFiles::MAX_BYTES ) {
					break;
				}
				$whole                   = max( $size, $state['whole'][ $path ] ?? (int) ( $entry['payload']['size'] ?? 0 ), (int) ( $state['before'][ $path ]['size'] ?? 0 ), 1 );
				$state['whole'][ $path ] = $whole;
				if ( $size < $whole ) {
					$state['cut_since'][ $path ] = $state['cut_since'][ $path ] ?? $now;
					if ( $now - $state['cut_since'][ $path ] < BusyFiles::patience( $size, $whole ) ) {
						BusyFiles::pause( BusyFiles::LOOK_AGAIN );
						throw new IncompleteWork( 'package', array() );
					}
				} else {
					unset( $state['cut_since'][ $path ] );
				}
				$this->site->fs()->delete( $target );
				$hash = $this->copier->copy_at_once(
					static function ( int $offset, int $length ) use ( $adapter, $payload ): string {
						return $adapter->package_bytes( $payload, $offset, $length );
					},
					$size,
					$target
				);
				if ( $hash === $payload['hash'] ) {
					// A write takes a moment, so a cut file is longer at one of the next looks.
					for ( $look = 0; $look < BusyFiles::LOOKS; $look++ ) {
						BusyFiles::pause( BusyFiles::BLINK );
						$later = (int) $source->export( FileAdapter::key_for( $path ) )['size'];
						if ( $later > $size ) {
							$state['whole'][ $path ] = max( $whole, $later );
							continue 2;
						}
					}
					if ( ! $this->at_rest( $path, $payload['hash'], $state ) ) {
						BusyFiles::pause( BusyFiles::LOOK_AGAIN );
						throw new IncompleteWork( 'package', array() );
					}
					unset( $state['slow_since'][ $path ] );
					$state['read_again'][ $path ] = $payload;
					$state['settled'][ $path ]    = true;
					$entry['payload']             = $payload;
					$state['files'][ $path ]      = $entry;
					return $payload;
				}
			} catch ( IncompleteWork $pause ) {
				$this->not_for_ever( $path, $state );
				throw $pause;
			} catch ( \RuntimeException $cut ) {
				unset( $cut ); // Removed or cut while it was read.
			}
		}
		if ( null === $source->fingerprint( FileAdapter::key_for( $path ) ) || $size > BusyFiles::MAX_BYTES ) {
			throw new SourceChanged( 'A package file changed during preparation.' );
		}
		$this->not_for_ever( $path, $state );
		BusyFiles::pause( BusyFiles::LOOK_AGAIN );
		throw new IncompleteWork( 'package', array() );
	}

	/**
	 * Note on the items what was copied of the files that moved on (copy_moving_source()): the baseline and Undo go by it.
	 *
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 * @param Job                 $job   Job.
	 * @param JobStore            $jobs  Items.
	 */
	private function note_read_again( array $state, Job $job, JobStore $jobs ): void {
		foreach ( $this->file_items( $job, $jobs, array_keys( $state['read_again'] ?? array() ) ) as $path => $item ) {
			$copied = Fingerprint::of( $state['read_again'][ $path ] );
			if ( $copied !== $item->plan_string( 'source_fingerprint' ) ) {
				$item->plan['source_fingerprint'] = $copied;
				$jobs->save_item( $item );
			}
		}
	}

	/**
	 * Mark the data files the switch put in place, so a visit since is no change that stops their items.
	 *
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 * @param Job                 $job   Job.
	 * @param JobStore            $jobs  Items.
	 */
	private function mark_placed( array $state, Job $job, JobStore $jobs ): void {
		$placed = array();
		foreach ( $state['files'] as $path => $entry ) {
			if ( ! $entry['local'] && BusyFiles::is_data( $path ) ) {
				$placed[] = $path;
			}
		}
		foreach ( $this->file_items( $job, $jobs, $placed ) as $item ) {
			if ( empty( $item->result[ BusyFiles::PLACED ] ) ) {
				$item->result[ BusyFiles::PLACED ] = true;
				$jobs->save_item( $item );
			}
		}
	}

	/**
	 * Items of a job that wait to be run, for some files.
	 *
	 * @param Job      $job   Job.
	 * @param JobStore $jobs  Items.
	 * @param string[] $paths Portable paths.
	 * @return array<string, JobItem> By path.
	 */
	private function file_items( Job $job, JobStore $jobs, array $paths ): array {
		$items = array();
		if ( array() === $paths ) {
			return $items;
		}
		$paths = self::as_set( $paths );
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, ItemStatus::RUNNABLE, array( FileAdapter::TYPE ) ) as $item ) {
			$key  = $item->plan_string( 'destination_key' ) ?? $item->plan_string( 'source_key' );
			$path = null === $key ? null : $this->adapter->path_of( $key );
			if ( null !== $path && isset( $paths[ $path ] ) ) {
				$items[ $path ] = $item;
			}
		}
		return $items;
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
	 * @throws IncompleteWork When another request is needed.
	 * @throws \RuntimeException When a file cannot be read.
	 */
	private function recheck( array &$state, Job $job, JobStore $jobs, RecoveryStore $recovery, SyncContext $context ): void {
		$this->rechecked    = array();
		$this->restless     = array();
		$this->reviewed     = array();
		$this->changed_file = '';
		$busy               = array();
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
				if ( null !== $built && isset( $carried['signature'] ) && $carried['signature'] !== $built->signature() ) {
					// Changed while a switch that was rolled back had it live.
					PackageCleanup::store( $this->site, $build, $path, $this->journal );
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
			foreach ( array_merge( array_diff( $actual, $expected ), array_diff( $expected, $actual ) ) as $path ) {
				if ( array_key_exists( $path, $state['given_up'] ?? array() ) ) {
					continue; // Removed by its plugin since the copy of it was made.
				}
				if ( ! BusyFiles::may_change( $path, $state ) ) {
					$this->changed( $path, 'Files were added or removed from the destination package during preparation.' );
				}
				$busy[ $rename['target'] ][ $path ] = true;
			}
		}
		// What changed once changes again: carried anew each time.
		foreach ( array_keys( $state['carried'] ?? array() ) as $path ) {
			$busy[ Packages::of( $path ) ][ $path ] = true;
		}
		foreach ( $state['before'] as $path => $payload ) {
			unset( $payload['retire_signature'] );
			if ( null !== $this->site->exclusions()->reason( $path, false ) || isset( $busy[ Packages::of( $path ) ][ $path ] ) || array_key_exists( $path, $state['given_up'] ?? array() ) ) {
				continue;
			}
			$stat = $this->site->fs()->stat( $this->absolute( $path ) );
			if ( isset( $state['before'][ $path ]['retire_signature'] ) && ( null === $stat || $stat->signature() !== $state['before'][ $path ]['retire_signature'] ) && BusyFiles::may_change( $path, $state ) ) {
				$busy[ Packages::of( $path ) ][ $path ] = true; // Not read for a guess: it may be large and change again.
				continue;
			}
			try {
				$changed = isset( $payload['signature'] ) ? null === $stat || $stat->signature() !== $payload['signature'] : $this->adapter->fingerprint( FileAdapter::key_for( $path ) ) !== Fingerprint::of( $payload );
			} catch ( IncompleteWork $pause ) {
				throw $pause;
			} catch ( \RuntimeException $cut ) {
				if ( ! BusyFiles::may_change( $path, $state ) ) {
					throw $cut;
				}
				$changed = true; // Cut or removed while it was read.
			}
			if ( $changed || null === $stat ) {
				if ( BusyFiles::may_change( $path, $state ) ) {
					$busy[ Packages::of( $path ) ][ $path ] = true;
					continue;
				}
				$this->changed( $path, 'The destination package changed during preparation.' );
			}
			$this->rechecked[ $path ] = $stat->signature();
		}
		$this->busy = $busy;
		$undo       = Rollback::JOB_TYPE === $job->job_type;
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, ItemStatus::RUNNABLE ) as $item ) {
			if ( FileAdapter::TYPE !== $item->type ) {
				continue;
			}
			$key  = $item->plan_string( 'destination_key' ) ?? $item->plan_string( 'source_key' );
			$path = null === $key ? null : $this->adapter->path_of( $key );
			if ( null === $path || ! in_array( Packages::of( $path ), array_column( $state['renames'], 'target' ), true ) ) {
				continue;
			}
			if ( BusyFiles::is_kept( $item, $path ) ) {
				continue; // Carried like every other data file of the site.
			}
			$this->reviewed[ $path ] = true;
			if ( array_key_exists( $path, $state['given_up'] ?? array() ) ) {
				continue;
			}
			$now = $this->adapter->fingerprint( FileAdapter::key_for( $path ) );
			// A file plan() found already at the reviewed source version stays runnable for the executor to commit as the same.
			if ( $now !== $item->plan_string( $undo ? 'current_fingerprint' : 'destination_fingerprint' ) && ( $undo || $now !== $item->plan_string( 'source_fingerprint' ) ) ) {
				$this->changed( $path, 'The destination package changed after review.' );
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
		$this->same_version( $state, $job, $jobs, $context );
		$source = $context->source()->adapter( FileAdapter::TYPE );
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, ItemStatus::RUNNABLE ) as $item ) {
			if ( FileAdapter::TYPE !== $item->type ) {
				continue;
			}
			$key  = $item->plan_string( 'source_key' ) ?? $context->source()->identities()->local_key_for( $item->uuid );
			$path = null === $key ? null : $this->adapter->path_of( $key );
			if ( null !== $path && ( BusyFiles::is_kept( $item, $path ) || ( isset( $state['files'][ $path ] ) && ! $state['files'][ $path ]['local'] && BusyFiles::is_data( $path ) ) ) ) {
				continue; // The build has it whole. What its plugin writes there since comes with the next job.
			}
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
	 * unchanged (only_moved() for a plugin of one file), or the switch is rolled back and the save stays on live. Data
	 * files the plugin itself keeps writing are copied into the new folder once more instead (BusyFiles). Excluded files are left out as in
	 * recheck(): logs grow all the time, and secrets are carried by PackageCleanup::retire(). A non-regular file in an
	 * old folder throws UnsafePath (check_tree()), which rolls back too.
	 *
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 * @throws SourceChanged When another file of an old folder was added, removed or changed since recheck().
	 */
	private function moved_aside( array &$state ): void {
		$nonsecret = static function ( string $path ): bool {
			return Exclusions::SECRET !== Exclusions::defaults()->reason( $path, false );
		};
		$last      = array();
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
			$busy     = array();
			foreach ( array_merge( array_diff( $actual, $expected ), array_diff( $expected, $actual ) ) as $path ) {
				if ( array_key_exists( $path, $state['given_up'] ?? array() ) ) {
					continue;
				}
				if ( ! BusyFiles::may_change( $path, $state, $this->reviewed ) ) {
					$this->changed( $path, 'Files were added to or removed from the destination package while it was switched.' );
				}
				$busy[ $path ] = true;
			}
			foreach ( array_keys( $this->carried + $this->restless ) as $path ) {
				if ( Packages::of( $path ) === $target ) {
					$busy[ $path ] = true;
				}
			}
			foreach ( $this->rechecked as $path => $signature ) {
				if ( Packages::of( $path ) !== $target || isset( $busy[ $path ] ) ) {
					continue;
				}
				$stat = $this->site->fs()->stat( $this->absolute( $rename['old'] . substr( $path, strlen( $target ) ) ) );
				if ( null === $stat || ( $stat->signature() !== $signature && ! ( $path === $target && $this->only_moved( $rename['old'], $signature, (string) ( $state['before'][ $path ]['hash'] ?? '' ) ) ) ) ) {
					if ( ! BusyFiles::may_change( $path, $state, $this->reviewed ) ) {
						$this->changed( $path, 'The destination package changed while it was switched.' );
					}
					$busy[ $path ] = true;
				}
			}
			$last[ $target ] = array_map( 'strval', array_keys( $busy ) );
			$this->carry( $state, $rename, $rename['old'], $last[ $target ], true );
		}
		$this->finish_writes( $state, $last );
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
				$name  = PortableName::encode( $name );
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
				$name = PortableName::encode( $name );
				$this->remove_old_tree( $path . '/' . $name, $target . '/' . $name, $state );
			}
			if ( ! $fs->remove_empty_dir( $absolute ) ) {
				throw new SourceChanged( 'New destination data remains in the old package folder; keep it for recovery.' );
			}
		} elseif ( $stat->is_file() ) {
			if ( $this->is_replaced( $target, $absolute, $state ) ) {
				// Written by a request that still had it open. Noted first, so a request that dies here still names it.
				$state['replaced'][] = $target;
				$this->save( $state );
			}
			$noted = in_array( $target, $state['written_over'] ?? array(), true );
			$over  = $noted || PackageCleanup::written_over( $this->site, $absolute, $stat, $target, $state, $this->policy->chunk_bytes() );
			try {
				if ( $over && ! $noted ) {
					// Noted first, so a request that dies here still names it.
					$state['written_over'][] = $target;
					$this->save( $state );
				}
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
	 * Note the files given up in the review that their plugin wrote in after the copy of them was made.
	 *
	 * @param array<string,mixed> $state Transaction.
	 * @phpstan-param State $state
	 */
	private function note_replaced( array &$state ): void {
		$found = array();
		foreach ( $state['renames'] as $rename ) {
			foreach ( array_keys( $state['given_up'] ?? array() ) as $path ) {
				$path = (string) $path;
				if ( Packages::of( $path ) === $rename['target'] && $this->is_replaced( $path, $this->absolute( $rename['old'] . substr( $path, strlen( $rename['target'] ) ) ), $state ) ) {
					$found[] = $path;
				}
			}
		}
		if ( array() !== $found ) {
			$state['replaced'] = array_merge( $state['replaced'] ?? array(), $found );
			$this->save( $state );
		}
	}

	/**
	 * Whether a file of an old folder was given up in the review, is not named yet, and is not as in the copy made of it.
	 *
	 * @param string              $path     Portable path it had.
	 * @param string              $absolute Where it is.
	 * @param array<string,mixed> $state    Transaction.
	 * @phpstan-param State $state
	 */
	private function is_replaced( string $path, string $absolute, array $state ): bool {
		if ( empty( $state['given_up'][ $path ] ) || in_array( $path, $state['replaced'] ?? array(), true ) ) {
			return false;
		}
		$stat = $this->site->fs()->stat( $absolute );
		return null !== $stat && $stat->is_file() && ! $this->holds( $absolute, $stat, $state['given_up'][ $path ] );
	}

	/**
	 * Whether a file holds what a payload says.
	 *
	 * @param string              $absolute Absolute file.
	 * @param FileStat            $stat     Its state.
	 * @param array<string,mixed> $payload  Payload.
	 */
	private function holds( string $absolute, FileStat $stat, array $payload ): bool {
		if ( $stat->size() !== (int) $payload['size'] ) {
			return false;
		}
		$hashes = array();
		$chunk  = $this->policy->chunk_bytes();
		$limit  = max( 1, $stat->size() );
		for ( $offset = 0; $offset < $limit; $offset += $chunk ) {
			$hashes[] = ContentHash::chunk( $this->site->fs()->read( $absolute, $offset, min( $chunk, $stat->size() - $offset ) ) );
		}
		return ContentHash::of_chunks( $hashes ) === $payload['hash'];
	}

	/**
	 * Remove the built folder of a switch that was rolled back, and keep what someone changed in it while it was live.
	 * What cannot be kept now stays where it is, for the clean up (PackageCleanup::collect()): the job still ends.
	 *
	 * @param array<string,mixed> $rename Rename.
	 * @phpstan-param Rename $rename
	 * @param array<string,mixed> $state  Preparation.
	 * @param Job                 $job    Job.
	 * @param JobStore            $jobs   Saves the names of what was kept.
	 * @throws IncompleteWork When the budget is spent.
	 */
	private function discard( array $rename, array $state, Job $job, JobStore $jobs ): void {
		$state['chunk_bytes'] = $this->policy->chunk_bytes();
		try {
			PackageCleanup::discard(
				$this->site,
				$rename['build'],
				$rename['target'],
				$this->journal,
				$state,
				function ( int $bytes ): void {
					$this->pause();
					$this->budget->charge( $bytes );
				},
				static function ( string $path ) use ( $job, $jobs ): void {
					self::name_set_aside( array( $path ), $job );
					$job->metrics['package_late_files'] = 'Late package files were preserved in protected storage.';
					$jobs->save( $job );
				}
			);
		} catch ( IncompleteWork $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			$job->metrics['package_cleanup_retry_admin'] = FailureDetails::clean( $e->getMessage() );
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
				$name = PortableName::encode( $name );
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
