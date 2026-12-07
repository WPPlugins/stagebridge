<?php
/**
 * First identities and baseline of a new same host pair.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Files\FileAdapter;
use StageBridge\Kernel\Contracts\CommitsBaselines;
use StageBridge\Kernel\Contracts\MapsIdentitiesInBulk;
use StageBridge\Kernel\Contracts\PagesDiscovery;
use StageBridge\Kernel\Contracts\BucketedAdapter;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\SourceActivity;
use StageBridge\Kernel\IncompleteWork;
use StageBridge\Kernel\Planner;
use StageBridge\Kernel\Resources\BaselineEntry;
use StageBridge\Kernel\Site;
use StageBridge\Kernel\Contracts\PlanningSnapshot;
use StageBridge\Kernel\Contracts\RequiresIdentityCoverage;
use StageBridge\Kernel\Uuid;

defined( 'ABSPATH' ) || exit;

/**
 * Gives every resource the same UUID on both sites and commits a baseline,
 * so the first sync after provisioning plans nothing.
 *
 * Staging is a copy of live with the same numeric IDs and paths, so a
 * resource is matched by its local key. Live keeps the UUIDs it already
 * has (or gets new ones); staging maps the same UUID to the same key.
 *
 * This happens in two passes. Payloads refer to other resources by UUID,
 * and reading a payload gives any referenced resource without a UUID a new
 * one. So every live identity is mapped onto staging first, for every
 * type, and only then is staging read and the baseline committed. Mappings
 * of resources staging turns out not to have are removed again.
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
 * Resumable: the cursor holds the type and position, every write replaces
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
	 */
	private function seed_types( array &$c, array $types, StepBudget $budget ): void {
		while ( ! $c['finished'] && ! $budget->exhausted() ) {
			if ( $c['index'] >= count( $types ) ) {
				if ( 'identities' === $c['pass'] ) {
					$c['pass']  = 'baseline';
					$c['index'] = 0;
					continue;
				}
				$c['finished'] = true;
				break;
			}
			$type = $types[ $c['index'] ];

			try {
				$done            = 'identities' === $c['pass'] ? $this->map_type( $type, $c, $budget ) : $this->seed_type( $type, $c, $budget );
				$c['incomplete'] = null;
			} catch ( IncompleteWork $e ) {
				// Hashing large files needs another request. Everything committed so far stays valid.
				$c['incomplete'] = $e->progress();
				$budget->stop();
				break;
			}

			if ( $done ) {
				++$c['index'];
				$c['offset'] = 0;
			}
		}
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

		$uuids = $this->live_uuids( $type );
		$keys  = array_keys( $uuids );
		$count = count( $keys );
		while ( $c['offset'] < $count ) {
			$end        = min( $count, (int) $c['offset'] + self::PER_UNIT );
			$identities = $this->staging->identities();
			if ( $identities instanceof MapsIdentitiesInBulk ) {
				// A page of mappings in a few queries, with the same rules as map().
				$mappings = array();
				for ( $i = (int) $c['offset']; $i < $end; $i++ ) {
					$mappings[] = array( $uuids[ $keys[ $i ] ], $type, (string) $keys[ $i ] );
				}
				$identities->map_many( $mappings );
			} else {
				for ( $i = (int) $c['offset']; $i < $end; $i++ ) {
					$identities->map( $uuids[ $keys[ $i ] ], $type, (string) $keys[ $i ] );
				}
			}
			$c['offset'] = $end;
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
			if ( $live instanceof \StageBridge\Kernel\Contracts\CreationData && $staging instanceof \StageBridge\Kernel\Contracts\CreationData && ! $live->has_creation_data() && ! $staging->has_creation_data() ) {
				$c['seeded'][ $type ] = 0;
				$this->record_coverage( $c );
			}
			$budget->done();
			return true;
		}

		if ( $live instanceof BucketedAdapter && $staging instanceof BucketedAdapter ) {
			return $this->seed_buckets( $type, $live, $staging, $c, $budget );
		}

		$snapshot = $staging instanceof PlanningSnapshot ? $staging : null;
		if ( null !== $snapshot ) {
			$snapshot->begin_planning();
		}
		try {
			$found = array();
			foreach ( $staging->discover() as $resource ) {
				$found[] = $resource;
			}
			foreach ( array_chunk( $found, self::PRIME_PAGE ) as $page ) {
				$page_keys  = array_map(
					static function ( $discovered ): string {
						return $discovered->local_key();
					},
					$page
				);
				$identities = $this->staging->identities();
				if ( $identities instanceof MapsIdentitiesInBulk ) {
					// Every staging resource gets its identity here, a page at a time; staging_uuid() then answers from the cache.
					$identities->claim_many( $type, $page_keys );
				} else {
					// Staging identities are read a page per query; staging_uuid() then answers from the cache.
					self::prime( $identities, $type, $page_keys );
				}
			}
			$settled = array();
			if ( null !== $snapshot ) {
				// Every discovered resource has its identity first, so payloads that named one are final.
				foreach ( $found as $resource ) {
					$this->staging_uuid( $type, $resource->local_key() );
				}
				$settled = $snapshot->settle_discovery();
			}

			$fields = ResourceAdapter::MERGE_FIELDS === $staging->get_merge_strategy();
			$count  = count( $found );
			while ( $c['offset'] < $count ) {
				$end     = min( $count, (int) $c['offset'] + self::PER_UNIT );
				$from    = (int) $c['offset'];
				$entries = $this->scope->run(
					function () use ( $type, $found, $settled, $fields, $staging, $from, $end ): array {
						if ( $fields && $staging instanceof PagesDiscovery && $staging->pages_discovery() ) {
							// One staging session reads the page's rows, meta and terms in a few queries; the field fingerprints below then come from its cache.
							$page = array();
							for ( $i = $from; $i < $end; $i++ ) {
								$page[] = $found[ $i ]->local_key();
							}
							foreach ( $staging->discover_keys( $page ) as $primed ) {
								unset( $primed );
							}
						}
						$entries = array();
						for ( $i = $from; $i < $end; $i++ ) {
							$key         = $found[ $i ]->local_key();
							$uuid        = $this->staging_uuid( $type, $key );
							$fingerprint = array_key_exists( $key, $settled ) ? $settled[ $key ] : $found[ $i ]->fingerprint();
							$entries[]   = BaselineEntry::active( $uuid, $type, $fingerprint ?? $found[ $i ]->fingerprint(), $fields ? $staging->field_fingerprints( $key ) : array(), $this->job_id );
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

		// Live resources that are not on staging, because they were created while live was copied, stay unmapped there.
		$present = array();
		foreach ( $found as $resource ) {
			$present[ $resource->local_key() ] = true;
		}
		foreach ( $this->live_uuids( $type ) as $key => $uuid ) {
			if ( ! isset( $present[ (string) $key ] ) && (string) $key === $this->staging->identities()->local_key_for( $uuid ) ) {
				$this->staging->identities()->unmap( $uuid );
			}
		}

		$c['seeded'][ $type ] = $count;
		$this->record_coverage( $c );
		$budget->done();
		return true;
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
				if ( $live->records_coverage( $kind ) && $staging instanceof RequiresIdentityCoverage && $staging->records_coverage( $kind ) ) {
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
	 * Existing identities of a page of local keys from one query, when the identity map can (PrimesIdentities).
	 *
	 * @param \StageBridge\Kernel\Contracts\IdentityMap $identities Identity map.
	 * @param string                                    $type       Resource type.
	 * @param string[]                                  $keys       Local keys.
	 * @return array<string, string|null> UUIDs by "type:key".
	 */
	private static function prime( \StageBridge\Kernel\Contracts\IdentityMap $identities, string $type, array $keys ): array {
		$keys = array_values(
			array_filter(
				$keys,
				static function ( string $key ): bool {
					return '' !== $key;
				}
			)
		);
		if ( ! $identities instanceof \StageBridge\Kernel\Contracts\PrimesIdentities || array() === $keys ) {
			return array();
		}
		return $identities->prime_identities( array( $type => $keys ) );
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
		foreach ( $this->live->adapter( $type )->discover() as $resource ) {
			$keys[] = $resource->local_key();
		}
		$uuids = array();
		foreach ( array_chunk( $keys, self::PRIME_PAGE ) as $page ) {
			if ( $identities instanceof MapsIdentitiesInBulk ) {
				// A page of identities read and the missing ones written in a few queries.
				$uuids += $identities->claim_many( $type, $page );
				continue;
			}
			// One query reads the identities of a page; only resources without one are looked up and mapped alone.
			$known = self::prime( $identities, $type, $page );
			foreach ( $page as $key ) {
				$uuid = $known[ $type . ':' . $key ] ?? $identities->uuid_for( $type, $key );
				if ( null === $uuid ) {
					$uuid = Uuid::v4();
					$identities->map( $uuid, $type, $key );
				}
				$uuids[ $key ] = $uuid;
			}
		}
		return $uuids;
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
