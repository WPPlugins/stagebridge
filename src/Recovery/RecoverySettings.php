<?php
/**
 * Recovery retention settings.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Database\SureOption;

defined( 'ABSPATH' ) || exit;

/**
 * How long checkpoints are kept, how many local restore points are kept and
 * for how long, and how much protected storage StageBridge may use.
 *
 * Stored in one option that is not autoloaded and removed on uninstall.
 */
final class RecoverySettings {

	public const OPTION = 'stagebridge_recovery_settings';

	public const CAPS_OPTION = 'stagebridge_checkpoint_retention_caps';

	/**
	 * Defaults: checkpoints for 30 days, the newest 3 restore points, no age limit, no quota.
	 */
	private const DEFAULTS = array(
		'checkpoint_days'    => 30,
		'restore_points'     => 3,
		'restore_point_days' => 0,
		'quota_mb'           => 0,
	);

	/**
	 * Allowed range of each setting.
	 */
	private const RANGES = array(
		'checkpoint_days'    => array( 1, 365 ),
		'restore_points'     => array( 1, 50 ),
		'restore_point_days' => array( 0, 3650 ),
		'quota_mb'           => array( 0, 1048576 ),
	);

	/**
	 * Values.
	 *
	 * @var array{checkpoint_days: int, restore_points: int, restore_point_days: int, quota_mb: int}
	 */
	private $values;

	/**
	 * The time safety copies are kept, as the database gave it in this request, null before it was asked.
	 *
	 * @var int|null
	 */
	private static $retention = null;

	/**
	 * What WordPress remembered of the settings when the database gave that time.
	 *
	 * @var mixed
	 */
	private static $remembered = null;

	/**
	 * Constructor.
	 *
	 * @param array{checkpoint_days: int, restore_points: int, restore_point_days: int, quota_mb: int} $values Valid values.
	 */
	private function __construct( array $values ) {
		$this->values = $values;
	}

	/**
	 * Settings saved for this site, or the defaults.
	 *
	 * Clean up deletes full backups and safety copies by these numbers. So the defaults count only when the database
	 * answered that nothing is saved, never after a read that failed. Read past what WordPress remembers: an older,
	 * smaller number would delete backups a person chose to keep.
	 *
	 * @throws DatabaseFailure When the database did not answer.
	 */
	public static function load(): self {
		global $wpdb;
		$stored = SureOption::read( $wpdb, $wpdb->options, self::OPTION );
		$saved  = null === $stored ? array() : maybe_unserialize( $stored );
		return self::from_array( is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Settings from untrusted values: unknown keys are dropped and numbers are clamped to their range.
	 *
	 * @param array<mixed> $values Values.
	 */
	public static function from_array( array $values ): self {
		$clean = self::DEFAULTS;
		foreach ( self::RANGES as $key => list( $min, $max ) ) {
			if ( isset( $values[ $key ] ) && is_numeric( $values[ $key ] ) ) {
				$clean[ $key ] = max( $min, min( $max, (int) $values[ $key ] ) );
			}
		}
		return new self( $clean );
	}

	/**
	 * Seconds recovery copies and checkpoints are kept, read from the saved settings.
	 *
	 * Screens ask this for every row, so the database is asked once in a request, and again when what WordPress
	 * remembers changed since. Code that deletes by this time asks load().
	 *
	 * @throws DatabaseFailure When the database did not answer.
	 */
	public static function retention(): int {
		if ( null === self::$retention || get_option( self::OPTION ) !== self::$remembered ) {
			self::$retention  = self::load()->checkpoint_seconds();
			self::$remembered = get_option( self::OPTION );
		}
		return self::$retention;
	}

	/**
	 * Protected storage quota in bytes, read from the saved settings. 0 for none.
	 */
	public static function quota(): int {
		return self::load()->quota_bytes();
	}

	/**
	 * Save the settings.
	 */
	public function save(): void {
		// WordPress saves nothing when it believes the same is stored already.
		\StageBridge\WordPress\StoredOption::read_again( self::OPTION );
		update_option( self::OPTION, $this->values, false );
		self::$retention = null;
	}

	/**
	 * Days a deployment checkpoint is kept.
	 */
	public function checkpoint_days(): int {
		return $this->values['checkpoint_days'];
	}

	/**
	 * Seconds a deployment checkpoint is kept.
	 */
	public function checkpoint_seconds(): int {
		return $this->values['checkpoint_days'] * 86400;
	}

	/**
	 * Most restore points kept.
	 */
	public function restore_points(): int {
		return $this->values['restore_points'];
	}

	/**
	 * Days a restore point is kept, 0 for no age limit.
	 */
	public function restore_point_days(): int {
		return $this->values['restore_point_days'];
	}

	/**
	 * Protected storage quota in megabytes, 0 for none.
	 */
	public function quota_mb(): int {
		return $this->values['quota_mb'];
	}

	/**
	 * Protected storage quota in bytes, 0 for none.
	 */
	public function quota_bytes(): int {
		return $this->values['quota_mb'] * 1048576;
	}

	/**
	 * Values.
	 *
	 * @return array{checkpoint_days: int, restore_points: int, restore_point_days: int, quota_mb: int}
	 */
	public function to_array(): array {
		return $this->values;
	}
}
