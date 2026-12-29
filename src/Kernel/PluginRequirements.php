<?php
/**
 * Plugin requirements of a sync.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\DestinationRuntime;
use StageBridge\Kernel\Contracts\SourceActivity;
use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\PluginAdapter;
use StageBridge\Kernel\Contracts\RequiresIdentityCoverage;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * Asks plugin adapters whether data may be written, and holds back items that may not.
 *
 * A blocked item is skipped: it keeps the action it would have had in
 * plan.blocked_action and the requirement in plan.blocked, so the review
 * shows it, and nothing about it is written, deleted or committed.
 */
final class PluginRequirements {

	/**
	 * Requirements per type, for one request.
	 *
	 * @var array<string, string|null>
	 */
	private $cache = array();

	/**
	 * Destination runtime requirements for this request.
	 *
	 * @var array<string,string|null>
	 */
	private $runtime_cache = array();

	/**
	 * Requirement of a type in a context, or null when it may be written.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type.
	 */
	public function of( SyncContext $context, string $type ): ?string {
		$source = $context->source()->adapters()->get( $type );
		if ( $context->predates_type( $type ) ) {
			return $this->predated( $context, $type );
		}
		$destination = $context->destination()->adapters()->get( $type );
		if ( $source instanceof SourceActivity && ! $source->source_active() ) {
			return __( 'The source plugin is inactive; its dormant data is preserved.', 'stagebridge' );
		}
		if ( ! array_key_exists( $type, $this->cache ) ) {
			$this->cache[ $type ] = ( $source instanceof PluginAdapter && $destination instanceof PluginAdapter ? $destination->requirement( $source->platform() ) : null ) ?? $this->destination( $context, $type );
		}
		return $this->cache[ $type ];
	}

	/**
	 * The note for a type the pair predates: staging must be made again to sync it.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type.
	 */
	public function predated( SyncContext $context, string $type ): string {
		$source   = $context->source()->adapters()->get( $type );
		$platform = $source instanceof PluginAdapter ? $source->platform() : array();
		/* translators: 1: adapter resource name, 2: resource noun, such as products. */
		return sprintf( __( 'This staging site was created before StageBridge could match %1$s on both sites. Remove and recreate staging to sync %2$s.', 'stagebridge' ), $platform['resource_name'] ?? $platform['name'] ?? $type, $platform['resource_noun'] ?? __( 'this data', 'stagebridge' ) );
	}

	/**
	 * The note for a type the pair predates whose adapters adopt existing resources, while its plugin
	 * is switched off on one site: switching it on there is enough, the next check adopts it.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type.
	 * @param Site        $site    The site where it is switched off.
	 */
	public function switched_off( SyncContext $context, string $type, Site $site ): string {
		$platform = array();
		foreach ( array( $context->source(), $context->destination() ) as $side ) {
			$adapter = $side->adapters()->get( $type );
			if ( $adapter instanceof PluginAdapter ) {
				$platform = $adapter->platform();
				break;
			}
		}
		$plugin = $platform['name'] ?? $type;
		$things = $platform['resource_name'] ?? $plugin;
		switch ( $site->name() ) {
			case 'live':
				/* translators: 1: plugin name, such as Elementor Pro, 2: adapter resource name, such as Elementor Pro templates. */
				return sprintf( __( '%1$s is switched off on the live site. Switch it on there and choose Check again to compare %2$s.', 'stagebridge' ), $plugin, $things );
			case 'staging':
				/* translators: 1: plugin name, such as Elementor Pro, 2: adapter resource name, such as Elementor Pro templates. */
				return sprintf( __( '%1$s is switched off on the staging site. Switch it on there and choose Check again to compare %2$s.', 'stagebridge' ), $plugin, $things );
			default:
				/* translators: 1: plugin name, such as Elementor Pro, 2: adapter resource name, such as Elementor Pro templates. */
				return sprintf( __( '%1$s is switched off on one of the sites. Switch it on there and choose Check again to compare %2$s.', 'stagebridge' ), $plugin, $things );
		}
	}

	/**
	 * The note for a type the pair predates whose adapters adopt existing resources, in a job that moves
	 * no baseline (a package install on staging): such a job never adopts, the next pull or push does.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type.
	 */
	public function at_next_sync( SyncContext $context, string $type ): string {
		$source   = $context->source()->adapters()->get( $type );
		$platform = $source instanceof PluginAdapter ? $source->platform() : array();
		/* translators: %s: adapter resource name, such as Elementor Pro templates. */
		return sprintf( __( '%s are compared at the next pull or push.', 'stagebridge' ), $platform['resource_name'] ?? $platform['name'] ?? $type );
	}

	/**
	 * The note for a type the background check leaves for a check a person starts, because matching it
	 * on both sites would change an identity a site gives (Planner::adopt()).
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type.
	 */
	public function adoption_waits( SyncContext $context, string $type ): string {
		$source   = $context->source()->adapters()->get( $type );
		$platform = $source instanceof PluginAdapter ? $source->platform() : array();
		/* translators: %s: adapter resource name, such as Elementor Pro templates. */
		return sprintf( __( 'Choose Check again to compare %s.', 'stagebridge' ), $platform['resource_name'] ?? $platform['name'] ?? $type );
	}

	/**
	 * The note for a new resource made on both sites that the background check leaves for a check a person
	 * starts (Planner::match_new()).
	 */
	public static function match_waits(): string {
		return __( 'Added on both sites. Choose Check again to match them.', 'stagebridge' );
	}

	/** Resource-specific type/history guards, without loading unchanged payloads.
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem     $item Planned item.
	 */
	public function item( SyncContext $context, JobItem $item ): ?string {
		$requirement = $this->coverage( $context, $item );
		if ( null !== $requirement ) {
			return $requirement;
		}
		$requirement = $this->of( $context, $item->type );
		if ( null !== $requirement ) {
			return $requirement;
		}
		foreach ( array( $context->source(), $context->destination() ) as $site ) {
			$adapter = $site->adapter( $item->type );
			$key     = $site->identities()->local_key_for( $item->uuid );
			if ( $adapter instanceof \StageBridge\Kernel\Contracts\ItemGuard && null !== $key ) {
				$requirement = $adapter->item_requirement( $key );
				if ( null !== $requirement ) {
					return $requirement;
				}
			}
			if ( $adapter instanceof \StageBridge\Kernel\Contracts\ResourceGuard && null !== $key ) {
				$deleting    = Action::DELETE === $item->action && $site === $context->destination();
				$requirement = self::at_once(
					$adapter,
					static function () use ( $adapter, $key, $deleting ): ?string {
						return null === $adapter->fingerprint( $key ) ? null : $adapter->resource_requirement( $key, $deleting );
					}
				);
				if ( null !== $requirement ) {
					return $requirement;
				}
			}
		}
		return null;
	}

	/**
	 * Run reads of one adapter that belong together, as one where the adapter can (ReadsAtOnce).
	 *
	 * @template T
	 * @param object        $adapter Adapter read.
	 * @param callable(): T $reads   Reads of this adapter only.
	 * @return T
	 */
	public static function at_once( $adapter, callable $reads ) {
		return $adapter instanceof \StageBridge\Kernel\Contracts\ReadsAtOnce ? $adapter->at_once( $reads ) : $reads();
	}

	/**
	 * Whole-resource identity coverage an older pair lacks, as declared by any
	 * source adapter. Payloads are read only for pairs missing a kind that
	 * applies to the item's type.
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem     $item Planned item.
	 */
	private function coverage( SyncContext $context, JobItem $item ): ?string {
		$registry = $context->source()->adapters();
		foreach ( $registry->types() as $type ) {
			$declarer = $registry->get( $type );
			if ( ! $declarer instanceof RequiresIdentityCoverage ) {
				continue;
			}
			$missing = array();
			foreach ( $declarer->coverage_types() as $kind => $types ) {
				if ( in_array( $item->type, $types, true ) && $context->predates_type( (string) $kind ) ) {
					$missing[] = (string) $kind;
				}
			}
			if ( array() === $missing ) {
				continue;
			}
			foreach ( array( $context->source(), $context->destination() ) as $site ) {
				$key = $site->identities()->local_key_for( $item->uuid );
				if ( null === $key ) {
					continue;
				}
				$adapter = $site->adapter( $item->type );
				if ( null === $adapter->fingerprint( $key ) ) {
					// Deleted here. What the other site still holds is asked, and without either there is nothing to match.
					continue;
				}
				$needs = $declarer->identity_coverage( $item->type, $adapter->export( $key ) );
				$kind  = $needs[ RequiresIdentityCoverage::RESOURCE ] ?? null;
				if ( null !== $kind && in_array( $kind, $missing, true ) ) {
					return $declarer->coverage_note( $kind );
				}
			}
		}
		return null;
	}

	/**
	 * Recovery needs only the destination runtime.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type Resource type.
	 */
	public function destination( SyncContext $context, string $type ): ?string {
		if ( ! array_key_exists( $type, $this->runtime_cache ) ) {
			$adapter                      = $context->destination()->adapters()->get( $type );
			$this->runtime_cache[ $type ] = $adapter instanceof DestinationRuntime ? $adapter->runtime_requirement() : null;
		}
		return $this->runtime_cache[ $type ];
	}

	/**
	 * Forget what was asked, so the next question reads live state.
	 */
	public function forget(): void {
		$this->cache         = array();
		$this->runtime_cache = array();
	}

	/**
	 * Whether an item would write or delete something, now or once a person resolves it.
	 *
	 * @param JobItem $item Item.
	 */
	public static function writes( JobItem $item ): bool {
		return '' !== $item->conflict_type || in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE, Action::CONFLICT ), true );
	}

	/**
	 * Hold an item back because of a requirement.
	 *
	 * @param JobItem $item        Item.
	 * @param string  $requirement Translated requirement.
	 */
	public static function block( JobItem $item, string $requirement ): void {
		$item->plan['blocked']        = $requirement;
		$item->plan['blocked_action'] = $item->action;
		$item->action                 = Action::SKIP;
		$item->status                 = ItemStatus::SKIPPED;
		$item->conflict_type          = '';
		$item->conflict_data          = array();
	}
}
