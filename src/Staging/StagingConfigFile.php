<?php
/**
 * What the wp-config.php in a staging folder says about whose site it is.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Files\NativeFilesystem;
use StageBridge\Staging\Configure\StagingGuard;
use StageBridge\Staging\Reconnect\WpConfigReader;

defined( 'ABSPATH' ) || exit;

/**
 * A staging folder keeps its hidden mark when somebody copies another site over it, or makes staging a real site.
 * The file is read as text, never run. StageBridge writes plain values into staging's wp-config.php, so a value that
 * is not plain was changed by a person.
 */
final class StagingConfigFile {

	/**
	 * The file names another database or table prefix.
	 */
	public const OTHER = 'other';

	/**
	 * The file is there, and its database or table prefix cannot be read for sure.
	 */
	public const UNSURE = 'unsure';

	/**
	 * Staging folder.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Constructor.
	 *
	 * @param string $root Absolute staging folder.
	 */
	public function __construct( string $root ) {
		$this->root = rtrim( $root, '/' );
	}

	/**
	 * Whether a site has its own file here. None in a creation that stopped early, and StageBridge's own guard is none.
	 */
	public function exists(): bool {
		$file = $this->root . '/wp-config.php';
		return ( file_exists( $file ) || is_link( $file ) ) && ! ( new StagingGuard( $this->root, new NativeFilesystem() ) )->is_guard( 'wp-config.php' );
	}

	/**
	 * Whether the file speaks against this being the staging site: OTHER, UNSURE, or null when it does not.
	 *
	 * @param string $db_name Staging's database.
	 * @param string $prefix  Staging's table prefix.
	 */
	public function against( string $db_name, string $prefix ): ?string {
		if ( ! $this->exists() ) {
			return null;
		}
		$values = WpConfigReader::read( $this->text() )['values'];
		$wanted = array(
			'db_name'      => $db_name,
			'table_prefix' => $prefix,
		);
		foreach ( $wanted as $key => $value ) {
			if ( isset( $values[ $key ] ) && $values[ $key ] !== $value ) {
				return self::OTHER;
			}
		}
		return isset( $values['db_name'], $values['table_prefix'] ) ? null : self::UNSURE;
	}

	/**
	 * The address the file sets with WP_HOME: null when it sets none, an empty string when it is not a plain value.
	 */
	public function home(): ?string {
		$code = '';
		foreach ( $this->exists() ? token_get_all( $this->text() ) : array() as $token ) {
			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$code .= is_array( $token ) ? $token[1] : $token;
			}
		}
		$all = (int) preg_match_all( '/\bdefine\s*\(\s*([\'"])WP_HOME\1|\bconst\s+WP_HOME\b/i', $code );
		if ( 0 === $all ) {
			return null;
		}
		$plain = preg_match( '/\bdefine\s*\(\s*([\'"])WP_HOME\1\s*,\s*([\'"])([^\'"$\\\\]+)\2\s*\)/i', $code, $found );
		return 1 === $all && 1 === $plain ? $found[3] : '';
	}

	/**
	 * Text of the file, empty when it cannot be read or is no wp-config.php by its size.
	 */
	private function text(): string {
		$file = $this->root . '/wp-config.php';
		if ( ! is_readable( $file ) || ! is_file( $file ) || (int) filesize( $file ) > WpConfigReader::MAX_BYTES ) {
			return '';
		}
		$text = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a file inside the staging folder, as text.
		return is_string( $text ) ? $text : '';
	}
}
