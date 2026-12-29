<?php
/**
 * Created resources an Undo leaves in place because something that stays uses them.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Recovery;

use StageBridge\Files\FileAdapter;
use StageBridge\Kernel\Contracts\IteratesItems;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\KnowsUnregistered;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\ResourceGuard;
use StageBridge\Kernel\Contracts\SaysWhyItStays;
use StageBridge\Kernel\Contracts\StaysAfterUndo;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\SyncContext;

defined( 'ABSPATH' ) || exit;

/**
 * StageBridge never removes a product, so a product a pull or push created stays when that is undone. Its
 * pictures, their files, its categories and its variations came with it and would be removed under it. This
 * finds them, so Undo keeps them with their product (Daniel, 2026-12-22).
 *
 * Only what the same pull or push created is ever kept here: anything else is not Undo's to remove.
 */
final class KeptByUndo {

	/**
	 * What to keep, by UUID, because something that stays uses it. The ones that stay by themselves are not in it:
	 * their ResourceGuard refuses their removal and says why.
	 *
	 * @param JobStore    $jobs       Jobs.
	 * @param SyncContext $context    Sites of the deployment, in its direction.
	 * @param Job         $deployment Deployment.
	 * @return array<string, true>
	 */
	public static function of( JobStore $jobs, SyncContext $context, Job $deployment ): array {
		$adapters = $context->destination()->adapters();
		$staying  = array();
		foreach ( $adapters->types() as $type ) {
			$adapter = $adapters->get( $type );
			if ( $adapter instanceof StaysAfterUndo ) {
				$staying[ $type ] = $adapter;
			}
		}
		if ( array() === $staying ) {
			return array();
		}

		$keys = array();
		foreach ( self::created( $jobs, $deployment, array_keys( $staying ) ) as $entry ) {
			$key = $entry->destination_key();
			if ( null !== $key ) {
				$keys[ $entry->type() ][] = $key;
			}
		}
		if ( array() === $keys ) {
			// The usual Undo: nothing it created stays, so the other items are not read for this.
			return array();
		}
		$used   = array();
		$others = array();
		foreach ( $keys as $type => $local ) {
			foreach ( $staying[ $type ]->used_by( $local ) as $of => $wanted ) {
				if ( $of !== $type ) {
					$others[ $of ] = ( $others[ $of ] ?? array() ) + array_fill_keys( $wanted, true );
				}
				$used[ $of ] = ( $used[ $of ] ?? array() ) + array_fill_keys( $wanted, true );
			}
		}

		$files    = $adapters->get( FileAdapter::TYPE );
		$kept     = array();
		$owners   = array();
		$overlays = array();
		foreach ( self::created( $jobs, $deployment, array() ) as $entry ) {
			$key     = $entry->destination_key();
			$adapter = $adapters->get( $entry->type() );
			if ( null === $key || null === $adapter ) {
				continue;
			}
			if ( $adapter instanceof OverlayAdapter ) {
				$overlays[ $entry->uuid() ] = array( $adapter, $key );
				continue;
			}
			$name = FileAdapter::TYPE === $entry->type() && $files instanceof FileAdapter ? (string) $files->path_of( $key ) : $key;
			if ( isset( $used[ $entry->type() ][ $name ] ) ) {
				$owners[ $entry->uuid() ] = true;
				if ( isset( $others[ $entry->type() ][ $name ] ) ) {
					$kept[ $entry->uuid() ] = true;
				}
			}
		}
		foreach ( $overlays as $uuid => $overlay ) {
			// Settings that belong to what stays, for example the SEO fields of the product.
			$owner = $overlay[0]->owner_uuid( $overlay[1] );
			if ( null !== $owner && isset( $owners[ $owner ] ) ) {
				$kept[ (string) $uuid ] = true;
			}
		}
		return $kept;
	}

	/**
	 * Why such a resource is left as it is, for the review and the panel.
	 */
	public static function note(): string {
		return __( 'Stays: a product that stays on this site uses it.', 'stagebridge' );
	}

	/**
	 * Why Undo never removes a resource the deployment created, or null when it removes it.
	 *
	 * @param ResourceAdapter $adapter Adapter of the site the Undo writes to.
	 * @param string          $key     Local key.
	 */
	public static function refusal( ResourceAdapter $adapter, string $key ): ?string {
		$requirement = $adapter instanceof ResourceGuard ? $adapter->resource_requirement( $key, true ) : null;
		if ( null === $requirement ) {
			return null;
		}
		$note = $adapter instanceof SaysWhyItStays ? $adapter->stays_note() : null;
		return $note ?? $requirement;
	}

	/**
	 * Whether the deployment brought a resource here: it created it, or wrote onto what this site only had in its
	 * trash. Undo takes both away again.
	 *
	 * @param CheckpointEntry $entry Entry.
	 */
	public static function brought( CheckpointEntry $entry ): bool {
		return Rollback::REMOVE === $entry->action() || $entry->removed();
	}

	/**
	 * What the deployment brought, a page at a time where the store can. With types, only what it created.
	 *
	 * @param JobStore $jobs       Jobs.
	 * @param Job      $deployment Deployment.
	 * @param string[] $types      Only these resource types, all when empty. A failed read throws: taken for nothing, Undo would remove what stays.
	 * @return \Generator<int, CheckpointEntry>
	 */
	private static function created( JobStore $jobs, Job $deployment, array $types ): \Generator {
		$items = $jobs instanceof IteratesItems ? $jobs->each_of( $deployment->id, array( ItemStatus::COMMITTED, ItemStatus::FAILED ), $types, 500, true ) : $jobs->items( $deployment->id, array( ItemStatus::COMMITTED, ItemStatus::FAILED ), 0, $types );
		foreach ( $items as $item ) {
			$entry = CheckpointEntry::of( $item );
			if ( null !== $entry && self::brought( $entry ) && ( array() === $types || Rollback::REMOVE === $entry->action() ) ) {
				yield $entry;
			}
		}
	}

	/**
	 * Why Undo leaves something alone while its plugin is off, or null when it can be read. It only reads as absent
	 * then: said to be undone, it would be forgotten and copied a second time once the plugin is back.
	 *
	 * @param ResourceAdapter $adapter Adapter on the site.
	 * @param string          $key     Local key.
	 */
	public static function plugin_off( ResourceAdapter $adapter, string $key ): ?string {
		return $adapter instanceof KnowsUnregistered && array() !== $adapter->unregistered( array( $key ) ) ? self::plugin_off_note() : null;
	}

	/** Text for what belongs to a plugin that is off. */
	public static function plugin_off_note(): string {
		return __( 'Stays: this belongs to a plugin that is switched off. Switch it on to undo this.', 'stagebridge' );
	}
}
