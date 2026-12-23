<?php
/**
 * A pair of sites.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * One row of the pairs table, seen from the site that stores it.
 *
 * The live site stores the pair with role "live" and coordinates it: it
 * keeps the baseline and the staging connection details. The staging site
 * stores a mirror row with role "staging" and the same pair UUID.
 */
final class Pair {

	public const ROLE_LIVE    = 'live';
	public const ROLE_STAGING = 'staging';

	public const STATUS_PROVISIONING = 'provisioning';
	public const STATUS_ACTIVE       = 'active';

	/**
	 * Row ID, 0 before it is stored.
	 *
	 * @var int
	 */
	public $id = 0;

	/**
	 * Pair UUID, the same on both sites.
	 *
	 * @var string
	 */
	public $pair_uuid;

	/**
	 * UUID of the site storing the row.
	 *
	 * @var string
	 */
	public $local_site_uuid;

	/**
	 * UUID of the other site.
	 *
	 * @var string
	 */
	public $peer_site_uuid;

	/**
	 * Label.
	 *
	 * @var string
	 */
	public $label = '';

	/**
	 * Role of the site storing the row.
	 *
	 * @var string
	 */
	public $role;

	/**
	 * Topology code, for example "subdomain-database".
	 *
	 * @var string
	 */
	public $topology = '';

	/**
	 * URL of the other site.
	 *
	 * @var string
	 */
	public $peer_url = '';

	/**
	 * Status.
	 *
	 * @var string
	 */
	public $status = self::STATUS_PROVISIONING;

	/**
	 * Whether both sites run on the same host. Code locations sync only when true.
	 *
	 * @var bool
	 */
	public $same_host = false;

	/**
	 * Capabilities of the pair.
	 *
	 * @var array<string, mixed>
	 */
	public $capabilities = array();

	/**
	 * Security metadata: for a live row, the staging location with sealed credentials.
	 *
	 * @var array<string, mixed>
	 */
	public $security_meta = array();

	/**
	 * Job that committed the latest baseline.
	 *
	 * @var int|null
	 */
	public $baseline_job_id = null;

	/**
	 * When the latest baseline was committed, Unix time.
	 *
	 * @var int|null
	 */
	public $baseline_at = null;

	/**
	 * When the pair row was made, Unix time, or 0 before it is stored. Read only: the store sets it.
	 *
	 * @var int
	 */
	public $created_at = 0;

	/**
	 * Constructor.
	 *
	 * @param string $pair_uuid       Pair UUID.
	 * @param string $local_site_uuid UUID of the site storing the row.
	 * @param string $peer_site_uuid  UUID of the other site.
	 * @param string $role            Role of the site storing the row.
	 */
	public function __construct( string $pair_uuid, string $local_site_uuid, string $peer_site_uuid, string $role ) {
		$this->pair_uuid       = $pair_uuid;
		$this->local_site_uuid = $local_site_uuid;
		$this->peer_site_uuid  = $peer_site_uuid;
		$this->role            = $role;
	}
}
