<?php
/**
 * The secret one same host pair shares between live and staging.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Uuid;
use StageBridge\Staging\Database\StagingDb;

defined( 'ABSPATH' ) || exit;

/**
 * One random 32 byte secret per pair, made by live.
 *
 * Live keeps it sealed in the pair's security data, which is never exported,
 * synced or sent to a browser. Staging gets it in a non autoloaded option
 * written by live into staging's options table, the way sign in tokens are.
 * Nothing returns it in an answer. Options starting with "stagebridge" are
 * never synced and this one is also left out of exports by name.
 */
final class PairLinkSecret {

	/**
	 * Option on staging.
	 */
	public const OPTION = 'stagebridge_pair_link';

	/**
	 * Key in the live pair's security data.
	 */
	public const META_KEY = 'link_secret';

	/**
	 * Credential box.
	 *
	 * @var SecretBox
	 */
	private $box;

	/**
	 * Live pairs.
	 *
	 * @var PairStore
	 */
	private $pairs;

	/**
	 * Leases, or null inside the provisioning job, which already owns the pair.
	 *
	 * @var LeaseManager|null
	 */
	private $leases;

	/**
	 * Constructor.
	 *
	 * @param SecretBox         $box    Credential box.
	 * @param PairStore         $pairs  Live pairs.
	 * @param LeaseManager|null $leases Leases that keep two ensures of one pair apart.
	 */
	public function __construct( SecretBox $box, PairStore $pairs, ?LeaseManager $leases = null ) {
		$this->box    = $box;
		$this->pairs  = $pairs;
		$this->leases = $leases;
	}

	/**
	 * Make a new secret: 32 random bytes as 64 hex digits.
	 */
	public static function generate(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * The secret of a live pair, or null when it has none or cannot be opened.
	 *
	 * @param Pair $pair Live pair.
	 */
	public function secret_of( Pair $pair ): ?string {
		$sealed = (string) ( $pair->security_meta[ self::META_KEY ] ?? '' );
		$secret = '' === $sealed ? null : $this->box->open( $sealed );
		return ( null !== $secret && 1 === preg_match( '/^[0-9a-f]{64}$/', $secret ) ) ? $secret : null;
	}

	/**
	 * Keep a secret on a pair, in memory only. The caller saves the pair.
	 *
	 * @param Pair   $pair   Live pair.
	 * @param string $secret Secret.
	 */
	public function keep( Pair $pair, string $secret ): void {
		$pair->security_meta[ self::META_KEY ] = $this->box->seal( $secret );
	}

	/**
	 * Make sure live and staging both hold the pair's secret.
	 *
	 * Makes one when the pair has none, or always when asked to replace it,
	 * saves the pair and writes staging's option when it differs. Without a
	 * reason to change anything, it reads one option on staging.
	 *
	 * @param Pair           $pair        Live pair.
	 * @param StagingTarget  $target      Staging site of the pair.
	 * @param string         $live_prefix Live table prefix.
	 * @param bool           $replace     Make a new secret even when one exists.
	 * @param StagingDb|null $db         An open staging connection, or null to open one.
	 * @throws StagingFailure When another ensure of this pair is running, the staging options table is not staging's own or the write fails.
	 */
	public function ensure( Pair $pair, StagingTarget $target, string $live_prefix, bool $replace = false, ?StagingDb $db = null ): void {
		$lease = 'pairlink-ensure:' . $pair->pair_uuid;
		$owner = Uuid::v4();
		if ( null !== $this->leases && ! $this->leases->acquire( $lease, $owner, 60 ) ) {
			throw new StagingFailure( __( 'The link between live and staging is being set up. Try again in a minute.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		try {
			$this->ensure_locked( $pair, $target, $live_prefix, $replace, $db );
		} finally {
			if ( null !== $this->leases ) {
				$this->leases->release( $lease, $owner );
			}
		}
	}

	/**
	 * The work of ensure() while the pair's lease is held.
	 *
	 * @param Pair           $pair        Live pair.
	 * @param StagingTarget  $target      Staging site of the pair.
	 * @param string         $live_prefix Live table prefix.
	 * @param bool           $replace     Make a new secret.
	 * @param StagingDb|null $db          An open staging connection, or null to open one.
	 * @throws StagingFailure When the write fails.
	 */
	private function ensure_locked( Pair $pair, StagingTarget $target, string $live_prefix, bool $replace, ?StagingDb $db ): void {
		// Another request may have made the secret since this pair was read.
		$fresh = $pair->id > 0 ? $this->pairs->find( $pair->id ) : null;
		if ( null !== $fresh ) {
			$pair->security_meta = $fresh->security_meta;
		}
		$secret = $replace ? null : $this->secret_of( $pair );
		if ( null === $secret ) {
			$secret = self::generate();
			$this->keep( $pair, $secret );
			if ( $pair->id > 0 ) {
				$this->pairs->save( $pair );
			}
		}

		$own   = null === $db;
		$db    = $db ?? $target->connect();
		$table = $target->prefix() . 'options';
		try {
			if ( ! $target->owns_table( $table, $live_prefix ) ) {
				throw new StagingFailure( __( 'StageBridge refused to write a table without the staging prefix.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
			$value   = (string) wp_json_encode(
				array(
					'pair_uuid' => $pair->pair_uuid,
					'secret'    => $secret,
				)
			);
			$current = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
			if ( is_string( $current ) && hash_equals( $value, $current ) ) {
				return;
			}
			$saved = $db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table, read past any cache by the staging site.
				$db->prepare(
					'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)',
					$table,
					self::OPTION,
					$value,
					'no'
				)
			);
			if ( false === $saved ) {
				throw new StagingFailure( __( 'StageBridge could not write the link between live and staging.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
		} finally {
			if ( $own ) {
				$db->close();
			}
		}
	}
}
