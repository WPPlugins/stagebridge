<?php
/**
 * What goes or stays together in an Undo: a page and what other adapters keep on it.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Recovery;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\HoldsVisitorComments;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\LooksOnce;
use StageBridge\Kernel\Contracts\NamesUses;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\FailedReads;
use StageBridge\Kernel\FieldSelection;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\IdSpaces;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\LinkOnlyChange;
use StageBridge\Kernel\RemovedInJob;
use StageBridge\Kernel\SyncContext;
use StageBridge\WordPress\OlderForm;

defined( 'ABSPATH' ) || exit;

/**
 * The Elementor design of a page, its SEO fields, its Astra settings and its ACF values are resources of their
 * own on the row of the page (IdSpaces). An Undo that takes the page to the trash takes them along. So the page and
 * what is on its row go together or stay together: where a person changed one of them, or keeps it, none goes
 * and the page asks, as in a push or pull (Executor::prepare_followers()). Without this a page stayed online with
 * its design removed, or went to the trash with a person's design.
 *
 * Read within RemovedInJob: what this Undo removed before still counts as there for what names it.
 */
final class ChangedOnRow {

	/** Most users of a row looked at in one check. */
	private const MOST = 200;

	/**
	 * Job store.
	 *
	 * @var JobStore
	 */
	private $jobs;

	/**
	 * What live uses by now.
	 *
	 * @var UsedByNow
	 */
	private $uses;

	/**
	 * Undo.
	 *
	 * @var Job
	 */
	private $job;

	/**
	 * Sites.
	 *
	 * @var SyncContext
	 */
	private $context;

	/**
	 * Items looked at in this check, by UUID, and whether each stays. One that is being looked at counts as going.
	 *
	 * @var array<string, bool>
	 */
	private $seen = array();

	/**
	 * Constructor.
	 *
	 * @param JobStore    $jobs    Job store.
	 * @param UsedByNow   $uses    What live uses by now.
	 * @param Job         $job     Undo.
	 * @param SyncContext $context Sites.
	 */
	public function __construct( JobStore $jobs, UsedByNow $uses, Job $job, SyncContext $context ) {
		$this->jobs    = $jobs;
		$this->uses    = $uses;
		$this->job     = $job;
		$this->context = $context;
	}

	/**
	 * Whether an item may not run because something else on its row changed or is kept, or because the row stays.
	 * What the Undo itself checks of the item is not checked here again.
	 *
	 * @param JobItem $item Item about to run: the row, or something on it.
	 * @param string  $key  Local key of the row.
	 * @throws \RuntimeException When the database did not answer.
	 */
	public function holds( JobItem $item, string $key ): bool {
		$space = IdSpaces::space( $item->type );
		if ( null === $space ) {
			return false;
		}
		$held       = false;
		$this->seen = array();
		$failed     = FailedReads::count();
		RemovedInJob::during(
			$this->jobs,
			$this->job->id,
			$this->context->destination()->identities(),
			function () use ( $item, $key, $space, &$held ): void {
				if ( IdSpaces::owns_rows( $item->type ) ) {
					$held = self::goes( $item ) && $this->changed_beside( $key, $space, $item->type );
					return;
				}
				$row  = $this->row( $key, $space );
				$held = null !== $row && self::goes( $row ) && $this->row_stays( $row, $key, $space, $item->type );
			}
		);
		if ( ! $held ) {
			self::check( $failed );
		}
		return $held;
	}

	/**
	 * Stop when the database refused a question of a look that found nothing. WordPress reads a refused question as
	 * a page without fields, so a person's change would look like nothing there and go with the page.
	 *
	 * @param int $failed Failed reads before the look.
	 * @throws \RuntimeException When there are more by now.
	 */
	private static function check( int $failed ): void {
		if ( FailedReads::count() !== $failed ) {
			throw new \RuntimeException( 'The database did not answer a question about what is on this site.' );
		}
	}

	/**
	 * Whether a row this Undo is to take away stays: it changed, something on it did, or live started to use it.
	 *
	 * @param JobItem $row   Item of the row.
	 * @param string  $key   Local key.
	 * @param string  $space Space of the row.
	 * @param string  $but   Type on the row that is not looked at.
	 */
	private function row_stays( JobItem $row, string $key, string $space, string $but = '' ): bool {
		$this->seen[ $row->uuid ] = false;
		$this->seen[ $row->uuid ] = $this->changed( $row->type, $row->uuid, $key ) || $this->changed_beside( $key, $space, $but ) || $this->used( $row, $key );
		return $this->seen[ $row->uuid ];
	}

	/**
	 * Whether something that stays uses the row, and the review did not name it.
	 *
	 * @param JobItem $row Item of the row.
	 * @param string  $key Local key.
	 */
	private function used( JobItem $row, string $key ): bool {
		$adapter = $this->context->destination()->adapters()->get( $row->type );
		// A copy: what is found is noted on the item when it is its turn.
		return Rollback::REMOVE === $row->plan_string( 'rollback' ) && $adapter instanceof NamesUses
			&& $this->uses->used_since( $this->job, clone $row, $adapter, $key, $this->context, array( $this, 'user_stays' ) );
	}

	/**
	 * Whether something that uses a row, and that this Undo has yet to take back, will stay.
	 *
	 * @param JobItem $user Its item.
	 * @throws \RuntimeException When the database did not answer.
	 */
	public function user_stays( JobItem $user ): bool {
		if ( isset( $this->seen[ $user->uuid ] ) || count( $this->seen ) >= self::MOST ) {
			return $this->seen[ $user->uuid ] ?? false;
		}
		$this->seen[ $user->uuid ] = false;

		$failed = FailedReads::count();
		$key    = $this->context->destination()->identities()->local_key_for( $user->uuid );
		$space  = IdSpaces::space( $user->type );
		if ( null === $key ) {
			return false;
		}
		$row = null === $space || IdSpaces::owns_rows( $user->type ) ? $user : $this->row( $key, $space );
		if ( null === $space || null === $row || ! self::goes( $row ) ) {
			$stays = $this->changed( $user->type, $user->uuid, $key );
		} else {
			$stays = $this->seen[ $row->uuid ] || $this->row_stays( $row, $key, $space );
		}
		if ( ! $stays ) {
			self::check( $failed );
		}
		$this->seen[ $user->uuid ] = $stays;
		return $stays;
	}

	/**
	 * The item of this Undo for the row itself, such as the page, or null when it was not chosen.
	 *
	 * @param string $key   Local key.
	 * @param string $space Space of the row.
	 */
	private function row( string $key, string $space ): ?JobItem {
		foreach ( IdSpaces::types()[ $space ] ?? array() as $type ) {
			$uuid = IdSpaces::owns_rows( $type ) ? $this->context->destination()->identities()->uuid_for( $type, $key ) : null;
			$row  = null === $uuid ? null : $this->jobs->find_item( $this->job->id, $uuid );
			if ( null !== $row ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Whether this Undo is to take a row away and has not yet: created by the deployment, or taken out of the trash by it.
	 *
	 * @param JobItem $row Item of the row.
	 */
	private static function goes( JobItem $row ): bool {
		return ( Rollback::REMOVE === $row->plan_string( 'rollback' ) || ! empty( $row->plan['removed'] ) )
			&& ( ItemStatus::CONFLICT === $row->status || self::kept( $row ) || in_array( $row->status, ItemStatus::RUNNABLE, true ) );
	}

	/**
	 * Whether a person chose to keep a resource as it is.
	 *
	 * @param JobItem $item Item.
	 */
	private static function kept( JobItem $item ): bool {
		return ItemStatus::SKIPPED === $item->status && isset( $item->plan['resolution'] );
	}

	/**
	 * Whether anything else kept on the row changed.
	 *
	 * @param string $key   Local key.
	 * @param string $space Space of the row.
	 * @param string $but   Type that is not looked at.
	 */
	private function changed_beside( string $key, string $space, string $but ): bool {
		$types = array();
		foreach ( IdSpaces::types()[ $space ] ?? array() as $type ) {
			if ( $type !== $but && ! IdSpaces::owns_rows( $type ) ) {
				$types[] = $type;
			}
		}
		// All at once: every row of a large Undo asks this.
		$uuids = IdSpaces::uuids_under( $this->context->destination()->identities(), $types, $key );
		$look  = function () use ( $types, $uuids, $key ): bool {
			return $this->any_changed( $types, $uuids, $key );
		};
		$site  = array() === $types || IdSpaces::POSTS !== $space || ! ctype_digit( $key ) ? null : $this->context->destination()->adapters()->get( $types[0] );
		// On staging each read opens the site and reads the page anew. One read serves all, unless someone saves meanwhile.
		return ( $site instanceof LooksOnce ? $site->look_once( $key, $look ) : null ) ?? $look();
	}

	/**
	 * Whether any of these resources on a row changed, or is there without a record.
	 *
	 * @param string[]              $types Their types.
	 * @param array<string, string> $uuids UUID by type, for those that have one.
	 * @param string                $key   Local key.
	 */
	private function any_changed( array $types, array $uuids, string $key ): bool {
		foreach ( $types as $type ) {
			$uuid = $uuids[ $type ] ?? null;
			if ( null !== $uuid && $this->changed( $type, $uuid, $key ) ) {
				return true;
			}
			$adapter = null === $uuid ? $this->context->destination()->adapters()->get( $type ) : null;
			if ( null !== $adapter && self::made_since( $adapter, $key ) ) {
				// Nobody recorded it, also when this Undo took the one before.
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether one resource on the row is not as this Undo expects it.
	 *
	 * @param string $type Its type.
	 * @param string $uuid Its UUID.
	 * @param string $key  Local key.
	 */
	private function changed( string $type, string $uuid, string $key ): bool {
		$adapter = $this->context->destination()->adapters()->get( $type );
		if ( null === $adapter ) {
			return false;
		}
		$undo = $this->jobs->find_item( $this->job->id, $uuid );
		if ( null !== $undo ) {
			if ( ItemStatus::CONFLICT === $undo->status || self::kept( $undo ) ) {
				return true;
			}
			if ( ItemStatus::COMMITTED === $undo->status ) {
				// Removed before the row: there again, a person saved it since.
				return Action::DELETE === $undo->action && null !== Rollback::present( $adapter, $key, true );
			}
			if ( in_array( $undo->status, ItemStatus::RUNNABLE, true ) ) {
				return self::commented( $adapter, $undo, $key )
					|| ( self::differs( $adapter, $key, $undo->plan_string( 'current_fingerprint' ), $undo->plan['selected_fields'] ?? null )
						&& ! LinkOnlyChange::only_link( $undo->plan_string( 'current_unlinked' ), LinkOnlyChange::of_resource( $adapter, $key ) ) );
			}
			if ( ItemStatus::SKIPPED !== $undo->status || empty( $undo->plan['blocked'] ) ) {
				return false;
			}
		}
		// Not chosen for this Undo, or its plugin is off: compared with what the deployment left.
		$deployed = $this->jobs->find_item( (int) ( $this->job->scope['deployment'] ?? 0 ), $uuid );
		if ( null === $deployed || ItemStatus::COMMITTED !== $deployed->status ) {
			// The deployment did not bring it, so it came later, by a person or by another push or pull.
			return self::made_since( $adapter, $key );
		}
		if ( Action::ADOPT === $deployed->action ) {
			// Came with the row with nothing in it, such as empty SEO fields.
			return self::differs( $adapter, $key, $deployed->plan_string( 'source_fingerprint' ), null );
		}
		$entry = CheckpointEntry::of( $deployed );
		return null !== $entry && Rollback::REOPEN !== $entry->action()
			&& self::differs( $adapter, $key, $entry->deployed_fingerprint(), Rollback::REMOVE === $entry->action() ? null : $entry->selected_fields() );
	}

	/**
	 * Whether there is something on a row that the deployment did not bring. Data that belongs to a page
	 * (OverlayAdapter), such as SEO fields, can read as there with nothing in it.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string          $key     Local key.
	 */
	private static function made_since( ResourceAdapter $adapter, string $key ): bool {
		if ( null === Rollback::present( $adapter, $key, true ) ) {
			return false;
		}
		if ( ! $adapter instanceof OverlayAdapter ) {
			return true;
		}
		$fields = $adapter->export( $key );
		unset( $fields[ $adapter->owner_field() ] );
		return ! self::blank( $fields );
	}

	/**
	 * Whether a value holds nothing, at any depth.
	 *
	 * @param mixed $value Value.
	 */
	private static function blank( $value ): bool {
		foreach ( is_array( $value ) ? $value : array() as $part ) {
			if ( ! self::blank( $part ) ) {
				return false;
			}
		}
		return is_array( $value ) || null === $value || '' === $value;
	}

	/**
	 * Whether a visitor commented on the row since the review.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 * @param JobItem         $undo    Item of the row.
	 * @param string          $key     Local key.
	 */
	private static function commented( ResourceAdapter $adapter, JobItem $undo, string $key ): bool {
		if ( ! isset( $undo->plan['newest_comment'] ) || ! $adapter instanceof HoldsVisitorComments ) {
			return false;
		}
		$comments = $adapter->visitor_comments( $key );
		return $comments['newest'] > (int) $undo->plan['newest_comment'] || $comments['count'] > (int) ( $undo->plan['visitor_comments'] ?? 0 );
	}

	/**
	 * Whether what is there now differs from a recorded fingerprint, also in the form earlier versions read (OlderForm).
	 * Nothing there, or nothing recorded, is no change.
	 *
	 * @param ResourceAdapter $adapter  Adapter.
	 * @param string          $key      Local key.
	 * @param string|null     $recorded Fingerprint recorded.
	 * @param mixed           $fields   Fields it is of, null for all.
	 */
	private static function differs( ResourceAdapter $adapter, string $key, ?string $recorded, $fields ): bool {
		$read = static function () use ( $adapter, $key, $fields ): ?string {
			$now = $adapter->fingerprint( $key );
			return null === $now || ! is_array( $fields ) ? $now : Fingerprint::of( FieldSelection::values( $adapter->export( $key ), array_values( array_map( 'strval', $fields ) ) ) );
		};
		$now  = null === $recorded ? null : $read();
		return null !== $now && $now !== $recorded && OlderForm::run( $read ) !== $recorded;
	}
}
