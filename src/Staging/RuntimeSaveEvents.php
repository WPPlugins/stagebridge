<?php
/**
 * Save events fired in the staging site's own WordPress.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\RebuildsInGroups;
use StageBridge\Kernel\RebuildUnavailable;
use StageBridge\WordPress\AdapterRuntimeClient;
use StageBridge\WordPress\AdapterRuntimeController;
use StageBridge\WordPress\SaveEvents;

defined( 'ABSPATH' ) || exit;

/**
 * Hands staging's save events to staging's own WordPress through the
 * adapter runtime, the way plugin writes to staging run: there staging's
 * own plugins react, with its staging safety profile loaded (mail held,
 * outgoing requests blocked), never live's plugins inside the staging scope.
 *
 * A staging request that dies while plugins react (exit, wp_die, a fatal
 * error or a timeout) fails only the posts it named. A staging site that
 * refuses or cannot be reached makes the rest of the job's events skip with
 * one note: they never run in live's request instead.
 *
 * A group of posts shares one staging request. SaveEventsRun, a row in
 * staging's database, says how far it came when the request or live's own
 * stops halfway, and makes a staging request that still runs start no more.
 */
final class RuntimeSaveEvents implements RebuildsInGroups {

	/**
	 * Diagnostic of a post whose request stopped.
	 */
	private const STOPPED = 'The staging request stopped while plugins reacted to this save.';

	/**
	 * Runtime client for posts on staging.
	 *
	 * @var AdapterRuntimeClient
	 */
	private $client;

	/**
	 * Notes.
	 *
	 * @var SaveEvents
	 */
	private $events;

	/**
	 * Constructor.
	 *
	 * @param AdapterRuntimeClient $client Runtime client of staging.
	 */
	public function __construct( AdapterRuntimeClient $client ) {
		$this->client = $client;
		$this->events = new SaveEvents();
	}

	/**
	 * Resource types.
	 *
	 * @return list<string>
	 */
	public function types(): array {
		return $this->events->types();
	}

	/**
	 * Fire the events on staging.
	 *
	 * @param string[]   $keys  Post IDs on staging.
	 * @param float|null $until microtime(true) at which the call stops waiting, at least MIN_WAIT seconds from now.
	 * @return array<string, string>
	 * @throws RebuildUnavailable When staging refuses or cannot be reached.
	 */
	public function rebuild( array $keys, ?float $until = null ): array {
		$keys = array_slice( array_values( array_map( 'strval', $keys ) ), 0, AdapterRuntimeController::SAVE_EVENTS_MAX );
		$wait = null === $until ? null : max( AdapterRuntimeClient::MIN_TIMEOUT, $until - microtime( true ) );
		try {
			$result = $this->client->call( AdapterRuntimeController::SAVE_EVENTS, array( 'keys' => $keys ), $wait );
		} catch ( \Exception $e ) {
			// The request started on staging and stopped there: a plugin hook ended it.
			if ( $this->stopped_there() ) {
				return array_fill_keys( $keys, self::STOPPED );
			}
			throw new RebuildUnavailable( 'The staging site did not run the save events.', 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$failed = array();
		foreach ( is_array( $result ) ? $result : array() as $key => $message ) {
			$failed[ (string) $key ] = is_string( $message ) ? $message : '';
		}
		return $failed;
	}

	/**
	 * Whether the last call that gave no result reached staging and stopped there.
	 */
	private function stopped_there(): bool {
		$status = $this->client->last_status();
		return 500 <= $status || 200 === $status || ( 0 === $status && $this->client->last_timed_out() );
	}

	/**
	 * Fire the events of a group on staging with one request.
	 *
	 * @param string     $run   ID of the group.
	 * @param string[]   $keys  Post IDs on staging.
	 * @param float|null $until microtime(true) at which the call stops waiting, at least MIN_WAIT seconds from now.
	 * @return array{ended: int, failed: array<string, string>, groups: bool}
	 * @throws RebuildUnavailable When staging refuses or cannot be reached.
	 */
	public function rebuild_group( string $run, array $keys, ?float $until = null ): array {
		$keys   = array_values( array_map( 'strval', $keys ) );
		$record = $this->client->save_events_run( $run );
		if ( ! $record->create() ) {
			throw new RebuildUnavailable( 'The staging site could not take note of the save events.' );
		}
		$wait = null === $until ? AdapterRuntimeClient::TIMEOUT : min( AdapterRuntimeClient::TIMEOUT, max( AdapterRuntimeClient::MIN_TIMEOUT, $until - microtime( true ) ) );
		try {
			$result = $this->client->call(
				AdapterRuntimeController::SAVE_EVENTS,
				array(
					'keys'  => $keys,
					'run'   => $run,
					'until' => microtime( true ) + $wait,
				),
				$wait
			);
		} catch ( \Exception $e ) {
			$stopped = $this->stopped_there();
			$taken   = $record->take();
			if ( ! $stopped && ( null === $taken || 0 === $taken['started'] ) ) {
				$record->forget();
				throw new RebuildUnavailable( 'The staging site did not run the save events.', 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
			return self::ended( $keys, $taken );
		}
		$result = is_array( $result ) ? $result : array();
		if ( ! isset( $result['ended'] ) ) {
			// Staging's StageBridge is older and knows no groups: it ran every post named and lists the failed ones.
			return array(
				'ended'  => count( $keys ),
				'failed' => self::failed_of( $keys, $result ),
				'groups' => false,
			);
		}
		$answer = self::ended(
			$keys,
			array(
				'started' => (int) $result['ended'],
				'over'    => true,
				'failed'  => is_array( $result['failed'] ?? null ) ? $result['failed'] : array(),
			)
		);

		$answer['groups'] = true;
		return $answer;
	}

	/**
	 * How far a group came that nobody waited for to the end.
	 *
	 * @param string   $run  ID of the group.
	 * @param string[] $keys Post IDs it was sent with.
	 * @return array{ended: int, failed: array<string, string>, groups: bool}
	 * @throws \StageBridge\Kernel\RebuildUnanswered When staging's database does not say how far the group came.
	 */
	public function settle_group( string $run, array $keys ): array {
		$keys  = array_values( array_map( 'strval', $keys ) );
		$taken = $this->client->save_events_run( $run )->take();
		// One post alone may have been sent to an older StageBridge, which keeps no record of what it ran.
		if ( null === $taken || ( 0 === $taken['started'] && count( $keys ) > 1 ) ) {
			return array(
				'ended'  => 0,
				'failed' => array(),
				'groups' => count( $keys ) > 1,
			);
		}
		return self::ended( $keys, $taken );
	}

	/**
	 * Forget the record of a group.
	 *
	 * @param string $run ID of the group.
	 */
	public function forget_group( string $run ): void {
		$this->client->save_events_run( $run )->forget();
	}

	/**
	 * What a group's record says about its posts.
	 *
	 * The post that was running when the group stopped failed. A group that never began counts its first post
	 * as failed, so a staging site that stops before any post cannot hold the job at the same place. Without a
	 * record nothing is known, so every post counts as failed: none is called rebuilt without knowing it, and
	 * none is announced twice.
	 *
	 * @param string[]                                                   $keys  Post IDs of the group.
	 * @param array{started: int, over: bool, failed: array<mixed>}|null $taken What the record held.
	 * @return array{ended: int, failed: array<string, string>, groups: bool}
	 */
	private static function ended( array $keys, ?array $taken ): array {
		if ( null === $taken ) {
			return array(
				'ended'  => count( $keys ),
				'failed' => array_fill_keys( $keys, self::STOPPED ),
				'groups' => false,
			);
		}
		$ended  = min( count( $keys ), max( 1, $taken['started'] ) );
		$failed = self::failed_of( array_slice( $keys, 0, $ended ), $taken['failed'] );
		if ( ! $taken['over'] || $taken['started'] < 1 ) {
			$failed[ $keys[ $ended - 1 ] ] = self::STOPPED;
		}
		return array(
			'ended'  => $ended,
			'failed' => $failed,
			'groups' => $taken['started'] > 0,
		);
	}

	/**
	 * Failure messages of posts of a group, others left out.
	 *
	 * @param string[]     $keys     Post IDs.
	 * @param array<mixed> $messages Messages by post ID.
	 * @return array<string, string>
	 */
	private static function failed_of( array $keys, array $messages ): array {
		$failed = array();
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $messages ) ) {
				$failed[ $key ] = is_string( $messages[ $key ] ) ? $messages[ $key ] : '';
			}
		}
		return $failed;
	}

	/**
	 * Translated note.
	 *
	 * @param int $failed Failed posts.
	 */
	public function note( int $failed ): string {
		return $this->events->note( $failed );
	}

	/** Translated note for a staging site that did not run the events. */
	public function unavailable_note(): string {
		return __( "Plugins on staging could not rebuild their generated files for the changed pages, because staging did not answer StageBridge's request. Open the pages on staging and click Update to rebuild them.", 'stagebridge' );
	}

	/**
	 * Translated note naming a post a plugin changed in reaction.
	 *
	 * @param string $label Post title.
	 */
	public function drift_note( string $label ): string {
		return $this->events->drift_note( $label );
	}
}
