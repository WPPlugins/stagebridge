<?php
/**
 * Same host staging topologies.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * Where a staging site lives and how its database is kept apart (section 17.1).
 */
final class Topology {

	/**
	 * A folder inside the live WordPress folder, served at the live URL plus the folder name.
	 */
	public const SUBFOLDER = 'subfolder';

	/**
	 * Any folder the host serves at its own subdomain.
	 */
	public const SUBDOMAIN = 'subdomain';

	/**
	 * A database of its own. Preferred.
	 */
	public const DATABASE_SEPARATE = 'separate';

	/**
	 * The live database with a distinct table prefix. The fallback when the host allows one database.
	 */
	public const DATABASE_PREFIX = 'prefix';

	/**
	 * Topology codes in order of preference. A separate database is preferred.
	 */
	public const PREFERRED = array( 'subdomain-database', 'subfolder-database', 'subdomain-prefix', 'subfolder-prefix' );

	/**
	 * Code stored in pairs.topology, for example "subdomain-database".
	 *
	 * @param string $location One of SUBFOLDER or SUBDOMAIN.
	 * @param string $database One of DATABASE_SEPARATE or DATABASE_PREFIX.
	 */
	public static function code( string $location, string $database ): string {
		return $location . '-' . ( self::DATABASE_SEPARATE === $database ? 'database' : 'prefix' );
	}

	/**
	 * Constants and static helpers only.
	 */
	private function __construct() {
	}
}
