<?php
/**
 * Health of a package on the staging site, asked in staging's own WordPress.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\ChecksPackageHealth;
use StageBridge\WordPress\AdapterRuntimeClient;
use StageBridge\WordPress\AdapterRuntimeController;

defined( 'ABSPATH' ) || exit;

/**
 * Asks staging, through the adapter runtime, whether a plugin or theme just
 * installed there has the expected version, is active or not, loaded and not
 * paused. There staging's own plugins and safety profile are loaded.
 *
 * An HTTP 500 or an answer with no result means staging's request died: a
 * fatal error. A timeout, a refusal or no connection is unknown, never healthy.
 */
final class RuntimePackageHealth implements ChecksPackageHealth {

	/**
	 * Runtime client of staging for a kind of package.
	 *
	 * @var callable(string): AdapterRuntimeClient
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param callable $client Makes the runtime client for "plugin" or "theme".
	 * @phpstan-param callable(string): AdapterRuntimeClient $client
	 */
	public function __construct( callable $client ) {
		$this->client = $client;
	}

	/**
	 * Check one installed package.
	 *
	 * @param string     $kind             "plugin" or "theme".
	 * @param string     $slug             Folder name.
	 * @param string     $expected_version Header version the install should have left.
	 * @param float|null $until            microtime(true) at which the call stops waiting.
	 * @return array{state: string, name: string, reason: string}
	 */
	public function check( string $kind, string $slug, string $expected_version, ?float $until = null ): array {
		$client = ( $this->client )( $kind );
		$wait   = null === $until ? null : max( AdapterRuntimeClient::MIN_TIMEOUT, $until - microtime( true ) );
		try {
			$args   = array(
				'kind' => $kind,
				'slug' => $slug,
			);
			$result = $client->call( AdapterRuntimeController::PACKAGE_HEALTH, $args, $wait );
		} catch ( \Exception $e ) {
			$status = $client->last_status();
			if ( 500 <= $status || 200 === $status ) {
				return self::result( ChecksPackageHealth::STATE_ERROR, '', __( 'the staging site stopped with a fatal error while loading it', 'stagebridge' ) );
			}
			if ( $client->last_timed_out() ) {
				return self::result( ChecksPackageHealth::STATE_UNKNOWN, '', __( 'the staging site did not answer in time', 'stagebridge' ) );
			}
			return self::result( ChecksPackageHealth::STATE_UNKNOWN, '', __( 'the staging site did not answer the request', 'stagebridge' ) );
		}
		return self::judge( is_array( $result ) ? $result : array(), $expected_version );
	}

	/**
	 * What staging reported, as healthy or an error with its reason.
	 *
	 * @param array<mixed,mixed> $report           The runtime's answer.
	 * @param string             $expected_version Version the install left.
	 * @return array{state: string, name: string, reason: string}
	 */
	public static function judge( array $report, string $expected_version ): array {
		$name = is_string( $report['name'] ?? null ) ? $report['name'] : '';
		if ( true !== ( $report['exists'] ?? null ) ) {
			return self::result( ChecksPackageHealth::STATE_ERROR, $name, __( 'staging cannot find it after the install', 'stagebridge' ) );
		}
		$version = is_string( $report['version'] ?? null ) ? $report['version'] : '';
		if ( $version !== $expected_version ) {
			/* translators: 1: version staging reports, 2: version that was installed. */
			return self::result( ChecksPackageHealth::STATE_ERROR, $name, sprintf( __( 'staging reports version %1$s, the install left version %2$s', 'stagebridge' ), '' === $version ? '?' : $version, $expected_version ) );
		}
		if ( true === ( $report['paused'] ?? null ) ) {
			return self::result( ChecksPackageHealth::STATE_ERROR, $name, __( 'WordPress paused it after a fatal error', 'stagebridge' ) );
		}
		if ( is_string( $report['error'] ?? null ) && '' !== $report['error'] ) {
			return self::result( ChecksPackageHealth::STATE_ERROR, $name, $report['error'] );
		}
		if ( true === ( $report['active'] ?? null ) && true !== ( $report['loaded'] ?? null ) ) {
			return self::result( ChecksPackageHealth::STATE_ERROR, $name, __( 'it is active but did not load', 'stagebridge' ) );
		}
		return self::result( ChecksPackageHealth::STATE_OK, $name, '' );
	}

	/**
	 * Result.
	 *
	 * @param string $state  State.
	 * @param string $name   Name.
	 * @param string $reason Reason.
	 * @return array{state: string, name: string, reason: string}
	 */
	private static function result( string $state, string $name, string $reason ): array {
		return array(
			'state'  => $state,
			'name'   => $name,
			'reason' => $reason,
		);
	}
}
