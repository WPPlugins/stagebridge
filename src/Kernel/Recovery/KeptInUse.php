<?php
/**
 * New themes and plugins an Undo leaves in place because the site uses them by now.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Recovery;

use StageBridge\Files\FileAdapter;
use StageBridge\Files\Packages;
use StageBridge\Files\UnsafePath;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\NamesFilesInUse;
use StageBridge\Kernel\Contracts\RecoveryStore;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\PluginRequirements;
use StageBridge\Kernel\SyncContext;
use StageBridge\WordPress\Adapters\PluginSettingAdapter;
use StageBridge\WordPress\Adapters\PluginStateAdapter;
use StageBridge\WordPress\Adapters\ThemeStateAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * A pull or push can bring a theme or plugin nobody uses yet. When a person switches to it afterwards, removing
 * its files would take the site down, so Undo keeps it and undoes the rest: the active theme, its parent, and
 * every plugin that is switched on. The settings the same pull or push brought with it stay too.
 *
 * What the pull or push itself switched on is not kept while the same Undo switches it back, which it does only
 * when nobody changed that since and, for a theme, when the theme before it is still there to go back to. Asked when the Undo is planned and again right before its files are removed.
 */
final class KeptInUse {

	/**
	 * Scope key of an Undo: what may have to stay, worked out once from what was chosen.
	 */
	public const SCOPE = 'brought';

	/**
	 * Plan key of an item left for this reason.
	 */
	public const PLAN = 'in_use';

	/**
	 * Why such a theme or plugin is left as it is, for the review and the result.
	 *
	 * @param string $package Package.
	 */
	public static function note( string $package ): string {
		return Packages::THEME === Packages::kind( $package )
			? __( 'Stays: this site uses this theme now.', 'stagebridge' )
			: __( 'Stays: this site uses this plugin now.', 'stagebridge' );
	}

	/**
	 * Leave an item as it is because the site uses its theme or plugin.
	 *
	 * @param JobItem $item    Item.
	 * @param string  $package Package.
	 */
	public static function hold( JobItem $item, string $package ): void {
		$item->plan[ self::PLAN ] = $package;
		PluginRequirements::block( $item, self::note( $package ) );
	}

	/**
	 * Whether WordPress may read a plugin or theme from this file: a theme's style.css, also of one a folder
	 * deeper, or a PHP file right in the plugin's folder.
	 *
	 * @param string $path Portable path.
	 */
	public static function may_be_main( string $path ): bool {
		$package = Packages::of( $path );
		if ( Packages::THEME === Packages::kind( $package ) ) {
			return 1 === preg_match( '#^[^/]+/[^/]+/([^/]+/)?style\.css$#i', $path );
		}
		return Packages::PLUGIN === Packages::kind( $package ) && ( $package === $path || dirname( $path ) === $package ) && 1 === preg_match( '/\.php$/i', $path );
	}

	/**
	 * Plugin or theme folder a setting of a deployment belongs to, empty when none.
	 *
	 * @param JobItem $item Item of the deployment.
	 */
	public static function setting_package( JobItem $item ): string {
		return PluginSettingAdapter::TYPE === $item->type ? (string) ( $item->plan_string( 'label_package' ) ?? $item->plan_string( 'package' ) ?? '' ) : '';
	}

	/**
	 * Which of the packages an Undo would remove the site uses, and still will when the Undo is over. In doubt a
	 * package counts as used: Undo never leaves a site without a working theme.
	 *
	 * @param array<string, string[]> $brought  Files each package may be read from (may_be_main()), by package.
	 * @param SyncContext             $context  Sites of the deployment, in its direction.
	 * @param JobStore                $jobs     Jobs.
	 * @param RecoveryStore           $recovery Kept copies.
	 * @param Job                     $undo     The Undo.
	 * @return array<string, true>
	 */
	public static function used( array $brought, SyncContext $context, JobStore $jobs, RecoveryStore $recovery, Job $undo ): array {
		if ( array() === $brought ) {
			return array();
		}
		$used = array();
		foreach ( array(
			Packages::THEME  => ThemeStateAdapter::TYPE,
			Packages::PLUGIN => PluginStateAdapter::TYPE,
		) as $kind => $type ) {
			$mine = array();
			foreach ( $brought as $package => $files ) {
				if ( Packages::kind( (string) $package ) === $kind ) {
					$mine[ (string) $package ] = array_map( 'strtolower', $files );
				}
			}
			if ( array() === $mine ) {
				continue;
			}
			$adapter = $context->destination()->adapters()->get( $type );
			if ( null === $adapter ) {
				// A pair of plain file trees, which run nothing. Both sites of a real pair always have it (ResourceAdapters).
				continue;
			}
			$running = $adapter instanceof NamesFilesInUse ? $adapter->files_in_use() : null;
			if ( null === $running ) {
				// The site does not say what it runs.
				$used += array_fill_keys( array_keys( $mine ), true );
				continue;
			}
			foreach ( $running as $name => $file ) {
				$name = (string) $name;
				foreach ( $mine as $package => $files ) {
					// Letter case is ignored: some servers run a folder under either.
					if ( isset( $used[ $package ] ) || strtolower( Packages::of( $file ) ) !== strtolower( $package ) || ( self::may_be_main( $file ) && ! in_array( strtolower( $file ), $files, true ) ) ) {
						continue;
					}
					$back = Packages::THEME === $kind
						? self::theme_goes_back( $adapter, $brought, $context, $jobs, $recovery, $undo )
						: null !== self::switch_back( $adapter, $name, PluginStateAdapter::uuid( $name ), $jobs, $undo );
					if ( ! $back ) {
						$used[ $package ] = true;
					}
				}
			}
		}
		return $used;
	}

	/**
	 * The item of the Undo that switches a theme or plugin back: planned to, and still as its plan found it. Both
	 * are planned before the files that are removed.
	 *
	 * @param ResourceAdapter $adapter Adapter of the switch.
	 * @param string          $key     Its local key.
	 * @param string          $uuid    Its UUID.
	 * @param JobStore        $jobs    Jobs.
	 * @param Job             $undo    The Undo.
	 */
	private static function switch_back( ResourceAdapter $adapter, string $key, string $uuid, JobStore $jobs, Job $undo ): ?JobItem {
		$now  = $adapter->fingerprint( $key );
		$item = null === $now ? null : $jobs->find_item( $undo->id, $uuid );
		return null !== $item && in_array( $item->status, ItemStatus::RUNNABLE, true ) && $now === $item->plan_string( 'current_fingerprint' ) ? $item : null;
	}

	/**
	 * Whether the Undo switches the site back to a theme it can run: that theme and its parent are here and stay,
	 * or come back with the same Undo. Otherwise the switch back fails, and the theme in use must stay.
	 *
	 * @param ResourceAdapter         $adapter  Adapter of the active theme.
	 * @param array<string, string[]> $brought  Packages the Undo would remove.
	 * @param SyncContext             $context  Sites of the deployment, in its direction.
	 * @param JobStore                $jobs     Jobs.
	 * @param RecoveryStore           $recovery Kept copies.
	 * @param Job                     $undo     The Undo.
	 */
	private static function theme_goes_back( ResourceAdapter $adapter, array $brought, SyncContext $context, JobStore $jobs, RecoveryStore $recovery, Job $undo ): bool {
		$item  = self::switch_back( $adapter, ThemeStateAdapter::KEY, ThemeStateAdapter::uuid(), $jobs, $undo );
		$files = $context->destination()->adapters()->get( FileAdapter::TYPE );
		$copy  = null === $item ? null : $item->plan_string( 'checkpoint_ref' );
		// With no theme before the deployment there is none to go back to: an active theme is never removed.
		if ( null === $item || null === $copy || Rollback::REMOVE === $item->plan_string( 'rollback' ) || ! $files instanceof FileAdapter ) {
			return false;
		}
		try {
			$theme = $recovery->load( $copy )['payload'];
			foreach ( array_unique( array( (string) ( $theme['stylesheet'] ?? '' ), (string) ( $theme['template'] ?? $theme['stylesheet'] ?? '' ) ) ) as $name ) {
				if ( ! ThemeStateAdapter::valid( $name ) || isset( $brought[ 'themes/' . $name ] ) ) {
					return false;
				}
				$key = FileAdapter::key_for( 'themes/' . $name . '/style.css' );
				if ( null !== $files->fingerprint( $key ) ) {
					continue;
				}
				$file = $jobs->find_item( $undo->id, $files->identity( $key ) );
				if ( null === $file || ! in_array( $file->status, ItemStatus::RUNNABLE, true ) || null === $file->plan_string( 'checkpoint_fingerprint' ) ) {
					return false;
				}
			}
		} catch ( CorruptRecoveryCopy | UnsafePath $e ) {
			return false;
		}
		return true;
	}

	/**
	 * Packages an Undo would remove as a whole, with the files they may be read from.
	 *
	 * @param array<string, list<string>> $removed Files that would be removed, by package.
	 * @param array<string, true>         $changed Packages with a file that would go back to an earlier version instead.
	 * @return array<string, list<string>>
	 */
	public static function brought( array $removed, array $changed ): array {
		$out = array();
		foreach ( array_diff_key( $removed, $changed ) as $package => $files ) {
			$main = array_values( array_filter( $files, array( self::class, 'may_be_main' ) ) );
			if ( array() !== $main && in_array( Packages::kind( $package ), array( Packages::PLUGIN, Packages::THEME ), true ) ) {
				$out[ $package ] = $main;
			}
		}
		return $out;
	}

	/**
	 * Static helpers only.
	 */
	private function __construct() {
	}
}
