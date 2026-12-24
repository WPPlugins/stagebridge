<?php
/**
 * Same host file source.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Reads files of a site on the same host, with that site's own locations
 * and exclusions, so a peer can never be asked for wp-config.php, protected
 * storage or anything reached through a symlink.
 */
final class LocalFileSource implements FileSource {

	/**
	 * The site read from.
	 *
	 * @var FileSite
	 */
	private $site;

	/**
	 * Constructor.
	 *
	 * @param FileSite $site The site read from.
	 */
	public function __construct( FileSite $site ) {
		$this->site = $site;
	}

	/**
	 * Read a byte range.
	 *
	 * @param string $path   Portable path.
	 * @param int    $offset Offset.
	 * @param int    $length Length.
	 * @throws UnsafePath When the path is not allowed.
	 * @throws \RuntimeException When the file is missing.
	 */
	public function read( string $path, int $offset, int $length ): string {
		$file = $this->site->locations()->absolute( $path, $this->site->fs() );
		if ( null !== $this->site->exclusions()->reason( $path, false ) ) {
			throw new UnsafePath( 'The source file is excluded.' );
		}

		$stat = $this->site->fs()->stat( $file );
		if ( null === $stat || ! $stat->is_file() ) {
			throw new \RuntimeException( 'The source file is missing.' );
		}

		return $this->site->fs()->read( $file, $offset, $length );
	}

	/**
	 * Rights and group of a file.
	 *
	 * @param string $path Portable path.
	 * @return array{int, int|null}|null
	 * @throws UnsafePath When the path is not allowed.
	 */
	public function rights( string $path ): ?array {
		return FileRights::with_group( $this->site->locations()->absolute( $path, $this->site->fs() ) );
	}
}
