<?php
/**
 * One honest progress report for every kind of job.
 *
 * @package StageBridge
 */

namespace StageBridge\Rest;

use StageBridge\Admin\Admin;
use StageBridge\Files\FileAdapter;
use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Recovery\RestorePoints;
use StageBridge\Staging\Remover;
use StageBridge\Staging\StagingProgress;
use StageBridge\Staging\StagingService;

defined( 'ABSPATH' ) || exit;

/**
 * Works out how far a job is, from the work it has really done.
 *
 * Every job reports the same shape: a percentage (null while it cannot be
 * known yet, such as while looking for changes), its steps, each done, now
 * or next with a count such as "128 of 412", and the step it is on.
 *
 * A pull or undo weighs its items: files by the average file size the check
 * measured, everything else as a small fixed amount, so a few large images
 * are not treated like a few short pages. Backups and restores weigh their
 * stages and count tables, file lists and checks inside each. Only data the
 * job already keeps is read: one grouped count query, never the items.
 */
final class JobProgress {

	/**
	 * Bytes a page, post, setting or other database item weighs, next to files.
	 */
	private const ITEM_BYTES = 262144;

	/**
	 * Share of a pull or undo kept for finishing: CSS, cache, closing the job.
	 */
	private const FINISHING = 3;

	/**
	 * Bytes one file weighs in a backup's files stage beside its size: listing, hashing and recording it.
	 */
	private const FILE_BYTES = 32768;

	/**
	 * Progress of a job.
	 *
	 * @param Job                               $job    Job.
	 * @param array<string, array<string, int>> $counts Item counts per type and status, for pushes, pulls and rollbacks.
	 * @return array{percent: int|null, now: string, detail: string, steps: list<array{key: string, label: string, state: string, detail: string}>, waiting?: string}
	 */
	public static function of( Job $job, array $counts = array() ): array {
		if ( in_array( $job->job_type, array( StagingService::JOB_PROVISION, StagingService::JOB_REMOVE ), true ) ) {
			return self::staging( $job );
		}
		if ( RestorePoints::JOB_CREATE === $job->job_type ) {
			return self::backup( $job );
		}
		if ( RestorePoints::JOB_RESTORE === $job->job_type ) {
			return self::restore( $job );
		}
		$report = self::sync( $job, $counts, Rollback::JOB_TYPE === $job->job_type );
		if ( JobStatus::RUNNING === $job->status && isset( $job->metrics['folder_away_since'] ) ) {
			$report['waiting'] = __( 'The folder of this staging site cannot be found. StageBridge waits up to 15 minutes for it to come back.', 'stagebridge' );
		}
		return $report;
	}

	/**
	 * A push, pull or undo.
	 *
	 * @param Job                               $job      Job.
	 * @param array<string, array<string, int>> $counts   Item counts per type and status.
	 * @param bool                              $rollback Whether it is an undo.
	 * @return array{percent: int|null, now: string, detail: string, steps: list<array{key: string, label: string, state: string, detail: string}>}
	 */
	private static function sync( Job $job, array $counts, bool $rollback ): array {
		if ( JobStatus::PLANNING === $job->status ) {
			return self::report( null, array( self::step( 'plan', $rollback ? __( 'Getting the earlier versions ready', 'stagebridge' ) : __( 'Looking for changes', 'stagebridge' ), 'now' ) ) );
		}

		$groups = array(
			'content' => array(
				'done'  => 0,
				'half'  => 0,
				'total' => 0,
			),
			'files'   => array(
				'done'  => 0,
				'half'  => 0,
				'total' => 0,
			),
		);
		foreach ( $counts as $type => $statuses ) {
			$group = FileAdapter::TYPE === $type ? 'files' : 'content';
			foreach ( $statuses as $status => $count ) {
				if ( in_array( $status, array( ItemStatus::COMMITTED, ItemStatus::FAILED ), true ) ) {
					$groups[ $group ]['done']  += $count;
					$groups[ $group ]['total'] += $count;
				} elseif ( ItemStatus::APPLYING === $status ) {
					$groups[ $group ]['half']  += $count;
					$groups[ $group ]['total'] += $count;
				} elseif ( ItemStatus::PENDING === $status ) {
					$groups[ $group ]['total'] += $count;
				}
			}
		}

		$estimate  = (array) ( $job->metrics['estimate'] ?? array() );
		$file_size = (int) ( $estimate['files'] ?? 0 ) > 0 ? max( 1, (int) ( $estimate['bytes'] ?? 0 ) / (int) $estimate['files'] ) : 4 * self::ITEM_BYTES;
		$weights   = array(
			'content' => self::ITEM_BYTES,
			'files'   => $file_size,
		);
		$total     = 0.0;
		$done      = 0.0;
		foreach ( $groups as $key => $group ) {
			$total += $group['total'] * $weights[ $key ];
			$done  += ( $group['done'] + $group['half'] / 2 ) * $weights[ $key ];
		}

		$finished = in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true );
		$items    = $total > 0 ? ( 100 - self::FINISHING ) * $done / $total : ( 100 - self::FINISHING );
		$percent  = $finished ? 100 : (int) min( 99, floor( $items ) );
		// A check waiting for review, or approved and not started, has copied nothing yet.
		$waiting = JobStatus::REVIEW === $job->status || JobStatus::READY === $job->status;
		if ( $waiting ) {
			$percent = 0;
		}

		// The review showed a plugin, an image with its sizes or a choice as one row each, and hid
		// bookkeeping items: count what the person approved (metrics shown, set on approval).
		// Each row counts as done when the whole job's items are, so it never runs ahead.
		$shown = isset( $job->metrics['shown'] ) && is_array( $job->metrics['shown'] ) ? (int) ( $job->metrics['shown']['changes'] ?? 0 ) : -1;
		if ( $shown < 0 && ! $rollback && JobStatus::REVIEW === $job->status && isset( $job->metrics['planned'] ) && is_array( $job->metrics['planned'] ) ) {
			// Before approval: the changes the check planned, counted as the review lists them (metrics planned),
			// never the items that only move the baseline, such as files both sites already hold alike.
			$shown = 0;
			foreach ( array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ) as $action ) {
				$shown += (int) ( $job->metrics['planned'][ $action ] ?? 0 );
			}
		}
		$detail = '';
		if ( $shown >= 0 ) {
			$all_total = $groups['content']['total'] + $groups['files']['total'];
			$all_done  = $groups['content']['done'] + $groups['files']['done'];
			$detail    = self::of_total( $all_total > 0 && $all_done >= $all_total ? $shown : (int) floor( $shown * ( $all_total > 0 ? $all_done / $all_total : 0 ) ), $shown );
			if ( $finished ) {
				$detail = self::of_total( $shown, $shown );
			}
		}

		$labels  = array(
			'content' => $rollback ? __( 'Putting back pages, posts and settings', 'stagebridge' ) : __( 'Pages, posts and settings', 'stagebridge' ),
			'files'   => $rollback ? __( 'Putting back files', 'stagebridge' ) : __( 'Files', 'stagebridge' ),
		);
		$steps   = array();
		$current = false;
		foreach ( $groups as $key => $group ) {
			if ( 0 === $group['total'] ) {
				continue;
			}
			$complete = $group['done'] >= $group['total'];
			$state    = $complete ? 'done' : ( $current ? 'next' : 'now' );
			$current  = $current || ! $complete;
			$steps[]  = self::step( $key, $labels[ $key ], $state, $shown >= 0 ? $detail : self::of_total( $group['done'], $group['total'] ) );
		}
		// With nothing left to copy the finish is the step it is on, but only once the job runs.
		$steps[] = self::step( 'finish', __( 'Checking it arrived and clearing the page cache', 'stagebridge' ), $finished ? 'done' : ( $current || $waiting ? 'next' : 'now' ) );

		return self::report( $percent, $steps );
	}

	/**
	 * Making a full backup.
	 *
	 * @param Job $job Restore point job.
	 * @return array{percent: int|null, now: string, detail: string, steps: list<array{key: string, label: string, state: string, detail: string}>}
	 */
	private static function backup( Job $job ): array {
		$cursor = $job->cursor;
		$parts  = array_values( array_map( 'strval', (array) ( $cursor['manifest']['parts'] ?? $job->scope['parts'] ?? array() ) ) );
		if ( isset( $cursor['tables'] ) ) {
			$tables = count( (array) $cursor['tables'] );
			$table  = min( $tables, (int) ( $cursor['table'] ?? 0 ) );
		} else {
			// The pack builder counts the tables it has started; the one it is on is not done yet.
			$tables  = (int) ( $cursor['table_total'] ?? 0 );
			$started = (int) ( $cursor['manifest']['table_count'] ?? 0 );
			$table   = min( $tables, max( 0, $started - ( 0 !== (int) ( $cursor['table'] ?? 0 ) ? 1 : 0 ) ) );
		}
		if ( isset( $cursor['locations'] ) ) {
			$folders = array_values( array_map( 'strval', (array) $cursor['locations'] ) );
		} else {
			$folders = array_values( array_diff( $parts, array( RestorePoints::DATABASE ) ) );
		}
		$places                = count( $folders );
		$place                 = min( $places, (int) ( $cursor['location'] ?? 0 ) );
		$files                 = (int) ( $cursor['manifest']['file_count'] ?? 0 );
		list( $share, $about ) = self::files_share( $cursor, $folders, $place, $files );

		// A backup lists only the stages it has: no files step when no folder was chosen, no database step without the database.
		$database = array() === $parts || in_array( RestorePoints::DATABASE, $parts, true );
		$folders  = array() === $parts || array() !== array_diff( $parts, array( RestorePoints::DATABASE ) );
		$stages   = array();
		if ( $database ) {
			$exported = (int) ( $cursor['expected_database'] ?? 0 );
			$copied   = $tables > 0 ? $table / $tables : 0;
			if ( $exported > 0 ) {
				// One big table is most of many databases: bytes exported against the last backup's keep the line moving through it.
				$copied = max( $copied, min( 0.95, (int) ( $cursor['manifest']['database_size'] ?? 0 ) / $exported ) );
			}
			/* translators: 1: number done, 2: number in total. */
			$stages[ RestorePoints::DATABASE ] = array( $folders ? 35 : 95, __( 'Copying the database', 'stagebridge' ), $copied, self::of_total( $table, $tables, __( '%1$s of %2$s tables', 'stagebridge' ) ) );
		}
		if ( $folders ) {
			/* translators: %s: number of files. */
			$detail = $files > 0 ? sprintf( _n( '%s file so far', '%s files so far', $files, 'stagebridge' ), number_format_i18n( $files ) ) : '';
			if ( $files > 0 && $about > $files ) {
				/* translators: 1: files copied so far, 2: files the last backup held. */
				$detail = sprintf( __( '%1$s of about %2$s files', 'stagebridge' ), number_format_i18n( $files ), number_format_i18n( $about ) );
			}
			$stages['files'] = array( $database ? 60 : 95, __( 'Copying files', 'stagebridge' ), $share, $detail );
		}
		$stages['finish'] = array( 5, __( 'Saving the backup', 'stagebridge' ), 0, '' );
		// Collecting lists, sealing packs and cleaning up all belong to saving the backup.
		$current = in_array( $job->phase, array( 'start', RestorePoints::DATABASE ), true ) ? RestorePoints::DATABASE : ( 'files' === $job->phase ? 'files' : 'finish' );
		if ( ! isset( $stages[ $current ] ) ) {
			$current = (string) array_key_first( $stages );
		}
		return self::staged( $job, $stages, $current );
	}

	/**
	 * How far the files stage of a backup is, and about how many files it holds in all.
	 *
	 * With the last backup's files and bytes of each folder, the stage moves with the files and
	 * bytes copied against them (a real site, rc.10: the bar sat at 50% for minutes while the file
	 * count rose from 17,000 to 43,000). Without them, a folder counts its top level entries
	 * (a year of uploads, a plugin), which the walk finishes one by one. A folder is never shown
	 * done before it is.
	 *
	 * @param array<string, mixed> $cursor  Backup cursor.
	 * @param string[]             $folders Folders of the backup, in the order they are copied.
	 * @param int                  $place   Folders finished.
	 * @param int                  $files   Files copied so far.
	 * @return array{0: float, 1: int} Share of the stage and the expected number of files (0 when unknown).
	 */
	private static function files_share( array $cursor, array $folders, int $place, int $files ): array {
		$places = count( $folders );
		if ( 0 === $places ) {
			return array( 0.0, 0 );
		}
		$expected = (array) ( $cursor['expected_parts'] ?? array() );
		if ( array() !== $expected && array() === array_diff( $folders, array_keys( $expected ) ) ) {
			$walked = (array) ( $cursor['walked'] ?? array() );
			$weigh  = static function ( $counted ): float {
				$counted = (array) $counted;
				return (float) ( (int) ( $counted['bytes'] ?? 0 ) + self::FILE_BYTES * (int) ( $counted['files'] ?? 0 ) );
			};
			$total  = 0.0;
			$done   = 0.0;
			$about  = 0;
			foreach ( $folders as $index => $folder ) {
				$want   = $weigh( $expected[ $folder ] );
				$got    = $weigh( $walked[ $folder ] ?? array() );
				$about += max( (int) ( $expected[ $folder ]['files'] ?? 0 ), (int) ( $walked[ $folder ]['files'] ?? 0 ) );
				if ( $index < $place ) {
					$total += max( $want, $got );
					$done  += max( $want, $got );
				} elseif ( $index === $place ) {
					$total += max( $want, $got );
					$done  += min( $got, 0.95 * max( $want, $got ) );
				} else {
					$total += $want;
				}
			}
			return array( $total > 0 ? min( 1.0, $done / $total ) : $place / $places, $about );
		}
		$share = $place / $places;
		$about = (int) ( $cursor['expected'] ?? 0 );
		if ( $about > 0 ) {
			// Older backups only know their total file count.
			return array( max( $share, min( 0.95, $files / $about ) ), $about );
		}
		$top = (array) ( $cursor['top'] ?? array() );
		if ( $place < $places && ( $top['location'] ?? '' ) === $folders[ $place ] && (int) ( $top['total'] ?? 0 ) > 0 ) {
			$share += min( 0.95, (int) $top['done'] / (int) $top['total'] ) / $places;
		}
		return array( $share, 0 );
	}

	/**
	 * Restoring a full backup.
	 *
	 * @param Job $job Full restore job.
	 * @return array{percent: int|null, now: string, detail: string, steps: list<array{key: string, label: string, state: string, detail: string}>}
	 */
	private static function restore( Job $job ): array {
		$cursor = $job->cursor;
		$checks = count( (array) ( $cursor['checks'] ?? array() ) );
		$check  = min( $checks, (int) ( $cursor['check'] ?? 0 ) );
		$pages  = count( (array) ( $cursor['pages'] ?? array() ) );
		$page   = min( $pages, (int) ( $cursor['page'] ?? 0 ) );
		$tables = count( (array) ( $cursor['tables'] ?? array() ) );
		$table  = min( $tables, (int) ( $cursor['table'] ?? 0 ) );
		$moved  = (int) ( $cursor['restored'] ?? 0 ) + (int) ( $cursor['removed'] ?? 0 );

		// Where each stage is, from the counts its cursor keeps: entries of the backup's lists gone through
		// over how many there are. The server's percent is what the person sees, so it moves with the work.
		$total     = (array) ( $cursor['verify_total'] ?? array() );
		$catalogue = max( 0, (int) ( $total['catalogue'] ?? 0 ) );
		$listed    = max( 0, (int) ( $total['files'] ?? 0 ) );
		$share     = static function ( $state, int $of ): float {
			return $of > 0 && is_array( $state ) ? min( 1.0, (int) ( $state['count'] ?? 0 ) / $of ) : 0.0;
		};
		// The database list is checked only when the database is restored: then it is half of the check.
		$listing = isset( $total['catalogue'] ) && 0 === $catalogue ? 0.0 : 0.5;
		if ( 'files' === ( $cursor['verify_phase'] ?? '' ) ) {
			$verified = $listing + ( 1 - $listing ) * $share( $cursor['verify_files'] ?? null, $listed );
		} else {
			$verified = isset( $cursor['verify_phase'] ) ? $listing * $share( $cursor['catalogue'] ?? null, $catalogue ) : 0.0;
		}
		$copied = $pages > 0 ? $page / $pages : $share( $cursor['file_iterator'] ?? null, $listed );
		$stored = $tables > 0 ? $table / $tables : $share( $cursor['database_iterator'] ?? null, $catalogue );

		$stages = array(
			'verify'                => array( 10, __( 'Checking the backup is complete', 'stagebridge' ), $checks > 0 ? $check / $checks : $verified, '' ),
			// The safety backup is a job of its own: its share is copied into the restore's cursor as it works (RecoveryService::safety_unit()).
			'safety'                => array( 15, __( 'Saving the site as it is now', 'stagebridge' ), min( 1.0, max( 0.0, (int) ( $cursor['safety_percent'] ?? 0 ) / 100 ) ), '' ),
			/* translators: %s: number of files. */
			'files'                 => array( 40, __( 'Putting back files', 'stagebridge' ), $copied, $moved > 0 ? sprintf( _n( '%s file so far', '%s files so far', $moved, 'stagebridge' ), number_format_i18n( $moved ) ) : '' ),
			/* translators: 1: number done, 2: number in total. */
			RestorePoints::DATABASE => array( 30, __( 'Putting back the database', 'stagebridge' ), $stored, self::of_total( $table, $tables, __( '%1$s of %2$s tables', 'stagebridge' ) ) ),
			'swap'                  => array( 5, __( 'Switching over', 'stagebridge' ), 'swap' === $job->phase ? 0 : 0.8 * min( 100, max( 0, (int) ( $cursor['changes_percent'] ?? 0 ) ) ) / 100, '' ),
		);
		$parts = (array) ( $job->scope['parts'] ?? array() );
		if ( array() !== $parts && ! in_array( RestorePoints::DATABASE, $parts, true ) ) {
			// Only files are restored: no database step, and its share goes to the safety backup and the files,
			// so the time left follows the steps that run.
			unset( $stages[ RestorePoints::DATABASE ] );
			$stages['safety'][0] = 25;
			$stages['files'][0]  = 60;
		}
		// Keys, the finish and cleaning up belong to switching over, as the database step does when no database is restored.
		$current = ( in_array( $job->phase, array( 'changes', 'keys', 'finish', 'cleanup' ), true ) || ( ! isset( $stages[ $job->phase ] ) && RestorePoints::DATABASE === $job->phase ) ) ? 'swap' : $job->phase;
		return self::staged( $job, $stages, $current );
	}

	/**
	 * Creating or removing a staging site.
	 *
	 * @param Job $job Staging job.
	 * @return array{percent: int|null, now: string, detail: string, steps: list<array{key: string, label: string, state: string, detail: string}>}
	 */
	private static function staging( Job $job ): array {
		// Making staging uses the step names Home shows for the job, so both read the same.
		$phases = Admin::phases();
		$labels = StagingService::JOB_REMOVE === $job->job_type
			? array(
				'prepare'  => __( 'Letting the staging site prepare for removal', 'stagebridge' ),
				'files'    => __( 'Removing the staging files', 'stagebridge' ),
				'database' => empty( $job->scope[ Remover::FORGET ] ) ? __( 'Removing the staging database tables', 'stagebridge' ) : __( 'Leaving out the staging database', 'stagebridge' ),
				'pair'     => __( 'Forgetting the staging site', 'stagebridge' ),
			)
			: array(
				'preflight' => $phases['preflight'],
				'files'     => $phases['files'],
				'database'  => $phases['database'],
				'configure' => $phases['configure'],
				'seed'      => $phases['seed'],
				'verify'    => $phases['verify'],
			);
		$items  = StagingProgress::items( $job );
		$phase  = 'pair' === $job->phase && ! isset( $labels['pair'] ) ? 'configure' : $job->phase;
		$steps  = array();
		$passed = true;
		foreach ( $labels as $key => $label ) {
			$passed = $passed && $key !== $phase;
			$state  = in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true ) ? 'done' : ( $key === $phase ? 'now' : ( $passed ? 'done' : 'next' ) );
			/* translators: 1: number done, 2: number in total. */
			$detail  = 'now' === $state && null !== $items ? self::of_total( $items['done'], $items['total'], 'tables' === $items['unit'] ? __( '%1$s of %2$s tables', 'stagebridge' ) : __( '%1$s of %2$s files', 'stagebridge' ) ) : '';
			$steps[] = self::step( $key, $label, $state, $detail );
		}
		return self::report( StagingProgress::percent( $job ), $steps );
	}

	/**
	 * Percentage and steps of a job made of weighted stages.
	 *
	 * @param Job                                                          $job     Job.
	 * @param array<string, array{0: int, 1: string, 2: float, 3: string}> $stages  Weight, label, share done and detail of each stage, in order.
	 * @param string                                                       $current Stage the job is in.
	 * @return array{percent: int|null, now: string, detail: string, steps: list<array{key: string, label: string, state: string, detail: string}>}
	 */
	private static function staged( Job $job, array $stages, string $current ): array {
		$finished = in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true );
		$known    = $finished || isset( $stages[ $current ] );
		$before   = 0.0;
		$percent  = 0.0;
		$passed   = true;
		$steps    = array();
		foreach ( $stages as $key => list( $weight, $label, $share, $detail ) ) {
			$passed = $passed && $key !== $current && $known;
			if ( $key === $current ) {
				$percent = $before + $weight * max( 0.0, min( 1.0, $share ) );
			}
			$before += $weight;
			$state   = $finished ? 'done' : ( $key === $current ? 'now' : ( $passed ? 'done' : 'next' ) );
			$steps[] = self::step( $key, $label, $state, 'now' === $state ? $detail : '' );
		}
		return self::report( $finished ? 100 : ( $known ? (int) min( 99, floor( $percent ) ) : 0 ), $steps );
	}

	/**
	 * One step.
	 *
	 * @param string $key    Key.
	 * @param string $label  What it does.
	 * @param string $state  done, now or next.
	 * @param string $detail A count such as "128 of 412", or empty.
	 * @return array{key: string, label: string, state: string, detail: string}
	 */
	private static function step( string $key, string $label, string $state, string $detail = '' ): array {
		return array(
			'key'    => $key,
			'label'  => $label,
			'state'  => $state,
			'detail' => $detail,
		);
	}

	/**
	 * "128 of 412", or empty when there is nothing to count.
	 *
	 * @param int    $done     Done.
	 * @param int    $total    Total.
	 * @param string $template Template with %1$s and %2$s, or empty for the plain form.
	 */
	private static function of_total( int $done, int $total, string $template = '' ): string {
		if ( $total < 1 ) {
			return '';
		}
		/* translators: 1: number done, 2: number in total. */
		$template = '' === $template ? __( '%1$s of %2$s', 'stagebridge' ) : $template;
		return sprintf( $template, number_format_i18n( min( $done, $total ) ), number_format_i18n( $total ) );
	}

	/**
	 * The report, with the step it is on.
	 *
	 * @param int|null                                                               $percent Percentage, or null while unknown.
	 * @param list<array{key: string, label: string, state: string, detail: string}> $steps   Steps.
	 * @return array{percent: int|null, now: string, detail: string, steps: list<array{key: string, label: string, state: string, detail: string}>}
	 */
	private static function report( ?int $percent, array $steps ): array {
		$now    = '';
		$detail = '';
		foreach ( $steps as $step ) {
			if ( 'now' === $step['state'] ) {
				$now    = $step['label'];
				$detail = $step['detail'];
				break;
			}
		}
		return array(
			'percent' => $percent,
			'now'     => $now,
			'detail'  => $detail,
			'steps'   => $steps,
		);
	}
}
