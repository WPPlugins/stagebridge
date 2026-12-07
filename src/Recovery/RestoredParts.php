<?php
/**
 * Which part of a site a restore covers, for setting baselines aside.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Files\FileAdapter;
use StageBridge\Files\Location;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Planner;
use StageBridge\WordPress\Adapters\PluginStateAdapter;
use StageBridge\WordPress\Adapters\ThemeStateAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * A restore sets aside only the baselines of the parts it restored (Daniel, 2026-11-30).
 * Themes, plugins, mu-plugins and uploads cover the files under their folders. The database
 * part covers every database backed type. Plugin activation belongs to the plugins part and the
 * active theme to the themes part: a restore keeps the stored activation, but a restore of package
 * files can change whether a plugin counts as active (its main file).
 */
final class RestoredParts {

	/**
	 * Part of a file whose folder is not known: it belongs to whichever file part was restored.
	 */
	public const ANY_FILES = '';

	/**
	 * The part a resource belongs to.
	 *
	 * @param string      $type Resource type, or a file bucket's type.
	 * @param string|null $path A file's portable path or its bucket name, null when not known.
	 */
	public static function of( string $type, ?string $path = null ): string {
		if ( PluginStateAdapter::TYPE === $type ) {
			return Location::PLUGINS;
		}
		if ( ThemeStateAdapter::TYPE === $type ) {
			return Location::THEMES;
		}
		if ( FileAdapter::TYPE !== $type && FileAdapter::TYPE . Planner::BUCKET_TYPE_SUFFIX !== $type ) {
			return RestorePoints::DATABASE;
		}
		// Long keys start with "#" and name no folder.
		if ( null === $path || '' === $path || '#' === $path[0] ) {
			return self::ANY_FILES;
		}
		$folder = explode( '/', $path )[0];
		return in_array( $folder, Location::ALL, true ) ? $folder : self::ANY_FILES;
	}

	/**
	 * The highest job ID set aside for a part, 0 when none.
	 *
	 * @param array<string, int> $boundaries Boundary per restored part.
	 * @param string|null        $part       Part, from of().
	 */
	public static function boundary( array $boundaries, ?string $part ): int {
		if ( null === $part ) {
			return 0;
		}
		if ( self::ANY_FILES === $part ) {
			$highest = 0;
			foreach ( Location::ALL as $folder ) {
				$highest = max( $highest, (int) ( $boundaries[ $folder ] ?? 0 ) );
			}
			return $highest;
		}
		return (int) ( $boundaries[ $part ] ?? 0 );
	}

	/**
	 * Whether restored parts cover a part.
	 *
	 * @param string[]    $parts Restored parts.
	 * @param string|null $part  Part, from of().
	 */
	public static function covers( array $parts, ?string $part ): bool {
		if ( null === $part ) {
			return false;
		}
		if ( self::ANY_FILES === $part ) {
			return array() !== array_intersect( $parts, Location::ALL );
		}
		return in_array( $part, $parts, true );
	}

	/**
	 * Known parts of a list, in their usual order, or null when there are none.
	 *
	 * @param mixed $parts Stored parts.
	 * @return list<string>|null
	 */
	public static function valid( $parts ): ?array {
		if ( ! is_array( $parts ) ) {
			return null;
		}
		$known = array_values( array_intersect( RestorePoints::PARTS, array_map( 'strval', $parts ) ) );
		return array() === $known ? null : $known;
	}

	/**
	 * The parts a full restore job restored, or null when they are not known.
	 *
	 * The check before the restore keeps the parts the backup holds of those chosen. A job that
	 * never got that far restored nothing beyond what was chosen.
	 *
	 * @param Job|null $job Full restore job.
	 * @return list<string>|null
	 */
	public static function of_job( ?Job $job ): ?array {
		if ( null === $job || RestorePoints::JOB_RESTORE !== $job->job_type ) {
			return null;
		}
		return self::valid( $job->cursor['parts'] ?? null ) ?? self::valid( $job->scope['parts'] ?? null );
	}

	/**
	 * Static helpers only.
	 */
	private function __construct() {
	}
}
