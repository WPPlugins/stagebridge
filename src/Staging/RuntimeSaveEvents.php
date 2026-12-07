<?php
/**
 * Save events fired in the staging site's own WordPress.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\RebuildsOnSave;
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
 */
final class RuntimeSaveEvents implements RebuildsOnSave {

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
			$status = $this->client->last_status();
			// The request started on staging and stopped there: a plugin hook ended it.
			if ( 500 <= $status || 200 === $status || ( 0 === $status && $this->client->last_timed_out() ) ) {
				$failed = array();
				foreach ( $keys as $key ) {
					$failed[ $key ] = 'The staging request stopped while plugins reacted to this save.';
				}
				return $failed;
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
