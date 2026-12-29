<?php
/**
 * How far a group of save events came.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Kernel\RebuildUnanswered;

defined( 'ABSPATH' ) || exit;

/**
 * One option row on staging that both sides of a group of save events use.
 *
 * Live writes it before it sends the group. Staging moves it on before each
 * post it starts, and stops when it cannot. Live marks it as taken when it
 * got no answer: from then on staging starts nothing more, and the row says
 * which posts had ended. Both sides change the row only while it still
 * holds what they read, so no post is ever started after live took the row.
 *
 * Live removes the row only once its job is saved past the group. So a
 * missing row always means that the group never began.
 *
 * The row is named and swept like a ticket of AdapterRuntimeController, so
 * backups and Remove staging treat it the same way. It is no ticket: no
 * nonce names it, and it holds only positions and failure messages.
 */
final class SaveEventsRun {

	/** Seconds a row may stay when nobody comes back for it. */
	public const TTL = 604800;

	/** Times live reads the row again when staging changed it in between. */
	private const TRIES = 5;

	/**
	 * Staging's database.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Staging's options table, kept because a plugin may change the prefix while it runs.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Option name.
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Value the row held when this side last read or wrote it, null before that.
	 *
	 * @var string|null
	 */
	private $value;

	/**
	 * Constructor.
	 *
	 * @param \wpdb  $db    Staging's database.
	 * @param string $table Staging's options table.
	 * @param string $run   ID of the group.
	 */
	public function __construct( \wpdb $db, string $table, string $run ) {
		$this->db    = $db;
		$this->table = $table;
		// Longer than any nonce, so no request can name this row as its ticket.
		$this->name = AdapterRuntimeController::ticket_name( 'save_events_run:' . $run );
	}

	/**
	 * Write the row, before the group is sent.
	 *
	 * @return bool False when the database did not write it.
	 * @throws RebuildUnanswered When another request already took this group.
	 */
	public function create(): bool {
		$value   = self::value( 0, false, array() );
		$written = $this->insert( $value );
		if ( 0 === $written ) {
			throw new RebuildUnanswered( 'Another request already took this group of save events.' );
		}
		return 1 === $written;
	}

	/**
	 * Staging: move the row on, before a post starts or after the last one.
	 *
	 * @param int                   $started How many posts were started, the next one included.
	 * @param bool                  $over    Whether all of these ended.
	 * @param array<string, string> $failed  Messages of the posts that failed so far, by key.
	 * @return bool False when live took the row, or the database did not answer: start nothing more.
	 */
	public function move( int $started, bool $over, array $failed ): bool {
		if ( null === $this->value ) {
			$value = $this->read();
			if ( ! is_string( $value ) || 0 !== self::parse( $value )['started'] || self::is_taken( $value ) ) {
				return false;
			}
			$this->value = $value;
		}
		$value = self::value( $started, $over, $failed );
		if ( 1 !== $this->db->query( $this->db->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $this->table, $value, $this->name, $this->value ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic: only while live did not take the row.
			return false;
		}
		$this->value = $value;
		return true;
	}

	/**
	 * Live: stop staging from starting more posts, and say how far it came. May be asked again.
	 *
	 * @return array{started: int, over: bool, failed: array<string, string>}|null Null when there was no row, so the group never began. It never will: a row marked as taken stands there now.
	 * @throws RebuildUnanswered When the database did not answer.
	 */
	public function take(): ?array {
		for ( $i = 0; $i < self::TRIES; $i++ ) {
			$value = $this->read();
			if ( false === $value ) {
				break;
			}
			if ( null === $value ) {
				$taken = $this->insert( self::value( 0, false, array(), true ) );
			} elseif ( self::is_taken( $value ) ) {
				return self::parse( $value );
			} else {
				$held  = self::parse( $value );
				$taken = $this->db->query( $this->db->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $this->table, self::value( $held['started'], $held['over'], $held['failed'], true ), $this->name, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic: staging starts nothing more once the row is taken.
			}
			if ( 1 === $taken ) {
				return null === $value ? null : self::parse( $value );
			}
			if ( false === $taken ) {
				break;
			}
		}
		throw new RebuildUnanswered( 'The record of the save events could not be read.' );
	}

	/**
	 * Remove the row, once the job is saved past the group. A row that stays is swept later.
	 */
	public function forget(): void {
		$this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE option_name = %s', $this->table, $this->name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only this group's row.
	}

	/**
	 * Write the row unless it is there.
	 *
	 * @param string $value Value.
	 * @return int|bool 1 when written, 0 when there was one, false when the database did not answer.
	 */
	private function insert( string $value ) {
		return $this->db->query( $this->db->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $this->table, $this->name, $value, 'no' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Both sites read and change this row, so it never goes through a cache.
	}

	/**
	 * The row's value now.
	 *
	 * @return string|false|null Null when there is no row, false when the database did not answer.
	 */
	private function read() {
		$rows = $this->db->get_col( $this->db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->table, $this->name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Never a cached value.
		if ( '' !== $this->db->last_error ) {
			return false;
		}
		return isset( $rows[0] ) ? (string) $rows[0] : null;
	}

	/**
	 * Value of the row: the expiry the cleanup of tickets reads, then the position.
	 *
	 * @param int                   $started Posts started.
	 * @param bool                  $over    Whether all of these ended.
	 * @param array<string, string> $failed  Messages by key.
	 * @param bool                  $taken   Whether live took the row.
	 */
	private static function value( int $started, bool $over, array $failed, bool $taken = false ): string {
		return sprintf( '%010d:', time() + self::TTL ) . (string) wp_json_encode(
			array(
				'started' => $started,
				'over'    => $over,
				'failed'  => $failed,
				'taken'   => $taken,
			),
			JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
		);
	}

	/**
	 * Whether live took the row.
	 *
	 * @param string $value Value.
	 */
	private static function is_taken( string $value ): bool {
		return ! empty( ( (array) json_decode( substr( $value, 11 ), true ) )['taken'] );
	}

	/**
	 * Read a value of the row.
	 *
	 * @param string $value Value.
	 * @return array{started: int, over: bool, failed: array<string, string>}
	 */
	private static function parse( string $value ): array {
		$data   = (array) json_decode( substr( $value, 11 ), true );
		$failed = array();
		foreach ( (array) ( $data['failed'] ?? array() ) as $key => $message ) {
			$failed[ (string) $key ] = is_string( $message ) ? $message : '';
		}
		return array(
			'started' => (int) ( $data['started'] ?? 0 ),
			'over'    => ! empty( $data['over'] ),
			'failed'  => $failed,
		);
	}
}
