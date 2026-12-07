<?php
/**
 * Local definitions and terms of attribute identities, for this request.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\WordPress\References;

defined( 'ABSPATH' ) || exit;

/**
 * Identities are looked up from the local side only (References::known()),
 * so this keeps, per site and type, the local ID of each identity found on
 * this site and reads them again once when an identity is not among them.
 * Never used during read-only discovery.
 */
final class AttributeIdentities {
	/** Local IDs by UUID, per references object and type.
	 *
	 * @var array<string,array<string,array<string,int>>> */
	private static $found = array();

	/**
	 * Local ID of an identity of a type, or null when it is not on this site.
	 *
	 * @param References $references Site references.
	 * @param string     $type       AttributeAdapter::TYPE or AttributeTermAdapter::TYPE.
	 * @param string     $uuid       Identity.
	 */
	public static function local( References $references, string $type, string $uuid ): ?int {
		// One References object belongs to one site; the connection is part of the key too (Catalog::site_key()).
		$site = spl_object_id( $references ) . "\0" . Catalog::site_key();
		if ( ! isset( self::$found[ $site ][ $type ][ $uuid ] ) ) {
			$ids = AttributeAdapter::TYPE === $type ? array_keys( AttributeTaxonomies::all() ) : AttributeTaxonomies::term_ids();
			$map = array();
			foreach ( $ids as $id ) {
				$known = $references->known( $type, (string) $id );
				if ( null !== $known ) {
					$map[ $known ] = (int) $id;
				}
			}
			self::$found[ $site ][ $type ] = $map;
		}
		return self::$found[ $site ][ $type ][ $uuid ] ?? null;
	}

	/** Forget every site's identities, for example after a write or a new mapping. */
	public static function forget(): void {
		self::$found = array();
	}
}
