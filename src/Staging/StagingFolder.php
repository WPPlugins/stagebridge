<?php
/**
 * The folder of a staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Files\FileRights;
use StageBridge\Files\Filesystem;
use StageBridge\Files\UnsafePath;
use StageBridge\Staging\Configure\StagingGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Creates, marks and removes a staging site's folder, and guarantees it can
 * never be a live folder.
 *
 * A staging folder may sit inside the live WordPress folder (subfolder
 * staging), but it is never the live folder, never above it, and never in or
 * around wp-admin, wp-includes, the content, uploads, plugin or theme folders.
 *
 * Ownership is recorded in a JSON marker naming the pair. Removal deletes
 * only a folder whose marker names the same pair, or an empty folder;
 * symlinks inside are unlinked, never followed. A folder that existed before
 * provisioning is emptied but kept. While a removal deletes files, the
 * staging guard stops every request to the folder.
 */
final class StagingFolder {

	/**
	 * Marker file name. JSON, never PHP, and denied to web visitors by the staging .htaccess.
	 */
	public const MARKER = '.stagebridge-staging.json';

	/**
	 * What not_of() says: the folder is another staging site's, or holds files that nothing names an owner for.
	 */
	public const OTHER  = 'other';
	public const NOBODY = 'nobody';

	/**
	 * Absolute root.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Absolute live root.
	 *
	 * @var string
	 */
	private $live_root;

	/**
	 * Filesystem.
	 *
	 * @var Filesystem
	 */
	private $fs;

	/**
	 * Constructor.
	 *
	 * @param string          $root Absolute staging folder.
	 * @param LiveEnvironment $live Live site.
	 * @param Filesystem      $fs   Filesystem.
	 * @throws UnsafePath When the folder is or touches a live folder, or is a symlink.
	 */
	public function __construct( string $root, LiveEnvironment $live, Filesystem $fs ) {
		$this->root = self::normalize( $root );
		$this->fs   = $fs;

		$stat = $fs->stat( $this->root );
		if ( null !== $stat && $stat->is_link() ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'The staging folder must not be a symlink.', 'stagebridge' ) : 'The staging folder must not be a symlink.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		$live_root       = self::normalize( $live->root() );
		$this->live_root = $live_root;
		if ( self::within( $live_root, $this->root ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'The staging folder must not be the live folder or contain it.', 'stagebridge' ) : 'The staging folder must not be the live folder or contain it.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$protected = array( $live_root . '/wp-admin', $live_root . '/wp-includes', $live->content_dir(), $live->uploads_dir(), $live->plugins_dir(), $live->themes_dir(), $live->mu_plugins_dir() );
		foreach ( $protected as $dir ) {
			$dir = self::normalize( $dir );
			if ( self::within( $this->root, $dir ) || self::within( $dir, $this->root ) ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'The staging folder must not be inside or around a live WordPress folder.', 'stagebridge' ) : 'The staging folder must not be inside or around a live WordPress folder.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		}
	}

	/**
	 * Absolute path without "." or ".." segments and without a trailing slash,
	 * with the parent's symlinks resolved when the parent exists.
	 *
	 * @param string $path Absolute path.
	 * @throws UnsafePath When the path is not absolute or has "." or ".." segments.
	 */
	public static function normalize( string $path ): string {
		$path = rtrim( $path, '/' );
		if ( '' === $path || '/' !== $path[0] || 1 === preg_match( '/[\x00-\x1F\x7F]/', $path ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'Staging folders are absolute paths.', 'stagebridge' ) : 'Staging folders are absolute paths.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		foreach ( explode( '/', substr( $path, 1 ) ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'Staging folders must not contain empty, "." or ".." segments.', 'stagebridge' ) : 'Staging folders must not contain empty, "." or ".." segments.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		}
		$parent = realpath( dirname( $path ) );
		return false === $parent ? $path : rtrim( $parent, '/' ) . '/' . basename( $path );
	}

	/**
	 * Absolute root.
	 */
	public function root(): string {
		return $this->root;
	}

	/**
	 * Create the folder when missing, open to nobody a shut live folder keeps out. Its parent must exist.
	 *
	 * @return bool True when StageBridge created it, false when it already existed.
	 * @throws UnsafePath When the path is not a folder or its parent is missing.
	 */
	public function create(): bool {
		$stat = $this->fs->stat( $this->root );
		if ( null !== $stat ) {
			if ( ! $stat->is_dir() ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'The staging path exists and is not a folder.', 'stagebridge' ) : 'The staging path exists and is not a folder.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			return false;
		}
		$parent = $this->fs->stat( dirname( $this->root ) );
		if ( null === $parent || ! $parent->is_dir() ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'The folder that holds the staging folder must exist.', 'stagebridge' ) : 'The folder that holds the staging folder must exist.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$marked = FileRights::hands_on( $this->live_root );
		$made   = FileRights::handed_on( dirname( $this->root ) );
		if ( null === $made ) {
			$this->fs->mkdir_p( $this->root );
			$made = FileRights::with_group( $this->root );
		}
		if ( null !== $made ) {
			$rights = FileRights::outside( $made, $this->live_root, $this->root );
			if ( $rights[0] !== $made[0] || null === $this->fs->stat( $this->root ) ) {
				FileRights::make_folder( $this->fs, $this->root, $rights[0], $rights[1], $marked );
			}
		}
		return true;
	}

	/**
	 * Whether the folder is missing or holds nothing.
	 */
	public function is_empty(): bool {
		$stat = $this->fs->stat( $this->root );
		return null === $stat || ( $stat->is_dir() && array() === $this->fs->list_dir( $this->root ) );
	}

	/**
	 * Record that the folder belongs to a pair.
	 *
	 * @param string $pair_uuid   Pair UUID.
	 * @param bool   $created_dir Whether StageBridge created the folder.
	 */
	public function write_marker( string $pair_uuid, bool $created_dir ): void {
		$file = $this->root . '/' . self::MARKER;
		$json = (string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Also used without WordPress.
			array(
				'pair_uuid'   => $pair_uuid,
				'created_dir' => $created_dir,
			)
		);
		$part = $this->root . '/.sb-' . sha1( self::MARKER ) . '.part';
		$this->fs->delete( $part );
		$this->fs->write_at( $part, 0, $json );
		$this->fs->replace( $part, $file );
		$this->fs->settle( $file );
	}

	/**
	 * The marker, or null when it is missing or unreadable.
	 *
	 * @return array{pair_uuid: string, created_dir: bool}|null
	 */
	public function marker(): ?array {
		return $this->marker_in( $this->root );
	}

	/**
	 * Whether what is in the folder is not this pair's: OTHER when its marker names another pair, NOBODY when it holds
	 * files and no marker at all. Null in every other case, also when the marker is there and cannot be read: it may
	 * be this pair's own.
	 *
	 * @param string $pair_uuid Pair UUID.
	 * @return string|null OTHER, NOBODY or null.
	 */
	public function not_of( string $pair_uuid ): ?string {
		$stat = $this->fs->stat( $this->root );
		if ( null === $stat || ! $stat->is_dir() || $stat->is_link() ) {
			return null;
		}
		$marker = $this->marker();
		if ( null !== $marker ) {
			return $marker['pair_uuid'] === $pair_uuid ? null : self::OTHER;
		}
		$names = $this->fs->list_dir( $this->root );
		return array() === $names || in_array( self::MARKER, $names, true ) ? null : self::NOBODY;
	}

	/**
	 * What a person reads when another staging site's folder is inside this one.
	 */
	public static function nested_message(): string {
		return function_exists( '__' ) ? __( 'Another staging site is inside this staging folder, so the removal stopped before deleting it. Remove the inner staging site first.', 'stagebridge' ) : 'Another staging site is inside this staging folder, so the removal stopped before deleting it. Remove the inner staging site first.';
	}

	/**
	 * Whether a folder lies inside another one, and is not the same folder.
	 *
	 * @param string $path Absolute folder.
	 * @param string $dir  Absolute folder, or anything else (a table key), which holds nothing.
	 */
	public static function strictly_inside( string $path, string $dir ): bool {
		$path = self::folder_key( $path );
		$dir  = self::folder_key( $dir );
		return '' !== $path && '' !== $dir && 0 === strpos( $path, $dir . '/' );
	}

	/**
	 * An absolute folder in one form for comparing: forward slashes, no slash at the end, and a Windows drive
	 * path in lower case, as Windows folders are. Empty for anything that is not an absolute folder.
	 *
	 * @param string $path Folder, or anything else (a table key).
	 */
	private static function folder_key( string $path ): string {
		$path = rtrim( str_replace( '\\', '/', $path ), '/' );
		if ( '' === $path ) {
			return '';
		}
		if ( '/' === $path[0] ) {
			return $path;
		}
		return 1 === preg_match( '#^[A-Za-z]:/#', $path . '/' ) ? strtolower( $path ) : '';
	}

	/**
	 * Whether two staging folders are the same, or one is inside the other.
	 *
	 * @param string $one   Absolute folder.
	 * @param string $other Absolute folder, or anything else (a table key), which never overlaps.
	 */
	public static function overlaps( string $one, string $other ): bool {
		$one   = self::folder_key( $one );
		$other = self::folder_key( $other );
		if ( '' === $one || '' === $other ) {
			return false;
		}
		return self::within( $one, $other ) || self::within( $other, $one );
	}

	/**
	 * The marker of a folder, or null when it is missing or unreadable.
	 *
	 * @param string $dir Folder.
	 * @return array{pair_uuid: string, created_dir: bool}|null
	 */
	private function marker_in( string $dir ): ?array {
		$file = $dir . '/' . self::MARKER;
		$stat = $this->fs->stat( $file );
		if ( null === $stat || ! $stat->is_file() || $stat->size() > 4096 ) {
			return null;
		}
		$data = json_decode( $this->fs->read( $file, 0, 4096 ), true );
		if ( ! is_array( $data ) || ! isset( $data['pair_uuid'] ) || ! is_string( $data['pair_uuid'] ) ) {
			return null;
		}
		return array(
			'pair_uuid'   => $data['pair_uuid'],
			'created_dir' => ! empty( $data['created_dir'] ),
		);
	}

	/**
	 * Delete the staging site's files within the budget.
	 *
	 * @param string     $pair_uuid Pair the folder must belong to.
	 * @param StepBudget $budget    Budget of this request.
	 * @return bool True when nothing is left to delete.
	 * @throws UnsafePath When the folder belongs to someone else.
	 */
	public function remove( string $pair_uuid, StepBudget $budget ): bool {
		$stat = $this->fs->stat( $this->root );
		if ( null === $stat ) {
			return true;
		}
		if ( ! $stat->is_dir() || $stat->is_link() ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'The staging path is not a folder.', 'stagebridge' ) : 'The staging path is not a folder.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		$marker = $this->marker();
		if ( null === $marker ) {
			if ( $this->is_empty() ) {
				return true;
			}
			throw new UnsafePath( function_exists( '__' ) ? __( 'The folder has no StageBridge staging marker, so it is left alone.', 'stagebridge' ) : 'The folder has no StageBridge staging marker, so it is left alone.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		if ( $marker['pair_uuid'] !== $pair_uuid ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'The folder belongs to another staging site.', 'stagebridge' ) : 'The folder belongs to another staging site.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		// While files go, no request may run what is left of staging's WordPress: the guard goes in
		// first and is deleted last, with the marker.
		( new StagingGuard( $this->root, $this->fs ) )->install( true );

		if ( ! $this->empty_tree( $this->root, $budget ) ) {
			return false;
		}
		$last = $this->marker();
		if ( ! $budget->held() || null === $last || $last['pair_uuid'] !== $pair_uuid ) {
			// Another request ended the removal meanwhile. What is in the folder now is not this site's.
			return false;
		}

		foreach ( StagingGuard::FILES as $name ) {
			$this->fs->delete( $this->root . '/' . $name );
		}
		$this->fs->delete( $this->root . '/' . self::MARKER );
		if ( $marker['created_dir'] ) {
			$this->fs->remove_empty_dir( $this->root );
		}
		return true;
	}

	/**
	 * Delete everything in a folder, depth first. The root marker and the guard go last.
	 * A folder below that holds a staging marker is another staging site's and is kept, with the
	 * folders that hold it (2.2.2). A staging site StageBridge recorded inside this one stops the
	 * removal before this runs (Remover::files()).
	 *
	 * @param string     $dir    Folder.
	 * @param StepBudget $budget Budget.
	 * @return bool True when the folder is empty.
	 */
	private function empty_tree( string $dir, StepBudget $budget ): bool {
		foreach ( $this->fs->list_dir( $dir ) as $name ) {
			if ( $dir === $this->root && ( self::MARKER === $name || in_array( $name, StagingGuard::FILES, true ) ) ) {
				continue;
			}
			if ( $budget->exhausted() ) {
				return false;
			}
			$path = $dir . '/' . $name;
			$stat = $this->fs->stat( $path );
			if ( null === $stat ) {
				continue;
			}
			if ( $stat->is_dir() && ! $stat->is_link() && null !== $this->fs->stat( $path . '/' . self::MARKER ) ) {
				// Another staging site's folder inside this one: it is kept, and so is the folder holding it.
				// Skipping it is no work, so a small budget still moves past it.
				continue;
			}
			if ( $stat->is_dir() && ! $stat->is_link() ) {
				if ( ! $this->empty_tree( $path, $budget ) ) {
					return false;
				}
				$this->fs->remove_empty_dir( $path );
			} elseif ( ! $budget->held() ) {
				return false;
			} else {
				$this->fs->delete( $path );
			}
			$budget->done();
		}
		return true;
	}

	/**
	 * Whether a path is the same as, or inside, a folder.
	 *
	 * @param string $path Path.
	 * @param string $dir  Folder.
	 */
	private static function within( string $path, string $dir ): bool {
		$dir = rtrim( $dir, '/' );
		return $path === $dir || '' === $dir || 0 === strpos( $path, $dir . '/' );
	}
}
