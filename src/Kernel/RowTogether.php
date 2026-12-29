<?php
/**
 * What goes or stays together in a push or pull: a page and the design another adapter keeps on it.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\HoldsVisitorComments;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\PagesDiscovery;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\WordPress\PostCaches;

defined( 'ABSPATH' ) || exit;

/**
 * The Elementor design of a page is a resource of its own on the row of the page (IdSpaces) and is removed right
 * before it. A request can end between the two, and a person can save either after the review. Without this the page went to the
 * trash with the design that person had just saved, or stayed online with its design taken off.
 *
 * SEO fields, theme settings and the like (OverlayAdapter) follow the removal of their owner in another way
 * (Executor::prepare_followers()) and are not looked at here. ChangedOnRow is the same rule for an Undo.
 */
final class RowTogether {

	/**
	 * Put the removal of what is on a row right before the removal of the row. All designs used to go first, so with
	 * many removals a page could be online for minutes without its design.
	 *
	 * @param JobItem[] $items Removals in the order they would run.
	 * @return list<JobItem>
	 */
	public static function next_to_its_row( array $items ): array {
		$rows = array();
		foreach ( $items as $item ) {
			if ( IdSpaces::owns_rows( $item->type ) && null !== $item->plan_string( 'destination_key' ) ) {
				$rows[ IdSpaces::space( $item->type ) . ':' . $item->plan_string( 'destination_key' ) ] = $item->uuid;
			}
		}
		$rest = array();
		$with = array();
		foreach ( $items as $item ) {
			$row = IdSpaces::owns_rows( $item->type ) ? null : ( $rows[ IdSpaces::space( $item->type ) . ':' . $item->plan_string( 'destination_key' ) ] ?? null );
			if ( null === $row ) {
				$rest[] = $item;
			} else {
				$with[ $row ][] = $item;
			}
		}
		$ordered = array();
		foreach ( $rest as $item ) {
			foreach ( $with[ $item->uuid ] ?? array() as $on_it ) {
				$ordered[] = $on_it;
			}
			$ordered[] = $item;
		}
		return $ordered;
	}

	/**
	 * Whether something on a row that is about to be removed is not as it was reviewed: changed since, waiting for a
	 * person's answer, or saved again after this job took it off.
	 *
	 * Read from the database: another request can have saved it a moment ago.
	 *
	 * @param JobStore    $jobs      Job store.
	 * @param Job         $job       Job.
	 * @param SyncContext $context   Sites.
	 * @param JobItem     $row       Item of the row, such as the page.
	 * @param string      $key       Its local key on the destination.
	 * @param callable    $unchanged Called with an adapter, a key and an item: whether what is stored is what the check noted.
	 * @phpstan-param callable(ResourceAdapter, string, JobItem): bool $unchanged
	 */
	public static function changed_on( JobStore $jobs, Job $job, SyncContext $context, JobItem $row, string $key, callable $unchanged ): bool {
		$space = IdSpaces::space( $row->type );
		if ( null === $space || ! IdSpaces::owns_rows( $row->type ) ) {
			return false;
		}
		$adapters = array();
		foreach ( IdSpaces::types()[ $space ] ?? array() as $type ) {
			$adapter = IdSpaces::owns_rows( $type ) ? null : $context->destination()->adapters()->get( $type );
			if ( null !== $adapter && ! $adapter instanceof OverlayAdapter ) {
				$adapters[ $type ] = $adapter;
			}
		}
		$uuids = IdSpaces::uuids_under( $context->destination()->identities(), array_map( 'strval', array_keys( $adapters ) ), $key );
		foreach ( $adapters as $type => $adapter ) {
			PostCaches::read_again( $adapter, $key );
			$now = $adapter->fingerprint( $key );
			if ( null === $now ) {
				continue;
			}
			$uuid = $uuids[ $type ] ?? null;
			if ( null === $uuid ) {
				// The check gave everything it found an identity, and a removal takes it back: this was saved since.
				if ( $adapter instanceof PagesDiscovery && array() !== $adapter->discovers( array( $key ) ) ) {
					return true;
				}
				continue;
			}
			$item = $jobs->find_item( $job->id, $uuid );
			if ( null === $item || ( ItemStatus::COMMITTED === $item->status && Action::DELETE !== $item->action ) ) {
				continue;
			}
			$reviewed = $item->plan_string( 'destination_fingerprint' );
			if ( in_array( $item->status, array( ItemStatus::CONFLICT, ItemStatus::COMMITTED ), true )
				|| ( null !== $reviewed && $now !== $reviewed && ! $unchanged( $adapter, $key, $item ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the row under something that is about to be removed stays, though the source has it no more: it was left
	 * out, it waits for a person's answer, or it is not as it was reviewed.
	 *
	 * @param JobStore    $jobs      Job store.
	 * @param Job         $job       Job.
	 * @param SyncContext $context   Sites.
	 * @param JobItem     $item      Item on the row, such as the design.
	 * @param string      $key       Its local key on the destination.
	 * @param callable    $unchanged Called with an adapter, a key and an item: whether what is stored is what the check noted.
	 * @phpstan-param callable(ResourceAdapter, string, JobItem): bool $unchanged
	 */
	public static function row_stays( JobStore $jobs, Job $job, SyncContext $context, JobItem $item, string $key, callable $unchanged ): bool {
		$space = IdSpaces::space( $item->type );
		if ( null === $space || IdSpaces::owns_rows( $item->type ) || $context->destination()->adapter( $item->type ) instanceof OverlayAdapter ) {
			return false;
		}
		$owners = array_values( array_filter( IdSpaces::types()[ $space ] ?? array(), array( IdSpaces::class, 'owns_rows' ) ) );
		foreach ( IdSpaces::uuids_under( $context->destination()->identities(), $owners, $key ) as $type => $uuid ) {
			$row     = $jobs->find_item( $job->id, $uuid );
			$adapter = $context->destination()->adapters()->get( $type );
			if ( null === $row || null === $adapter || null !== $row->plan_string( 'source_fingerprint' ) ) {
				// The source still has the page and only took its design off.
				continue;
			}
			PostCaches::read_again( $adapter, $key );
			$now = $adapter->fingerprint( $key );
			if ( null === $now ) {
				continue;
			}
			if ( Action::DELETE !== $row->action || ! in_array( $row->status, ItemStatus::RUNNABLE, true )
				|| ( $now !== $row->plan_string( 'destination_fingerprint' ) && ! $unchanged( $adapter, $key, $row ) )
				|| null !== self::new_comments( $adapter, $row, $key )
				|| isset( SettingTargets::named( $context )[ $type . ':' . $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What visitors wrote on a page about to be removed when there is more than the review showed, else null.
	 *
	 * @param ResourceAdapter $adapter Its adapter.
	 * @param JobItem         $item    Its item.
	 * @param string          $key     Its local key.
	 * @return array{count: int, newest: int}|null
	 */
	public static function new_comments( ResourceAdapter $adapter, JobItem $item, string $key ): ?array {
		if ( ! isset( $item->plan['newest_comment'] ) || ! $adapter instanceof HoldsVisitorComments ) {
			return null;
		}
		$comments = $adapter->visitor_comments( $key );
		$more     = $comments['newest'] > (int) $item->plan['newest_comment'] || $comments['count'] > (int) ( $item->plan['visitor_comments'] ?? 0 );
		return $more ? $comments : null;
	}
}
