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
use StageBridge\Kernel\Jobs\ItemPages;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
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
 */
final class PictureFiles {

	/**
	 * How many files the review names.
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
