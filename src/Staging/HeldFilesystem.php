<?php
/**
 * Writes files only while the request holds its job.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Files\FileStat;
use StageBridge\Files\Filesystem;

defined( 'ABSPATH' ) || exit;

/**
 * Looks at the job's lease right before each change in the staging folder. A request that hung may find
 * that another one ended its job, and that the folder is another site's now.
 */
final class HeldFilesystem implements Filesystem {

	/**
	 * Filesystem that does the work.
	 *
	 * @var Filesystem
	 */
	private $fs;

	/**
	 * Budget, which knows whether this request still holds the job.
	 *
	 * @var StepBudget
	 */
	private $budget;

	/**
	 * Constructor.
	 *
	 * @param Filesystem $fs     Filesystem that does the work.
	 * @param StepBudget $budget Budget of this request.
	 */
	public function __construct( Filesystem $fs, StepBudget $budget ) {
		$this->fs     = $fs;
		$this->budget = $budget;
	}

	/**
	 * Metadata of a path, without following links.
	 *
	 * @param string $path Absolute path.
	 */
	public function stat( string $path ): ?FileStat {
		return $this->fs->stat( $path );
	}

	/**
	 * Names in a folder.
	 *
	 * @param string $dir Absolute folder.
	 * @return list<string>
	 */
	public function list_dir( string $dir ): array {
		return $this->fs->list_dir( $dir );
	}

	/**
	 * Read bytes of a file.
	 *
	 * @param string $file   Absolute file.
	 * @param int    $offset Offset.
	 * @param int    $length Length.
	 */
	public function read( string $file, int $offset, int $length ): string {
		return $this->fs->read( $file, $offset, $length );
	}

	/**
	 * Write bytes at an offset.
	 *
	 * @param string $file   Absolute file.
	 * @param int    $offset Offset.
	 * @param string $bytes  Bytes.
	 */
	public function write_at( string $file, int $offset, string $bytes ): void {
		$this->budget->require_held();
		$this->fs->write_at( $file, $offset, $bytes );
	}

	/**
	 * Cut a file.
	 *
	 * @param string $file Absolute file.
	 * @param int    $size Size.
	 */
	public function truncate( string $file, int $size ): void {
		$this->budget->require_held();
		$this->fs->truncate( $file, $size );
	}

	/**
	 * Move a file over another.
	 *
	 * @param string $from Absolute file.
	 * @param string $to   Absolute file.
	 */
	public function replace( string $from, string $to ): void {
		$this->budget->require_held();
		$this->fs->replace( $from, $to );
	}

	/**
	 * Delete a file.
	 *
	 * @param string $file Absolute file.
	 */
	public function delete( string $file ): void {
		$this->budget->require_held();
		$this->fs->delete( $file );
	}

	/**
	 * Make a folder with its parents.
	 *
	 * @param string $dir Absolute folder.
	 */
	public function mkdir_p( string $dir ): void {
		$this->budget->require_held();
		$this->fs->mkdir_p( $dir );
	}

	/**
	 * Remove a folder when it is empty.
	 *
	 * @param string $dir Absolute folder.
	 */
	public function remove_empty_dir( string $dir ): bool {
		$this->budget->require_held();
		return $this->fs->remove_empty_dir( $dir );
	}

	/**
	 * Free bytes on the disk of a path.
	 *
	 * @param string $path Absolute path.
	 */
	public function free_space( string $path ): ?int {
		return $this->fs->free_space( $path );
	}

	/**
	 * Give a written file its final permissions.
	 *
	 * @param string $file Absolute file.
	 */
	public function settle( string $file ): void {
		$this->budget->require_held();
		$this->fs->settle( $file );
	}

	/**
	 * Real path of a path.
	 *
	 * @param string $path Absolute path.
	 */
	public function real_path( string $path ): ?string {
		return $this->fs->real_path( $path );
	}
}
