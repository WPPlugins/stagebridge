<?php
/**
 * A person change adapter running against the staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\ComparesEmptyAlike;
use StageBridge\Kernel\Contracts\KeepsSettingsPerSite;
use StageBridge\Kernel\Contracts\TellsPersonChanges;

defined( 'ABSPATH' ) || exit;

/**
 * Runs every call of a staging adapter that tells person changes apart,
 * that question included, inside the staging scope.
 */
final class ScopedPersonChangesAdapter extends ScopedAdapter implements TellsPersonChanges, KeepsSettingsPerSite, ComparesEmptyAlike, \StageBridge\Kernel\Contracts\HeldWithPackage, \StageBridge\Kernel\Contracts\LosesOwners {

	/**
	 * Staging adapter.
	 *
	 * @var TellsPersonChanges
	 */
	private $teller;

	/**
	 * Constructor.
	 *
	 * @param TellsPersonChanges $inner Adapter built for the staging site.
	 * @param StagingScope       $scope Scope.
	 */
	public function __construct( TellsPersonChanges $inner, StagingScope $scope ) {
		parent::__construct( $inner, $scope );
		$this->teller = $inner;
	}

	/**
	 * Whether the current state on staging is a person's change made at or after a time.
	 *
	 * @param string $local_key Local key.
	 * @param int    $since     Unix time.
	 */
	public function person_changed( string $local_key, int $since ): bool {
		return $this->scope->run(
			function () use ( $local_key, $since ): bool {
				return $this->teller->person_changed( $local_key, $since );
			}
		);
	}

	/**
	 * Whether staging holds exactly what a person last saved there.
	 *
	 * @param string $local_key Local key.
	 */
	public function left_by_person( string $local_key ): bool {
		return $this->scope->run(
			function () use ( $local_key ): bool {
				return $this->teller->left_by_person( $local_key );
			}
		);
	}

	/**
	 * Whether staging keeps the resource as it is, when the adapter says so.
	 *
	 * @param string $local_key Local key.
	 */
	public function kept_per_site( string $local_key ): bool {
		return $this->teller instanceof KeepsSettingsPerSite && $this->teller->kept_per_site( $local_key );
	}

	/**
	 * Fingerprints of the empty value on staging, when the adapter has one (ComparesEmptyAlike).
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function empty_fingerprints_of( string $local_key ): array {
		$teller = $this->teller;
		if ( ! $teller instanceof ComparesEmptyAlike ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $teller, $local_key ): array {
				return $teller->empty_fingerprints_of( $local_key );
			}
		);
	}

	/**
	 * Whether the setting holds only parts each site keeps, read inside the scope.
	 *
	 * @param string $local_key Option name.
	 */
	public function holds_only_kept_parts( string $local_key ): bool {
		$teller = $this->teller;
		if ( ! $teller instanceof ComparesEmptyAlike ) {
			return false;
		}
		return $this->scope->run(
			static function () use ( $teller, $local_key ): bool {
				return $teller->holds_only_kept_parts( $local_key );
			}
		);
	}

	/**
	 * Whether staging has no such resource at all. Never, for an adapter without empty values.
	 *
	 * @param string $local_key Local key.
	 */
	public function is_missing( string $local_key ): bool {
		$teller = $this->teller;
		if ( ! $teller instanceof ComparesEmptyAlike ) {
			return false;
		}
		return $this->scope->run(
			static function () use ( $teller, $local_key ): bool {
				return $teller->is_missing( $local_key );
			}
		);
	}

	/**
	 * Rollback mode of the adapter, when it has one.
	 *
	 * @param bool $on Whether a rollback is working.
	 */
	public function rollback_mode( bool $on ): void {
		if ( $this->teller instanceof KeepsSettingsPerSite ) {
			$this->teller->rollback_mode( $on );
		}
	}

	/**
	 * Whether the adapter no longer reads or writes the resource, when it says so.
	 *
	 * @param string $local_key Local key.
	 * @param bool   $was_here  Whether it existed before the push or pull.
	 */
	public function lost_owner( string $local_key, bool $was_here ): bool {
		$teller = $this->teller;
		if ( ! $teller instanceof \StageBridge\Kernel\Contracts\LosesOwners ) {
			return false;
		}
		return $this->scope->run(
			static function () use ( $teller, $local_key, $was_here ): bool {
				return $teller->lost_owner( $local_key, $was_here );
			}
		);
	}
}
