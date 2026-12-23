<?php
/**
 * Warning before a sync switches a plugin off while content could lose its protection.
 *
 * @package StageBridge
 */

namespace StageBridge\ContentControl;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\CreationData;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\SyncContext;
use StageBridge\WordPress\Adapters\PluginStateAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * StageBridge cannot tell what a plugin protects. But a site that moves from one members plugin to
 * Content Control has new rules on staging and the old plugin switched off there: a pull that takes
 * the switch and not the rules leaves members only content open to everyone. So while the receiving
 * site lacks a rule the other site has, the review names the plugins it would switch off.
 */
final class SwitchOffWarning {

	/**
	 * Sentences for the review, none when nothing is at risk.
	 *
	 * @param iterable             $items   Items of the job.
	 * @param array<string, mixed> $blocked Notes of the types the plan blocked, by type.
	 * @param SyncContext          $context Sites.
	 * @param array<mixed>         $packages Plugins and themes of the job: "package" (plugins/folder) and "name".
	 * @return list<string>
	 * @phpstan-param iterable<JobItem> $items
	 */
	public static function notes( iterable $items, array $blocked, SyncContext $context, array $packages ): array {
		$names = array();
		foreach ( $packages as $package ) {
			if ( is_array( $package ) && '' !== (string) ( $package['name'] ?? '' ) ) {
				$names[ (string) ( $package['package'] ?? '' ) ] = (string) $package['name'];
			}
		}
		$off     = array();
		$own     = false;
		$missing = isset( $blocked[ RestrictionAdapter::TYPE ] ) && self::has_rules( $context->source()->adapters()->get( RestrictionAdapter::TYPE ) );
		foreach ( $items as $item ) {
			$action = (string) ( $item->plan['blocked_action'] ?? $item->action );
			// A switch off on live starts unticked, so what it would do is kept aside: the warning is for the person who ticks it.
			$planned = empty( $item->plan['deferred'] ) ? $item->action : (string) $item->plan_string( 'planned_action' );
			if ( PluginStateAdapter::TYPE === $item->type && Action::DELETE === $planned ) {
				$key    = (string) $item->plan_string( 'destination_key' );
				$folder = explode( '/', $key )[0];
				$own    = $own || RestrictionAdapter::PLUGIN === $key;
				$off[]  = $names[ 'plugins/' . $folder ] ?? $folder;
			} elseif ( RestrictionAdapter::TYPE === $item->type && null !== $item->plan_string( 'source_key' ) && null === $item->plan_string( 'destination_fingerprint' )
				&& in_array( $action, array( Action::CREATE, Action::CONFLICT ), true ) ) {
				$missing = true;
			}
		}
		if ( array() === $off ) {
			return array();
		}
		if ( ! in_array( RestrictionAdapter::TYPE, $context->shared_types(), true ) ) {
			// Rules are not part of this job, so none of its items says what is missing.
			$missing = self::has_rules( $context->source()->adapters()->get( RestrictionAdapter::TYPE ) ) && ! self::has_rules( $context->destination()->adapters()->get( RestrictionAdapter::TYPE ) );
		}
		$notes = array();
		if ( $missing ) {
			$notes[] = sprintf(
				/* translators: %s: names of plugins. */
				__( '%s is switched off on the other site, and the receiving site does not have all the Content Control rules of that site yet. If that plugin protects content on the receiving site, the content could become public when it is switched off. Leave the switch unticked, copy the rules first, check them while logged out, and only then switch the plugin off.', 'stagebridge' ),
				implode( ', ', array_unique( $off ) )
			);
		}
		if ( $own && self::has_rules( $context->destination()->adapters()->get( RestrictionAdapter::TYPE ) ) ) {
			$notes[] = __( 'Content Control is switched off on the other site, but the receiving site has rules in it. If you switch it off there too, the content they protect could become public.', 'stagebridge' );
		}
		return $notes;
	}

	/**
	 * Whether a site holds any rule.
	 *
	 * @param mixed $adapter Its adapter of rules, or null.
	 */
	private static function has_rules( $adapter ): bool {
		return $adapter instanceof CreationData && $adapter->has_creation_data();
	}
}
