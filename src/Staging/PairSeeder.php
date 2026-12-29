<?php
/**
 * First identities and baseline of a new same host pair.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Answer;
use StageBridge\Database\SureOption;
use StageBridge\Files\FileAdapter;
use StageBridge\Kernel\Contracts\ChecksRowIds;
use StageBridge\Kernel\Contracts\CommitsBaselines;
use StageBridge\Kernel\Contracts\CreationData;
use StageBridge\Kernel\Contracts\IdentityMap;
use StageBridge\Kernel\Contracts\KeyedByRowId;
use StageBridge\Kernel\Contracts\MapsIdentitiesInBulk;
use StageBridge\Kernel\Contracts\PagesDiscovery;
use StageBridge\Kernel\Contracts\BucketedAdapter;
use StageBridge\Kernel\Contracts\PrimesIdentities;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\SourceActivity;
use StageBridge\Kernel\IncompleteWork;
use StageBridge\Kernel\Planner;
use StageBridge\Kernel\Resources\BaselineEntry;
use StageBridge\Kernel\Site;
use StageBridge\Kernel\Contracts\PlanningSnapshot;
use StageBridge\Kernel\Contracts\RequiresIdentityCoverage;
use StageBridge\Kernel\Contracts\SeedsInPages;
use StageBridge\Kernel\Storage\WpdbResourceTable;
use StageBridge\Kernel\Uuid;
use StageBridge\Recovery\DatabaseFailure;
use StageBridge\WordPress\LoadedContent;

defined( 'ABSPATH' ) || exit;

/**
 * Gives every resource the same UUID on both sites and commits a baseline,
 * so the first sync after provisioning plans nothing.
 *
 * Staging is a copy of live with the same numeric IDs and paths, so a
 * resource is matched by its local key. Live keeps the UUIDs it already
 * has (or gets new ones); staging maps the same UUID to the same key.
 *
 * This happens in three passes. Payloads refer to other resources by UUID,
 * and reading a payload gives any referenced resource without a UUID a new
 * one. So every live identity is mapped onto staging first, for every
 * type, and only then is staging read and the baseline committed. Mappings
 * of resources staging turns out not to have are removed again.
 *
 * Live is in use meanwhile, so its list of resources can lose, gain or
 * reorder entries between two requests. The first pass (identities) never
 * continues at a position in it: each request maps what staging has no
 * identity for yet. The second (copied) goes the other way for posts, terms
 * and other rows with an ID: what staging holds and has no identity for, such
 * as a post live has trashed since the copy, gets the identity of the same
 * row on live, so a post restored later is still the same post.
 *
 * The baseline records what staging holds, which is what live held when it
 * was copied. Resources whose fingerprints already match therefore plan
 * nothing. If live changed while it was being copied, the next push shows
 * exactly those changes as live edits, and a resource deleted on live
 * during the copy shows as a confirmed deletion: the baseline tells the
 * truth about the copy, it never hides a difference.
 *
 * Field fingerprints are stored for field merged types, as the executor
 * does, so later field merges work. File buckets whose summaries already
 * match on both sites are recorded as settled, as the planner does.
 *
 * Resumable: the cursor holds the pass, type and position, every write replaces
 * the same rows, and running a type again gives the same result.
 *
 * Cursor keys: pass, index, offset, finished, seeded, incomplete.
 */
final class PairSeeder {

	/**
	 * Local keys whose identities are read with one query.
	 */
	private const PRIME_PAGE = 200;

	/**
	 * File entries of one bucket held before they are committed.
	 */
	private const COMMIT_GROUP = 1000;

	/**
	 * Resources per unit of work.
	 */
	private const PER_UNIT = 50;

	/**
	 * Live site.
	 *
	 * @var Site
	 */
	private $live;

	/**
	 * Staging site.
	 *
	 * @var Site
	 */
	private $staging;

	/**
	 * Baseline of the pair.
	 *
	 * @var \StageBridge\Kernel\Contracts\BaselineStore
	 */
	private $baseline;

	/**
	 * Provision job committing the baseline.
	 *
	 * @var int
	 */
	private $job_id;

	/**
	 * Staging scope, so a page of staging reads shares one object cache.
	 *
	 * @var StagingScope
	 */
	private $scope;

	/**
	 * Posts and terms seeding loads into live's object cache, let go of page by page.
	 *
	 * @var LoadedContent
	 */
	private $loaded;

	/**
	 * Constructor.
	 *
	 * @param PairSites                     $sites   Pair sites.
	 * @param \StageBridge\Files\WorkBudget $budget  File engine budget of this request.
	 * @param int                           $job_id  Provision job.
	 */
	public function __construct( PairSites $sites, \StageBridge\Files\WorkBudget $budget, int $job_id ) {
		list( $this->live, $this->staging ) = $sites->sites( $budget );
		$this->baseline                     = $sites->live_identities();
		$this->job_id                       = $job_id;
		$this->scope                        = $sites->scope();
		$this->loaded                       = new LoadedContent();
	}

	/**
	 * Seed until the budget is spent.
	 *
	 * @param array<string, mixed> $cursor Cursor from the last request, empty to start.
	 * @param StepBudget           $budget Budget of this request.
	 * @return array<string, mixed> Cursor to store.
	 */
	public function seed( array $cursor, StepBudget $budget ): array {
		$c     = array_merge(
			array(
				'pass'       => 'identities',
				'index'      => 0,
				'offset'     => 0,
				'finished'   => false,
				'seeded'     => array(),
				'incomplete' => null,
				'hashed'     => array(),
			),
			$cursor
		);
		$types = $this->live->adapters()->types();
		try {
			$this->seed_types( $c, $types, $budget );
		} finally {
			$this->count_hashing( $c );
		}

		return $c;
	}

	/**
	 * Files hashed while seeding, per site, added up over the requests.
	 *
	 * @param array<string, mixed> $c Cursor.
	 */
	private function count_hashing( array &$c ): void {
		foreach ( array(
			'live'    => $this->live,
			'staging' => $this->staging,
		) as $side => $site ) {
			$files = $site->adapters()->get( FileAdapter::TYPE );
			if ( ! $files instanceof FileAdapter ) {
				continue;
			}
			$stats                = $files->stats();
			$before               = (array) ( $c['hashed'][ $side ] ?? array() );
			$c['hashed'][ $side ] = array(
				'files' => (int) ( $before['files'] ?? 0 ) + $stats['hashed_files'],
				'bytes' => (int) ( $before['bytes'] ?? 0 ) + $stats['hashed_bytes'],
			);
		}
	}

	/**
	 * Seed types until the budget is spent.
	 *
	 * @param array<string, mixed> $c      Cursor.
	 * @param string[]             $types  Resource types.
	 * @param StepBudget           $budget Budget of this request.
	 * @throws DatabaseFailure When the database refused an identity or a baseline.
	 */
	private function seed_types( array &$c, array $types, StepBudget $budget ): void {
		while ( ! $c['finished'] && ! $budget->exhausted() ) {
			if ( $c['index'] >= count( $types ) ) {
				if ( 'baseline' !== $c['pass'] ) {
					$c['pass']  = 'identities' === $c['pass'] ? 'copied' : 'baseline';
					$c['index'] = 0;
					continue;
				}
				$c['finished'] = true;
				break;
			}
			$type    = $types[ $c['index'] ];
			$refused = $this->refused();

			try {
				$done            = 'baseline' === $c['pass'] ? $this->seed_type( $type, $c, $budget ) : ( 'copied' === $c['pass'] ? $this->match_copied( $type, $budget ) : $this->map_type( $type, $c, $budget ) );
				$c['incomplete'] = null;
			} catch ( IncompleteWork $e ) {
				// Hashing large files needs another request. Everything committed so far stays valid.
				$c['incomplete'] = $e->progress();
				$budget->stop();
				break;
			}
			if ( $this->refused() > $refused ) {
				// The pair would keep a wrong start: a later pull or push would ask about things nobody changed.
				$failure = SureOption::failure( $this->scope->db() );
				throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Kept in the job, escaped where it is shown.
			}

			if ( $done ) {
				++$c['index'];
				$c['offset'] = 0;
			}
		}
	}

	/**
	 * Identities and baselines the database refused so far, on both sites.
	 */
	private function refused(): int {
		$refused = 0;
		$stores  = array( $this->baseline, $this->staging->identities() );
		foreach ( $stores as $store ) {
			$refused += $store instanceof WpdbResourceTable ? $store->refused() : 0;
		}
		return $refused;
	}

	/**
	 * What a question to an adapter gives, when the database of either site answered the last thing it asked.
	 *
	 * @param callable(): bool $ask Question that answers "unsure" as it answers yes, or no.
	 * @throws DatabaseFailure When the database did not answer.
	 */
	private function answered( callable $ask ): bool {
		global $wpdb;
		$sites  = array( $wpdb, $this->scope->db() );
		$before = array( $wpdb->num_queries, $this->scope->db()->num_queries );
		$answer = $ask();
		foreach ( $sites as $n => $db ) {
			// Without a new question an older error is somebody else's.
			if ( $db->num_queries > $before[ $n ] ) {
				Answer::sure( $db );
			}
		}
		return $answer;
	}

	/**
	 * Give live resources of one type a UUID and map the same UUID to the same key on staging.
	 *
	 * Bucketed types derive UUIDs from paths and need no mapping.
	 *
	 * @param string               $type   Resource type.
	 * @param array<string, mixed> $c      Cursor.
	 * @param StepBudget           $budget Budget.
	 */
	private function map_type( string $type, array &$c, StepBudget $budget ): bool {
		$live    = $this->live->adapter( $type );
		$staging = $this->staging->adapter( $type );
		if ( ( $live instanceof SourceActivity && ! $live->source_active() ) || ( $staging instanceof SourceActivity && ! $staging->source_active() ) ) {
			$budget->done();
			return true;
		}
		if ( $live instanceof BucketedAdapter ) {
			$budget->done();
			return true;
		}

		// Live's list can change between requests, so what is left is asked of staging, never taken from a position.
		$left       = $this->unmapped( $type, $this->live_uuids( $type ) );
		$identities = $this->staging->identities();
		foreach ( array_chunk( $left, self::PER_UNIT ) as $done => $page ) {
			self::map_page( $identities, $page );
			// How many are mapped, for whoever looks at the job: no request continues from it.
			$c['offset'] = (int) $c['offset'] + count( $page );
			$budget->done();
			if ( ( $done + 1 ) * self::PER_UNIT < count( $left ) && $budget->exhausted() ) {
				return false;
			}
		}
		if ( array() === $left ) {
			$budget->done();
		}
		return true;
	}

	/**
	 * Mappings staging does not have yet.
	 *
	 * @param string                $type  Resource type.
	 * @param array<string, string> $uuids Live's UUIDs by local key.
	 * @return list<array{0: string, 1: string, 2: string}> UUID, type and local key.
	 */
	private function unmapped( string $type, array $uuids ): array {
		$identities = $this->staging->identities();
		$left       = array();
		foreach ( array_chunk( $uuids, self::PRIME_PAGE, true ) as $page ) {
			$known = self::known( $identities, $type, array_map( 'strval', array_keys( $page ) ) );
			foreach ( $page as $key => $uuid ) {
				// Another identity is left in, so mapping refuses it.
				if ( ( $known[ $key ] ?? null ) !== $uuid ) {
					$left[] = array( $uuid, $type, (string) $key );
				}
			}
		}
		return $left;
	}

	/**
	 * Give what staging holds and live no longer lists the identity of the same row on live, before any
	 * payload of staging is read and gives it another one.
	 *
	 * Only types whose keys can be listed without reading a payload. Others are matched when their
	 * baseline is committed (claim()).
	 *
	 * @param string     $type   Resource type.
	 * @param StepBudget $budget Budget.
	 */
	private function match_copied( string $type, StepBudget $budget ): bool {
		$live    = $this->live->adapter( $type );
		$staging = $this->staging->adapter( $type );
		if ( ! $live instanceof KeyedByRowId || ! $live->owns_rows()
			|| ( $live instanceof SourceActivity && ! $live->source_active() ) || ( $staging instanceof SourceActivity && ! $staging->source_active() ) ) {
			return true;
		}
		if ( $staging instanceof SeedsInPages ) {
			$this->claim( $type, $staging->seeding_keys(), false );
		} elseif ( $staging instanceof PagesDiscovery && $staging->pages_discovery() ) {
			$missing = array();
			foreach ( array_chunk( $staging->discovery_keys(), self::PRIME_PAGE ) as $page ) {
				$missing = array_merge( $missing, array_diff( $page, array_map( 'strval', array_keys( self::known( $this->staging->identities(), $type, $page ) ) ) ) );
			}
			// The list may name rows that are no resource: they get no identity.
			$this->claim( $type, array() === $missing ? array() : $staging->discovers( $missing ), false );
		}
		$budget->done();
		return true;
	}

	/**
	 * Commit the baseline of one type from what staging holds. Returns whether the type is finished.
	 *
	 * @param string               $type   Resource type.
	 * @param array<string, mixed> $c      Cursor.
	 * @param StepBudget           $budget Budget.
	 * @throws IncompleteWork When the file engine needs another request.
	 */
	private function seed_type( string $type, array &$c, StepBudget $budget ): bool {
		$live    = $this->live->adapter( $type );
		$staging = $this->staging->adapter( $type );

		// Inactive data cannot be seeded. Empty raw storage still establishes coverage.
		if ( ( $live instanceof SourceActivity && ! $live->source_active() ) || ( $staging instanceof SourceActivity && ! $staging->source_active() ) ) {
			if ( $live instanceof CreationData && $staging instanceof CreationData
				&& ! $this->answered( array( $live, 'has_creation_data' ) ) && ! $this->answered( array( $staging, 'has_creation_data' ) ) ) {
				$c['seeded'][ $type ] = 0;
				$this->record_coverage( $c );
			}
			$budget->done();
			return true;
		}

		if ( $live instanceof BucketedAdapter && $staging instanceof BucketedAdapter ) {
			return $this->seed_buckets( $type, $live, $staging, $c, $budget );
		}

		if ( $staging instanceof SeedsInPages ) {
			$keys = $staging->seeding_keys();
			$this->claim( $type, $keys, 0 === (int) $c['offset'] );
			$count = count( $keys );
			while ( $c['offset'] < $count ) {
				$end     = min( $count, (int) $c['offset'] + self::PER_UNIT );
				$page    = array_slice( $keys, (int) $c['offset'], $end - (int) $c['offset'] );
				$uuids   = $this->staging_uuids( $type, $page );
				$entries = array();
				foreach ( $staging->seeding_page( $page ) as $key => $read ) {
					$entries[] = BaselineEntry::active( $uuids[ $key ] ?? $this->staging_uuid( $type, (string) $key ), $type, $read['fingerprint'], $read['fields'], $this->job_id );
				}
				$this->commit( $entries );
				$this->loaded->release();
				$c['seeded'][ $type ] = $end;
				$c['offset']          = $end;
				$budget->done();
				if ( $c['offset'] < $count && $budget->exhausted() ) {
					return false;
				}
			}
			$this->finish_type( $type, $keys, $c, $budget );
			return true;
		}

		$snapshot = $staging instanceof PlanningSnapshot ? $staging : null;
		if ( null !== $snapshot ) {
			$snapshot->begin_planning();
		}
		try {
			$found = array();
			$keys  = array();
			$paged = null === $snapshot && $staging instanceof PagesDiscovery && $staging->pages_discovery() ? $staging : null;
			if ( null !== $paged ) {
				// Only the list: what each holds is read below, a page at a time, so the request can stop in between.
				$keys = self::listed( $paged );
			} else {
				foreach ( $staging->discover() as $resource ) {
					$found[] = $resource;
				}
			}
			foreach ( $found as $resource ) {
				$keys[] = $resource->local_key();
			}
			$this->claim( $type, $keys, 0 === (int) $c['offset'] );
			$settled = array();
			if ( null !== $snapshot ) {
				// Every discovered resource has its identity first, so payloads that named one are final.
				foreach ( array_chunk( $keys, self::PRIME_PAGE ) as $page ) {
					$this->staging_uuids( $type, $page );
				}
				$settled = $snapshot->settle_discovery();
			}

			$fields = ResourceAdapter::MERGE_FIELDS === $staging->get_merge_strategy();
			$count  = count( $keys );
			while ( $c['offset'] < $count ) {
				$end     = min( $count, (int) $c['offset'] + self::PER_UNIT );
				$from    = (int) $c['offset'];
				$entries = $this->scope->run(
					function () use ( $type, $keys, $found, $settled, $fields, $staging, $paged, $from, $end ): array {
						$page  = array_slice( $keys, $from, $end - $from );
						$uuids = $this->staging_uuids( $type, $page );
						$read  = array();
						if ( null !== $paged ) {
							// One staging session reads the page's rows, meta and terms in a few queries; the field fingerprints below then come from its cache.
							foreach ( $paged->discover_keys( $page ) as $resource ) {
								$read[ $resource->local_key() ] = $resource->fingerprint();
							}
						} else {
							foreach ( array_slice( $found, $from, $end - $from ) as $resource ) {
								$read[ $resource->local_key() ] = $settled[ $resource->local_key() ] ?? $resource->fingerprint();
							}
						}
						$entries = array();
						foreach ( $read as $key => $fingerprint ) {
							$key       = (string) $key;
							$entries[] = BaselineEntry::active( $uuids[ $key ], $type, $fingerprint, $fields ? $staging->field_fingerprints( $key ) : array(), $this->job_id );
						}
						return $entries;
					}
				);
				$this->commit( $entries );
				$c['seeded'][ $type ] = $end;
				$c['offset']          = $end;
				$budget->done();
				if ( $c['offset'] < $count && $budget->exhausted() ) {
					return false;
				}
			}
		} finally {
			if ( null !== $snapshot ) {
				$snapshot->end_planning();
			}
		}

		$this->finish_type( $type, $keys, $c, $budget );
		return true;
	}

	/**
	 * Give every staging resource its identity, a page at a time.
	 *
	 * One without an identity gets the one the same resource has on live. Where live deleted it for good,
	 * staging's is a resource of its own.
	 *
	 * @param string   $type  Resource type.
	 * @param string[] $keys  Local keys staging holds.
	 * @param bool     $adopt Whether live takes the identity staging already gave a resource, because a payload
	 *                        named it, where live has none.
	 */
	private function claim( string $type, array $keys, bool $adopt ): void {
		$staging = $this->staging->identities();
		$live    = $this->live->identities();
		foreach ( array_chunk( array_map( 'strval', $keys ), self::PRIME_PAGE ) as $page ) {
			$known = self::known( $staging, $type, $page );
			$there = $adopt && array() !== $known ? self::known( $live, $type, array_map( 'strval', array_keys( $known ) ) ) : array();
			$match = array();
			$own   = array();
			foreach ( $page as $key ) {
				if ( isset( $known[ $key ] ) ) {
					// The Elementor kit has one fixed identity, which live may use for another kit by now: it stays there.
					if ( $adopt && ! isset( $there[ $key ] ) && in_array( $live->local_key_for( $known[ $key ] ), array( null, '' ), true ) && $this->on_live( $type, $key ) ) {
						try {
							self::map_page( $live, array( array( $known[ $key ], $type, $key ) ) );
						} catch ( \RuntimeException $e ) {
							// Another request gave it one just now, and that one stays.
							continue;
						}
					}
				} elseif ( $this->on_live( $type, $key ) ) {
					$match[] = $key;
				} else {
					$own[] = $key;
				}
			}
			$mappings = array();
			foreach ( self::identities_of( $live, $type, $match ) as $key => $uuid ) {
				$mappings[] = array( $uuid, $type, (string) $key );
			}
			self::map_page( $staging, $mappings );
			self::identities_of( $staging, $type, $own );
		}
	}

	/**
	 * Whether live still has the resource staging holds a copy of, in any state, its trash included.
	 *
	 * A row's ID names the same row on both sites only while live has it. Other keys are names, which are
	 * the same resource on both sites whenever live has them.
	 *
	 * @param string $type Resource type.
	 * @param string $key  Local key.
	 */
	private function on_live( string $type, string $key ): bool {
		$adapter    = $this->live->adapter( $type );
		$identities = $this->live->identities();
		if ( ! $adapter instanceof KeyedByRowId || ! $identities instanceof ChecksRowIds ) {
			return true;
		}
		return true === $identities->row_exists( $adapter->id_space(), $key );
	}

	/**
	 * Close a type whose baseline is committed.
	 *
	 * @param string               $type   Resource type.
	 * @param string[]             $keys   Local keys staging holds.
	 * @param array<string, mixed> $c      Cursor.
	 * @param StepBudget           $budget Budget.
	 */
	private function finish_type( string $type, array $keys, array &$c, StepBudget $budget ): void {
		// Live resources that are not on staging, because they were created while live was copied, stay unmapped there,
		// also when live has trashed them since: staging gives its next post the same ID.
		$present    = array_fill_keys( $keys, true );
		$identities = $this->staging->identities();
		$absent     = array();
		if ( $identities instanceof MapsIdentitiesInBulk ) {
			foreach ( $identities->mapped( $type ) as $uuid => $key ) {
				if ( ! isset( $present[ $key ] ) ) {
					$absent[ $key ] = (string) $uuid;
				}
			}
		} else {
			foreach ( $this->live_uuids( $type ) as $key => $uuid ) {
				if ( ! isset( $present[ (string) $key ] ) && (string) $key === $identities->local_key_for( $uuid ) ) {
					$absent[ $key ] = $uuid;
				}
			}
		}
		foreach ( array_chunk( $absent, self::PRIME_PAGE, true ) as $page ) {
			$known = self::known( $this->live->identities(), $type, array_map( 'strval', array_keys( $page ) ) );
			foreach ( $page as $key => $uuid ) {
				// One live does not share names something staging's own payloads refer to.
				if ( ( $known[ $key ] ?? null ) === $uuid ) {
					$identities->unmap( $uuid );
				}
			}
		}

		$c['seeded'][ $type ] = count( $keys );
		$this->record_coverage( $c );
		$budget->done();
	}

	/**
	 * Record each coverage kind an adapter declares once every type it applies
	 * to was seeded and both sites' adapters say their data allows it.
	 *
	 * @param array<string, mixed> $c Cursor.
	 */
	private function record_coverage( array &$c ): void {
		$registry = $this->live->adapters();
		foreach ( $registry->types() as $declaring ) {
			$live = $registry->get( $declaring );
			if ( ! $live instanceof RequiresIdentityCoverage ) {
				continue;
			}
			$staging = $this->staging->adapter( $declaring );
			foreach ( $live->coverage_types() as $kind => $types ) {
				$kind = (string) $kind;
				if ( isset( $c['seeded'][ $kind ] ) || array() !== array_diff( $types, array_keys( (array) $c['seeded'] ) ) ) {
					continue;
				}
				$records = static function ( RequiresIdentityCoverage $site ) use ( $kind ): callable {
					return static function () use ( $site, $kind ): bool {
						return $site->records_coverage( $kind );
					};
				};
				if ( $staging instanceof RequiresIdentityCoverage && $this->answered( $records( $live ) ) && $this->answered( $records( $staging ) ) ) {
					$c['seeded'][ $kind ] = 0;
				}
			}
		}
	}

	/**
	 * Staging identity of a resource, giving it one when it has none.
	 *
	 * @param string $type Resource type.
	 * @param string $key  Local key.
	 */
	private function staging_uuid( string $type, string $key ): string {
		$uuid = $this->staging->identities()->uuid_for( $type, $key );
		if ( null === $uuid ) {
			$uuid = Uuid::v4();
			$this->staging->identities()->map( $uuid, $type, $key );
		}
		return $uuid;
	}

	/**
	 * Staging identities of a page of resources, giving one to each that has none.
	 *
	 * Read a page at a time again, also after claim(): a request keeps only so many identities, and a large site
	 * has more (WpdbResourceTable::IDENTITY_CACHE_LIMIT). A refused read finds nothing, and staging_uuid() then
	 * asks for each and stops when the database does not answer.
	 *
	 * @param string   $type Resource type.
	 * @param string[] $keys Local keys.
	 * @return array<int|string, string> UUIDs by local key.
	 */
	private function staging_uuids( string $type, array $keys ): array {
		$uuids = self::known( $this->staging->identities(), $type, $keys );
		foreach ( $keys as $key ) {
			if ( ! isset( $uuids[ $key ] ) ) {
				$uuids[ $key ] = $this->staging_uuid( $type, $key );
			}
		}
		return $uuids;
	}

	/**
	 * Existing identities of a page of local keys from one query, when the identity map can (PrimesIdentities).
	 *
	 * @param IdentityMap $identities Identity map.
	 * @param string      $type       Resource type.
	 * @param string[]    $keys       Local keys.
	 * @return array<string, string|null> UUIDs by "type:key".
	 */
	private static function prime( IdentityMap $identities, string $type, array $keys ): array {
		$keys = array_values(
			array_filter(
				$keys,
				static function ( string $key ): bool {
					return '' !== $key;
				}
			)
		);
		if ( ! $identities instanceof PrimesIdentities || array() === $keys ) {
			return array();
		}
		return $identities->prime_identities( array( $type => $keys ) );
	}

	/**
	 * Identities a page of local keys has, without those that have none.
	 *
	 * @param IdentityMap $identities Identity map.
	 * @param string      $type       Resource type.
	 * @param string[]    $keys       Local keys.
	 * @return array<int|string, string> UUIDs by local key.
	 */
	private static function known( IdentityMap $identities, string $type, array $keys ): array {
		$primed = self::prime( $identities, $type, $keys );
		$found  = array();
		foreach ( $keys as $key ) {
			$uuid = $identities instanceof PrimesIdentities ? ( $primed[ $type . ':' . $key ] ?? null ) : $identities->uuid_for( $type, $key );
			if ( null !== $uuid ) {
				$found[ $key ] = $uuid;
			}
		}
		return $found;
	}

	/**
	 * UUIDs of every live resource of a type by local key, giving new resources one.
	 *
	 * @param string $type Resource type.
	 * @return array<string, string>
	 */
	private function live_uuids( string $type ): array {
		$identities = $this->live->identities();
		$keys       = array();
		$live       = $this->live->adapter( $type );
		if ( $live instanceof SeedsInPages ) {
			$keys = $live->seeding_keys();
		} elseif ( $live instanceof PagesDiscovery && $live->pages_discovery() ) {
			// The same resources in the same order as discover(), without what they hold: only their keys count here.
			$keys = self::listed( $live, array( $this->loaded, 'release' ) );
		} else {
			foreach ( $live->discover() as $resource ) {
				$keys[] = $resource->local_key();
				if ( 0 === count( $keys ) % self::PRIME_PAGE ) {
					$this->loaded->release();
				}
			}
			$this->loaded->release();
		}
		$uuids = array();
		foreach ( array_chunk( $keys, self::PRIME_PAGE ) as $page ) {
			$uuids += self::identities_of( $identities, $type, $page );
		}
		return $uuids;
	}

	/**
	 * Local keys of the resources a paged adapter has, in the order of discover(). What they hold is not read: on a
	 * site with many posts that takes longer than a request has.
	 *
	 * @param PagesDiscovery $adapter Adapter.
	 * @param callable|null  $after   Done after each page.
	 * @return list<string>
	 */
	private static function listed( PagesDiscovery $adapter, ?callable $after = null ): array {
		$keys  = array();
		$pages = array_chunk( $adapter->discovery_keys(), self::PRIME_PAGE );
		do {
			if ( null !== $after ) {
				$after();
			}
			$page = array_shift( $pages );
			$keys = array_merge( $keys, null === $page ? array() : $adapter->discovers( $page ) );
		} while ( null !== $page );
		return $keys;
	}

	/**
	 * Identities of a page of local keys, giving those without one a new one.
	 *
	 * @param IdentityMap $identities Identity map.
	 * @param string      $type       Resource type.
	 * @param string[]    $keys       Local keys.
	 * @return array<int|string, string> UUIDs by local key.
	 */
	private static function identities_of( IdentityMap $identities, string $type, array $keys ): array {
		if ( $identities instanceof MapsIdentitiesInBulk ) {
			// Read, and the missing ones written, in a few queries.
			return $identities->claim_many( $type, $keys );
		}
		// One query reads the page; only resources without an identity are looked up and mapped alone.
		$known = self::prime( $identities, $type, $keys );
		$uuids = array();
		foreach ( $keys as $key ) {
			$uuid = $known[ $type . ':' . $key ] ?? $identities->uuid_for( $type, $key );
			if ( null === $uuid ) {
				$uuid = Uuid::v4();
				$identities->map( $uuid, $type, $key );
			}
			$uuids[ $key ] = $uuid;
		}
		return $uuids;
	}

	/**
	 * Record a page of mappings, in a few queries where the identity map can, with the same rules as map().
	 *
	 * @param IdentityMap                                        $identities Identity map.
	 * @param array<int, array{0: string, 1: string, 2: string}> $mappings   UUID, type and local key.
	 * @phpstan-param list<array{0: string, 1: string, 2: string}> $mappings
	 */
	private static function map_page( IdentityMap $identities, array $mappings ): void {
		if ( $identities instanceof MapsIdentitiesInBulk ) {
			$identities->map_many( $mappings );
			return;
		}
		foreach ( $mappings as $mapping ) {
			$identities->map( ...$mapping );
		}
	}

	/**
	 * Seed a bucketed type, bucket by bucket. UUIDs derive from paths, so only the baseline is written.
	 *
	 * @param string               $type    Resource type.
	 * @param BucketedAdapter      $live    Live adapter.
	 * @param BucketedAdapter      $staging Staging adapter.
	 * @param array<string, mixed> $c       Cursor.
	 * @param StepBudget           $budget  Budget.
	 * @throws IncompleteWork When hashing needs another request.
	 */
	private function seed_buckets( string $type, BucketedAdapter $live, BucketedAdapter $staging, array &$c, StepBudget $budget ): bool {
		$staging_buckets = $staging->buckets();
		$live_buckets    = $live->buckets();
		$names           = array_map( 'strval', array_keys( $staging_buckets ) );
		sort( $names, SORT_STRING );

		$count = count( $names );
		while ( $c['offset'] < $count ) {
			$bucket  = $names[ (int) $c['offset'] ];
			$files   = 0;
			$entries = array();
			foreach ( $staging->discover_bucket( $bucket ) as $resource ) {
				$entries[] = BaselineEntry::active( $staging->identity( $resource->local_key() ), $type, $resource->fingerprint(), array(), $this->job_id );
				++$files;
				if ( count( $entries ) >= self::COMMIT_GROUP ) {
					$this->commit( $entries );
					$entries = array();
				}
			}
			$this->commit( $entries );
			if ( ( $live_buckets[ $bucket ] ?? null ) === $staging_buckets[ $bucket ] ) {
				$this->baseline->commit( BaselineEntry::active( Planner::bucket_uuid( $type, $bucket ), $type . Planner::BUCKET_TYPE_SUFFIX, $staging_buckets[ $bucket ], array(), $this->job_id ) );
			}
			$c['seeded'][ $type ] = ( $c['seeded'][ $type ] ?? 0 ) + $files;
			++$c['offset'];
			$budget->done();
			if ( $c['offset'] < $count && $budget->exhausted() ) {
				return false;
			}
		}
		if ( 0 === $count ) {
			$budget->done();
		}
		return true;
	}

	/**
	 * Commit baseline entries, in groups where the store can.
	 *
	 * Only after this returns does the cursor move past them, so a request
	 * that dies here commits the same entries again on the next one.
	 *
	 * @param BaselineEntry[] $entries Entries.
	 * @phpstan-param list<BaselineEntry> $entries
	 */
	private function commit( array $entries ): void {
		if ( $this->baseline instanceof CommitsBaselines ) {
			$this->baseline->commit_many( $entries );
			return;
		}
		foreach ( $entries as $entry ) {
			$this->baseline->commit( $entry );
		}
	}
}
