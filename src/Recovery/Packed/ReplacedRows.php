<?php
/**
 * Tables cut into the chunks a full backup would cut them into, without a backup.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Recovery\LocalDatabase;
use StageBridge\Storage\Packs\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the tables a full restore replaced in the order and the portions of Builder, and stores nothing.
 *
 * A portion with the same rows as a chunk of the safety backup has the same checksum, so RestoreChanges can compare
 * both without a second backup. Where the portions are cut only decides how much has to be read again: rows are
 * compared one by one as soon as a checksum differs.
 *
 * Every question the server does not answer, and every value it gives no checksum for, throws. The caller then takes
 * the tables as changed. Nothing here ever says "the same" because it could not look.
 */
final class ReplacedRows {

	/**
	 * The replaced tables under the names they had.
	 *
	 * @var LocalDatabase
	 */
	private $tables;

	/**
	 * Tables whose rows are not read.
	 *
	 * @var string[]
	 */
	private $passed;

	/**
	 * Memory ceiling of the request, or 0.
	 *
	 * @var int
	 */
	private $memory;

	/**
	 * Definition of the current table, by its name.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $definitions = array();

	/**
	 * The last rows read, by where they were read.
	 *
	 * @var array{0: string, 1: array{rows: list<array<string, mixed>>, last: bool, next: array<string, mixed>, guard: int}}|null
	 */
	private $batch = null;

	/**
	 * The last entry given, by the place asked for: the caller asks for it again until it has dealt with it.
	 *
	 * @var array{0: string, 1: array<string, mixed>|null, 2: array<string, mixed>}|null
	 */
	private $given = null;

	/**
	 * Constructor.
	 *
	 * @param LocalDatabase $tables   The replaced tables (LocalDatabase::replaced()).
	 * @param string[]      $left_out Options the safety backup left out.
	 * @param string[]      $passed   Tables whose rows are no change, so that nobody reads them.
	 * @param int           $memory   Memory ceiling of the request, or 0.
	 */
	public function __construct( LocalDatabase $tables, array $left_out, array $passed, int $memory = 0 ) {
		$this->passed = $passed;
		// A view of its own: what this look leaves out is not what a backup of the same tables leaves out.
		$this->tables = clone $tables;
		$this->tables->leave_out( $left_out );
		$this->memory = $memory;
	}

	/**
	 * The next table or chunk, in the order of a backup's catalogue.
	 *
	 * @param array<string, mixed> $at Where to go on, empty at the start. Moved behind the entry.
	 * @return array<string, mixed>|null A table with "create", a chunk with "sha256" and its "bytes", or null at the end.
	 * @throws \RuntimeException When something could not be read.
	 */
	public function next( array &$at ): ?array {
		$place = Catalogue::encode( $at );
		if ( null === $this->given || $this->given[0] !== $place ) {
			$entry       = $this->step( $at );
			$this->given = array( $place, $entry, $at );
		}
		$at = $this->given[2];
		return $this->given[1];
	}

	/**
	 * Read the next table or chunk.
	 *
	 * @param array<string, mixed> $at Place, moved on.
	 * @return array<string, mixed>|null
	 */
	private function step( array &$at ): ?array {
		if ( isset( $at['table'] ) && empty( $at['ended'] ) ) {
			$chunk = $this->chunk( $at );
			if ( null !== $chunk ) {
				return $chunk;
			}
		}
		$table = (string) ( $at['table'] ?? '' );
		do {
			$table = $this->tables->next_table( $table );
			if ( null === $table ) {
				return null;
			}
		} while ( ! $this->tables->owns( $table ) );
		$at = array(
			'table' => $table,
			'place' => $this->start( $table ),
			'skip'  => 0,
			'guard' => 0,
		) + ( in_array( $table, $this->passed, true ) ? array( 'ended' => true ) : array() );
		return array(
			'type'   => 'table',
			'table'  => $table,
			'create' => $this->tables->create_statement( $table ),
		);
	}

	/**
	 * The next chunk of the current table, cut where Builder cuts it, or null at the end of the table.
	 *
	 * @param array<string, mixed> $at Place, moved on.
	 * @return array<string, mixed>|null
	 */
	private function chunk( array &$at ): ?array {
		$table = $at['table'];
		$key   = $this->definition( $table )['integer_key'];
		$chunk = new Chunk( $table );
		$of    = 0;
		while ( true ) {
			if ( '' !== $key && ! isset( $at['range'] ) ) {
				$range = $this->tables->next_range( $table, $key, $at['range_end'] ?? null );
				if ( null === $range ) {
					$at['ended'] = true;
					break;
				}
				$at['range'] = $range;
				// Read on after the last range, also after one that an older version read in smaller ranges.
				$at['place'] = isset( $at['range_end'] ) ? array( 'after' => array( (string) $at['range_end'] ) ) : $this->start( $table );
				$at['skip']  = 0;
			}
			$batch = $this->batch( $at );
			$count = count( $batch['rows'] );
			// These tables do not change any more. Fewer rows than were read here before would mean that they did.
			Format::check( $at['skip'] <= $count );
			while ( $at['skip'] < $count ) {
				$stretch = isset( $at['range'] ) ? Builder::stretch( (string) $batch['rows'][ $at['skip'] ][ $key ] ) : 0;
				$of      = 0 === $chunk->count() ? $stretch : $of;
				if ( $chunk->count() >= Builder::CHUNK_ROWS || $of !== $stretch || ! $chunk->admit( $batch['rows'][ $at['skip'] ] ) ) {
					return self::entry( $table, $chunk );
				}
				++$at['skip'];
			}
			$at['place'] = $batch['next'];
			$at['skip']  = 0;
			$at['guard'] = $batch['guard'];
			if ( ! $batch['last'] ) {
				continue;
			}
			if ( ! isset( $at['range'] ) ) {
				$at['ended'] = true;
				break;
			}
			$at['range_end'] = $at['range']['end'];
			unset( $at['range'] );
			if ( $chunk->count() > 0 ) {
				break;
			}
		}
		return $chunk->count() > 0 ? self::entry( $table, $chunk ) : null;
	}

	/**
	 * Entry of a chunk.
	 *
	 * @param string $table Table.
	 * @param Chunk  $chunk Chunk.
	 * @return array<string, mixed>
	 */
	private static function entry( string $table, Chunk $chunk ): array {
		$bytes = $chunk->bytes();
		return array(
			'type'   => 'chunk',
			'table'  => $table,
			'sha256' => hash( 'sha256', $bytes ),
			'bytes'  => $bytes,
		);
	}

	/**
	 * The rows at a place.
	 *
	 * @param array<string, mixed> $at Place.
	 * @return array{rows: list<array<string, mixed>>, last: bool, next: array<string, mixed>, guard: int}
	 */
	private function batch( array $at ): array {
		$place = Catalogue::encode( array( $at['table'], $at['range'] ?? null, $at['place'], $at['guard'] ) );
		if ( null === $this->batch || $this->batch[0] !== $place ) {
			$this->batch = null;
			$this->batch = array( $place, $this->read( $at ) );
		}
		return $this->batch[1];
	}

	/**
	 * Read the rows at a place, as Builder reads them.
	 *
	 * @param array<string, mixed> $at Place.
	 * @return array{rows: list<array<string, mixed>>, last: bool, next: array<string, mixed>, guard: int}
	 */
	private function read( array $at ): array {
		$table      = $at['table'];
		$definition = $this->definition( $table );
		$place      = $at['place'];
		$guard      = (int) $at['guard'];
		do {
			list( $guard, $limit ) = Builder::batch_size( $definition, $guard );
			Builder::admit_memory( $limit * $guard, $this->memory );
			$found = $this->tables->admitted_batch( $table, $definition, $place, $limit, $guard, Format::PACK_DATABASE_CHUNK_BYTES, $at['range'] ?? null );
			if ( null !== $found['large'] ) {
				return array(
					'rows'  => array( $this->large( $table, $definition, $found['large'] ) ),
					'last'  => false,
					'next'  => array( 'after' => $found['large'] ),
					'guard' => $guard,
				);
			}
			// The first row needs a larger guard: again with fewer rows.
			$again = array() === $found['rows'] && $found['over'] > 0;
			if ( $again ) {
				$larger = Builder::power( $found['over'] );
				Format::check( $larger > $guard );
				$guard = $larger;
			}
		} while ( $again );
		$count = count( $found['rows'] );
		if ( ! array_key_exists( 'after', $place ) ) {
			$next = array( 'offset' => (int) $place['offset'] + $count );
		} else {
			$next = 0 === $count ? $place : array( 'after' => $found['after'] );
		}
		// A place that does not move on would be read for ever.
		Format::check( $count > 0 || $found['last'] );
		return array(
			'rows'  => $found['rows'],
			'last'  => $found['last'],
			'next'  => $next,
			'guard' => array() === $definition['keys'] ? $guard : Builder::power( $found['max'] ),
		);
	}

	/**
	 * A row with values too big to read, each named by the checksum the server works out.
	 *
	 * @param string               $table      Table.
	 * @param array<string, mixed> $definition Definition.
	 * @param array<int, mixed>    $key        Key of the row.
	 * @return array<string, mixed>
	 */
	private function large( string $table, array $definition, array $key ): array {
		$plan = $this->tables->large_plan( $table, $definition, $key );
		Format::check( null !== $plan );
		$lengths = array_column( $plan, 'length', 'column' );
		$sealed  = $this->tables->large_seal( $table, $definition, $key, $lengths );
		$hashes  = $this->tables->large_hashes( $table, $definition, $key, $lengths );
		Format::check( null !== $sealed && null !== $sealed['row'] );
		$row = array();
		foreach ( $definition['columns'] as $column ) {
			if ( isset( $lengths[ $column ] ) ) {
				$row[ $column ] = array( 'l' => array( 'sha256' => $hashes[ $column ] ) );
				continue;
			}
			Format::check( array_key_exists( $column, $sealed['row'] ) );
			$row[ $column ] = $sealed['row'][ $column ];
		}
		return $row;
	}

	/**
	 * Start of a table or of a range of it.
	 *
	 * @param string $table Table.
	 * @return array<string, mixed>
	 */
	private function start( string $table ): array {
		return Builder::start( $this->definition( $table ) );
	}

	/**
	 * Definition of a table, read once a request.
	 *
	 * @param string $table Table.
	 * @return array<string, mixed>
	 */
	private function definition( string $table ): array {
		if ( ! isset( $this->definitions[ $table ] ) ) {
			$this->definitions = array( $table => $this->tables->definition( $table ) );
		}
		return $this->definitions[ $table ];
	}
}
