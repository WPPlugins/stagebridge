<?php
/**
 * What on live uses a resource that an Undo is about to remove.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Recovery;

use StageBridge\Files\FileAdapter;
use StageBridge\Files\GeneratedFiles;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\NamesUses;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\PagesRunnableItems;
use StageBridge\Kernel\Contracts\SearchesUses;
use StageBridge\Kernel\IdSpaces;
use StageBridge\Kernel\IncompleteWork;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\SyncContext;
use StageBridge\WordPress\References;

defined( 'ABSPATH' ) || exit;

/**
 * A pull creates a page or picture, and live starts to use it: as the homepage, as the parent of its own pages, in
 * a menu, or in a post written since. Undo of the pull removes what it created, so it asks first, as it does for a
 * post visitors commented on. What the same Undo takes back is no use: it is gone, or as it was before the pull,
 * by the time the page or picture is removed.
 *
 * Asked while the Undo is planned, many resources at once, and again right before each is removed. A search that
 * does not fit in one request goes on in the next one (SearchesUses). The second time
 * nothing is assumed: whatever still uses it then, and was not in the review, stops the removal.
 *
 * @phpstan-import-type SiteUse from NamesUses
 */
final class UsedByNow {

	/**
	 * Plan key: what uses it, as the review showed it.
	 */
	public const PLAN = 'used_by';

	/**
	 * Plan key: every use known at the review, to tell a later one apart.
	 */
	private const KNOWN = 'uses_known';

	/**
	 * Plan key of an uploads file: the picture of the same Undo it belongs to.
	 */
	private const PICTURE = 'picture';

	/**
	 * Plan key of an uploads file: the picture it belongs to that is no part of this Undo.
	 */
	private const OTHER_PICTURE = 'other_picture';

	/**
	 * Job metric: the search for uses that is going on, or was finished (SearchesUses).
	 */
	public const SEARCH = 'uses_search';

	/** How a setting uses the page it names. */
	public const ROLES = array(
		'page_on_front'              => 'homepage',
		'page_for_posts'             => 'posts_page',
		'wp_page_for_privacy_policy' => 'privacy_page',
	);

	/** Uses the review names. */
	private const SHOWN = 3;

	/** Uses remembered by key. Of more, only the number is remembered. */
	private const REMEMBERED = 100;

	/**
	 * Jobs.
	 *
	 * @var JobStore
	 */
	private $jobs;

	/**
	 * The Undo the rest is about.
	 *
	 * @var int
	 */
	private $job = 0;

	/**
	 * Uses read in this request, by type and local key. Without an entry they were not read.
	 *
	 * @var array<string, array<int|string, list<SiteUse>>>
	 */
	private $read = array();

	/**
	 * Pictures of uploads files read in this request, by portable path.
	 *
	 * @var array<string, int>
	 */
	private $pictures = array();

	/**
	 * Pictures the plan comes to next.
	 *
	 * @var string[]
	 */
	private $coming = array();

	/**
	 * Whether this request should stop, or null when it has no limit.
	 *
	 * @var (callable(): bool)|null
	 */
	private $spent;

	/**
	 * Saves the items of the plan that are held, called before one is read. Null while an Undo runs.
	 *
	 * @var (callable(): void)|null
	 */
	private $save;

	/**
	 * Constructor.
	 *
	 * @param JobStore $jobs Jobs.
	 */
	public function __construct( JobStore $jobs ) {
		$this->jobs = $jobs;
	}

	/**
	 * Read what uses a page of resources about to be planned, in as few queries as possible.
	 *
	 * @param Job               $job     Undo.
	 * @param SyncContext       $context Sites.
	 * @param CheckpointEntry[] $entries Entries of this page whose undo removes a resource.
	 */
	public function read( Job $job, SyncContext $context, array $entries ): void {
		$this->start( $job );
		$keys     = array();
		$paths    = array();
		$adapters = $context->destination()->adapters();
		foreach ( $entries as $entry ) {
			$adapter = $adapters->get( $entry->type() );
			$key     = $entry->destination_key();
			if ( null === $key ) {
				continue;
			}
			if ( $adapter instanceof NamesUses ) {
				$keys[ $entry->type() ][] = $key;
			} elseif ( $adapter instanceof FileAdapter ) {
				$path = (string) $adapter->path_of( $key );
				if ( 0 === strpos( $path, 'uploads/' ) ) {
					$paths[] = $path;
				}
			}
		}
		foreach ( $keys as $type => $local ) {
			$adapter = $adapters->get( $type );
			if ( $adapter instanceof SearchesUses ) {
				// Searched for when the first of them is planned: an earlier request may have found them already.
				$this->coming = $local;
			} elseif ( $adapter instanceof NamesUses ) {
				foreach ( $adapter->uses_of( $local ) as $key => $uses ) {
					$this->read[ $type ][ $key ] = $uses;
				}
				$this->read[ $type ] = ( $this->read[ $type ] ?? array() ) + array_fill_keys( $local, array() );
			}
		}
		$names = $adapters->get( References::TYPE_ATTACHMENT );
		if ( array() !== $paths && $names instanceof NamesUses ) {
			global $wpdb;
			$this->pictures = GeneratedFiles::attachments( $wpdb, $paths ) + $this->pictures;
		}
	}

	/**
	 * Note on a planned removal what uses the resource now.
	 *
	 * @param Job                      $job     Undo.
	 * @param JobItem                  $item    Item being planned.
	 * @param NamesUses                $adapter Its adapter.
	 * @param string                   $key     Its local key.
	 * @param SyncContext              $context Sites.
	 * @param array<string, int|mixed> $chosen  Resources of this Undo, by UUID.
	 * @return bool Whether something that stays uses it.
	 * @throws IncompleteWork When the search goes on in the next request.
	 */
	public function note( Job $job, JobItem $item, NamesUses $adapter, string $key, SyncContext $context, array $chosen ): bool {
		$this->start( $job );
		$type = $adapter->get_type();
		if ( ! isset( $this->read[ $type ][ $key ] ) ) {
			if ( $adapter instanceof SearchesUses ) {
				$at    = array_search( $key, $this->coming, true );
				$keys  = false === $at ? array( $key ) : array_slice( $this->coming, (int) $at );
				$state = $this->search( $job, $adapter, 'plan', $key, $keys );
				$keys  = array_map( 'strval', (array) $state['keys'] );
				$found = $adapter->found_uses( $state, $keys, false );
			} else {
				$keys  = array( $key );
				$found = $adapter->uses_of( $keys );
			}
			foreach ( $keys as $local ) {
				$this->read[ $type ][ $local ] = $found[ $local ] ?? array();
			}
		}
		$uses = array();
		foreach ( $this->read[ $adapter->get_type() ][ $key ] ?? array() as $use ) {
			if ( ! $this->goes( $job, $use, $context, $chosen ) ) {
				$uses[] = $use;
			}
		}
		self::remember( $item, $uses );
		return array() !== $uses;
	}

	/**
	 * Whether something uses the resource now that the review did not name. What it finds is noted on the item.
	 *
	 * @param Job                            $job     Undo.
	 * @param JobItem                        $item    Item about to remove the resource.
	 * @param NamesUses                      $adapter Its adapter.
	 * @param string                         $key     Its local key.
	 * @param SyncContext                    $context Sites.
	 * @param (callable(JobItem): bool)|null $stays Whether what this Undo has yet to take back will stay, null when it goes.
	 */
	public function used_since( Job $job, JobItem $item, NamesUses $adapter, string $key, SyncContext $context, ?callable $stays = null ): bool {
		$this->start( $job );
		$found = $adapter instanceof SearchesUses ? $this->searched( $job, $item, $adapter, $key ) : ( $adapter->uses_of( array( $key ) )[ $key ] ?? array() );
		$uses  = array();
		foreach ( $found as $use ) {
			if ( ! $this->goes( $job, $use, $context, null, $stays ) ) {
				$uses[] = $use;
			}
		}
		$known = (array) ( $item->plan[ self::KNOWN ] ?? array() );
		$count = (int) ( $item->plan[ self::PLAN ]['count'] ?? 0 );
		$new   = count( $known ) < $count ? count( $uses ) > $count : array() !== array_diff( array_map( array( self::class, 'mark' ), $uses ), $known );
		if ( $new ) {
			self::remember( $item, $uses );
		}
		return $new;
	}

	/**
	 * Note on a planned removal of an uploads file which picture it belongs to.
	 *
	 * @param JobItem              $item    Item being planned.
	 * @param FileAdapter          $files   File adapter.
	 * @param string               $key     Its local key.
	 * @param SyncContext          $context Sites.
	 * @param array<string, mixed> $chosen  Resources of this Undo, by UUID.
	 */
	public function note_picture( JobItem $item, FileAdapter $files, string $key, SyncContext $context, array $chosen ): void {
		$picture = $this->pictures[ (string) $files->path_of( $key ) ] ?? null;
		$uuid    = null === $picture ? null : $context->destination()->identities()->uuid_for( References::TYPE_ATTACHMENT, (string) $picture );
		if ( null !== $uuid && isset( $chosen[ $uuid ] ) ) {
			$item->plan[ self::PICTURE ] = $uuid;
		} elseif ( null !== $picture ) {
			// Its record came with another pull, or was not chosen: it stays, and a record without its file shows nothing.
			$item->plan[ self::OTHER_PICTURE ] = $picture;
		}
	}

	/**
	 * Whether an uploads file belongs to a picture that this Undo left on the site.
	 *
	 * @param Job         $job     Undo.
	 * @param JobItem     $item    Item about to remove the file.
	 * @param SyncContext $context Sites.
	 */
	public function picture_stays( Job $job, JobItem $item, SyncContext $context ): bool {
		$other = (int) ( $item->plan[ self::OTHER_PICTURE ] ?? 0 );
		if ( $other > 0 ) {
			$adapter = $context->destination()->adapters()->get( References::TYPE_ATTACHMENT );
			return null !== $adapter && null !== $adapter->fingerprint( (string) $other );
		}
		$uuid = $item->plan_string( self::PICTURE );
		if ( null === $uuid ) {
			return false;
		}
		$picture = $this->jobs->find_item( $job->id, $uuid );
		if ( null === $picture || ItemStatus::COMMITTED === $picture->status ) {
			return false;
		}
		$adapter = $context->destination()->adapters()->get( References::TYPE_ATTACHMENT );
		$key     = $context->destination()->identities()->local_key_for( $uuid ) ?? $picture->plan_string( 'destination_key' );
		return null !== $adapter && null !== $key && null !== $adapter->fingerprint( $key );
	}

	/**
	 * The picture an uploads file belongs to, noted when the Undo was planned: the UUID of its item in this Undo,
	 * an empty text when its record is not part of this Undo and stays, or null when the file belongs to none.
	 *
	 * @param JobItem $item Item of a file.
	 */
	public static function picture_of( JobItem $item ): ?string {
		return (int) ( $item->plan[ self::OTHER_PICTURE ] ?? 0 ) > 0 ? '' : $item->plan_string( self::PICTURE );
	}

	/**
	 * Why such a file is left as it is.
	 */
	public static function picture_note(): string {
		return __( 'Stays with its picture in the media library.', 'stagebridge' );
	}

	/**
	 * What the review says about the uses of an item, or an empty text.
	 *
	 * @param JobItem $item Item.
	 */
	public static function text( JobItem $item ): string {
		$noted = $item->plan[ self::PLAN ] ?? null;
		return is_array( $noted ) ? self::in_words( (array) ( $noted['uses'] ?? array() ), (int) ( $noted['count'] ?? 0 ) ) : '';
	}

	/**
	 * Uses in words, or an empty text.
	 *
	 * @param array<int, mixed> $uses  The first of them.
	 * @param int               $count How many there are.
	 */
	public static function in_words( array $uses, int $count ): string {
		if ( array() === $uses ) {
			return '';
		}
		$texts = array();
		foreach ( $uses as $use ) {
			$texts[] = self::use_text( (string) ( $use['as'] ?? '' ), (string) ( $use['name'] ?? '' ), (string) ( $use['key'] ?? '' ) );
		}
		$texts = array_values( array_unique( $texts ) );
		$more  = $count - count( $uses );
		if ( $more > 0 ) {
			/* translators: %d: number of other things that use a page or picture. */
			$texts[] = sprintf( _n( '%d more', '%d more', $more, 'stagebridge' ), $more );
		}
		return implode( ', ', $texts );
	}

	/**
	 * One use in words.
	 *
	 * @param string $how  How it is used.
	 * @param string $name Name of what uses it.
	 * @param string $key  Its local key.
	 */
	private static function use_text( string $how, string $name, string $key ): string {
		$name = '' === $name ? __( '(no title)', 'stagebridge' ) : $name;
		switch ( $how ) {
			case 'homepage':
				return __( 'it is your homepage', 'stagebridge' );
			case 'posts_page':
				return __( 'it is the page that lists your posts', 'stagebridge' );
			case 'privacy_page':
				return __( 'it is your privacy policy page', 'stagebridge' );
			case 'menu':
				return __( 'it is in a menu', 'stagebridge' );
			case 'parent':
				/* translators: %s: page title. */
				return sprintf( __( 'the page "%s" is below it', 'stagebridge' ), $name );
			case 'shows':
				/* translators: %s: title of a post, page or category. */
				return sprintf( __( '"%s" uses it', 'stagebridge' ), $name );
		}
		/* translators: %s: name of a setting as the database has it. */
		return sprintf( __( 'the setting %s uses it', 'stagebridge' ), $key );
	}

	/**
	 * Whether this Undo takes a use back: what uses the resource is removed or put back as it was before the pull.
	 *
	 * @param Job                            $job     Undo.
	 * @param array                          $by      Use.
	 * @phpstan-param SiteUse           $by
	 * @param SyncContext                    $context Sites.
	 * @param array<string, mixed>|null      $chosen  While it is planned, the resources of this Undo by UUID. Null while it runs: only what is still to be undone counts.
	 * @param (callable(JobItem): bool)|null $stays   Whether an item still to be undone will stay after all, null when none does.
	 */
	private function goes( Job $job, array $by, SyncContext $context, ?array $chosen, ?callable $stays = null ): bool {
		$identities = $context->destination()->identities();
		$adapters   = $context->destination()->adapters();
		$space      = array(
			NamesUses::BY_POST => IdSpaces::POSTS,
			NamesUses::BY_TERM => IdSpaces::TERMS,
		)[ $by['of'] ] ?? null;
		foreach ( $adapters->types() as $type ) {
			$declared = IdSpaces::space( $type );
			if ( $declared !== $space && null !== $declared ) {
				continue;
			}
			if ( null !== $space && null === $declared && ! $adapters->get( $type ) instanceof OverlayAdapter && ! $adapters->get( $type ) instanceof \StageBridge\Kernel\Contracts\PluginAdapter ) {
				// Keyed by name: options, files, plugins.
				continue;
			}
			foreach ( $by['keys'] as $key ) {
				$uuid = $identities->uuid_for( $type, $key );
				if ( null === $uuid || ( null !== $chosen && ! isset( $chosen[ $uuid ] ) ) ) {
					continue;
				}
				if ( null !== $this->save ) {
					// Planned a moment ago, it may not be saved yet. Its answer counts here.
					( $this->save )();
				}
				$item = $this->jobs->find_item( $job->id, $uuid );
				if ( null === $item ) {
					if ( null !== $chosen ) {
						// Its turn in the plan comes later.
						return true;
					}
					continue;
				}
				if ( in_array( $item->status, ItemStatus::RUNNABLE, true ) && ( null === $stays || ! $stays( $item ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Keep what uses a resource on its item.
	 *
	 * @param JobItem $item Item.
	 * @param array   $uses Uses.
	 * @phpstan-param list<SiteUse> $uses
	 */
	private static function remember( JobItem $item, array $uses ): void {
		unset( $item->plan[ self::PLAN ], $item->plan[ self::KNOWN ] );
		if ( array() === $uses ) {
			return;
		}
		$shown = array();
		foreach ( array_slice( $uses, 0, self::SHOWN ) as $use ) {
			$shown[] = array(
				'as'   => $use['as'],
				'name' => mb_substr( $use['name'], 0, 100 ),
				'key'  => $use['keys'][0] ?? '',
			);
		}
		$item->plan[ self::PLAN ]  = array(
			'count' => count( $uses ),
			'uses'  => $shown,
		);
		$item->plan[ self::KNOWN ] = array_map( array( self::class, 'mark' ), array_slice( $uses, 0, self::REMEMBERED ) );
	}

	/**
	 * A use as one short text.
	 *
	 * @param array $by Use.
	 * @phpstan-param SiteUse $by
	 */
	private static function mark( array $by ): string {
		return $by['as'] . ' ' . $by['of'] . ' ' . ( $by['keys'][0] ?? '' );
	}

	/**
	 * Keys of the same type the Undo removes next, so they are read together.
	 *
	 * @param Job     $job  Undo.
	 * @param JobItem $item Item about to run.
	 * @param string  $key  Its local key.
	 * @return list<string>
	 */
	private function next_keys( Job $job, JobItem $item, string $key ): array {
		$keys = array( $key );
		if ( $this->jobs instanceof PagesRunnableItems ) {
			foreach ( $this->jobs->runnable_after( $job->id, $item->seq, $item->id, 200 ) as $next ) {
				$local = $next->plan_string( 'destination_key' );
				if ( $next->type === $item->type && Rollback::REMOVE === $next->plan_string( 'rollback' ) && null !== $local ) {
					$keys[] = $local;
				}
			}
		}
		return $keys;
	}

	/**
	 * What uses a resource right before it is removed, from one search for all that are removed next. What changed
	 * on the site since the search began is looked at, and what it found is read again: this Undo may have taken it
	 * back.
	 *
	 * @param Job          $job     Undo.
	 * @param JobItem      $item    Item about to remove the resource.
	 * @param SearchesUses $adapter Its adapter.
	 * @param string       $key     Its local key.
	 * @return list<array{as: string, of: string, keys: list<string>, name: string}>
	 * @throws IncompleteWork When the search goes on in the next request.
	 */
	private function searched( Job $job, JobItem $item, SearchesUses $adapter, string $key ): array {
		$fresh = null;
		if ( $this->covers( $job, $adapter, 'run', $key ) && ! empty( $job->metrics[ self::SEARCH ]['done'] ) ) {
			$fresh                        = $adapter->refresh_uses( $job->metrics[ self::SEARCH ] );
			$job->metrics[ self::SEARCH ] = $fresh ?? array();
		}
		while ( empty( $fresh['done'] ) ) {
			// A new one, also when the last one got too old, or one that must read a part of the site again.
			$state = $this->search( $job, $adapter, 'run', $key, $this->covers( $job, $adapter, 'run', $key ) ? array() : $this->next_keys( $job, $item, $key ) );
			$fresh = $adapter->refresh_uses( $state ) ?? array();

			$job->metrics[ self::SEARCH ] = $fresh;
		}
		return $adapter->found_uses( $fresh, array( $key ), true )[ $key ] ?? array();
	}

	/**
	 * Whether the search kept with the job, finished or not, is for this resource.
	 *
	 * @param Job          $job     Undo.
	 * @param SearchesUses $adapter Adapter.
	 * @param string       $purpose Plan or run: a search of the plan can be days old when the Undo runs.
	 * @param string       $key     Local key.
	 */
	private function covers( Job $job, SearchesUses $adapter, string $purpose, string $key ): bool {
		$state = $job->metrics[ self::SEARCH ] ?? null;
		return is_array( $state ) && ( $state['for'] ?? '' ) === $purpose && ( $state['type'] ?? '' ) === $adapter->get_type() && in_array( $key, (array) $state['keys'], true );
	}

	/**
	 * The finished search for a resource. One that was begun goes on, else a new one begins. It is kept with the
	 * job, which is saved at the end of every request.
	 *
	 * @param Job          $job     Undo.
	 * @param SearchesUses $adapter Adapter.
	 * @param string       $purpose Plan or run.
	 * @param string       $key     Local key.
	 * @param string[]     $keys    Local keys to look for with it, when a new search begins.
	 * @return array<string, mixed>
	 * @throws IncompleteWork When it goes on in the next request.
	 */
	private function search( Job $job, SearchesUses $adapter, string $purpose, string $key, array $keys ): array {
		$state = $this->covers( $job, $adapter, $purpose, $key ) ? $job->metrics[ self::SEARCH ] : array();
		if ( empty( $state['done'] ) ) {
			$state = $adapter->search_uses( $keys, $state, $this->spent );

			$state['for']  = $purpose;
			$state['type'] = $adapter->get_type();

			$job->metrics[ self::SEARCH ] = $state;
			if ( empty( $state['done'] ) ) {
				// The number tells a run without an open tab that the search moves on (JobStepper::signature()).
				throw new IncompleteWork( 'comparing', array( 'step' => (int) ( $state['steps'] ?? 0 ) ) );
			}
		}
		return $state;
	}

	/**
	 * Forget what was read for another Undo.
	 *
	 * @param Job $job Undo.
	 */
	private function start( Job $job ): void {
		if ( $this->job !== $job->id ) {
			$this->job      = $job->id;
			$this->read     = array();
			$this->pictures = array();
		}
	}

	/**
	 * Forget what was read. Called when a request starts, because the site can change between two.
	 *
	 * @param (callable(): bool)|null $spent Whether the request should stop, null when it has no limit.
	 * @param (callable(): void)|null $save  Saves the items of the plan that are held (PlannedItems), null when none are.
	 */
	public function forget( ?callable $spent = null, ?callable $save = null ): void {
		$this->spent    = $spent;
		$this->save     = $save;
		$this->read     = array();
		$this->coming   = array();
		$this->pictures = array();
	}
}
