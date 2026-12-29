<?php
/**
 * Expired package preparation and executable sibling cleanup.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Kernel\Jobs\FailureDetails;

use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/** No visitor scans: called by the coordinator and existing daily cleanup. */
final class PackageCleanup {

	/**
	 * Load the immutable inventory separately from the compact progress cursor.
	 *
	 * @param FileSite            $site Destination.
	 * @param array<string,mixed> $state Cursor.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When the immutable inventory is missing.
	 */
	public static function expand( FileSite $site, array $state ): array {
		if ( ! isset( $state['map'] ) ) {
			return $state;
		}
		$map = $site->storage()->read_json( $site->storage()->path( ProtectedStorage::AREA_JOBS, (string) $state['map'] ) );
		if ( null === $map ) {
			throw new \RuntimeException( 'The package inventory is missing and needs attention.' );
		}
		return BusyFiles::over( $state + $map );
	}

	/**
	 * Retire any leftover preparation after cancellation, using normal lock checks.
	 *
	 * @param FileSite                                $site Destination.
	 * @param \StageBridge\Kernel\Jobs\Job            $job Cancelled job.
	 * @param \StageBridge\Kernel\Leases\LeaseManager $leases Coordinator leases.
	 * @param \StageBridge\Kernel\Contracts\JobStore  $jobs Coordinator jobs.
	 */
	public static function cancelled( FileSite $site, \StageBridge\Kernel\Jobs\Job $job, \StageBridge\Kernel\Leases\LeaseManager $leases, \StageBridge\Kernel\Contracts\JobStore $jobs ): void {
		if ( 'cancelled' !== $job->status ) {
			return;
		}
		$storage = $site->storage();
		$file    = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'packages:' . $job->operation_id, 'json' ) );
		$state   = $storage->read_json( $file );
		if ( null === $state ) {
			self::collect( $site, $leases, $jobs );
			return;
		}
		$state['expires_at'] = 1;
		$storage->write_json( $file, $state );
		self::collect( $site, $leases, $jobs );
	}

	/**
	 * Remove expired preparations only when no pending receipt references them.
	 * Unreadable job records stop cleanup conservatively: they may be journals.
	 *
	 * @param FileSite                                     $site Destination.
	 * @param \StageBridge\Kernel\Leases\LeaseManager|null $leases Coordinator job leases.
	 * @param \StageBridge\Kernel\Contracts\JobStore|null  $jobs Coordinator jobs.
	 * @return int Preparations retired.
	 */
	public static function collect( FileSite $site, ?\StageBridge\Kernel\Leases\LeaseManager $leases = null, ?\StageBridge\Kernel\Contracts\JobStore $jobs = null ): int {
		$storage    = $site->storage();
		$states     = array();
		$pending    = array();
		$referenced = array();
		$names      = array();
		foreach ( $storage->files( ProtectedStorage::AREA_JOBS ) as $name ) {
			if ( '.json' === substr( $name, -5 ) ) {
				$names[ $name ] = true;
			}
		}
		// The inventory map of a cursor is the largest record here. It is read once, through its cursor below,
		// and as a record of its own only when no cursor read it: a map holds no expiry, journal, phase or map
		// of its own, so it never adds anything else. A map that cannot be read still stops cleanup.
		$maps = array();
		foreach ( array_keys( $names ) as $name ) {
			$map = $storage->name( ProtectedStorage::AREA_JOBS, 'package-map:' . $name, 'json' );
			if ( isset( $names[ $map ] ) ) {
				$maps[ $map ] = false;
			}
		}
		$order = array_merge( array_keys( array_diff_key( $names, $maps ) ), array_keys( $maps ) );
		foreach ( $order as $name ) {
			$file = $storage->path( ProtectedStorage::AREA_JOBS, $name );
			if ( true === ( $maps[ $name ] ?? null ) ) {
				continue;
			}
			$state = $storage->read_json( $file );
			if ( null === $state ) {
				return 0;
			}
			if ( isset( $state['expires_at'], $state['journal'] ) || in_array( $state['phase'] ?? '', array( 'switching', 'rollback' ), true ) ) {
				foreach ( $state['renames'] ?? array() as $rename ) {
					$referenced[] = $rename['build'];
					$referenced[] = $rename['old'];
				}
			}
			if ( isset( $state['map'] ) ) {
				$map = self::expand( $site, $state );
				if ( isset( $maps[ (string) $state['map'] ] ) ) {
					$maps[ (string) $state['map'] ] = true;
				}
				foreach ( $map['renames'] ?? array() as $rename ) {
					$referenced[] = $rename['build'];
					$referenced[] = $rename['old'];
				}
			}
			if ( in_array( $state['phase'] ?? '', array( 'switching', 'rollback' ), true ) ) {
				foreach ( $state['renames'] ?? array() as $rename ) {
					$pending[] = $rename['build'];
					$pending[] = $rename['old'];
				}
			}
			if ( isset( $state['expires_at'], $state['journal'] ) && (int) $state['expires_at'] <= (int) $site->fs_clock()->now() ) {
				$states[ $file ] = $state;
			}
		}
		$budget  = new WorkBudget( $site->fs_clock(), 5.0, 64 * TransferPolicy::DEFAULT_CHUNK );
		$charge  = static function ( int $bytes ) use ( $budget ): void {
			if ( $budget->charged() > 0 && $budget->exhausted() ) {
				throw new \StageBridge\Kernel\IncompleteWork( 'package', array() );
			}
			$budget->charge( $bytes );
		};
		$removed = 0;
		foreach ( $states as $file => $cursor ) {
			$journal = $storage->path( ProtectedStorage::AREA_JOBS, (string) $cursor['journal'] );
			$job_id  = (int) ( $cursor['job_id'] ?? 0 );
			$owner   = \StageBridge\Kernel\Uuid::v4();
			if ( $job_id > 0 && ( null === $leases || ! $leases->acquire( 'job:' . $job_id, $owner, 300, $job_id ) ) ) {
				continue;
			}
			$guard = new PackageJournal( $site, $journal );
			try {
				$guard->locked(
					static function () use ( $site, $storage, $file, $journal, $guard, $pending, $jobs, $job_id, $charge, &$removed ): void {
						$cursor = $storage->read_json( $file );
						if ( null === $cursor || (int) ( $cursor['expires_at'] ?? PHP_INT_MAX ) > (int) $site->fs_clock()->now() ) {
							return;
						}
						$receipt = $storage->read_json( $journal );
						if ( null !== $receipt && ! in_array( $receipt['phase'] ?? '', array( 'switched', 'rolled_back' ), true ) ) {
							return;
						}
						if ( null !== $receipt && 'switched' === $receipt['phase'] && $job_id > 0 ) {
							if ( null === $jobs ) {
								return;
							}
							$job = $jobs->find( $job_id );
							if ( null !== $job && in_array( $job->status, array( 'ready', 'running' ), true ) ) {
								$job->metrics['package_resume_required'] = 'Packages are switched. Resume this job to commit baselines and run activation.';
								$jobs->save( $job );
								$state = self::expand( $site, $cursor );
								$over  = self::over( $site, $file, $state );
								foreach ( $state['renames'] as $rename ) {
									self::retire( $site, $rename['old'], $rename['target'], $journal, $state['before'], $charge, (int) ( $state['chunk_bytes'] ?? TransferPolicy::DEFAULT_CHUNK ), $over );
								}
								return;
							}
						}
						$state = self::expand( $site, $cursor );
						$over  = self::over( $site, $file, $state );
						if ( null === $receipt ) {
							foreach ( $state['renames'] as $rename ) {
								if ( null !== $site->fs()->stat( $site->locations()->absolute( $rename['old'], $site->fs() ) ) ) {
									return;
								}
							}
						}
						foreach ( $state['renames'] as $rename ) {
							$guard->validate( $rename );
							if ( in_array( $rename['build'], $pending, true ) || in_array( $rename['old'], $pending, true ) ) {
								return;
							}
						}
						if ( null !== $jobs && $job_id > 0 ) {
							$job = $jobs->find( $job_id );
							if ( null !== $job && in_array( $job->status, array( 'ready', 'running' ), true ) ) {
								$job->status      = 'failed';
								$job->error       = 'package_preparation_expired';
								$job->finished_at = (int) $site->fs_clock()->now();
								$jobs->save( $job );
							}
						}
						foreach ( $state['renames'] as $rename ) {
							if ( null === $receipt ) {
								self::remove( $site, $rename['build'], null, $state['before'], (int) ( $state['chunk_bytes'] ?? TransferPolicy::DEFAULT_CHUNK ) );
							} else {
								self::discard( $site, $rename['build'], $rename['target'], $journal, $state, $charge );
							}
							$storage->delete( $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'sibling:' . $rename['build'], 'json' ) ) );
							if ( null !== $receipt && 'switched' === $receipt['phase'] ) {
								self::retire( $site, $rename['old'], $rename['target'], $journal, $state['before'], $charge, (int) ( $state['chunk_bytes'] ?? TransferPolicy::DEFAULT_CHUNK ), $over );
							} else {
								self::remove( $site, $rename['old'], $rename['target'], $state['before'], (int) ( $state['chunk_bytes'] ?? TransferPolicy::DEFAULT_CHUNK ) );
							}
						}
						$site->finish_switch( $journal );
						$map_name = $cursor['map'] ?? $storage->name( ProtectedStorage::AREA_JOBS, 'package-map:' . basename( $file ), 'json' );
						$storage->delete( $storage->path( ProtectedStorage::AREA_JOBS, (string) $map_name ) );
						$storage->delete( $journal );
						$storage->delete( $file );
						++$removed;
					}
				);
				if ( null === $storage->size( $file ) ) {
					$storage->delete( substr( $journal, 0, -5 ) . '.bin' );
				}
			} catch ( \Throwable $error ) {
				// Retain unknown paths and late destination data for administrator recovery.
				continue;
			} finally {
				if ( $job_id > 0 ) {
					$leases->release( 'job:' . $job_id, $owner );
				}
			}
		}
		$orphans = array();
		foreach ( array( 'plugins', 'themes' ) as $location ) {
			$root = $site->locations()->get( $location );
			if ( null === $root ) {
				continue;
			}
			foreach ( $site->fs()->list_dir( $root->root() ) as $name ) {
				$path = $location . '/' . PortableName::encode( $name );
				if ( 1 !== preg_match( '/^\.sb-(?:build|old)-[0-9a-f]{32}$/', $name ) || in_array( $path, $referenced, true ) ) {
					continue;
				}
				try {
					// An orphan may be the only surviving copy. Never infer its target.
					$site->locations()->absolute( $path, $site->fs() );
					if ( false !== strpos( $name, '.sb-build-' ) ) {
						$marker  = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'sibling:' . $path, 'json' ) );
						$created = $storage->read_json( $marker );
						if ( null !== $created && (int) $created['created_at'] <= (int) $site->fs_clock()->now() - 86400 ) {
							self::remove( $site, $path, null, array(), TransferPolicy::DEFAULT_CHUNK );
							$storage->delete( $marker );
						}
						continue;
					}
					$orphans[] = $path;
				} catch ( \Throwable $error ) {
					continue;
				}
			}
		}
		if ( function_exists( 'update_option' ) ) {
			$attention = get_option( SwitchRecovery::ORPHANS, array() );
			$attention = is_array( $attention ) ? $attention : array();
			$key       = hash( 'sha256', $storage->base() );
			unset( $attention[ $key ] );
			if ( array() !== $orphans ) {
				$attention[ $key ] = $orphans;
			}
			update_option( SwitchRecovery::ORPHANS, $attention, false );
		}
		return $removed;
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
	 * @param FileSite            $site     Destination.
	 * @param string              $absolute Old file.
	 * @param FileStat            $old      Its state.
	 * @param string              $target   Its portable path on the site.
	 * @param array<string,mixed> $state    Preparation: files and built_until.
	 * @param int                 $chunk    Size of the parts to compare.
	 */
	public static function written_over( FileSite $site, string $absolute, FileStat $old, string $target, array $state, int $chunk ): bool {
		if ( empty( $state['files'][ $target ]['local'] ) || 0 === $old->size() || Exclusions::SECRET === Exclusions::defaults()->reason( $target, false ) ) {
			return false; // A secret is looked after in retire().
		}
		$fs = $site->fs();
		try {
			$live = $site->locations()->absolute( PathGuard::normalize( $target ), $fs );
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
			$length = min( $chunk, $old->size() );
			foreach ( array_unique( array( 0, $old->size() - $length ) ) as $offset ) {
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
	 * The question written_over() for the clean up, which may be all that is left to ask it: the job could not remove the
	 * old folder, for example on a full disk. What it finds is noted for a job that goes on.
	 *
	 * @param FileSite            $site  Destination.
	 * @param string              $file  Preparation state path.
	 * @param array<string,mixed> $state Preparation.
	 * @return callable(string, FileStat, string): bool
	 */
	private static function over( FileSite $site, string $file, array $state ): callable {
		return static function ( string $absolute, FileStat $old, string $target ) use ( $site, $file, $state ): bool {
			if ( ! self::written_over( $site, $absolute, $old, $target, $state, (int) ( $state['chunk_bytes'] ?? TransferPolicy::DEFAULT_CHUNK ) ) ) {
				return false;
			}
			$cursor = $site->storage()->read_json( $file );
			$noted  = (array) ( $cursor['written_over'] ?? array() );
			if ( null !== $cursor && ! in_array( $target, $noted, true ) ) {
				$cursor['written_over'] = array_merge( $noted, array( $target ) );
				$site->storage()->write_json( $file, $cursor );
			}
			return true;
		};
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- Budget callback exceptions are part of this contract.
	/**
	 * Delete inventoried bytes and preserve changed or late destination data.
	 *
	 * @param FileSite                          $site Destination.
	 * @param string                            $path Retired relative path.
	 * @param string                            $target Original relative path.
	 * @param string                            $journal Journal path.
	 * @param array<string,array<string,mixed>> $before Inventory.
	 * @param callable|null                     $charge Budget callback.
	 * @param int                               $chunk Copy chunk size.
	 * @param callable|null                     $over Whether the site's file was written over since: absolute old file, its
	 *                                                state and target. The old one is kept then.
	 * @return bool Whether late data was kept.
	 * @throws UnsafePath When a retired path is not regular.
	 * @throws SourceChanged When another file arrives during removal.
	 * @throws \StageBridge\Kernel\IncompleteWork When the copy budget is spent.
	 * @throws \StageBridge\Storage\StorageFull When retained data exceeds quota.
	 */
	public static function retire( FileSite $site, string $path, string $target, string $journal, array $before = array(), ?callable $charge = null, int $chunk = TransferPolicy::DEFAULT_CHUNK, ?callable $over = null ): bool {
		// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
		$fs       = $site->fs();
		$absolute = $site->locations()->absolute( PathGuard::normalize( $path ), $fs );
		$stat     = $fs->stat( $absolute );
		if ( null === $stat ) {
			self::resolve_attention( $target );
			return false;
		}
		if ( $stat->is_dir() ) {
			$kept = false;
			foreach ( $fs->list_dir( $absolute ) as $name ) {
				$name = PortableName::encode( $name );
				$kept = self::retire( $site, $path . '/' . $name, $target . '/' . $name, $journal, $before, $charge, $chunk, $over ) || $kept;
			}
			if ( ! $fs->remove_empty_dir( $absolute ) ) {
				throw new SourceChanged( 'New data arrived in a retired package; cleanup will retry.' );
			}
			self::resolve_attention( $target );
			return $kept;
		}
		if ( ! $stat->is_file() ) {
			throw new UnsafePath( 'A retired package contains a non-regular file.' );
		}
		$secret   = Exclusions::SECRET === Exclusions::defaults()->reason( $target, false );
		$storage  = $site->storage();
		$progress = null;
		$known    = null !== $over && $over( $absolute, $stat, $target ) ? null : ( $before[ $target ] ?? null );
		$matches  = null !== $known && ( $known['retire_signature'] ?? $known['signature'] ?? null ) === $stat->signature();
		if ( ! $secret && null !== $known && ! $matches && isset( $known['hash'] ) ) {
			$progress = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'retired-hash:' . basename( $journal ) . ':' . $path, 'json' ) );
			$cursor   = $storage->read_json( $progress );
			if ( null === $cursor || $cursor['signature'] !== $stat->signature() ) {
				$cursor = array(
					'signature' => $stat->signature(),
					'hashes'    => array(),
					'offset'    => 0,
				);
			}
			$limit = max( 1, $stat->size() );
			while ( $cursor['offset'] < $limit ) {
				$length = min( $chunk, $stat->size() - $cursor['offset'] );
				if ( null !== $charge ) {
					$charge( max( 1, $length ) );
				}
				$cursor['hashes'][] = ContentHash::chunk( $fs->read( $absolute, $cursor['offset'], $length ) );
				$cursor['offset']  += max( 1, $length );
				self::reserve( $site, $target, 128 );
				$storage->write_json( $progress, $cursor );
				$storage->expire_after( $progress, $site->retention() );
			}
			$matches = ContentHash::of_chunks( $cursor['hashes'] ) === $known['hash'];
		}
		if ( $matches ) {
			$current = $fs->stat( $absolute );
			if ( null === $current || $current->signature() !== $stat->signature() ) {
				throw new SourceChanged( 'Retired file changed during verification.' );
			}
			$fs->delete( $absolute );
			if ( null !== $progress ) {
				$storage->delete( $progress );
			}
			self::resolve_attention( $target );
			return false;
		}
		if ( $secret ) {
			$live    = $site->locations()->absolute( $target, $fs );
			$current = $fs->stat( $live );
			$marker  = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'carried:' . basename( $journal ) . ':' . $target, 'json' ) );
			$carried = $storage->read_json( $marker );
			if ( null === $current || ( null !== $carried && $current->is_file() && $current->signature() === $carried['signature'] ) ) {
				$fs->mkdir_p( dirname( $live ) );
				try {
					$fs->replace( $absolute, $live );
					self::resolve_attention( $target );
					return false;
				} catch ( \RuntimeException $error ) {
					self::attention( $target, ( function_exists( '__' ) ? __( 'Destination secret could not be renamed; cleanup will preserve it in protected storage.', 'stagebridge' ) : 'Destination secret could not be renamed; cleanup will preserve it in protected storage.' ), $error->getMessage() );
				}
			}
		}
		$storage  = $site->storage();
		$vault    = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'retired:' . basename( $journal ) . ':' . $path, 'bin' ) );
		$manifest = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'retired-manifest:' . basename( $journal ), 'json' ) );
		$entries  = $storage->read_json( $manifest ) ?? array();
		self::reserve( $site, $target, max( 0, $stat->size() - ( $storage->size( $vault ) ?? 0 ) ) + 1024 );
		if ( null === $storage->meta( $vault ) ) {
			$storage->expire_after(
				$vault,
				$site->retention(),
				array(
					'path'            => $target,
					'package_journal' => basename( $journal ),
				)
			);
		}
		try {
			$fs->replace( $absolute, $vault );
			$storage->seal( $vault );
		} catch ( \RuntimeException $error ) {
			if ( null !== $fs->stat( $absolute ) ) {
				$meta = $storage->meta( $vault );
				if ( ( $meta['signature'] ?? null ) !== $stat->signature() ) {
					$fs->truncate( $vault, 0 );
				}
				$storage->expire_after(
					$vault,
					$site->retention(),
					array(
						'signature'       => $stat->signature(),
						'path'            => $target,
						'package_journal' => basename( $journal ),
					)
				);
				$size = $stat->size();
				for ( $offset = $storage->size( $vault ) ?? 0; $offset < $size; ) {
					$bytes = $fs->read( $absolute, $offset, min( $chunk, $stat->size() - $offset ) );
					if ( null !== $charge ) {
						$charge( strlen( $bytes ) );
					}
					$fs->write_at( $vault, $offset, $bytes );
					$storage->seal( $vault );
					$offset += strlen( $bytes );
					if ( '' === $bytes ) {
						throw new SourceChanged( 'Retired file shortened during copying.' );
					}
				}
				if ( null === $fs->stat( $absolute ) || $fs->stat( $absolute )->signature() !== $stat->signature() ) {
					throw new SourceChanged( 'Retired file changed during copying.' );
				}
				$fs->delete( $absolute );
			} elseif ( $storage->size( $vault ) !== $stat->size() ) {
				throw $error;
			}
			// Otherwise it did move, and only what came after failed: the vault holds the only copy.
		}
		$entries[ $target ] = basename( $vault );
		$storage->write_json( $manifest, $entries );
		$storage->expire_after( $manifest, $site->retention() );
		self::resolve_attention( $target );
		if ( $secret ) {
			self::attention( $target, ( function_exists( '__' ) ? __( 'Changed destination secret preserved in protected storage; administrator attention is required.', 'stagebridge' ) : 'Changed destination secret preserved in protected storage; administrator attention is required.' ) );
		}

		if ( null !== $progress ) {
			$storage->delete( $progress );
		}
		return true;
	}

	/**
	 * Reserve retirement space, leaving an administrator explanation on failure.
	 *
	 * @param FileSite $site Destination.
	 * @param string   $target Relative destination path.
	 * @param int      $bytes Additional space.
	 * @throws \StageBridge\Storage\StorageFull When reservation fails.
	 */
	private static function reserve( FileSite $site, string $target, int $bytes ): void {
		try {
			$site->storage()->reserve( ProtectedStorage::AREA_JOBS, $bytes );
		} catch ( \StageBridge\Storage\StorageFull $error ) {
			self::attention( $target, ( function_exists( '__' ) ? __( 'The old package folder is still there because protected storage could not reserve space.', 'stagebridge' ) : 'The old package folder is still there because protected storage could not reserve space.' ), $error->getMessage() );
			throw $error;
		}
	}

	/**
	 * Record paths and reasons only; never credential contents.
	 *
	 * @param string $path Relative destination path.
	 * @param string $reason Translated administrator explanation.
	 * @param string $detail Server diagnostic, kept separately.
	 */
	public static function attention( string $path, string $reason, string $detail = '' ): void {
		if ( function_exists( 'update_option' ) ) {
			$notices          = get_option( SwitchRecovery::RETIREMENT, array() );
			$notices          = is_array( $notices ) ? $notices : array();
			$notices[ $path ] = array(
				'message'             => $reason,
				'message_user_facing' => SwitchRecovery::MESSAGE_VERSION,
				'detail_admin'        => FailureDetails::clean( $detail ),
			);
			update_option( SwitchRecovery::RETIREMENT, $notices, false );
		}
	}

	/**
	 * Clear a resolved retirement explanation.
	 *
	 * @param string $path Relative destination path.
	 */
	public static function resolve_attention( string $path ): void {
		if ( function_exists( 'update_option' ) ) {
			$notices = get_option( SwitchRecovery::RETIREMENT, array() );
			if ( is_array( $notices ) && isset( $notices[ $path ] ) ) {
				unset( $notices[ $path ] );
				update_option( SwitchRecovery::RETIREMENT, $notices, false );
			}
		}
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- Budget callback exceptions are part of this contract.
	/**
	 * Delete the built folder of a switch that was rolled back. It may have been live for a moment, so what is not as
	 * it was built, or was added to it, is kept in protected storage.
	 *
	 * @param FileSite            $site    Destination.
	 * @param string              $path    Built folder, or something in it.
	 * @param string              $target  Its portable path on the site.
	 * @param string              $journal Journal path.
	 * @param array<string,mixed> $state   Preparation: files, built and chunk_bytes.
	 * @param callable(int):void  $charge  Budget callback, asked before each file.
	 * @param callable|null       $kept    Told the portable path of each file before it is kept.
	 * @throws UnsafePath When the folder holds something else than files and folders.
	 * @throws SourceChanged When another file arrives during removal.
	 * @throws \StageBridge\Kernel\IncompleteWork When the budget is spent.
	 */
	public static function discard( FileSite $site, string $path, string $target, string $journal, array $state, callable $charge, ?callable $kept = null ): void {
		// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
		$fs       = $site->fs();
		$absolute = $site->locations()->absolute( PathGuard::normalize( $path ), $fs );
		$stat     = $fs->stat( $absolute );
		if ( null === $stat ) {
			return;
		}
		if ( $stat->is_dir() ) {
			foreach ( $fs->list_dir( $absolute ) as $name ) {
				$entry = $fs->stat( $absolute . '/' . $name );
				if ( null !== $entry && $entry->is_link() ) {
					// StageBridge builds no links. This one was written while the folder was live: it goes itself, and
					// what it points to is never touched.
					$charge( 1 );
					$fs->delete( $absolute . '/' . $name );
					continue;
				}
				$name = PortableName::encode( $name );
				self::discard( $site, $path . '/' . $name, $target . '/' . $name, $journal, $state, $charge, $kept );
			}
			if ( ! $fs->remove_empty_dir( $absolute ) ) {
				throw new SourceChanged( 'New data arrived in a package build; cleanup will retry.' );
			}
			return;
		}
		if ( ! $stat->is_file() ) {
			throw new UnsafePath( 'A package build contains a non-regular file.' );
		}
		$charge( max( 1, $stat->size() ) );
		if ( self::as_built( $site, $absolute, $stat, $target, $journal, $state ) ) {
			$fs->delete( $absolute );
			return;
		}
		if ( null !== $kept ) {
			$kept( $target );
		}
		self::store( $site, $absolute, $target, $journal );
	}

	/**
	 * Whether a file of a build is still the one that was built.
	 *
	 * @param FileSite            $site     Destination.
	 * @param string              $absolute Built file.
	 * @param FileStat            $stat     Its state.
	 * @param string              $target   Its portable path on the site.
	 * @param string              $journal  Journal path.
	 * @param array<string,mixed> $state    Preparation.
	 */
	public static function as_built( FileSite $site, string $absolute, FileStat $stat, string $target, string $journal, array $state ): bool {
		$payload = $state['files'][ $target ]['payload'] ?? null;
		if ( ! is_array( $payload ) ) {
			return false;
		}
		if ( '' !== $payload['hash'] ) {
			if ( $stat->size() !== (int) $payload['size'] ) {
				return false;
			}
			$chunk  = (int) ( $state['chunk_bytes'] ?? TransferPolicy::DEFAULT_CHUNK );
			$hashes = array();
			$limit  = max( 1, $stat->size() );
			for ( $offset = 0; $offset < $limit; $offset += $chunk ) {
				$hashes[] = ContentHash::chunk( $site->fs()->read( $absolute, $offset, min( $chunk, $stat->size() - $offset ) ) );
			}
			return ContentHash::of_chunks( $hashes ) === $payload['hash'];
		}
		// Copied from the site itself without a hash: a secret, which the last check may have copied again, or a log.
		$storage = $site->storage();
		$carried = $storage->read_json( $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'carried:' . basename( $journal ) . ':' . $target, 'json' ) ) );
		return ( $carried['signature'] ?? $state['built'][ $target ] ?? null ) === $stat->signature();
	}

	/**
	 * Move a file into protected storage for the usual time.
	 *
	 * @param FileSite $site    Destination.
	 * @param string   $file    Absolute file.
	 * @param string   $path    Its portable path on the site.
	 * @param string   $journal Journal path.
	 * @throws \RuntimeException When it cannot be stored. The file is where it was then.
	 */
	public static function store( FileSite $site, string $file, string $path, string $journal ): void {
		$storage = $site->storage();
		// A random name: early request recovery has no storage key to make one with.
		$copy = $storage->path( ProtectedStorage::AREA_JOBS, bin2hex( random_bytes( 16 ) ) . '.bin' );
		$storage->expire_after(
			$copy,
			$site->retention(),
			array(
				'path'            => $path,
				'package_journal' => basename( $journal ),
			)
		);
		$site->fs()->replace( $file, $copy );
		$storage->seal( $copy );
	}

	/**
	 * Delete a contained build; old files must still match the before inventory.
	 *
	 * @param FileSite                          $site Destination.
	 * @param string                            $path Generated sibling or child.
	 * @param string|null                       $original Original path for old data, null for builds.
	 * @param array<string,array<string,mixed>> $before Planned destination inventory.
	 * @param int                               $chunk Content hash chunk size.
	 * @throws SourceChanged When old data is new or modified.
	 */
	private static function remove( FileSite $site, string $path, ?string $original, array $before, int $chunk ): void {
		$fs       = $site->fs();
		$absolute = $site->locations()->absolute( PathGuard::normalize( $path ), $fs );
		$stat     = $fs->stat( $absolute );
		if ( null === $stat ) {
			return;
		}
		if ( $stat->is_dir() ) {
			foreach ( $fs->list_dir( $absolute ) as $name ) {
				$name = PortableName::encode( $name );
				self::remove( $site, $path . '/' . $name, null === $original ? null : $original . '/' . $name, $before, $chunk );
			}
			if ( ! $fs->remove_empty_dir( $absolute ) ) {
				throw new SourceChanged( 'Package cleanup found new destination data.' );
			}
			return;
		}
		if ( ! $stat->is_file() || ( null !== $original && ! isset( $before[ $original ] ) ) ) {
			throw new SourceChanged( 'Package cleanup found new destination data.' );
		}
		if ( null !== $original ) {
			// Compare chunks using the policy recorded by preparation.
			$hashes = array();
			$size   = $stat->size();
			$limit  = max( 1, $size );
			for ( $offset = 0; $offset < $limit; $offset += $chunk ) {
				$hashes[] = ContentHash::chunk( $fs->read( $absolute, $offset, min( $chunk, $stat->size() - $offset ) ) );
			}
			if ( ContentHash::of_chunks( $hashes ) !== $before[ $original ]['hash'] ) {
				throw new SourceChanged( 'Package cleanup found changed destination data.' );
			}
		}
		$fs->delete( $absolute );
	}
}
