<?php
/**
 * Which settings and tables belong to which plugin or theme.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Ownership of options and database tables by plugin or theme package, such
 * as "plugins/woo-cart-abandonment-recovery" or "themes/astra".
 *
 * The ledger staging keeps (see Staging\PluginLedger) says exactly what each
 * plugin created. For plugins set up before StageBridge was there, names
 * that start with the plugin's folder name are counted as its own, and a
 * theme owns its theme_mods option. The same ownership is used on both sites
 * of a pair, so they agree on which settings exist.
 */
final class PluginOwnership {

	/**
	 * Option on a staging site holding the ledger.
	 */
	public const LEDGER_OPTION = 'stagebridge_plugin_ledger';

	/**
	 * Shortest folder name used for prefix matching. Shorter ones match too much.
	 */
	private const MIN_PREFIX = 6;

	/**
	 * Recorded options and tables per package.
	 *
	 * @var array<string, array{options: array<string, true>, tables: array<string, true>}>
	 */
	private $ledger;

	/**
	 * Packages installed on either site.
	 *
	 * @var list<string>
	 */
	private $packages;

	/**
	 * Option name to package, from the ledger.
	 *
	 * @var array<string, string>
	 */
	private $recorded = array();

	/**
	 * Reads the settings of the push or pull an Undo takes back, until it was asked.
	 *
	 * @var callable|null
	 */
	private $then;

	/**
	 * Option name to package, as that push or pull recorded them.
	 *
	 * @var array<string, string>
	 */
	private $owners_then = array();

	/**
	 * Constructor.
	 *
	 * @param mixed    $ledger   Stored ledger value.
	 * @param string[] $packages Plugin and theme packages installed on either site.
	 */
	public function __construct( $ledger, array $packages ) {
		$this->ledger   = self::clean( $ledger );
		$this->packages = array_values( array_unique( array_map( 'strval', $packages ) ) );
		foreach ( $this->ledger as $package => $owned ) {
			foreach ( array_keys( $owned['options'] ) as $name ) {
				if ( ! isset( $this->recorded[ $name ] ) ) {
					// The first recorded owner keeps a setting.
					$this->recorded[ $name ] = $package;
				}
			}
		}
	}

	/**
	 * The same ownership for the Undo of a push or pull.
	 *
	 * @param callable $then Reads the settings that push or pull recorded, in the form of the ledger. Asked once, for
	 *                       the first setting nothing else gives an owner.
	 */
	public function with( callable $then ): self {
		$ownership              = clone $this;
		$ownership->then        = $then;
		$ownership->owners_then = array();
		return $ownership;
	}

	/**
	 * Ownership with nothing recorded and no packages.
	 */
	public static function none(): self {
		return new self( array(), array() );
	}

	/**
	 * Packages installed on either site.
	 *
	 * @return list<string>
	 */
	public function packages(): array {
		return $this->packages;
	}

	/**
	 * Package owning an option, or an empty string.
	 *
	 * @param string $name Option name.
	 */
	public function owner_of_option( string $name ): string {
		// A plugin bound to an outside service keeps every option it owns on each site (ServiceConnections::PER_SITE).
		return $this->is_kept_per_site( $name ) ? '' : $this->recorded_owner( $name );
	}

	/**
	 * Whether an option is one that a plugin whose every setting stays on each site recorded as its own.
	 *
	 * Only what staging's ledger recorded counts, by exact name. A name that merely starts with the
	 * plugin's folder name is not swept in: the ledger has not recorded it, so it stays an ordinary setting.
	 *
	 * @param string $name Option name.
	 */
	public function is_kept_per_site( string $name ): bool {
		return isset( $this->recorded[ $name ] ) && ServiceConnections::keeps_settings_per_site( $this->recorded[ $name ] );
	}

	/**
	 * Package owning an option, by the ledger first and then by the folder name.
	 *
	 * @param string $name Option name.
	 */
	private function recorded_owner( string $name ): string {
		if ( ContentPolicy::is_plugin_option_excluded( $name ) ) {
			return '';
		}
		$lower = strtolower( $name );
		if ( 0 === strpos( $lower, 'theme_mods_' ) ) {
			// A theme's settings are always its own, whatever code changed them.
			$package = 'themes/' . substr( $name, 11 );
			// An Undo may have removed a theme new to live before it comes to the theme's settings.
			return in_array( $package, $this->packages, true ) ? $package : $this->owner_then( $name );
		}
		$named = $this->named_owner( $lower );
		if ( isset( $this->recorded[ $name ] ) ) {
			$recorded = $this->recorded[ $name ];
			// The ledger records whose code wrote a setting. A library bundled in many plugins
			// (such as a usage opt in) runs from one plugin's folder for all of them, so a setting
			// named after another installed plugin, that does not name the plugin whose code ran,
			// belongs to the plugin it is named after.
			// An extension named after the plugin it extends (woocommerce-gateway-stripe writing
			// woocommerce_stripe_settings) keeps what it recorded.
			if ( '' !== $named && $named !== $recorded && ! self::names( $lower, $recorded ) && ! self::extends_package( $recorded, $named ) ) {
				return $named;
			}
			return $recorded;
		}
		return '' === $named ? $this->owner_then( $name ) : $named;
	}

	/**
	 * Package a setting belonged to when the push or pull an Undo takes back ran, or an empty string.
	 *
	 * @param string $name Option name.
	 */
	private function owner_then( string $name ): string {
		if ( null !== $this->then ) {
			foreach ( self::clean( ( $this->then )() ) as $package => $owned ) {
				$this->owners_then += array_fill_keys( array_map( 'strval', array_keys( $owned['options'] ) ), $package );
			}
			$this->then = null;
		}
		return $this->owners_then[ $name ] ?? '';
	}

	/**
	 * Installed package whose folder name starts an option name, the longest one, or an empty string.
	 *
	 * @param string $lower Lowercased option name.
	 */
	private function named_owner( string $lower ): string {
		$best  = '';
		$width = 0;
		foreach ( $this->packages as $package ) {
			foreach ( self::prefixes( $package ) as $prefix ) {
				if ( strlen( $prefix ) > $width && 0 === strpos( $lower, $prefix ) ) {
					$best  = $package;
					$width = strlen( $prefix );
				}
			}
		}
		return $best;
	}

	/**
	 * Whether a package's folder name starts with another package's folder name
	 * as a whole word: "woocommerce-gateway-stripe" extends "woocommerce".
	 *
	 * @param string $package Package that may be an extension.
	 * @param string $base    Package it may extend.
	 */
	private static function extends_package( string $package, string $base ): bool {
		$slug = static function ( string $package ): string {
			return str_replace( '_', '-', strtolower( (string) preg_replace( '/\.php$/i', '', (string) substr( $package, (int) strpos( $package, '/' ) + 1 ) ) ) );
		};
		$base = $slug( $base );
		return '' !== $base && 0 === strpos( $slug( $package ), $base . '-' );
	}

	/**
	 * Whether an option name contains a package's folder name, with - or _ between its words.
	 *
	 * @param string $lower   Lowercased option name.
	 * @param string $package Package.
	 */
	private static function names( string $lower, string $package ): bool {
		$slug = strtolower( (string) preg_replace( '/\.php$/i', '', (string) substr( $package, (int) strpos( $package, '/' ) + 1 ) ) );
		$flat = str_replace( '-', '_', $lower );
		return '' !== $slug && false !== strpos( $flat, str_replace( '-', '_', $slug ) );
	}

	/**
	 * Owned option names that exist in an options table, mapped to their package.
	 *
	 * @param \wpdb $db Database with the site's prefix set.
	 * @return array<string, string>
	 */
	public function options_in( \wpdb $db ): array {
		$names = array_keys( $this->recorded );
		$likes = array( 'theme\\_mods\\_%' );
		foreach ( $this->packages as $package ) {
			foreach ( self::prefixes( $package ) as $prefix ) {
				$likes[] = $db->esc_like( $prefix ) . '%';
			}
		}
		foreach ( array_chunk( array_unique( $likes ), 40 ) as $chunk ) {
			$where = implode( ' OR ', array_fill( 0, count( $chunk ), 'option_name LIKE %s' ) );
			$found = $db->get_col( $db->prepare( "SELECT option_name FROM %i WHERE {$where}", array_merge( array( $db->options ), $chunk ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders only, built above.
			$names = array_merge( $names, array_map( 'strval', (array) $found ) );
		}

		$owned = array();
		foreach ( array_unique( $names ) as $name ) {
			$package = $this->owner_of_option( $name );
			if ( '' !== $package ) {
				$owned[ $name ] = $package;
			}
		}
		if ( array() !== $owned ) {
			// Only names that really exist here: recorded ones may have been removed.
			$exists = array();
			foreach ( array_chunk( array_keys( $owned ), 200 ) as $chunk ) {
				$in     = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
				$exists = array_merge( $exists, (array) $db->get_col( $db->prepare( "SELECT option_name FROM %i WHERE option_name IN ({$in})", array_merge( array( $db->options ), $chunk ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders only, built above.
			}
			$owned = array_intersect_key( $owned, array_flip( array_map( 'strval', $exists ) ) );
		}
		ksort( $owned, SORT_STRING );
		return $owned;
	}

	/**
	 * Tables a package owns in a database, without the site prefix.
	 *
	 * @param string $package Package.
	 * @param \wpdb  $db      Database with the site's prefix set.
	 * @return list<string>
	 */
	public function tables_in( string $package, \wpdb $db ): array {
		return array_values( array_filter( $this->existing_tables( $package, $db ), array( self::class, 'is_safe_table' ) ) );
	}

	/**
	 * Tables of a package that StageBridge cannot copy safely because of their names, so a review can name them.
	 *
	 * @param string $package Package.
	 * @param \wpdb  $db      Database the package's tables are looked up in, with its prefix set.
	 * @return list<string> Names without prefix, sorted.
	 */
	public function unsafe_tables_in( string $package, \wpdb $db ): array {
		return array_values( array_filter( $this->existing_tables( $package, $db ), static fn( string $table ): bool => ! self::is_safe_table( $table ) ) );
	}

	/**
	 * Whether StageBridge can read and write a table with this name safely.
	 *
	 * @param string $table Name without prefix.
	 */
	private static function is_safe_table( string $table ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_$-]{1,60}$/D', $table );
	}

	/**
	 * Tables of a package that exist, whatever their names, without StageBridge's own.
	 *
	 * @param string $package Package.
	 * @param \wpdb  $db      Database.
	 * @return list<string> Names without prefix, sorted.
	 */
	private function existing_tables( string $package, \wpdb $db ): array {
		$prefix = $db->prefix;
		$tables = array();
		foreach ( array_keys( $this->ledger[ $package ]['tables'] ?? array() ) as $table ) {
			$tables[ $table ] = true;
		}
		foreach ( self::prefixes( $package ) as $owner ) {
			$found = $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $prefix . $owner ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table list.
			foreach ( (array) $found as $table ) {
				$tables[ substr( (string) $table, strlen( $prefix ) ) ] = true;
			}
		}

		$out = array();
		foreach ( array_keys( $tables ) as $table ) {
			$table = (string) $table;
			if ( '' === $table || 0 === strpos( strtolower( $table ), 'stagebridge' ) ) {
				continue;
			}
			$exists = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $prefix . $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table list.
			if ( null !== $exists ) {
				$out[] = $table;
			}
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Name prefixes counted as a package's own when nothing was recorded.
	 *
	 * @param string $package Package.
	 * @return list<string>
	 */
	public static function prefixes( string $package ): array {
		if ( 0 !== strpos( $package, 'plugins/' ) ) {
			return array();
		}
		$slug = strtolower( (string) preg_replace( '/\.php$/i', '', substr( $package, 8 ) ) );
		if ( strlen( $slug ) < self::MIN_PREFIX ) {
			return array();
		}
		return array_values( array_unique( array( str_replace( '-', '_', $slug ) . '_', $slug . '_', $slug . '-' ) ) );
	}

	/**
	 * Plugin and theme packages in a wp-content folder. StageBridge's own are left out.
	 *
	 * @param string $content Absolute path of wp-content.
	 * @return list<string>
	 */
	public static function packages_in( string $content ): array {
		$packages = array();
		foreach ( array( 'plugins', 'themes' ) as $location ) {
			$dir = rtrim( $content, '/' ) . '/' . $location;
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			foreach ( (array) scandir( $dir ) as $entry ) {
				$entry = (string) $entry;
				if ( '' === $entry || '.' === $entry[0] || is_link( $dir . '/' . $entry ) ) {
					continue;
				}
				$is_dir = is_dir( $dir . '/' . $entry );
				if ( ! $is_dir && ( 'themes' === $location || 1 !== preg_match( '/\.php$/i', $entry ) || 'index.php' === $entry ) ) {
					continue;
				}
				if ( 'plugins' === $location && 1 === preg_match( '/^stagebridge(-pro)?$/', $entry ) ) {
					continue;
				}
				$packages[] = $location . '/' . \StageBridge\Files\PortableName::encode( $entry );
			}
		}
		sort( $packages, SORT_STRING );
		return $packages;
	}

	/**
	 * A stored ledger as clean arrays.
	 *
	 * @param mixed $ledger Stored value.
	 * @return array<string, array{options: array<string, true>, tables: array<string, true>}>
	 */
	private static function clean( $ledger ): array {
		$out = array();
		foreach ( is_array( $ledger ) ? $ledger : array() as $package => $owned ) {
			$package = (string) $package;
			if ( 1 !== preg_match( '#^(plugins|themes)/[A-Za-z0-9._-]+$#', $package ) || ! is_array( $owned ) ) {
				continue;
			}
			$out[ $package ] = array(
				'options' => array(),
				'tables'  => array(),
			);
			foreach ( array( 'options', 'tables' ) as $kind ) {
				foreach ( array_keys( (array) ( $owned[ $kind ] ?? array() ) ) as $name ) {
					$out[ $package ][ $kind ][ (string) $name ] = true;
				}
			}
		}
		return $out;
	}
}
