<?php
/**
 * A downloadable copy of a restore point.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

defined( 'ABSPATH' ) || exit;

/**
 * Streams a restore point as an uncompressed tar archive, part by part, so
 * any size can be downloaded without building a file on the server and
 * without a public URL.
 *
 * Layout:
 *
 * - stagebridge-restore-point.json: label, versions, activation state and table definitions;
 * - database/TABLE/N.json: pages of rows, as stored, except that a value saved
 *   as its own entry is the cell {"l": {"path", "size", "sha256", "scheme"}};
 * - database/TABLE/N-K.bin: the bytes of the K-th such value of page N;
 * - files/LOCATION/PATH: the kept files;
 * - stagebridge-file-checksums.jsonl: one line per kept file and per value member.
 *
 * Every part is checked against its checksum while it is read. Names longer
 * than the ustar limit use GNU long name entries.
 */
final class BackupPackage {

	/**
	 * Restore points.
	 *
	 * @var RestorePoints
	 */
	private $points;

	/**
	 * Restore point row ID.
	 *
	 * @var int
	 */
	private $id;

	/**
	 * Modification time written in the archive.
	 *
	 * @var int
	 */
	private $time;

	/**
	 * Manifest already checked before sending headers, when supplied.
	 *
	 * @var array<string, mixed>|null
	 */
	private $manifest;

	/**
	 * Constructor.
	 *
	 * @param RestorePoints             $points Restore points.
	 * @param int                       $id     Restore point row ID.
	 * @param array<string, mixed>|null $manifest Verified root manifest.
	 * @param int                       $about_cap Most bytes of the description kept in memory between measuring and sending it; more is built twice.
	 */
	public function __construct( RestorePoints $points, int $id, ?array $manifest = null, int $about_cap = self::ABOUT_KEPT_BYTES ) {
		$this->about_cap = $about_cap;
		$this->manifest  = $manifest ?? $points->manifest( $id );
		$this->points    = $points;
		$this->id        = $id;
		$row             = $points->get( $id );
		$this->time      = null === $row ? 0 : (int) $row['created_at'];
		// The pin is held before this package, and so its stream, is returned.
		$this->pin = $points->download_pin( $id );
	}

	/** Reader publication held before returning this package.
	 *
	 * @var Packed\DownloadPin
	 */
	private $pin;

	/** Most bytes of the description kept in memory between measuring it and sending it. */
	private const ABOUT_KEPT_BYTES = 8388608;

	/**
	 * Times the description was built from the database chunks, for tests.
	 *
	 * @var int
	 */
	private $about_passes = 0;

	/**
	 * Cap on the kept description.
	 *
	 * @var int
	 */
	private $about_cap;

	/**
	 * Times the description was built from the point's database chunks while sending.
	 */
	public function about_passes(): int {
		return $this->about_passes;
	}

	/**
	 * Download file name.
	 */
	public function file_name(): string {
		return self::name_for( $this->id, $this->time );
	}

	/**
	 * Download file name from the indexed row alone, so screens never read the root or pin the point.
	 *
	 * @param int $id         Restore point row ID.
	 * @param int $created_at Creation time.
	 */
	public static function name_for( int $id, int $created_at ): string {
		return 'stagebridge-restore-point-' . $id . '-' . gmdate( 'Ymd-His', $created_at ) . '.tar';
	}

	/**
	 * Send the archive.
	 *
	 * @param callable $write Receives the bytes in order.
	 * @phpstan-param callable(string): void $write
	 * @throws \StageBridge\Kernel\Recovery\CorruptRecoveryCopy When a part is damaged. What was sent so far is not a valid archive then.
	 */
	public function send( callable $write ): void {
		$this->send_packed( $write, $this->manifest ?? $this->points->manifest( $this->id ) );
	}

	/**
	 * Stream portable metadata in two bounded traversals to determine tar length.
	 *
	 * @param array<string,mixed> $manifest Bounded authenticated root.
	 * @return \Generator<int,string>
	 */
	private function about( array $manifest ): \Generator {
		$about = $manifest;
		unset( $about['catalogue'], $about['files'], $about['format'] );
		$about['package_format'] = 2;
		$json                    = Packed\Catalogue::encode( $about );
		yield substr( $json, 0, -1 ) . ',"tables":{';
		$open  = false;
		$rows  = 0;
		$chunk = 0;
		foreach ( $this->points->catalogue( $manifest ) as $entry ) {
			if ( 'table' === $entry['type'] ) {
				if ( $open ) {
					yield '],"rows":' . $rows . '},';
				}
				yield Packed\Catalogue::encode( $entry['table'] ) . ':{"create":' . Packed\Catalogue::encode( $entry['create'] ) . ',"chunks":[';
				$open  = true;
				$rows  = 0;
				$chunk = 0;
			} else {
				$data = $this->portable( $entry, $manifest )['data'];
				yield ( $chunk > 0 ? ',' : '' ) . Packed\Catalogue::encode(
					array(
						'sha256' => hash( 'sha256', Packed\Catalogue::encode( $data ) ),
						'rows'   => count( $data['rows'] ),
					)
				);
				$rows += count( $data['rows'] );
				++$chunk;
			}
		}
		if ( $open ) {
			yield '],"rows":' . $rows . '}';
		}
		yield '}}';
	}
	/**
	 * A stored chunk in its portable form, with the value members it names.
	 *
	 * A value reference names pack locations that mean nothing outside this
	 * site, so the archive cell names the value's member, its length and its
	 * identity under the block rule instead.
	 *
	 * Options other plugins keep out of backups (LocalDatabase::KEPT_OPTIONS_FILTER) never leave the
	 * site: a backup made before they were named still holds them, so its download leaves them out,
	 * with the values they name, after the chunk was checked as stored.
	 *
	 * @param array<string,mixed> $entry    Catalogue chunk.
	 * @param array<string,mixed> $manifest Authenticated root of the restore point.
	 * @return array{data:array<string,mixed>,values:list<array{path:string,ref:array<string,mixed>}>}
	 * @throws \StageBridge\Kernel\Recovery\CorruptRecoveryCopy When the chunk is damaged or its references are inconsistent.
	 */
	private function portable( array $entry, array $manifest ): array {
		$prefix = (string) $manifest['prefix'];
		$data   = $this->points->database_chunk( $entry, $prefix );
		$stored = 0;
		foreach ( $data['rows'] as $row ) {
			foreach ( Packed\Chunk::references( (array) $row ) as $ref ) {
				if ( ! is_int( $ref['size'] ?? null ) || ! is_string( $ref['sha256'] ?? null ) ) {
					$this->points->packed()->report_damage( $entry );
					throw new \StageBridge\Kernel\Recovery\CorruptRecoveryCopy( 'A database value reference is malformed.' );
				}
				++$stored;
			}
		}
		if ( (int) ( $entry['large'] ?? 0 ) !== $stored ) {
			$this->points->packed()->report_damage( $entry );
			throw new \StageBridge\Kernel\Recovery\CorruptRecoveryCopy( 'A database chunk does not hold the value references its catalogue entry counts.' );
		}
		$data['rows'] = LocalDatabase::exportable_rows( (string) $entry['table'], $prefix, $data['rows'], LocalDatabase::option_names( $manifest['kept_options'] ?? array() ) );
		$values       = array();
		foreach ( $data['rows'] as $index => $row ) {
			foreach ( Packed\Chunk::references( (array) $row ) as $column => $ref ) {
				$path                              = 'database/' . $entry['table'] . '/' . $entry['ordinal'] . '-' . count( $values ) . '.bin';
				$values[]                          = array(
					'path' => $path,
					'ref'  => $ref,
				);
				$data['rows'][ $index ][ $column ] = array(
					'l' => array(
						'path'   => $path,
						'size'   => $ref['size'],
						'sha256' => $ref['sha256'],
						'scheme' => \StageBridge\Storage\Packs\Format::hash_scheme( $ref['size'] ),
					),
				);
			}
		}
		return array(
			'data'   => $data,
			'values' => $values,
		);
	}
	/**
	 * Stream one entry's bytes as a member, verifying its identity under the block rule.
	 *
	 * @param callable(string):void $write Output sink.
	 * @param string                $name  Member name.
	 * @param array<string,mixed>   $ref   Logical reference with size and sha256.
	 * @param Packed\DownloadPin    $pin   Held download.
	 * @throws \StageBridge\Kernel\Recovery\CorruptRecoveryCopy When the bytes fail their checksum.
	 */
	private function stream( callable $write, string $name, array $ref, Packed\DownloadPin $pin ): void {
		$resolved = $this->points->packed()->resolve( $ref, 1 );
		$this->header( $write, $name, $ref['size'] );
		// One native hash per content block of what is streamed.
		$hash = new \StageBridge\Storage\Packs\BlockDigest( $ref['size'] );
		while ( ! $hash->done() ) {
			$pin->renew();
			$bytes = $this->points->packed()->range( $resolved, $hash->offset(), $hash->take() );
			$hash->update( $bytes );
			$write( $bytes );
		}
		if ( ! hash_equals( $ref['sha256'], $hash->digest() ) ) {
			$this->points->packed()->report_damage( $ref );
			throw new \StageBridge\Kernel\Recovery\CorruptRecoveryCopy( 'A downloaded part failed its checksum.' );
		}
		$this->pad( $write, $ref['size'] );
	}
	/**
	 * Checksum lines: one per kept file, by its path under files/, then one per value member, by its member name.
	 *
	 * @param array<string,mixed> $manifest Root.
	 * @return \Generator<int,string>
	 * @throws \RuntimeException When integrity, ownership or the bounded operation fails.
	 */
	private function checksums( array $manifest ): \Generator {
		foreach ( $this->points->catalogue( $manifest ) as $entry ) {
			if ( 'chunk' !== $entry['type'] || 0 === (int) ( $entry['large'] ?? 0 ) ) {
				continue;
			}
			foreach ( $this->portable( $entry, $manifest )['values'] as $value ) {
				yield Packed\Catalogue::encode(
					array(
						'path'   => $value['path'],
						'size'   => $value['ref']['size'],
						'sha256' => $value['ref']['sha256'],
						'scheme' => \StageBridge\Storage\Packs\Format::hash_scheme( $value['ref']['size'] ),
					)
				) . "\n";
			}
		}
		foreach ( $this->points->entries( $manifest, 'files' ) as $entry ) {
			// For files over one content block, sha256 is SHA256 over the raw SHA256 digests of their 1 MiB blocks.
			yield Packed\Catalogue::encode(
				array(
					'path'   => $entry['path'],
					'size'   => $entry['size'],
					'sha256' => $entry['sha256'],
					'scheme' => \StageBridge\Storage\Packs\Format::hash_scheme( $entry['size'] ),
				)
			) . "\n";
		}
	}
	/**
	 * Read or stream bounded authenticated entries.
	 *
	 * @param callable(string):void $write Output sink.
	 * @param array<string,mixed>   $manifest Authenticated bounded root.
	 * @throws \StageBridge\Kernel\Recovery\CorruptRecoveryCopy When the bounded operation cannot continue safely.
	 */
	private function send_packed( callable $write, array $manifest ): void {
		$this->points->packed()->bind_point( $this->id );
		$pin     = $this->pin;
		$success = false;
		$this->points->packed()->before_read(
			static function () use ( $pin ): void {
				$pin->renew();
			}
		);
		try {
			// An unsent package whose lease already expired must stop before its first read or byte.
			$pin->renew();
			// The entry's size is needed before its first byte, and building it reads and hashes every
			// database chunk of the point. Read them once and keep the (small) text for the stream; only a
			// description over the memory bound is built a second time.
			$length = 0;
			$kept   = '';
			$keep   = true;
			++$this->about_passes;
			foreach ( $this->about( $manifest ) as $bytes ) {
				$length = \StageBridge\Storage\Packs\Format::add( $length, strlen( $bytes ) );
				if ( $keep ) {
					$kept .= $bytes;
					if ( $length > $this->about_cap ) {
						$keep = false;
						$kept = '';
					}
				}
			}
			$this->header( $write, 'stagebridge-restore-point.json', $length );
			if ( ! $keep ) {
				++$this->about_passes;
			}
			foreach ( $keep ? array( $kept ) : $this->about( $manifest ) as $bytes ) {
				$pin->renew();
				$write( $bytes );
			}
			$this->pad( $write, $length );
			foreach ( $this->points->catalogue( $manifest ) as $entry ) {
				if ( 'chunk' !== $entry['type'] ) {
					continue;
				}
				$portable = $this->portable( $entry, $manifest );
				$this->entry( $write, 'database/' . $entry['table'] . '/' . $entry['ordinal'] . '.json', Packed\Catalogue::encode( $portable['data'] ) );
				foreach ( $portable['values'] as $value ) {
					$this->stream( $write, $value['path'], $value['ref'], $pin );
				}
			}
			foreach ( $this->points->entries( $manifest, 'files' ) as $entry ) {
				\StageBridge\Files\PathGuard::normalize( $entry['path'] );
				// The download holds the name as it is on the site. The checksums and the manifest keep the portable one.
				$this->stream( $write, 'files/' . \StageBridge\Files\PortableName::decode( $entry['path'] ), $entry, $pin );
			}
			$length = 0;
			foreach ( $this->checksums( $manifest ) as $line ) {
				$length = \StageBridge\Storage\Packs\Format::add( $length, strlen( $line ) );
			}
			$this->header( $write, 'stagebridge-file-checksums.jsonl', $length );
			foreach ( $this->checksums( $manifest ) as $line ) {
				$pin->renew();
				$write( $line );
			}
			$this->pad( $write, $length );
			$pin->renew();
			$write( str_repeat( "\0", 1024 ) );
			$success = true;
		} finally {
			$this->points->packed()->before_read( null );
			$pin->close( $success );
		}
	}

	/**
	 * One whole entry.
	 *
	 * @param callable $write Writer.
	 * @param string   $name  Name.
	 * @param string   $bytes Contents.
	 * @phpstan-param callable(string): void $write
	 */
	private function entry( callable $write, string $name, string $bytes ): void {
		$this->header( $write, $name, strlen( $bytes ) );
		$write( $bytes );
		$this->pad( $write, strlen( $bytes ) );
	}

	/**
	 * Header of an entry, preceded by a GNU long name entry when needed.
	 *
	 * @param callable $write Writer.
	 * @param string   $name  Name.
	 * @param int      $size  Size.
	 * @phpstan-param callable(string): void $write
	 */
	private function header( callable $write, string $name, int $size ): void {
		if ( strlen( $name ) > 100 ) {
			$write( $this->block( '././@LongLink', strlen( $name ) + 1, 'L' ) );
			$write( $name . "\0" );
			$this->pad( $write, strlen( $name ) + 1 );
			$name = substr( $name, 0, 100 );
		}
		$write( $this->block( $name, $size, '0' ) );
	}

	/**
	 * A ustar header block.
	 *
	 * @param string $name Name, at most 100 bytes.
	 * @param int    $size Size.
	 * @param string $type Type flag.
	 */
	private function block( string $name, int $size, string $type ): string {
		$header  = str_pad( $name, 100, "\0" );
		$header .= str_pad( '0000644', 7, '0', STR_PAD_LEFT ) . "\0";
		$header .= str_pad( '0', 7, '0', STR_PAD_LEFT ) . "\0";
		$header .= str_pad( '0', 7, '0', STR_PAD_LEFT ) . "\0";
		$header .= str_pad( decoct( $size ), 11, '0', STR_PAD_LEFT ) . "\0";
		$header .= str_pad( decoct( $this->time ), 11, '0', STR_PAD_LEFT ) . "\0";
		$header .= '        ';
		$header .= $type;
		$header .= str_repeat( "\0", 100 );
		$header .= "ustar\0" . '00';
		$header .= str_pad( '', 32, "\0" );
		$header .= str_pad( '', 32, "\0" );
		$header .= str_repeat( "\0", 8 ) . str_repeat( "\0", 8 );
		$header .= str_repeat( "\0", 155 );
		$header  = str_pad( $header, 512, "\0" );

		$sum = 0;
		for ( $i = 0; $i < 512; $i++ ) {
			$sum += ord( $header[ $i ] );
		}
		return substr( $header, 0, 148 ) . str_pad( decoct( $sum ), 6, '0', STR_PAD_LEFT ) . "\0 " . substr( $header, 156 );
	}

	/**
	 * Pad an entry to a whole block.
	 *
	 * @param callable $write Writer.
	 * @param int      $size  Size of the entry.
	 * @phpstan-param callable(string): void $write
	 */
	private function pad( callable $write, int $size ): void {
		$rest = $size % 512;
		if ( 0 !== $rest ) {
			$write( str_repeat( "\0", 512 - $rest ) );
		}
	}
}
