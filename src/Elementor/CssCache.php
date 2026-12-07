<?php
/**
 * Elementor's generated CSS.
 *
 * @package StageBridge
 */

namespace StageBridge\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * Clears the CSS Elementor generated from data StageBridge just changed, so
 * the site never serves stale styles. Elementor builds it again the next
 * time the page is viewed.
 *
 * StageBridge always removes what Elementor itself removes, whether or not
 * Elementor is active: the _elementor_css and _elementor_element_cache meta
 * and the post-{ID}.css files in uploads/elementor/css. A kit change affects
 * every page, so it clears all of them and the global CSS option.
 *
 * When Elementor is active on the site that is running, its own API is
 * called as well (Post CSS delete for single posts, the files manager's
 * clear_cache() at job completion), so Elementor's hooks and caches see
 * the change. That API belongs to the running site only: inside a staging
 * scope it would act on live's loaded plugin, so it is never called there.
 *
 * Files are only removed inside the uploads folder of the site, by exact
 * name, never through a symlink.
 */
final class CssCache {

	/**
	 * Folder of generated CSS inside uploads.
	 */
	public const FOLDER = 'elementor/css';

	/**
	 * Option Elementor keeps its global CSS state in.
	 */
	public const GLOBAL_OPTION = '_elementor_global_css';

	/**
	 * Generated file names Elementor rebuilds.
	 */
	private const FILE_PATTERN = '/^(?:(?:post|loop)-\d+|global)\.css$/';

	/**
	 * Whether Elementor's API may be called: the running site, not a scope.
	 *
	 * @var bool
	 */
	private $use_api;

	/**
	 * Constructor.
	 *
	 * @param bool $use_api Whether this site is the one WordPress is running.
	 */
	public function __construct( bool $use_api ) {
		$this->use_api = $use_api;
	}

	/**
	 * Clear the generated CSS of some posts.
	 *
	 * @param int[] $post_ids Post IDs.
	 */
	public function posts( array $post_ids ): void {
		$folder = $this->folder();
		foreach ( array_unique( array_map( 'intval', $post_ids ) ) as $post_id ) {
			if ( $post_id <= 0 ) {
				continue;
			}
			foreach ( Elementor::GENERATED_META as $key ) {
				delete_post_meta( $post_id, $key );
			}
			if ( null !== $folder ) {
				self::delete_file( $folder, 'post-' . $post_id . '.css' );
			}
			$this->api_post( $post_id );
		}
	}

	/**
	 * Clear every generated CSS file and cache, as Elementor does after a kit change.
	 *
	 * @param bool $report_failure Propagate API failures to the job finalizer.
	 */
	public function everything( bool $report_failure = false ): void {
		foreach ( Elementor::GENERATED_META as $key ) {
			delete_post_meta_by_key( $key );
		}
		delete_option( self::GLOBAL_OPTION );

		$folder = $this->folder();
		if ( null !== $folder ) {
			$names = scandir( $folder );
			foreach ( false === $names ? array() : $names as $name ) {
				if ( 1 === preg_match( self::FILE_PATTERN, $name ) ) {
					self::delete_file( $folder, $name );
				}
			}
		}

		$this->api_everything( $report_failure );
	}

	/**
	 * The generated CSS folder of this site, or null when it is missing or unsafe.
	 */
	private function folder(): ?string {
		$uploads = wp_upload_dir( null, false );
		$base    = (string) $uploads['basedir'];
		if ( '' === $base ) {
			return null;
		}

		$root   = realpath( $base );
		$parent = $base . '/elementor';
		$folder = $base . '/' . self::FOLDER;
		if ( false === $root || is_link( $parent ) || is_link( $folder ) || ! is_dir( $folder ) ) {
			return null;
		}

		$real = realpath( $folder );
		if ( false === $real || 0 !== strpos( $real, rtrim( $root, '/' ) . '/' ) ) {
			return null;
		}
		return $real;
	}

	/**
	 * Delete one generated file by its exact name.
	 *
	 * @param string $folder Validated folder.
	 * @param string $name   File name matching FILE_PATTERN.
	 */
	private static function delete_file( string $folder, string $name ): void {
		if ( 1 !== preg_match( self::FILE_PATTERN, $name ) ) {
			return;
		}
		$file = $folder . '/' . $name;
		if ( is_file( $file ) && ! is_link( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Let Elementor delete one post's CSS, when it is active here.
	 *
	 * @param int $post_id Post ID.
	 */
	private function api_post( int $post_id ): void {
		$class = '\Elementor\Core\Files\CSS\Post';
		if ( ! $this->use_api || ! class_exists( $class ) || ! is_callable( array( $class, 'create' ) ) ) {
			return;
		}
		try {
			$file = call_user_func( array( $class, 'create' ), $post_id );
			if ( is_object( $file ) && method_exists( $file, 'delete' ) ) {
				$file->delete();
			}
		} catch ( \Throwable $e ) {
			// StageBridge already removed the meta and file Elementor would remove.
			return;
		}
	}

	/**
	 * Let Elementor clear its whole files cache, when it is active here.
	 *
	 * @param bool $report_failure Propagate API failures.
	 * @throws \Throwable When reporting an Elementor API failure.
	 */
	private function api_everything( bool $report_failure ): void {
		$class = '\Elementor\Plugin';
		if ( ! $this->use_api || ! class_exists( $class ) || ! is_callable( array( $class, 'instance' ) ) ) {
			return;
		}
		try {
			$plugin = call_user_func( array( $class, 'instance' ) );
			if ( ! is_object( $plugin ) || ! property_exists( $plugin, 'files_manager' ) ) {
				return;
			}
			$files = $plugin->files_manager;
			if ( is_object( $files ) && method_exists( $files, 'clear_cache' ) ) {
				$files->clear_cache();
			}
		} catch ( \Throwable $e ) {
			if ( $report_failure ) {
				throw $e;
			}
			return;
		}
	}
}
