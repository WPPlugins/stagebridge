<?php
/**
 * Resource types that hand out ids from one table.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\KeyedByRowId;
use StageBridge\Kernel\Contracts\ResourceAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * Which resource types use the ids of which table, as their adapters declare it (Contracts\KeyedByRowId). Posts,
 * attachments, menu items, library templates and a shop's products are rows of one table, terms and menus rows of
 * another, so one local id can be mapped under two types after a full restore. Types of other kinds (options,
 * files, plugin state) are keyed by name and share nothing.
 *
 * A declaration is a fact about a type, the same on every site and in every registry, so each adapter's is noted
 * when it is registered (AdapterRegistry::register()) and kept for the request. The core types are known before
 * any registry is built, as they were before module contract 1.4.1. A type no adapter registered in this request
 * has none: its rows are left as they are.
 */
final class IdSpaces {

	/**
	 * Post ids: posts, pages, attachments, menu items, library templates, products.
	 */
	public const POSTS = 'posts.ID';

	/**
	 * Term ids: categories, tags, menus, attribute terms.
	 */
	public const TERMS = 'terms.term_id';

	/**
	 * Declarations by type: the space, and whether the type owns its rows. Starts with the core types, which
	 * their adapters (PostRecords, TermRecords) declare the same way.
	 *
	 * @var array<string, array{0: string, 1: bool}>
	 */
	private static $declared = array(
		'post'       => array( self::POSTS, true ),
		'attachment' => array( self::POSTS, true ),
		'menu_item'  => array( self::POSTS, true ),
		'term'       => array( self::TERMS, true ),
		'menu'       => array( self::TERMS, true ),
	);

	/**
	 * Note an adapter's declaration, when it makes one.
	 *
	 * @param ResourceAdapter $adapter Adapter being registered.
	 */
	public static function note( ResourceAdapter $adapter ): void {
		if ( ! $adapter instanceof KeyedByRowId ) {
			return;
		}
		$space = $adapter->id_space();
		if ( null !== self::table( $space ) ) {
			self::$declared[ $adapter->get_type() ] = array( $space, $adapter->owns_rows() );
		}
	}

	/**
	 * Table and id column of a space, without the site prefix, or null when it is not one.
	 *
	 * @param string $space Space, as KeyedByRowId::id_space() gives it.
	 * @return array{0: string, 1: string}|null
	 */
	public static function table( string $space ): ?array {
		return 1 === preg_match( '/^([A-Za-z0-9_]{1,64})\.([A-Za-z0-9_]{1,64})$/', $space, $parts ) ? array( $parts[1], $parts[2] ) : null;
	}

	/**
	 * Every declared type, by the space whose ids it uses.
	 *
	 * @return array<string, list<string>>
	 */
	public static function types(): array {
		$spaces = array();
		foreach ( self::$declared as $type => $declaration ) {
			$spaces[ $declaration[0] ][] = (string) $type;
		}
		return $spaces;
	}

	/**
	 * The space a type declared, or null when it declared none.
	 *
	 * @param string $type Resource type.
	 */
	public static function space( string $type ): ?string {
		return self::$declared[ $type ][0] ?? null;
	}

	/**
	 * Whether a type declared that a row of its table is a resource of this type and of no other.
	 *
	 * @param string $type Resource type.
	 */
	public static function owns_rows( string $type ): bool {
		return self::$declared[ $type ][1] ?? false;
	}

	/**
	 * Other types that own rows of the table whose rows a type owns. Empty for a type that owns none, such as
	 * the Elementor design of a post: it and its post share an id by design.
	 *
	 * @param string $type Resource type.
	 * @return list<string>
	 */
	public static function siblings( string $type ): array {
		if ( ! self::owns_rows( $type ) ) {
			return array();
		}
		$space    = self::$declared[ $type ][0];
		$siblings = array();
		foreach ( self::$declared as $other => $declaration ) {
			if ( $other !== $type && $declaration[1] && $declaration[0] === $space ) {
				$siblings[] = (string) $other;
			}
		}
		return $siblings;
	}

	/**
	 * UUIDs that a local key has under the other types that own rows of the same table, by type.
	 *
	 * One query when the identity map can read several types at once, else one per type.
	 *
	 * @param \StageBridge\Kernel\Contracts\IdentityMap $identities Identity map of the site.
	 * @param string                                    $type       Resource type.
	 * @param string                                    $local_key  Local key.
	 * @return array<string, string>
	 */
	public static function sibling_uuids( \StageBridge\Kernel\Contracts\IdentityMap $identities, string $type, string $local_key ): array {
		return self::uuids_under( $identities, self::siblings( $type ), $local_key );
	}

	/**
	 * UUIDs that a local key has under several types, by type. A type the key has no identity under is left out.
	 *
	 * One query when the identity map can read several types at once, else one per type.
	 *
	 * @param \StageBridge\Kernel\Contracts\IdentityMap $identities Identity map of the site.
	 * @param string[]                                  $types      Resource types.
	 * @param string                                    $local_key  Local key.
	 * @return array<string, string>
	 */
	public static function uuids_under( \StageBridge\Kernel\Contracts\IdentityMap $identities, array $types, string $local_key ): array {
		if ( array() === $types ) {
			return array();
		}
		if ( $identities instanceof \StageBridge\Kernel\Contracts\ReadsSiblingIdentities ) {
			return $identities->uuids_for_key( $types, $local_key );
		}
		$found = array();
		foreach ( $types as $type ) {
			$uuid = $identities->uuid_for( $type, $local_key );
			if ( null !== $uuid ) {
				$found[ $type ] = $uuid;
			}
		}
		return $found;
	}
}
