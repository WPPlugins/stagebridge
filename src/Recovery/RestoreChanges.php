<?php
/**
 * What the site saved while a full restore ran.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Files\WorkBudget;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Recovery\Packed\Catalogue;
use StageBridge\Recovery\Packed\Chunk;
use StageBridge\Recovery\Packed\ReplacedRows;

defined( 'ABSPATH' ) || exit;

/**
 * Compares the safety backup of a full restore with the backup of the tables that restore replaced.
 *
 * Both hold a table in the same order in chunks of rows, and a chunk names its content by its hash. So only chunks
 * that differ are read. A row that one side holds and the other side holds too, in another chunk, is no change.
 * What is left at the end of a table was added, changed or removed between the two backups.
 */
final class RestoreChanges {

	/**
	 * Different rows of one table held at a time. A table with more says "many" instead of a number.
	 */
	private const HELD = 400;

	/**
	 * Changes the result names one by one, and tables it lists.
	 */
	private const NAMED  = 20;
	private const LISTED = 10;

	/**
	 * Seconds after which a look into the replaced tables saves how far it is.
	 */
	private const LOOK_SECONDS = 1.0;

	/**
	 * Letters of a title or a name in the result.
	 */
	private const LETTERS = 60;

	/**
	 * Options WordPress, a plugin or StageBridge writes by itself, and those a restore keeps anyway. True means a name prefix.
	 */
	private const OWN_OPTIONS = array(
		'_transient_'            => true,
		'_site_transient_'       => true,
		'stagebridge_'           => true,
		'action_scheduler_lock_' => true,
		'cron'                   => false,
		'rewrite_rules'          => false,
		'auto_updater.lock'      => false,
		'core_updater.lock'      => false,
	);

	/**
	 * Tables a site writes to by itself all the time: queues, their logs and carts that end by themselves.
	 */
	private const OWN_TABLES = array( 'actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups', 'actionscheduler_logs', 'woocommerce_sessions' );

	/**
	 * Restore points.
	 *
	 * @var RestorePoints
	 */
	private $points;

	/**
	 * Site table prefix.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * User whose account the restore keeps as it is, or 0.
	 *
	 * @var int
	 */
	private $user;

	/**
	 * Options one of the two backups leaves out, in lower case.
	 *
	 * @var array<string, true>
	 */
	private $left_out = array();

	/**
	 * Constructor.
	 *
	 * @param RestorePoints $points Restore points.
	 * @param string        $prefix Table prefix of the site.
	 * @param int           $user   User whose account the restore keeps as it is, or 0.
	 */
	public function __construct( RestorePoints $points, string $prefix, int $user ) {
		$this->points = $points;
		$this->prefix = $prefix;
		$this->user   = $user;
	}

	/**
	 * Compare until the request has no time left, at least one step.
	 *
	 * With $tables the replaced tables themselves are read, and nothing is backed up. That look ends at the first
	 * table that differs, because from there on a backup is needed anyway.
	 *
	 * @param int                  $before Safety backup.
	 * @param array<string, mixed> $state  Where the last request stopped. Its point is the backup of the replaced tables.
	 * @param WorkBudget           $budget Budget of the request.
	 * @param LocalDatabase|null   $tables The replaced tables, to look into them in place of a backup of them.
	 * @param int                  $memory Memory ceiling of the request, for such a look.
	 * @return array<string, mixed> The state, with done and the tables that differ once it is through.
	 * @throws \RuntimeException When one of the backups cannot be read.
	 */
	public function compare( int $before, array $state, WorkBudget $budget, ?LocalDatabase $tables = null, int $memory = 0 ): array {
		$after = null === $tables ? (int) $state['point'] : 0;
		$roots = array( 'a' => $this->points->manifest( $before ) );
		if ( null === $tables ) {
			$roots['b'] = $this->points->manifest( $after );
		}
		$ids = array(
			'a' => $before,
			'b' => $after,
		);
		foreach ( $roots as $root ) {
			$this->left_out += array_fill_keys( array_map( 'strtolower', array_merge( FullRestore::KEPT_OPTIONS, LocalDatabase::option_names( $root['kept_options'] ?? array() ) ) ), true );
		}
		$list  = array( 'a' => $this->points->iterator( $roots['a'], 'catalogue' ) );
		$live  = null;
		$until = $budget->now() + self::LOOK_SECONDS;
		if ( null === $tables ) {
			$list['b'] = $this->points->iterator( $roots['b'], 'catalogue' );
		} else {
			$own = array();
			foreach ( self::OWN_TABLES as $name ) {
				$own[] = $this->prefix . $name;
			}
			$live = new ReplacedRows( $tables, LocalDatabase::option_names( $roots['a']['kept_options'] ?? array() ), $own, $memory );
		}
		$state += array(
			'a'       => array(),
			'b'       => array(),
			'table'   => '',
			'keys'    => array(),
			'pending' => array(),
			'tables'  => array(),
			'names'   => array(),
			'more'    => 0,
		);
		do {
			$next = array();
			$to   = array();
			foreach ( $list as $side => $entries ) {
				$to[ $side ] = $state[ $side ];
				$this->points->packed()->bind_point( $ids[ $side ] );
				$next[ $side ] = $entries->next( $roots[ $side ]['catalogue'], $to[ $side ] );
			}
			if ( null !== $live ) {
				$to['b']   = $state['b'];
				$next['b'] = $live->next( $to['b'] );
			}
			$a    = $next['a'];
			$b    = $next['b'];
			$rest = null !== $a && 'chunk' === $a['type'] && $a['table'] === $state['table'];
			if ( null !== $b && 'chunk' === $b['type'] ) {
				if ( ! $rest ) {
					$this->read( $state, $after, $b, 1 );
				} elseif ( $a['sha256'] !== $b['sha256'] ) {
					$this->read( $state, $before, $a, -1 );
					$this->read( $state, $after, $b, 1 );
				}
				$state['b'] = $to['b'];
				if ( $rest ) {
					$state['a'] = $to['a'];
				}
				$this->limit( $state );
			} elseif ( $rest ) {
				$this->read( $state, $before, $a, -1 );
				$state['a'] = $to['a'];
				$this->limit( $state );
			} elseif ( null !== $a && null !== $b && strcmp( $a['table'], $b['table'] ) < 0 ) {
				// A table this restore did not replace.
				$state['a'] = $to['a'];
			} else {
				$this->settle( $state );
				if ( null === $b ) {
					return self::ended( $state, $after );
				}
				$state['table'] = $b['table'];
				$state['keys']  = self::keys( (string) $b['create'] );
				$state['b']     = $to['b'];
				if ( null !== $a && $a['table'] === $b['table'] ) {
					$state['a'] = $to['a'];
				}
			}
			if ( null !== $live && array() !== $state['tables'] ) {
				return self::ended( $state, $after );
			}
		} while ( ! $budget->exhausted() && ( null === $live || $budget->now() < $until ) );
		return $state;
	}

	/**
	 * State of a comparison that is through.
	 *
	 * @param array<string, mixed> $state State.
	 * @param int                  $after Backup of the replaced tables, or 0.
	 * @return array<string, mixed>
	 */
	private static function ended( array $state, int $after ): array {
		return array(
			'done'   => true,
			'point'  => $after,
			'tables' => $state['tables'],
			'names'  => $state['names'],
			'more'   => $state['more'],
		);
	}

	/**
	 * Count the rows of one chunk for one side. Rows both sides hold cancel each other out.
	 *
	 * @param array<string, mixed> $state State, updated.
	 * @param int                  $point Backup it belongs to.
	 * @param array<string, mixed> $entry Catalogue entry of the chunk.
	 * @param int                  $sign  -1 for the safety backup, 1 for the replaced tables.
	 */
	private function read( array &$state, int $point, array $entry, int $sign ): void {
		$name = substr( $state['table'], strlen( $this->prefix ) );
		if ( ! empty( $state['tables'][ $state['table'] ]['many'] ) || in_array( $name, self::OWN_TABLES, true ) ) {
			return;
		}
		if ( isset( $entry['bytes'] ) ) {
			// Rows of the replaced tables, in the form a backup holds them.
			$rows = (array) ( json_decode( $entry['bytes'], true )['rows'] ?? null );
		} else {
			$this->points->packed()->bind_point( $point );
			$rows = $this->points->database_chunk( $entry, $this->prefix )['rows'];
		}
		foreach ( $rows as $row ) {
			$row = (array) $row;
			if ( $this->is_own( $name, $row ) ) {
				continue;
			}
			foreach ( Chunk::references( $row ) as $column => $reference ) {
				// A big value is a reference to its content. Where that lies is no part of it.
				$row[ $column ] = array( 'l' => (string) ( $reference['sha256'] ?? '' ) );
			}
			$hash  = substr( hash( 'sha256', Catalogue::encode( $row ) ), 0, 32 );
			$count = (int) ( $state['pending'][ $hash ][0] ?? 0 ) + $sign;
			if ( 0 === $count ) {
				unset( $state['pending'][ $hash ] );
				continue;
			}
			$key = '';
			foreach ( $state['keys'] as $column ) {
				$key .= Catalogue::encode( $row[ $column ] ?? null ) . ',';
			}
			$state['pending'][ $hash ] = array( $count, '' === $key ? '' : substr( hash( 'sha256', $key ), 0, 16 ), self::label( $name, $row ) );
		}
	}

	/**
	 * Stop counting a table that differs in more rows than are held.
	 *
	 * @param array<string, mixed> $state State, updated.
	 */
	private function limit( array &$state ): void {
		if ( count( $state['pending'] ) > self::HELD ) {
			$this->name( $state, array_filter( array_column( $state['pending'], 2 ) ) );
			$state['tables'][ $state['table'] ] = array( 'many' => true );
			$state['pending']                   = array();
		}
	}

	/**
	 * Note what is left of a table at its end.
	 *
	 * @param array<string, mixed> $state State, updated.
	 */
	private function settle( array &$state ): void {
		$rows = array();
		foreach ( $state['pending'] as $hash => list( $count, $key, $label ) ) {
			$key = '' === $key ? 'row ' . $hash : $key;
			if ( ! isset( $rows[ $key ] ) ) {
				$rows[ $key ] = array( 0, 0, '' );
			}
			$rows[ $key ][ $count > 0 ? 1 : 0 ] += abs( $count );
			if ( $count > 0 || '' === $rows[ $key ][2] ) {
				$rows[ $key ][2] = $label;
			}
		}
		$state['pending'] = array();
		if ( array() === $rows ) {
			return;
		}
		$found = array(
			'added'   => 0,
			'changed' => 0,
			'removed' => 0,
		);
		foreach ( $rows as list( $gone, $new ) ) {
			$changed           = min( $gone, $new );
			$found['changed'] += $changed;
			$found['added']   += $new - $changed;
			$found['removed'] += $gone - $changed;
		}
		$state['tables'][ $state['table'] ] = $found;
		$this->name( $state, array_filter( array_column( $rows, 2 ) ) );
	}

	/**
	 * Keep the names of changes, up to NAMED.
	 *
	 * @param array<string, mixed> $state  State, updated.
	 * @param string[]             $labels Labels.
	 */
	private function name( array &$state, array $labels ): void {
		$labels         = array_values( $labels );
		$room           = max( 0, self::NAMED - count( $state['names'] ) );
		$state['names'] = array_merge( $state['names'], array_slice( $labels, 0, $room ) );
		$state['more'] += max( 0, count( $labels ) - $room );
	}

	/**
	 * Whether the site wrote a row by itself, or the restore keeps it as it is.
	 *
	 * @param string               $table Table without its prefix.
	 * @param array<string, mixed> $row   Row.
	 */
	private function is_own( string $table, array $row ): bool {
		switch ( $table ) {
			case 'options':
				$name = strtolower( self::text( $row, 'option_name' ) );
				foreach ( self::OWN_OPTIONS as $own => $partial ) {
					if ( $partial ? 0 === strpos( $name, $own ) : $name === $own ) {
						return true;
					}
				}
				return isset( $this->left_out[ $name ] );
			case 'posts':
				return 'auto-draft' === self::text( $row, 'post_status' );
			case 'postmeta':
				return '_edit_lock' === self::text( $row, 'meta_key' );
			case 'users':
				return $this->user > 0 && self::text( $row, 'ID' ) === (string) $this->user;
			case 'usermeta':
				return 'session_tokens' === self::text( $row, 'meta_key' ) || ( $this->user > 0 && self::text( $row, 'user_id' ) === (string) $this->user );
		}
		return false;
	}

	/**
	 * What a person knows a row by, or empty: the title of a post, the author of a comment.
	 *
	 * @param string               $table Table without its prefix.
	 * @param array<string, mixed> $row   Row.
	 */
	private static function label( string $table, array $row ): string {
		if ( 'posts' === $table && 'revision' !== self::text( $row, 'post_type' ) ) {
			$title = self::short( self::text( $row, 'post_title' ) );
			return '' === $title ? '' : '"' . $title . '"';
		}
		if ( 'comments' === $table ) {
			$author = self::short( self::text( $row, 'comment_author' ) );
			/* translators: %s: name of the person who wrote a comment. */
			return '' === $author ? '' : sprintf( __( 'a comment by %s', 'stagebridge' ), $author );
		}
		return '';
	}

	/**
	 * Plain text, cut to a length that fits a sentence.
	 *
	 * @param string $text Text.
	 */
	private static function short( string $text ): string {
		$text = trim( wp_strip_all_tags( $text ) );
		return mb_strlen( $text ) > self::LETTERS ? mb_substr( $text, 0, self::LETTERS ) . '…' : $text;
	}

	/**
	 * A stored value that is text, or empty.
	 *
	 * @param array<string, mixed> $row    Row.
	 * @param string               $column Column.
	 */
	private static function text( array $row, string $column ): string {
		return is_string( $row[ $column ] ?? null ) ? $row[ $column ] : '';
	}

	/**
	 * Columns of the primary key in a CREATE TABLE statement.
	 *
	 * @param string $create Statement.
	 * @return list<string>
	 */
	private static function keys( string $create ): array {
		if ( 1 !== preg_match( '/^\s*PRIMARY KEY \((.+?)\)(?:,| USING|$| [A-Z])/m', $create, $match ) ) {
			return array();
		}
		preg_match_all( '/`((?:[^`]|``)+)`/', $match[1], $columns );
		return array_map(
			static function ( string $column ): string {
				return str_replace( '``', '`', $column );
			},
			$columns[1]
		);
	}

	/**
	 * Tell the person what was saved meanwhile and which full backup holds it.
	 *
	 * @param Job                  $job    Full restore job with its report.
	 * @param array<string, mixed> $state  Finished state of compare(), or of a restore that could not look.
	 * @param RestorePoints        $points Restore points.
	 */
	public static function report( Job $job, array $state, RestorePoints $points ): void {
		if ( ! empty( $state['failed'] ) ) {
			$job->metrics['warnings'][]   = __( 'StageBridge could not check whether something was saved on this site while the restore ran. An order, a comment or a post from that time may be missing. Please check.', 'stagebridge' );
			$job->metrics['detail_admin'] = (string) ( $state['detail'] ?? '' );
			return;
		}
		$tables = (array) ( $state['tables'] ?? array() );
		if ( array() === $tables ) {
			return;
		}
		$point                             = (int) ( $state['point'] ?? 0 );
		$job->metrics['report']['changes'] = array(
			'restore_point' => $point,
			'tables'        => $tables,
			'names'         => (array) ( $state['names'] ?? array() ),
		);

		$said = array_map( 'strval', (array) ( $state['names'] ?? array() ) );
		if ( ! empty( $state['more'] ) ) {
			/* translators: %d: number of further pages, posts or comments. */
			$said[] = sprintf( _n( '%d more', '%d more', (int) $state['more'], 'stagebridge' ), (int) $state['more'] );
		}
		$listed = array();
		foreach ( $tables as $table => $found ) {
			if ( ! empty( $found['many'] ) ) {
				/* translators: %s: table name. */
				$listed[] = sprintf( __( 'many rows in %s', 'stagebridge' ), $table );
				continue;
			}
			$rows = array_sum( $found );
			/* translators: 1: number of rows, 2: table name. */
			$listed[] = sprintf( _n( '%1$d row in %2$s', '%1$d rows in %2$s', $rows, 'stagebridge' ), $rows, $table );
		}
		if ( count( $listed ) > self::LISTED ) {
			$rest   = count( $listed ) - self::LISTED;
			$listed = array_slice( $listed, 0, self::LISTED );
			/* translators: %d: number of further tables. */
			$listed[] = sprintf( _n( 'and %d more table', 'and %d more tables', $rest, 'stagebridge' ), $rest );
		}
		$row = $points->get( $point );
		/* translators: 1: names of pages, posts and comments and numbers of table rows, 2: name of a full backup. */
		$job->metrics['warnings'][] = sprintf( __( 'While the restore ran, this was saved, changed or deleted on this site: %1$s. The restored site does not have these changes. They are in the full backup "%2$s", which holds the database as it was right before it was replaced. It stays for at least 7 days.', 'stagebridge' ), implode( ', ', array_merge( $said, $listed ) ), SafetyName::display( (string) ( $row['summary']['label'] ?? '' ) ) );
	}
}
