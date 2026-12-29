<?php
/**
 * Plugin and theme changes a person chose to ignore.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Database\Answer;
use StageBridge\Recovery\DatabaseFailure;

defined( 'ABSPATH' ) || exit;

/**
 * What a plugin or theme changed by itself can be ignored for one pair (Daniel, 2026-11-22).
 *
 * The record keeps the version of the package on both sites. While both still match it, the
 * package's self made file changes are not listed in a review. They are never applied, because
 * they are left out by default, so this only hides them. A different version on either site ends
 * the ignore by itself: a real update is never hidden.
 *
 * Each record belongs to one direction, so an ignore made in a pull hides nothing in a push. It also
 * lists the exact files it hides, each with a fingerprint of both sides: a file edited since, or a new
 * one, shows normally.
 *
 * One option that is not autoloaded: pair ID, then direction, then package key, then the record.
 */
final class IgnoredSelfChanges {

	public const OPTION = 'stagebridge_ignored_self_changes';

	/**
	 * Most files one ignore keeps. A plugin with more is not offered an Ignore button.
	 */
	public const MAX_FILES = 2000;

	/**
	 * Whether this is a plugin or theme key, such as plugins/akismet or themes/astra.
	 *
	 * @param string $package Key to check.
	 */
	public static function valid_key( string $package ): bool {
		return 1 === preg_match( '#^(plugins|themes)/[A-Za-z0-9][A-Za-z0-9._-]*$#D', $package ) && false === strpos( $package, '..' );
	}

	/**
	 * Whether this is a pull or a push.
	 *
	 * @param string $direction Direction.
	 */
	public static function valid_direction( string $direction ): bool {
		return 'pull' === $direction || 'push' === $direction;
	}

	/**
	 * The mark of one file: its key with the fingerprints of both sides, shortened.
	 *
	 * @param string $source      Source fingerprint, empty when the file is gone there.
	 * @param string $destination Destination fingerprint, empty when it is not there.
	 */
	public static function mark( string $source, string $destination ): string {
		return substr( hash( 'sha256', $source . "\n" . $destination ), 0, 16 );
	}

	/**
	 * Every record, by pair ID, direction and package key.
	 *
	 * @return array<int, array<string, array<string, array<string, mixed>>>>
	 */
	public static function all(): array {
		return self::records( get_option( self::OPTION, array() ) );
	}

	/**
	 * Every record, asked from the database itself: for a caller that saves the whole set again.
	 *
	 * @return array<int, array<string, array<string, array<string, mixed>>>>
	 * @throws DatabaseFailure When the database did not answer.
	 */
	private static function stored(): array {
		return self::records( Answer::option( self::OPTION ) );
	}

	/**
	 * The valid records of a stored value.
	 *
	 * @param mixed $stored Stored value.
	 * @return array<int, array<string, array<string, array<string, mixed>>>>
	 */
	private static function records( $stored ): array {
		$out = array();
		foreach ( is_array( $stored ) ? $stored : array() as $pair => $directions ) {
			if ( ! is_array( $directions ) || (int) $pair < 1 ) {
				continue;
			}
			foreach ( $directions as $direction => $records ) {
				if ( ! self::valid_direction( (string) $direction ) || ! is_array( $records ) ) {
					continue;
				}
				foreach ( $records as $package => $record ) {
					if ( self::valid_key( (string) $package ) && is_array( $record ) ) {
						$out[ (int) $pair ][ (string) $direction ][ (string) $package ] = $record;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Save the whole set, or remove the option when it is empty.
	 *
	 * @param array<int, array<string, array<string, array<string, mixed>>>> $all Records.
	 */
	private static function save( array $all ): void {
		foreach ( $all as $pair => $directions ) {
			foreach ( $directions as $direction => $records ) {
				if ( array() === $records ) {
					unset( $all[ $pair ][ $direction ] );
				}
			}
			if ( array() === $all[ $pair ] ) {
				unset( $all[ $pair ] );
			}
		}
		if ( array() === $all ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Ignore the self made changes of one package, as they are now.
	 *
	 * @param int                  $pair_id     Pair ID.
	 * @param string               $direction   pull or push.
	 * @param string               $package     Package key.
	 * @param string               $name        Readable name.
	 * @param string               $source      Version on the source.
	 * @param string               $destination Version on the destination.
	 * @param array<string,string> $items       Mark of each file, by its key.
	 */
	public static function ignore( int $pair_id, string $direction, string $package, string $name, string $source, string $destination, array $items ): void {
		$all                                       = self::stored();
		$all[ $pair_id ][ $direction ][ $package ] = array(
			'name'                => $name,
			'source_version'      => $source,
			'destination_version' => $destination,
			'ignored_at'          => time(),
			'items'               => $items,
		);
		self::save( $all );
	}

	/**
	 * Stop ignoring one package.
	 *
	 * @param int    $pair_id   Pair ID.
	 * @param string $direction pull or push.
	 * @param string $package   Package key.
	 * @return bool Whether there was a record.
	 */
	public static function stop( int $pair_id, string $direction, string $package ): bool {
		$all = self::stored();
		if ( ! isset( $all[ $pair_id ][ $direction ][ $package ] ) ) {
			return false;
		}
		unset( $all[ $pair_id ][ $direction ][ $package ] );
		self::save( $all );
		return true;
	}

	/**
	 * Drop every record of a pair that no longer exists.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public static function forget_pair( int $pair_id ): void {
		$all = self::stored();
		if ( isset( $all[ $pair_id ] ) ) {
			unset( $all[ $pair_id ] );
			self::save( $all );
		}
	}

	/**
	 * The record when the package is ignored at exactly these versions. A record for other versions has ended and is dropped.
	 *
	 * @param int    $pair_id     Pair ID.
	 * @param string $direction   pull or push.
	 * @param string $package     Package key.
	 * @param string $source      Version on the source now.
	 * @param string $destination Version on the destination now.
	 * @return array<string, mixed>|null
	 */
	public static function active( int $pair_id, string $direction, string $package, string $source, string $destination ): ?array {
		$record = self::all()[ $pair_id ][ $direction ][ $package ] ?? null;
		if ( null === $record ) {
			return null;
		}
		if ( '' !== $source && (string) ( $record['source_version'] ?? '' ) === $source && (string) ( $record['destination_version'] ?? '' ) === $destination ) {
			return $record;
		}
		try {
			self::stop( $pair_id, $direction, $package );
		} catch ( DatabaseFailure $e ) {
			// It has ended either way. The next check drops it.
			unset( $e );
		}
		return null;
	}

	/**
	 * A short mark of what is ignored for one pair and direction. A check that was planned under another mark no longer shows what a new check would.
	 *
	 * @param int    $pair_id   Pair ID.
	 * @param string $direction pull or push.
	 */
	public static function stamp( int $pair_id, string $direction ): string {
		$records = self::all()[ $pair_id ][ $direction ] ?? array();
		ksort( $records );
		return array() === $records ? '' : substr( hash( 'sha256', (string) wp_json_encode( $records ) ), 0, 16 );
	}
}
