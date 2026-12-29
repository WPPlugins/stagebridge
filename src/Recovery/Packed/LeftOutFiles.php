<?php
/** The files and folders a backup does not hold, and why.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

defined( 'ABSPATH' ) || exit;

/**
 * What the walk of a backup met and could not take. What Exclusions leaves
 * out by design is not listed here.
 *
 * Each one is a work row, stored before the row that skips it, so a request
 * that dies never loses one. The manifest keeps a bounded list (record()):
 * a path is proven absent from the site only when the list is complete and
 * holds neither the path nor a folder above it.
 */
final class LeftOutFiles {

	/** A link: StageBridge never follows it. */
	public const LINK = 'link';

	/** A folder whose names can be listed and whose contents cannot be opened. */
	public const UNREADABLE = 'unreadable';

	/** Gone, or replaced by something else, after its folder was listed. */
	public const GONE = 'gone';

	/** A name PathGuard refuses. */
	public const NAME = 'name';

	/** Neither a file nor a folder, such as a socket. */
	public const SPECIAL = 'special';

	private const REASONS = array( self::LINK, self::UNREADABLE, self::GONE, self::NAME, self::SPECIAL );

	/** Work domain. */
	private const KIND = 'left_out';

	/** Most entries, and most bytes of them, one manifest lists. */
	public const KEPT       = 500;
	public const KEPT_BYTES = 65536;

	/** Paths one sentence names. */
	public const NAMED = 10;

	/** Rows.
	 *
	 * @var WorkRows
	 */
	private $rows;

	/**
	 * Constructor.
	 *
	 * @param WorkRows $rows Owning job's work rows.
	 */
	public function __construct( WorkRows $rows ) {
		$this->rows = $rows;
	}

	/**
	 * Store what was left out. A path already stored keeps its first reason.
	 *
	 * @param array<string,array{0:string,1:string}> $entries Kind (file, dir, link or unknown) and reason by portable path.
	 */
	public function add( array $entries ): void {
		$rows = array();
		foreach ( $entries as $path => $entry ) {
			$rows[ (string) $path ] = array(
				'path' => (string) $path,
				'kind' => $entry[0],
				'why'  => $entry[1],
			);
		}
		if ( array() !== $rows ) {
			$this->rows->put_many( self::KIND, 0, $rows, array(), true );
		}
	}

	/** An empty record, as the manifest stores it.
	 *
	 * @return array{list:list<array{path:string,kind:string,why:string}>,counts:array<string,int>,count:int,complete:bool}
	 */
	public static function none(): array {
		return array(
			'list'     => array(),
			'counts'   => array(),
			'count'    => 0,
			'complete' => true,
		);
	}

	/**
	 * Add one batch of stored rows to the record.
	 *
	 * @param array<string,mixed> $record Record so far, as none() starts it.
	 * @param int                 $after  Last row taken, 0 at the start.
	 * @return bool Whether every row is in the record.
	 */
	public function collect( array &$record, int &$after ): bool {
		$rows = $this->rows->batch( self::KIND, $after );
		if ( array() === $rows ) {
			return true;
		}
		$bytes = strlen( Catalogue::encode( $record['list'] ) );
		foreach ( $rows as $row ) {
			$after                    = $row['id'];
			$why                      = (string) $row['data']['why'];
			$record['counts'][ $why ] = (int) ( $record['counts'][ $why ] ?? 0 ) + 1;
			++$record['count'];
			$bytes += strlen( Catalogue::encode( $row['data'] ) ) + 1;
			if ( ! $record['complete'] || count( $record['list'] ) >= self::KEPT || $bytes > self::KEPT_BYTES ) {
				$record['complete'] = false;
				continue;
			}
			$record['list'][] = $row['data'];
		}
		return false;
	}

	/**
	 * Whether a record names a path, or a folder above it, as there and not in the backup.
	 *
	 * @param array<string,mixed> $record Record, empty for a backup made before there was one.
	 * @param string              $path   Portable path.
	 */
	public static function names( array $record, string $path ): bool {
		foreach ( (array) ( $record['list'] ?? array() ) as $entry ) {
			$left = (string) ( $entry['path'] ?? '' );
			if ( '' !== $left && ( $path === $left || 0 === strpos( $path, $left . '/' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What the list of backups needs of a record: the counts and the first paths of each reason.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return array<string,array{count:int,paths:list<string>}>
	 */
	public static function summary( array $record ): array {
		$summary = array();
		foreach ( (array) ( $record['counts'] ?? array() ) as $why => $count ) {
			$summary[ (string) $why ] = array(
				'count' => (int) $count,
				'paths' => array(),
			);
		}
		foreach ( (array) ( $record['list'] ?? array() ) as $entry ) {
			$why = (string) ( $entry['why'] ?? '' );
			if ( isset( $summary[ $why ] ) && count( $summary[ $why ]['paths'] ) < self::NAMED ) {
				$summary[ $why ]['paths'][] = (string) preg_replace( '/\p{C}/u', '?', \StageBridge\Files\PortableName::shown( (string) $entry['path'] ) );
			}
		}
		return $summary;
	}

	/**
	 * Sentences for the result of a backup and the list of backups.
	 *
	 * @param array<mixed> $summary What summary() returned, also of an uploaded or older backup.
	 * @return list<string>
	 */
	public static function notes( array $summary ): array {
		$notes = array();
		foreach ( self::REASONS as $why ) {
			$count = (int) ( $summary[ $why ]['count'] ?? 0 );
			if ( $count <= 0 ) {
				continue;
			}
			$text    = self::listed( (array) ( $summary[ $why ]['paths'] ?? array() ), $count );
			$notes[] = sprintf( self::sentence( $why, $count ), $text );
		}
		return $notes;
	}

	/**
	 * Sentence for files a restore did not put back, because a rule of this site covers them now.
	 *
	 * @param array<mixed> $paths First paths.
	 * @param int          $count How many there are.
	 */
	public static function ruled_out_note( array $paths, int $count ): string {
		/* translators: %s: one or more file paths. */
		return sprintf( _n( 'This file is in the backup and was not put back, because a rule on this site now tells StageBridge to leave it alone: %s. It stays as it was before the restore.', 'These files are in the backup and were not put back, because a rule on this site now tells StageBridge to leave them alone: %s. They stay as they were before the restore.', $count, 'stagebridge' ), self::listed( $paths, $count ) );
	}

	/**
	 * Paths in one line, the first ones when there are many.
	 *
	 * @param array<mixed> $paths Paths.
	 * @param int          $count How many there are.
	 */
	private static function listed( array $paths, int $count ): string {
		$paths = array_slice( array_map( 'strval', $paths ), 0, self::NAMED );
		if ( array() === $paths ) {
			return number_format_i18n( $count );
		}
		$text = implode( ', ', $paths );
		$more = $count - count( $paths );
		if ( $more <= 0 ) {
			return $text;
		}
		/* translators: 1: comma separated names, 2: how many more there are. */
		return sprintf( _n( '%1$s and %2$s more', '%1$s and %2$s more', $more, 'stagebridge' ), $text, number_format_i18n( $more ) );
	}

	/**
	 * The sentence of one reason, with a place for the paths.
	 *
	 * @param string $why   Reason.
	 * @param int    $count How many paths.
	 */
	private static function sentence( string $why, int $count ): string {
		switch ( $why ) {
			case self::LINK:
				/* translators: %s: one or more file or folder paths. */
				return _n( 'This link is not in the backup, because it leads to a file or folder that is kept somewhere else: %s. Back up the place it leads to separately.', 'These links are not in the backup, because they lead to files or folders that are kept somewhere else: %s. Back up the places they lead to separately.', $count, 'stagebridge' );
			case self::UNREADABLE:
				/* translators: %s: one or more folder paths. */
				return _n( 'What is in this folder is not in the backup, because the server does not let StageBridge open it: %s. Ask your host to correct the permissions of the folder, then make a new backup.', 'What is in these folders is not in the backup, because the server does not let StageBridge open them: %s. Ask your host to correct the permissions of the folders, then make a new backup.', $count, 'stagebridge' );
			case self::GONE:
				/* translators: %s: one or more file or folder paths. */
				return _n( 'This file or folder is not in the backup, because it was removed or replaced while the backup was made: %s. If it should be there, make a new backup.', 'These files or folders are not in the backup, because they were removed or replaced while the backup was made: %s. If they should be there, make a new backup.', $count, 'stagebridge' );
			case self::NAME:
				/* translators: %s: one or more file or folder paths. */
				return _n( 'This file or folder is not in the backup, because its name has a character StageBridge cannot use, such as a backslash: %s. Rename it, then make a new backup.', 'These files or folders are not in the backup, because their names have a character StageBridge cannot use, such as a backslash: %s. Rename them, then make a new backup.', $count, 'stagebridge' );
			default:
				/* translators: %s: one or more paths. */
				return _n( 'This is not in the backup, because it is not an ordinary file or folder: %s.', 'These are not in the backup, because they are not ordinary files or folders: %s.', $count, 'stagebridge' );
		}
	}
}
