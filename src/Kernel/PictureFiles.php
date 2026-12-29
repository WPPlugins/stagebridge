<?php
/**
 * The files of a picture and its record in the media library belong together.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Files\FileAdapter;
use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Compare\ConflictType;
use StageBridge\Kernel\Compare\Reason;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\KnowsLibraryFiles;
use StageBridge\Kernel\Contracts\MissesAfterUndo;
use StageBridge\Kernel\Jobs\ItemPages;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Jobs\Resolution;
use StageBridge\WordPress\References;

defined( 'ABSPATH' ) || exit;

/**
 * A file is compared by its path, a record of the media library by its identity. So when a picture was deleted and
 * the same file uploaded again, the file looks like the old one while the record is a new one.
 *
 * A file the source deleted is not removed from the destination while a picture there names it, as its file, a size,
 * its original or what the picture editor keeps, unless the source's own picture names it too: then somebody deleted
 * only the file there, and the tick decides as for any other file. Where it is sure that a file stays the review leaves
 * it out from the start and names it (keep_used()). The executor asks once more right before a removal (used()), after
 * the pictures of the job were written and removed.
 *
 * The other way round a file the destination deleted stays deleted, unless a picture that arrives needs it: a new one,
 * one that is brought back, or one the person decides about (bring_along()). At the end of a job every picture it
 * made is looked at once more: one without its file is named, and the job does not say it is completed when it should have
 * brought the file (look_at_new()).
 */
final class PictureFiles {

	/**
	 * Plan entry of a picture a person decides about: UUIDs of the files that arrive with it or stay away with it.
	 */
	public const FILES = 'picture_files';

	/**
	 * Plan entry of such a file: UUIDs of the pictures that use it, one of which is enough for it to arrive.
	 */
	private const PICTURES = 'pictures';

	/**
	 * Job metric of the look at the end: the item to go on after, how many pictures miss their file, for how
	 * many of them the job should have brought it, and names of some.
	 */
	public const CHECKED = 'picture_check';

	/**
	 * How many pictures without their file, or files that stay, a note names.
	 */
	private const NAMED = 5;

	/**
	 * Job metric: how many files the review leaves out because a picture uses them, and names of some.
	 */
	public const KEPT = 'kept_files';

	/**
	 * How many files are asked about at once.
	 */
	public const ASKED = 1000;

	/**
	 * Leave files alone that a picture of the destination will still use, before the review shows them, and note their
	 * names for it.
	 *
	 * Where the picture itself goes, or this job may change it to other files, nothing changes here: that depends on
	 * what the person ticks, so the executor decides. It also decides about what is left when the time is up.
	 *
	 * @param JobStore    $jobs    Job store.
	 * @param Job         $job     Job that just finished planning.
	 * @param SyncContext $context Its context.
	 * @param float       $until   Microtime to stop at, after one group of files.
	 */
	public static function keep_used( JobStore $jobs, Job $job, SyncContext $context, float $until ): void {
		$kept  = array(
			'count' => 0,
			'names' => array(),
		);
		$stays = array();
		$files = array();
		foreach ( ItemPages::of( $jobs, $job->id, array( ItemStatus::PENDING, ItemStatus::CONFLICT ), array( FileAdapter::TYPE ) ) as $item ) {
			if ( Action::DELETE !== $item->action && ConflictType::DELETE_VS_MODIFY !== $item->conflict_type ) {
				continue;
			}
			$path = self::upload_path( $context->destination(), (string) $item->plan_string( 'destination_key' ) );
			if ( '' !== $path ) {
				$files[ $path ] = $item->uuid;
			}
		}
		foreach ( array_chunk( $files, self::ASKED, true ) as $group ) {
			try {
				$owners = self::owners( $context->destination(), array_keys( $group ) );
				$source = self::owners( $context->source(), array_keys( $owners ), false );
			} catch ( \RuntimeException $e ) {
				// The executor asks again before it removes anything.
				break;
			}
			foreach ( $owners as $path => $keys ) {
				foreach ( self::apart( $context, $keys, $source[ $path ] ?? array() ) as $key => $uuid ) {
					$stays[ $key ] = $stays[ $key ] ?? self::stays( $jobs, $job, $uuid );
					if ( ! $stays[ $key ] ) {
						continue;
					}
					$item = $jobs->find_item( $job->id, $group[ $path ] );
					if ( null !== $item ) {
						$item->action         = Action::SKIP;
						$item->status         = ItemStatus::SKIPPED;
						$item->conflict_type  = '';
						$item->conflict_data  = array();
						$item->plan['reason'] = Reason::DESTINATION_ONLY;
						$jobs->save_item( $item );
						++$kept['count'];
						if ( count( $kept['names'] ) < self::NAMED ) {
							$kept['names'][] = substr( $path, 8 );
						}
					}
					break;
				}
			}
			if ( microtime( true ) >= $until ) {
				break;
			}
		}
		if ( $kept['count'] > 0 ) {
			$job->metrics[ self::KEPT ] = $kept;
		}
	}

	/**
	 * Let files the destination deleted come with a picture that arrives and uses them, before the review shows them.
	 *
	 * Without this the file stayed what it was alone, deleted on the destination, and the picture arrived empty.
	 *
	 * @param JobStore    $jobs    Job store.
	 * @param Job         $job     Job that just finished planning.
	 * @param SyncContext $context Its context.
	 * @throws \RuntimeException When the media library of the source cannot be read.
	 */
	public static function bring_along( JobStore $jobs, Job $job, SyncContext $context ): void {
		$files = array();
		foreach ( ItemPages::of( $jobs, $job->id, array( ItemStatus::SKIPPED, ItemStatus::CONFLICT ), array( FileAdapter::TYPE ) ) as $item ) {
			if ( ConflictType::MODIFY_VS_DELETE !== $item->conflict_type && ! BringBack::offered( $item ) ) {
				continue;
			}
			$path = self::upload_path( $context->source(), (string) $item->plan_string( 'source_key' ) );
			if ( '' !== $path ) {
				$files[ $path ] = $item;
			}
		}
		// Without an answer the check stops: the picture would arrive without its file, and no later check offers that file.
		$owners  = self::owners( $context->source(), array_keys( $files ) );
		$decided = array();
		foreach ( $owners as $path => $keys ) {
			$file   = $files[ $path ];
			$new    = false;
			$offer  = false;
			$asked  = array();
			$others = array();
			foreach ( $keys as $key ) {
				$uuid = $context->source()->identities()->uuid_for( References::TYPE_ATTACHMENT, $key );
				if ( null !== $uuid && ! array_key_exists( $uuid, $others ) ) {
					$others[ $uuid ] = $decided[ $uuid ] ?? $jobs->find_item( $job->id, $uuid );
				}
			}
			foreach ( array_filter( $others ) as $picture ) {
				$new   = $new || ( Action::CREATE === $picture->action && ItemStatus::PENDING === $picture->status && '' === $picture->conflict_type );
				$offer = $offer || BringBack::offered( $picture );
				if ( ConflictType::MODIFY_VS_DELETE === $picture->conflict_type ) {
					$asked[] = $picture;
				}
			}
			if ( ! $new && ! $offer && array() === $asked ) {
				// Its picture is on the destination, or there is none: the file was deleted there and stays so.
				continue;
			}
			$file->conflict_type = '';
			$file->conflict_data = array();
			BringBack::withdraw( $file );
			if ( $new ) {
				$file->action         = Action::CREATE;
				$file->status         = ItemStatus::PENDING;
				$file->plan['reason'] = Reason::NEW_RESOURCE;
			} elseif ( $offer ) {
				$file->plan['reason'] = Reason::DESTINATION_DELETED;
				BringBack::offer( $file );
			} else {
				$file->plan['reason']          = Reason::DESTINATION_DELETED;
				$file->plan['deferred']        = true;
				$file->plan['planned_action']  = Action::CREATE;
				$file->plan[ BringBack::WITH ] = $asked[0]->uuid;
				$file->plan[ self::PICTURES ]  = array_column( $asked, 'uuid' );
				foreach ( $asked as $picture ) {
					$picture->plan[ self::FILES ] = array_merge( (array) ( $picture->plan[ self::FILES ] ?? array() ), array( $file->uuid ) );
					$decided[ $picture->uuid ]    = $picture;
					$jobs->save_item( $picture );
				}
			}
			$jobs->save_item( $file );
		}
	}

	/**
	 * Make the files of a picture a person decided about follow that choice (bring_along()).
	 *
	 * @param JobStore $jobs    Job store.
	 * @param JobItem  $picture Picture as saved.
	 */
	public static function align( JobStore $jobs, JobItem $picture ): void {
		foreach ( (array) ( $picture->plan[ self::FILES ] ?? array() ) as $uuid ) {
			$file = $jobs->find_item( $picture->job_id, (string) $uuid );
			if ( null === $file ) {
				continue;
			}
			$arrives = false;
			foreach ( (array) ( $file->plan[ self::PICTURES ] ?? array() ) as $other ) {
				$user    = (string) $other === $picture->uuid ? $picture : $jobs->find_item( $picture->job_id, (string) $other );
				$arrives = $arrives || ( null !== $user && ItemStatus::PENDING === $user->status && Action::CREATE === $user->action );
			}
			if ( BringBack::follow( $arrives, $file ) ) {
				$jobs->save_item( $file );
			}
		}
	}

	/**
	 * Look whether every picture a job made has its file, a page of pictures at a time. A file the source does not
	 * have either is no fault of the job.
	 *
	 * @param JobStore              $jobs    Job store.
	 * @param Job                   $job     Job with nothing left to run.
	 * @param SyncContext           $context Its context.
	 * @param callable( int ): bool $more    Whether the request may go on, by the number of pictures looked at in it.
	 * @return bool False when the next request goes on.
	 */
	public static function look_at_new( JobStore $jobs, Job $job, SyncContext $context, callable $more ): bool {
		$state = (array) ( $job->metrics[ self::CHECKED ] ?? array() );
		if ( ! empty( $state['done'] ) ) {
			return true;
		}
		$state += array(
			'after'   => 0,
			'missing' => 0,
			'failed'  => 0,
			'names'   => array(),
		);
		$looked = 0;
		$both   = in_array( References::TYPE_ATTACHMENT, $context->shared_types(), true );
		$source = $both ? $context->source()->adapter( References::TYPE_ATTACHMENT ) : null;
		$target = $both ? $context->destination()->adapter( References::TYPE_ATTACHMENT ) : null;
		while ( $source instanceof MissesAfterUndo && $target instanceof MissesAfterUndo ) {
			$page = Regeneration::changed( $jobs, $job->id, array( References::TYPE_ATTACHMENT ), (int) $state['after'] );
			foreach ( $page as $item ) {
				if ( ! $more( $looked ) ) {
					$job->metrics[ self::CHECKED ] = $state;
					return false;
				}
				++$looked;
				$state['after'] = (int) $item->id;
				$from           = (string) $item->plan_string( 'source_key' );
				$to             = (string) $context->destination()->identities()->local_key_for( $item->uuid );
				if ( Action::CREATE === $item->action && '' !== $from && '' !== $to && null !== $target->missing_after_undo( $to ) && null === $source->missing_after_undo( $from ) ) {
					++$state['missing'];
					$state['failed'] += self::left_out( $jobs, $job, $context, $from ) ? 0 : 1;
					if ( count( $state['names'] ) < self::NAMED ) {
						$state['names'][] = '' === (string) $item->plan_string( 'label' ) ? '#' . $to : (string) $item->plan_string( 'label' );
					}
				}
			}
			if ( array() === $page ) {
				break;
			}
		}
		$state['done']                 = true;
		$job->metrics[ self::CHECKED ] = $state;
		if ( $state['missing'] > 0 ) {
			$names                    = implode( ', ', $state['names'] ) . ( $state['missing'] > count( $state['names'] ) ? ', …' : '' );
			$job->metrics['warnings'] = array_merge(
				(array) ( $job->metrics['warnings'] ?? array() ),
				/* translators: 1: number of pictures, 2: their names. */
				array( sprintf( _n( '%1$d picture arrived without its file, so it does not show: %2$s. Copy the file by hand, or upload it again.', '%1$d pictures arrived without their files, so they do not show: %2$s. Copy the files by hand, or upload them again.', (int) $state['missing'], 'stagebridge' ), (int) $state['missing'], $names ) )
			);
		}
		return true;
	}

	/**
	 * Whether a job made a picture without the file it should have brought (look_at_new()).
	 *
	 * @param Job $job Job.
	 */
	public static function incomplete( Job $job ): bool {
		return (int) ( $job->metrics[ self::CHECKED ]['failed'] ?? 0 ) > 0;
	}

	/**
	 * Whether the file of a picture was left out on purpose: files are no part of the job, the exclusions cover it, or
	 * the person did not tick it or kept what the destination has.
	 *
	 * @param JobStore    $jobs    Job store.
	 * @param Job         $job     Job.
	 * @param SyncContext $context Context.
	 * @param string      $key     Local key of the picture on the source.
	 */
	private static function left_out( JobStore $jobs, Job $job, SyncContext $context, string $key ): bool {
		if ( ! in_array( FileAdapter::TYPE, $context->shared_types(), true ) ) {
			return true;
		}
		$library = $context->source()->adapter( References::TYPE_ATTACHMENT );
		$files   = $context->source()->adapter( FileAdapter::TYPE );
		$path    = $library instanceof KnowsLibraryFiles ? $library->main_file( $key ) : '';
		if ( '' === $path ) {
			return false;
		}
		$file = FileAdapter::key_for( $path );
		$item = $jobs->find_item( $job->id, FileAdapter::uuid_of( $file ) );
		if ( null === $item ) {
			return $files instanceof FileAdapter && $files->is_excluded( $file );
		}
		return ! empty( $item->plan['deferred'] ) || ( '' !== $item->conflict_type && Resolution::KEEP_SOURCE !== $item->plan_string( 'resolution' ) );
	}

	/**
	 * Which of these files a picture on the destination names now that the source's own picture does not name.
	 *
	 * @param SyncContext $context Context.
	 * @param string[]    $paths   Portable paths under uploads/.
	 * @return array<string, true>
	 * @throws \RuntimeException When a media library cannot be read.
	 */
	public static function used( SyncContext $context, array $paths ): array {
		$owners = self::owners( $context->destination(), $paths );
		$source = self::owners( $context->source(), array_keys( $owners ), false );
		$used   = array();
		foreach ( $owners as $path => $keys ) {
			foreach ( self::apart( $context, $keys, $source[ $path ] ?? array() ) as $uuid ) {
				$used[ $path ] = true;
				break;
			}
		}
		return $used;
	}

	/**
	 * Portable path of a file in a site's uploads folder, '' for any other file.
	 *
	 * @param Site   $site Site.
	 * @param string $key  Local key there.
	 */
	public static function upload_path( Site $site, string $key ): string {
		$adapter = $site->adapter( FileAdapter::TYPE );
		$path    = $adapter instanceof FileAdapter ? (string) $adapter->path_of( $key ) : '';
		return 0 === strpos( $path, 'uploads/' ) ? $path : '';
	}

	/**
	 * Those pictures of the destination that name a file while the same picture on the source is gone or names others.
	 *
	 * @param SyncContext $context Context.
	 * @param string[]    $keys    Local keys of the pictures that name the file on the destination.
	 * @param string[]    $source  Local keys of the pictures that name it on the source.
	 * @return \Generator<string, string|null> UUID by local key.
	 */
	private static function apart( SyncContext $context, array $keys, array $source ): \Generator {
		foreach ( $keys as $key ) {
			$uuid = $context->destination()->identities()->uuid_for( References::TYPE_ATTACHMENT, $key );
			if ( null === $uuid || array() === $source || ! in_array( (string) $context->source()->identities()->local_key_for( $uuid ), $source, true ) ) {
				yield $key => $uuid;
			}
		}
	}

	/**
	 * Whether a picture of the destination stays as it is whatever the person decides in the review.
	 *
	 * @param JobStore    $jobs Job store.
	 * @param Job         $job  Job.
	 * @param string|null $uuid The picture, null when StageBridge does not know it.
	 */
	private static function stays( JobStore $jobs, Job $job, ?string $uuid ): bool {
		$item = null === $uuid ? null : $jobs->find_item( $job->id, $uuid );
		return null === $item || ! ( Action::DELETE === $item->action || ConflictType::DELETE_VS_MODIFY === $item->conflict_type || ! empty( $item->plan['deferred'] ) || in_array( $item->status, array( ItemStatus::PENDING, ItemStatus::CONFLICT ), true ) );
	}

	/**
	 * Local keys of the pictures that name each path, none when the site has no media library to ask.
	 *
	 * @param Site     $site    Site.
	 * @param string[] $paths   Portable paths under uploads/.
	 * @param bool     $trashed Whether a picture a person put in the trash counts.
	 * @return array<string, list<string>>
	 * @throws \RuntimeException When the media library cannot be read.
	 */
	private static function owners( Site $site, array $paths, bool $trashed = true ): array {
		if ( array() === $paths || ! in_array( References::TYPE_ATTACHMENT, $site->adapters()->types(), true ) ) {
			return array();
		}
		$adapter = $site->adapter( References::TYPE_ATTACHMENT );
		return $adapter instanceof KnowsLibraryFiles ? $adapter->library_files( $paths, $trashed ) : array();
	}
}
