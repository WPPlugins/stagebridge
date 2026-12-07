<?php
/**
 * A list of a site's resources that the database did not return.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\Contracts\UserFacingFailure;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by discovery when the query that lists a site's posts or terms
 * fails. An empty list in its place would plan every baseline row of the
 * type as deleted on both sites, so the planning step fails instead and is
 * tried again; after the usual tries the check stops (PlanningStalled).
 *
 * Its message is translated and names no table or server detail
 * (UserFacingFailure). The server's error stays in detail().
 */
final class DiscoveryUnreadable extends \RuntimeException implements UserFacingFailure {

	/**
	 * What could not be read and the server's error.
	 *
	 * @var string
	 */
	private $detail;

	/**
	 * Constructor.
	 *
	 * @param string $what  What was being listed, for example "post type page".
	 * @param string $error The database's error, or empty.
	 */
	public function __construct( string $what, string $error ) {
		parent::__construct( __( 'StageBridge could not read the list of this site\'s content from the database, so the check stopped without planning anything. Try the check again in a minute.', 'stagebridge' ) );
		$this->detail = sprintf( 'Could not list %1$s: %2$s', $what, '' === $error ? 'no rows returned' : $error );
	}

	/**
	 * What could not be read, with the server's error.
	 */
	public function detail(): string {
		return $this->detail;
	}
}
