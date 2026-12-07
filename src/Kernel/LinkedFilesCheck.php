<?php
/**
 * Checks the pages a job changed can load their local files.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\ChecksLinkedFiles;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\RebuildsOnSave;
use StageBridge\Kernel\Jobs\Job;

defined( 'ABSPATH' ) || exit;

/**
 * The last finish step of a push, pull, undo or new staging site: open each
 * changed page on the destination once and check that the local style,
 * script and font files it links load. A missing file gets one more
 * rebuild of its page (the save events) and one more check; a file still
 * missing is named in the job's notes with its page and folder.
 *
 * Bounded: PER_PAGE file requests a page, PER_JOB a job, MAX_PAGES pages a
 * job, PAGE_SECONDS a page, and the request's deadline, which is passed to
 * the checker so it stops between files and shortens its timeouts. The
 * position is in the job metrics (METRIC) and saved before each page, so a
 * request that ends resumes there and a page whose request died is skipped. It never fails the job. When the site cannot reach
 * itself the check stops for the job with one note.
 */
final class LinkedFilesCheck {

	/** Most file requests for one page. */
	public const PER_PAGE = 40;

	/** Most file requests for one job. */
	public const PER_JOB = 300;

	/** Most pages opened for one job. */
	public const MAX_PAGES = 100;

	/** Pages checked after creating staging, besides the home page. */
	public const RECENT = 10;

	/** Most missing file notes for one job; the count stays exact. */
	public const MAX_NOTES = 10;

	/** Most seconds one page may take, its retry included. */
	public const PAGE_SECONDS = 8.0;

	/** Seconds a request without a known budget may spend. */
	public const DEFAULT_SECONDS = 20.0;

	/** Seconds the one page a request always checks gets, even when the request is spent. */
	public const MIN_SECONDS = 1.0;

	/** Job metrics key of the position. */
	public const METRIC = 'linked_files';

	/**
	 * Check the pages a finished push, pull or undo created or updated.
	 *
	 * The job is saved with the page marked as attempted before each page,
	 * so a request that dies there is never repeated: the next request skips
	 * that page and counts it as interrupted.
	 *
	 * @param JobStore      $jobs     Job store.
	 * @param Job           $job      Job. Metrics are updated, and saved before each page.
	 * @param SyncContext   $context  Sites of the job.
	 * @param callable|null $more     Called before each further page with the pages done in this request; false stops this request.
	 * @param float|null    $deadline microtime(true) at which this request's budget ends. Null for DEFAULT_SECONDS from now.
	 * @return bool Whether the check is finished.
	 */
	public static function after_job( JobStore $jobs, Job $job, SyncContext $context, ?callable $more = null, ?float $deadline = null ): bool {
		$files = $context->destination()->linked_files();
		$state = (array) ( $job->metrics[ self::METRIC ] ?? array() );
		if ( null === $files || ! empty( $state['done'] ) ) {
			return true;
		}
		$deadline = $deadline ?? microtime( true ) + self::DEFAULT_SECONDS;
		$save     = static function ( array $state ) use ( $jobs, $job ): void {
			$job->metrics[ self::METRIC ] = $state;
			$jobs->save( $job );
		};
		self::forget_attempt( $state );
		$rebuild = $context->destination()->rebuild();
		$done    = 0;
		while ( true ) {
			$page = Regeneration::changed( $jobs, $job->id, $files->types(), (int) ( $state['after'] ?? 0 ) );
			foreach ( $page as $item ) {
				if ( $done > 0 && ( microtime( true ) >= $deadline || ( null !== $more && ! $more( $done ) ) ) ) {
					$job->metrics[ self::METRIC ] = $state;
					return false;
				}
				$state['after'] = $item->id;
				if ( 'already_restored' === $item->plan_string( 'reason' ) ) {
					continue;
				}
				$key = $item->result['local_key'] ?? null;
				$key = is_string( $key ) ? $key : $item->plan_string( 'destination_key' );
				if ( null === $key || '' === $key ) {
					continue;
				}
				++$done;
				$state['attempting'] = $item->id;
				$save( $state );
				$go = self::one( $job, $state, $files, $rebuild, $key, self::page_deadline( $deadline ) );
				unset( $state['attempting'] );
				if ( ! $go ) {
					break 2;
				}
			}
			if ( count( $page ) < Regeneration::PAGE ) {
				break;
			}
		}
		$state['done']                = true;
		$job->metrics[ self::METRIC ] = $state;
		return true;
	}

	/**
	 * Check the home page and the most recently changed pages of a new site.
	 *
	 * @param Job                        $job      Job. Metrics are updated, and saved through $save before each page.
	 * @param ChecksLinkedFiles          $files    Pages of the site.
	 * @param RebuildsOnSave|null        $rebuild  Save events of the site.
	 * @param callable|null              $more     Called before each further page with the pages done in this request; false stops this request.
	 * @param float|null                 $deadline microtime(true) at which this request's budget ends. Null for DEFAULT_SECONDS from now.
	 * @param (callable(Job): void)|null $save     Saves the job.
	 * @return bool Whether the check is finished.
	 */
	public static function pages( Job $job, ChecksLinkedFiles $files, ?RebuildsOnSave $rebuild, ?callable $more = null, ?float $deadline = null, ?callable $save = null ): bool {
		$state = (array) ( $job->metrics[ self::METRIC ] ?? array() );
		if ( ! empty( $state['done'] ) ) {
			return true;
		}
		$deadline = $deadline ?? microtime( true ) + self::DEFAULT_SECONDS;
		if ( ! isset( $state['keys'] ) ) {
			$state['keys'] = array_values( array_unique( array_merge( array( ChecksLinkedFiles::HOME ), $files->recent( self::RECENT ) ) ) );
		}
		self::forget_attempt( $state );
		$keys  = array_map( 'strval', (array) $state['keys'] );
		$done  = 0;
		$total = count( $keys );
		for ( $i = (int) ( $state['index'] ?? 0 ); $i < $total; $i++ ) {
			if ( $done > 0 && ( microtime( true ) >= $deadline || ( null !== $more && ! $more( $done ) ) ) ) {
				$job->metrics[ self::METRIC ] = $state;
				return false;
			}
			$state['index']      = $i + 1;
			$state['attempting'] = $i + 1;
			++$done;
			$job->metrics[ self::METRIC ] = $state;
			if ( null !== $save ) {
				$save( $job );
			}
			$go = self::one( $job, $state, $files, $rebuild, $keys[ $i ], self::page_deadline( $deadline ) );
			unset( $state['attempting'] );
			if ( ! $go ) {
				break;
			}
		}
		$state['done']                = true;
		$job->metrics[ self::METRIC ] = $state;
		return true;
	}

	/**
	 * A page marked as attempted by a request that ended there: its position
	 * is already past it, so it only counts as interrupted.
	 *
	 * @param array<string, mixed> $state Position, changed in place.
	 */
	private static function forget_attempt( array &$state ): void {
		if ( isset( $state['attempting'] ) ) {
			$state['interrupted'] = (int) ( $state['interrupted'] ?? 0 ) + 1;
			unset( $state['attempting'] );
		}
	}

	/**
	 * When one page must be done: PAGE_SECONDS at most, and the rest of the
	 * request, but never less than MIN_SECONDS so every request moves on.
	 *
	 * @param float $deadline End of the request.
	 */
	private static function page_deadline( float $deadline ): float {
		$now = microtime( true );
		return max( $now + self::MIN_SECONDS, min( $deadline, $now + self::PAGE_SECONDS ) );
	}

	/**
	 * Check one page, retry its rebuild once when a file is missing, and note what is still missing.
	 *
	 * @param Job                  $job     Job.
	 * @param array<string, mixed> $state   Position, changed in place.
	 * @param ChecksLinkedFiles    $files   Pages of the destination.
	 * @param RebuildsOnSave|null  $rebuild Save events of the destination.
	 * @param string               $key     Local key.
	 * @param float                $until   When this page, its retry included, must be done.
	 * @return bool Whether the next page may be checked.
	 */
	private static function one( Job $job, array &$state, ChecksLinkedFiles $files, ?RebuildsOnSave $rebuild, string $key, float $until ): bool {
		$where = $files->page( $key );
		if ( '' === $where['url'] ) {
			return true;
		}
		$state['pages'] = (int) ( $state['pages'] ?? 0 ) + 1;
		$result         = self::check( $state, $files, $where['url'], $until );
		$partial        = null !== $result && $result['partial'];
		if ( null !== $result && array() !== $result['missing'] && null !== $rebuild && $where['post'] > 0 && self::left( $state ) > 0 && $until - microtime( true ) >= Regeneration::UNIT_SECONDS + self::MIN_SECONDS ) {
			// A plugin may make its file on save: give it one more chance, then look again,
			// only when this page has time left for both.
			try {
				$rebuild->rebuild( array( (string) $where['post'] ), $until - self::MIN_SECONDS );
			} catch ( RebuildUnavailable $e ) {
				// Look again all the same; the note about the missing file follows.
				unset( $e );
			}
			$result  = self::check( $state, $files, $where['url'], $until );
			$partial = $partial || ( null !== $result && $result['partial'] );
		}
		if ( $partial ) {
			// Out of time for this page: what was found is kept, the rest is not checked.
			$state['partial'] = (int) ( $state['partial'] ?? 0 ) + 1;
		}
		if ( null === $result ) {
			$warnings                 = (array) ( $job->metrics['warnings'] ?? array() );
			$warnings[]               = $files->skipped_note( (string) ( $state['skipped'] ?? '' ) );
			$job->metrics['warnings'] = $warnings;
			return false;
		}
		$noted = array();
		foreach ( $result['missing'] as $file ) {
			$id = $file['kind'] . '|' . $file['folder'];
			if ( isset( $noted[ $id ] ) ) {
				continue;
			}
			$noted[ $id ]     = true;
			$state['missing'] = (int) ( $state['missing'] ?? 0 ) + 1;
			if ( $state['missing'] <= self::MAX_NOTES ) {
				$warnings                 = (array) ( $job->metrics['warnings'] ?? array() );
				$warnings[]               = $files->missing_note( $where['title'], $file['folder'], $file['kind'] );
				$job->metrics['warnings'] = $warnings;
			}
		}
		return self::left( $state ) > 0 && (int) $state['pages'] < self::MAX_PAGES;
	}

	/**
	 * Open the page once, counting its requests and remembering present files.
	 *
	 * @param array<string, mixed> $state Position, changed in place.
	 * @param ChecksLinkedFiles    $files Pages of the destination.
	 * @param string               $url   Page URL.
	 * @param float                $until When the requests must have ended.
	 * @return array{missing: list<array{folder: string, kind: string}>, partial: bool}|null Null when the site cannot reach itself.
	 */
	private static function check( array &$state, ChecksLinkedFiles $files, string $url, float $until ): ?array {
		$seen   = array_fill_keys( array_map( 'strval', (array) ( $state['seen'] ?? array() ) ), true );
		$result = $files->check( $url, min( self::PER_PAGE, self::left( $state ) ), $seen, $until );

		$state['requested'] = (int) ( $state['requested'] ?? 0 ) + max( 0, $result['requested'] );
		foreach ( $result['present'] as $present ) {
			$seen[ $present ] = true;
		}
		$state['seen'] = array_slice( array_keys( $seen ), 0, self::PER_JOB );
		if ( ChecksLinkedFiles::UNREACHABLE === $result['status'] ) {
			$state['skipped'] = $result['reason'];
			return null;
		}
		return array(
			'missing' => ChecksLinkedFiles::CHECKED === $result['status'] ? $result['missing'] : array(),
			'partial' => $result['partial'],
		);
	}

	/**
	 * File requests the job may still make.
	 *
	 * @param array<string, mixed> $state Position.
	 */
	private static function left( array $state ): int {
		return max( 0, self::PER_JOB - (int) ( $state['requested'] ?? 0 ) );
	}
}
