<?php
/**
 * What on this site uses a page or a picture.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Files\GeneratedFiles;
use StageBridge\Kernel\Contracts\NamesUses;
use StageBridge\Recovery\Packed\DatabaseUnavailable;
use StageBridge\Staging\ChangeSignal;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the site's own tables for the adapters that name uses (Contracts\NamesUses). Only reads.
 *
 * Pages are looked up by key. A picture can be named anywhere, so the database first picks the rows that hold
 * part of its ID or its folder, in one pass over each table however many pictures are asked for. Of those,
 * NamedPictures reads only the ones that hold a whole ID or file name. The pass goes through each table in steps,
 * so a search can stop after any of them and go on in another request (Contracts\SearchesUses).
 *
 * @phpstan-import-type SiteUse from NamesUses
 */
final class UsesOnSite {

	/** Pages of a shop, by option. */
	private const SHOP_PAGES = array( 'woocommerce_shop_page_id', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id', 'woocommerce_terms_page_id' );

	/** Post types whose rows show nothing on the site. */
	private const NOT_SHOWN = "'revision', 'attachment', 'customize_changeset', 'oembed_cache', 'user_request'";

	/** Most bytes read together, unless one row alone is longer. */
	private const BYTES = 1000000;

	/** Most rows read together. */
	private const ROWS = 200;

	/** Most numbers looked for, and most spellings of folders and files: each is one more search through every text. */
	private const NEEDLES = 5;
	private const FOLDERS = 8;

	/** Fewest other numbers that tell what a list is about, and most that are looked up (is_about_something_else()). */
	private const OTHERS      = 10;
	private const OTHERS_READ = 1000;

	/** Post types that show other posts by a reference in their text: synced patterns and the menus of a block theme. */
	private const REFERENCED = array( 'wp_block', 'wp_navigation' );

	/** Rows of a table looked through in the first step, then as many as take about half a second. */
	private const STEP = 500;

	/** Seconds after which a finished search looks for later changes, and after which it begins again. */
	private const LOOK_AGAIN = 60;
	private const TOO_OLD    = 900;

	/** The fields of posts among sources(), and the seconds after which they are read again (fields_again()). */
	private const FIELDS       = 1;
	private const FIELDS_AGAIN = 1;

	/**
	 * What uses these posts and pages: the site's settings, the pages below them and its menus.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, list<SiteUse>>
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	public static function of_pages( array $ids ): array {
		global $wpdb;
		$uses = array();
		$ids  = self::ids( $ids );
		if ( array() === $ids ) {
			return $uses;
		}
		$wanted   = array_fill_keys( $ids, true );
		$settings = array( 'show_on_front', 'page_on_front', 'page_for_posts', 'wp_page_for_privacy_policy' );
		$settings = array_column( self::rows( 'SELECT option_name AS name, option_value AS value FROM %i WHERE option_name IN ( [texts] )', array( $wpdb->options ), array_merge( $settings, self::SHOP_PAGES ) ), 'value', 'name' );
		$roles    = \StageBridge\Kernel\Recovery\UsedByNow::ROLES;
		if ( 'page' !== ( $settings['show_on_front'] ?? '' ) ) {
			// Kept by WordPress, but not in use.
			unset( $settings['page_on_front'], $settings['page_for_posts'] );
		}
		foreach ( $settings as $name => $value ) {
			if ( isset( $wanted[ (int) $value ] ) ) {
				$uses[ (int) $value ][] = self::used( $roles[ $name ] ?? 'setting', NamesUses::BY_OPTION, array( (string) $name ), '' );
			}
		}
		foreach ( array_chunk( $ids, self::ROWS ) as $chunk ) {
			$below = self::rows( "SELECT ID AS id, post_parent AS target, post_title AS name FROM %i WHERE post_parent IN ( [ids] ) AND post_type NOT IN ( 'nav_menu_item', " . self::NOT_SHOWN . " ) AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) ORDER BY ID", array( $wpdb->posts ), $chunk );
			foreach ( $below as $row ) {
				$uses[ (int) $row['target'] ][] = self::used( 'parent', NamesUses::BY_POST, array( (string) $row['id'] ), (string) $row['name'] );
			}
			// A menu can also list a term with the same number.
			$links = self::rows( "SELECT p.ID AS id, o.meta_value AS target FROM %i o INNER JOIN %i t ON t.post_id = o.post_id AND t.meta_key = '_menu_item_type' AND t.meta_value = 'post_type' INNER JOIN %i p ON p.ID = o.post_id AND p.post_type = 'nav_menu_item' AND p.post_status = 'publish' WHERE o.meta_key = '_menu_item_object_id' AND o.meta_value IN ( [texts] ) ORDER BY p.ID", array( $wpdb->postmeta, $wpdb->postmeta, $wpdb->posts ), array_map( 'strval', $chunk ) );
			foreach ( $links as $row ) {
				$uses[ (int) $row['target'] ][] = self::used( 'menu', NamesUses::BY_POST, array( (string) $row['id'] ), '' );
			}
		}
		return self::in_blocks( $ids, $uses );
	}

	/**
	 * The posts of the same kind right below these, such as the pages below a page. Not one in the trash.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, array<int, string>> Titles by ID, by the ID they are below.
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	public static function below( array $ids ): array {
		global $wpdb;
		$below = array();
		foreach ( array_chunk( self::ids( $ids ), self::ROWS ) as $chunk ) {
			$rows = self::rows( "SELECT c.ID AS id, c.post_parent AS above, c.post_type AS type, c.post_title AS name FROM %i c INNER JOIN %i p ON p.ID = c.post_parent AND p.post_type = c.post_type WHERE c.post_parent IN ( [ids] ) AND c.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) ORDER BY c.ID", array( $wpdb->posts, $wpdb->posts ), $chunk );
			foreach ( $rows as $row ) {
				if ( is_post_type_hierarchical( (string) $row['type'] ) ) {
					$below[ (int) $row['above'] ][ (int) $row['id'] ] = (string) $row['name'];
				}
			}
		}
		return $below;
	}

	/**
	 * Add the menus of a block theme that link to these posts, and what shows one that is a synced pattern or such a
	 * menu itself.
	 *
	 * @param int[]                     $ids  Post IDs.
	 * @param array<int, list<SiteUse>> $uses Uses found so far.
	 * @return array<int, list<SiteUse>>
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	private static function in_blocks( array $ids, array $uses ): array {
		global $wpdb;
		$wanted = array_fill_keys( $ids, true );
		$shown  = "p.post_status NOT IN ( 'trash', 'auto-draft' )";
		$links  = self::query( "SELECT p.ID AS id, p.post_content AS value FROM %i p WHERE p.post_type IN ( 'wp_navigation', 'wp_template', 'wp_template_part' ) AND $shown AND LOCATE( 'wp:navigation-', p.post_content ) > 0 ORDER BY p.ID", array( $wpdb->posts ) );
		foreach ( $links as $row ) {
			foreach ( array_keys( array_intersect_key( self::linked( (string) $row['value'] ), $wanted ) ) as $id ) {
				$uses[ $id ][] = self::used( 'menu', NamesUses::BY_POST, array( (string) $row['id'] ), '' );
			}
		}
		$types = array();
		foreach ( array_chunk( $ids, self::ROWS ) as $chunk ) {
			$types += array_column( self::rows( 'SELECT ID AS id, post_type AS name FROM %i WHERE ID IN ( [ids] )', array( $wpdb->posts ), $chunk ), 'name', 'id' );
		}
		$wanted = array_intersect_key( $wanted, array_intersect( $types, self::REFERENCED ) );
		if ( array() === $wanted ) {
			return $uses;
		}
		// Only for these: it reads every text of the site once.
		$after = 0;
		do {
			$rows = self::query( 'SELECT p.ID AS id, p.post_title AS name, p.post_content AS value FROM %i p WHERE p.ID > %d AND p.post_type NOT IN ( ' . self::NOT_SHOWN . " ) AND $shown AND LOCATE( '\"ref\"', CAST( p.post_content AS BINARY ) ) > 0 ORDER BY p.ID LIMIT 50", array( $wpdb->posts, $after ) );
			$read = count( $rows );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				foreach ( array_keys( array_intersect_key( self::referenced( (string) $row['value'] ), $wanted ) ) as $id ) {
					if ( $id !== $after ) {
						$uses[ $id ][] = self::used( 'shows', NamesUses::BY_POST, array( (string) $after ), (string) $row['name'] );
					}
				}
			}
		} while ( 50 === $read );
		foreach ( self::rows( 'SELECT option_value AS value FROM %i WHERE option_name IN ( [texts] )', array( $wpdb->options ), array( 'widget_block' ) ) as $row ) {
			foreach ( array_keys( array_intersect_key( self::referenced( (string) $row['value'] ), $wanted ) ) as $id ) {
				$uses[ $id ][] = self::used( 'setting', NamesUses::BY_OPTION, array( 'widget_block' ), '' );
			}
		}
		return $uses;
	}

	/**
	 * Posts and pages the links of a block menu lead to.
	 *
	 * @param string $text Block markup.
	 * @return array<int, true>
	 */
	private static function linked( string $text ): array {
		$found = array();
		preg_match_all( '/<!--\s+wp:navigation-(?:link|submenu)\s+({.*?})\s+\/?-->/s', $text, $blocks );
		foreach ( $blocks[1] as $json ) {
			$link = json_decode( $json, true );
			// A link to a category has the number of the category.
			if ( is_array( $link ) && isset( $link['id'] ) && is_numeric( $link['id'] ) && 'taxonomy' !== ( $link['kind'] ?? '' ) && ! in_array( $link['type'] ?? '', array( 'category', 'tag', 'post_format' ), true ) ) {
				$found[ (int) $link['id'] ] = true;
			}
		}
		return $found;
	}

	/**
	 * Synced patterns and block menus a text shows.
	 *
	 * @param string $text Block markup.
	 * @return array<int, true>
	 */
	private static function referenced( string $text ): array {
		preg_match_all( '/"ref"\s*:\s*"?(\d+)/', $text, $found );
		return array_fill_keys( array_map( 'intval', $found[1] ), true );
	}

	/**
	 * What shows these pictures or links to them: posts of every kind with their fields, categories and settings.
	 * On a large site this takes long. search_pictures() does the same in steps.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array<int, list<SiteUse>>
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	public static function of_pictures( array $ids ): array {
		return self::found_pictures( self::search_pictures( $ids, array(), null ), $ids, false );
	}

	/**
	 * The search of of_pictures() for what a pull or push must leave because something here uses it. A post a person
	 * moved to the trash uses it too, as for categories (TermAdapter::in_use()): it can come back. A file is looked
	 * for itself and through the Media Library item it belongs to.
	 *
	 * @param string[]                $keys  Attachment IDs, or portable paths under uploads/, for a new search.
	 * @param bool                    $files Whether they are paths.
	 * @param array<string, mixed>    $state State, empty for a new search.
	 * @param (callable(): bool)|null $spent Whether to stop, asked between steps.
	 * @return array<string, mixed>
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	public static function search_kept( array $keys, bool $files, array $state, ?callable $spent ): array {
		global $wpdb;
		if ( array() !== $state ) {
			return self::search_pictures( array(), $state, $spent );
		}
		$keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
		$of   = array();
		$ids  = $keys;
		if ( $files ) {
			$owners = array() === $keys ? array() : array_filter( GeneratedFiles::attachments( $wpdb, $keys ) );
			$ids    = $owners;
			foreach ( $keys as $index => $path ) {
				// A file no item has stands under a number no item can have.
				$of[ $path ] = (int) ( $owners[ $path ] ?? -1 - $index );
			}
		}
		return self::search_pictures(
			array_map( 'intval', $ids ),
			array(),
			$spent,
			array(
				'keys'  => $keys,
				'files' => $of,
				'trash' => true,
			)
		);
	}

	/**
	 * Whether a finished search of search_kept() found a use of one of its keys that still is one.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $key   Attachment ID or portable path.
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	public static function is_kept( array $state, string $key ): bool {
		return array() !== self::found_pictures( $state, array( (int) ( $state['files'][ $key ] ?? $key ) ), true );
	}

	/**
	 * Begin or continue the search of of_pictures() (SearchesUses::search_uses()).
	 *
	 * @param int[]                   $ids   Attachment IDs, for a new search.
	 * @param array<string, mixed>    $state State, empty for a new search.
	 * @param (callable(): bool)|null $spent Whether to stop, asked between steps.
	 * @param array<string, mixed>    $also  More of the state of a new search (search_kept()): its own keys, files (other
	 *                                       files to look for, each with the ID it counts for) and trash (whether a
	 *                                       post a person moved to the trash counts).
	 * @return array<string, mixed>
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	public static function search_pictures( array $ids, array $state, ?callable $spent, array $also = array() ): array {
		global $wpdb;
		if ( array() === $state ) {
			$ids   = self::ids( $ids );
			$state = $also + array(
				'keys'  => array_map( 'strval', $ids ),
				'ids'   => $ids,
				'files' => array(),
				'trash' => false,
				'done'  => array() === $ids && empty( $also['files'] ),
				'steps' => 0,
				'table' => 0,
				'after' => 0,
				'rows'  => self::STEP,
				'found' => array(),
			) + self::now();
		}
		$look    = self::look( (array) $state['ids'], (array) $state['files'] );
		$sources = self::sources( (bool) $state['trash'] );
		while ( ! $state['done'] ) {
			$source = $sources[ (int) $state['table'] ];
			$began  = microtime( true );
			$last   = self::query( 'SELECT MAX( id ) AS id FROM ( SELECT %i AS id FROM %i WHERE %i > %d ORDER BY %i LIMIT %d ) step', array( $source['key'], $source['tables'][0], $source['key'], (int) $state['after'], $source['key'], (int) $state['rows'] ) )[0]['id'] ?? null;
			if ( null === $last ) {
				if ( self::FIELDS === (int) $state['table'] ) {
					$state['fields_read'] = microtime( true );
				}
				++$state['table'];
				$state['after'] = 0;
				$state['done']  = ! empty( $state['again'] ) || ! isset( $sources[ (int) $state['table'] ] );
				$state['again'] = false;
				continue;
			}
			$row_key        = $source['alias'] . '.' . $source['key'];
			$state['found'] = self::pick( $source, $look, $row_key . ' > %d AND ' . $row_key . ' <= %d', array( (int) $state['after'], (int) $last ), (array) $state['found'] );
			$state['after'] = (int) $last;
			++$state['steps'];
			$took = microtime( true ) - $began;
			if ( self::FIELDS === (int) $state['table'] ) {
				$state['fields_took'] = $took + (float) ( $state['fields_took'] ?? 0 );
			}
			if ( $took < 0.25 ) {
				$state['rows'] = min( 50000, 2 * (int) $state['rows'] );
			} elseif ( $took > 1 ) {
				$state['rows'] = max( 20, intdiv( (int) $state['rows'], 2 ) );
			}
			if ( null !== $spent && $spent() ) {
				break;
			}
		}
		if ( $state['done'] && ! isset( $state['ended'] ) ) {
			$state['ended'] = time();
		}
		return $state;
	}

	/**
	 * Add to a finished search what changed since it began or was last brought up to date: posts made or saved since,
	 * with their fields, and every category and setting (SearchesUses::refresh_uses()). A search whose fields of posts
	 * must be read again comes back unfinished: search_pictures() does that in its steps.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>|null
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	public static function refresh_pictures( array $state ): ?array {
		// Where reading the fields again takes minutes, the search must not be too old each time that ends.
		$old = max( self::TOO_OLD, 20 * (int) ( $state['fields_took'] ?? 0 ) );
		if ( empty( $state['done'] ) || time() - (int) ( $state['ended'] ?? 0 ) > $old ) {
			return null;
		}
		if ( self::fields_again( $state ) ) {
			return array(
				'done'        => false,
				'again'       => true,
				'table'       => self::FIELDS,
				'after'       => 0,
				'fields_took' => 0,
			) + $state;
		}
		$now = self::now();
		if ( null !== $now['seen'] && $now['seen'] === $state['seen'] && $now['since'] - (int) $state['since'] < self::LOOK_AGAIN ) {
			return $state;
		}
		$look = self::look( (array) $state['ids'], (array) $state['files'] );
		foreach ( self::sources( (bool) $state['trash'] ) as $source ) {
			$posts          = NamesUses::BY_POST === $source['of'];
			$where          = $posts ? '( p.post_modified_gmt >= %s OR p.ID > %d )' : '1 = 1';
			$values         = $posts ? array( gmdate( 'Y-m-d H:i:s', (int) $state['since'] - 5 ), (int) $state['top'] ) : array();
			$state['found'] = self::pick( $source, $look, $where, $values, (array) $state['found'] );
			if ( $posts && 'm' === $source['alias'] ) {
				// A field can change without its post: new ones, and every featured picture.
				$state['found'] = self::pick( $source, $look, 'm.meta_id > %d', array( (int) $state['field'] ), (array) $state['found'] );
				$state['found'] = self::pick( $source, $look, "m.meta_key = '_thumbnail_id'", array(), (array) $state['found'] );
			}
		}
		return $now + $state;
	}

	/**
	 * Whether the fields of posts must be read again before the search is relied on. A plugin can change a field that
	 * was there already without saving its post, and nothing on the site tells when. Reading them never takes more
	 * time than what came between.
	 *
	 * @param array<string, mixed> $state State of a finished search.
	 */
	private static function fields_again( array $state ): bool {
		return microtime( true ) - (float) ( $state['fields_read'] ?? 0 ) > max( self::FIELDS_AGAIN, (float) ( $state['fields_took'] ?? 0 ) );
	}

	/**
	 * What a search found (SearchesUses::found_uses()).
	 *
	 * @param array<string, mixed> $state State.
	 * @param int[]                $ids   Attachment IDs asked about.
	 * @param bool                 $still Read what was found again, and leave out what no longer uses them.
	 * @return array<int, list<SiteUse>>
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	public static function found_pictures( array $state, array $ids, bool $still ): array {
		$found = array_intersect_key( (array) ( $state['found'] ?? array() ), array_fill_keys( self::ids( $ids ), true ) );
		if ( $still && array() !== $found ) {
			$owners = array();
			foreach ( $found as $users ) {
				foreach ( array_keys( $users ) as $user ) {
					list( $of, $key )      = explode( ' ', $user, 2 );
					$owners[ $of ][ $key ] = $key;
				}
			}
			$look  = self::look( array_values( array_intersect( (array) $state['ids'], array_keys( $found ) ) ), array_intersect( (array) $state['files'], array_keys( $found ) ) );
			$found = array();
			foreach ( self::sources( (bool) $state['trash'] ) as $source ) {
				foreach ( array_chunk( array_values( $owners[ $source['of'] ] ?? array() ), self::ROWS ) as $chunk ) {
					$found = self::pick( $source, $look, $source['owner'] . ' IN ( ' . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ' )', $chunk, $found );
				}
			}
		}
		$uses = array();
		foreach ( $found as $picture => $users ) {
			foreach ( array_keys( $users ) as $user ) {
				$uses[ (int) $picture ][ $user ] = explode( ' ', $user, 2 );
			}
		}
		return self::named( $uses );
	}

	/**
	 * What tells later changes apart: the time, the site's own "last change by a person", its newest post and field.
	 *
	 * @return array{since: int, seen: string|null, top: int, field: int}
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	private static function now(): array {
		global $wpdb;
		return array(
			'since' => time(),
			'seen'  => ChangeSignal::stored(),
			'top'   => (int) ( self::query( 'SELECT MAX( ID ) AS id FROM %i', array( $wpdb->posts ) )[0]['id'] ?? 0 ),
			'field' => (int) ( self::query( 'SELECT MAX( meta_id ) AS id FROM %i', array( $wpdb->postmeta ) )[0]['id'] ?? 0 ),
		);
	}

	/**
	 * What to look for to find these pictures.
	 *
	 * @param int[]              $ids   Attachment IDs.
	 * @param array<string, int> $files Other files to look for, each with the ID it counts for.
	 * @return array{ids: array<int, true>, paths: array<string, int>, numbers: list<string>, folders: list<string>, names: array<int|string, true>}
	 * @throws DatabaseUnavailable When their files cannot be read.
	 */
	private static function look( array $ids, array $files = array() ): array {
		$paths = $files + ( array() === $ids ? array() : self::paths( $ids ) );
		$names = array();
		foreach ( array_keys( $paths ) as $path ) {
			// Not basename(): before PHP 8 it can leave out letters of other alphabets at the start of a name.
			$names[ self::plain( (string) substr( (string) strrchr( '/' . $path, '/' ), 1 ) ) ] = true;
		}
		return array(
			'ids'     => array_fill_keys( $ids, true ),
			'paths'   => $paths,
			'numbers' => self::numbers( $ids ),
			'folders' => self::folders( array_map( 'strval', array_keys( $paths ) ) ),
			'names'   => $names,
		);
	}

	/**
	 * Where a picture can be named.
	 *
	 * Each has the query for the rows that may name one, with [value] for the text and [rows] for the part of the
	 * table, the one that reads a text, and the columns of the row's key and of what it belongs to.
	 *
	 * @param bool $trash Whether a post a person moved to the trash counts.
	 * @return list<array{of: string, pick: string, read: string, column: string, tables: list<string>, alias: string, key: string, owner: string}>
	 */
	private static function sources( bool $trash = false ): array {
		global $wpdb;
		$shown  = 'p.post_type NOT IN ( ' . self::NOT_SHOWN . ' ) AND p.post_status NOT IN ( ' . ( $trash ? '' : "'trash', " ) . "'auto-draft' )";
		$fields = 'm.meta_key NOT IN ( ' . NamedPictures::NOT_READ . " ) AND m.meta_key NOT LIKE '\\_menu\\_item\\_%%' AND m.meta_key NOT LIKE '\\_stagebridge%%' AND m.meta_key NOT LIKE '\\_wp\\_trash%%'";
		return array(
			array(
				'of'     => NamesUses::BY_POST,
				'pick'   => "SELECT p.ID AS id, p.ID AS owner, p.post_status AS status, '' AS name, LENGTH( [value] ) AS bytes FROM %i p WHERE [rows] AND $shown AND ( [needles] )",
				'read'   => 'SELECT p.ID AS id, [value] AS value FROM %i p WHERE p.ID IN ( [ids] )',
				'column' => "CONCAT( p.post_content, '\n', p.post_excerpt )",
				'tables' => array( $wpdb->posts ),
				'alias'  => 'p',
				'key'    => 'ID',
				'owner'  => 'p.ID',
			),
			array(
				'of'     => NamesUses::BY_POST,
				'pick'   => "SELECT m.meta_id AS id, p.ID AS owner, p.post_status AS status, m.meta_key AS name, LENGTH( [value] ) AS bytes FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE [rows] AND $shown AND $fields AND ( [needles] )",
				'read'   => 'SELECT m.meta_id AS id, [value] AS value FROM %i m WHERE m.meta_id IN ( [ids] )',
				'column' => 'm.meta_value',
				'tables' => array( $wpdb->postmeta, $wpdb->posts ),
				'alias'  => 'm',
				'key'    => 'meta_id',
				'owner'  => 'm.post_id',
			),
			array(
				'of'     => NamesUses::BY_TERM,
				'pick'   => "SELECT t.term_taxonomy_id AS id, t.term_id AS owner, '' AS name, LENGTH( [value] ) AS bytes FROM %i t WHERE [rows] AND ( [needles] )",
				'read'   => 'SELECT t.term_taxonomy_id AS id, [value] AS value FROM %i t WHERE t.term_taxonomy_id IN ( [ids] )',
				'column' => 't.description',
				'tables' => array( $wpdb->term_taxonomy ),
				'alias'  => 't',
				'key'    => 'term_taxonomy_id',
				'owner'  => 't.term_id',
			),
			array(
				'of'     => NamesUses::BY_TERM,
				'pick'   => "SELECT m.meta_id AS id, m.term_id AS owner, m.meta_key AS name, LENGTH( [value] ) AS bytes FROM %i m WHERE [rows] AND $fields AND ( [needles] )",
				'read'   => 'SELECT m.meta_id AS id, [value] AS value FROM %i m WHERE m.meta_id IN ( [ids] )',
				'column' => 'm.meta_value',
				'tables' => array( $wpdb->termmeta ),
				'alias'  => 'm',
				'key'    => 'meta_id',
				'owner'  => 'm.term_id',
			),
			array(
				'of'     => NamesUses::BY_OPTION,
				'pick'   => "SELECT o.option_id AS id, o.option_name AS owner, o.option_name AS name, LENGTH( [value] ) AS bytes FROM %i o WHERE [rows] AND o.option_name NOT LIKE '\\_transient%%' AND o.option_name NOT LIKE '\\_site\\_transient%%' AND o.option_name NOT LIKE 'stagebridge%%' AND o.option_name NOT IN ( 'cron', 'rewrite_rules', 'active_plugins', 'recently_edited' ) AND ( [needles] )",
				'read'   => 'SELECT o.option_id AS id, [value] AS value FROM %i o WHERE o.option_id IN ( [ids] )',
				'column' => 'o.option_value',
				'tables' => array( $wpdb->options ),
				'alias'  => 'o',
				'key'    => 'option_id',
				'owner'  => 'o.option_name',
			),
		);
	}

	/**
	 * Add what names one of the pictures in a part of one table.
	 *
	 * @param array                          $source Where to look (sources()).
	 * @phpstan-param array{of: string, pick: string, read: string, column: string, tables: list<string>, alias: string, key: string, owner: string} $source
	 * @param array                          $look   What to look for (look()).
	 * @phpstan-param array{ids: array<int, true>, paths: array<string, int>, numbers: list<string>, folders: list<string>, names: array<int|string, true>} $look
	 * @param string                         $where  Condition for the part of the table.
	 * @param list<int|string>               $values Its values.
	 * @param array<int, array<string, int>> $found  Found so far: by picture, a BY_ constant with the local key.
	 * @return array<int, array<string, int>>
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	private static function pick( array $source, array $look, string $where, array $values, array $found ): array {
		$of     = $source['of'];
		$column = $source['column'];
		$theme  = 'theme_mods_' . (string) StoredOption::get( 'stylesheet', '' );
		// The part of the table stands before the texts in every query.
		$sql = str_replace( array( '[value]', '[rows]' ), array( $column, $where ), $source['pick'] );
		foreach ( self::holding( $sql, $column, array_merge( $source['tables'], $values ), array_merge( $look['numbers'], $look['folders'] ) ) as $batch ) {
			if ( NamesUses::BY_OPTION === $of ) {
				$batch = array_filter(
					$batch,
					static function ( array $row ) use ( $theme ): bool {
						// Settings of a theme that is not in use show nothing.
						return 0 !== strpos( (string) $row['name'], 'theme_mods_' ) || $theme === $row['name'];
					}
				);
			}
			if ( array() === $batch ) {
				continue;
			}
			$texts = array();
			foreach ( self::rows( str_replace( '[value]', $column, $source['read'] ), array( $source['tables'][0] ), array_keys( $batch ) ) as $row ) {
				if ( NamesUses::BY_OPTION === $of && ContentPolicy::only_a_number( (string) $batch[ (int) $row['id'] ]['name'], (string) $row['value'] ) ) {
					// Thumbnails 150 wide say nothing about picture 150.
					continue;
				}
				if ( self::may_name( (string) $row['value'], $look ) ) {
					$texts[ (int) $row['id'] ] = (string) $row['value'];
				}
			}
			$batch = array_intersect_key( $batch, $texts );
			if ( array() === $batch ) {
				continue;
			}
			$described = '' === (string) reset( $batch )['name'] || NamesUses::BY_OPTION === $of ? array() : self::described( $of, $batch );
			foreach ( $texts as $id => $text ) {
				$from  = $batch[ $id ];
				$named = new NamedPictures();
				if ( '' === (string) $from['name'] ) {
					$named->in_text( $text );
				} elseif ( NamesUses::BY_OPTION === $of ) {
					$named->in_option( (string) $from['name'], $text );
					foreach ( self::is_from_elsewhere( $text ) ? $named->lists() : array() as $place => $numbers ) {
						if ( array() !== array_intersect_key( $numbers, $look['ids'] ) && self::is_about_something_else( array_keys( array_diff_key( $numbers, $look['ids'] ) ) ) ) {
							$named->leave_out( $place );
						}
					}
				} else {
					$named->in_field( (string) $from['name'], $text, isset( $described[ $from['owner'] . ' _' . $from['name'] ] ) );
				}
				$pictures = array_intersect_key( $named->ids(), $look['ids'] ) + array_flip( array_intersect_key( $look['paths'], $named->paths() ) );
				if ( array() !== $pictures && 'trash' === ( $from['status'] ?? '' ) && RemovedPosts::still_stagebridge_s( (int) $from['owner'] ) ) {
					// StageBridge put it there itself.
					continue;
				}
				foreach ( array_keys( $pictures ) as $picture ) {
					// Never a part of them: the ones left out could be the ones that stay.
					$found[ $picture ][ $of . ' ' . $from['owner'] ] = 1;
				}
			}
		}
		return $found;
	}

	/**
	 * Whether a setting reads like something fetched from another site: it holds at least ten addresses, none of them
	 * on this site. Numbers alone cannot tell a maker's entries from forms, people or other things of this site that
	 * are no posts.
	 *
	 * @param string $text Value as stored.
	 */
	private static function is_from_elsewhere( string $text ): bool {
		$count = (int) preg_match_all( '#(?:https?:)?//([a-z0-9][a-z0-9.-]*)#i', str_replace( '\\/', '/', $text ), $found );
		if ( $count < self::OTHERS ) {
			return false;
		}
		$hosts = array_unique( array_map( 'strtolower', $found[1] ) );
		foreach ( array( 'home', 'siteurl' ) as $name ) {
			$own = (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( (string) StoredOption::get( $name, '' ), PHP_URL_HOST ) ) );
			if ( '' === $own ) {
				return false;
			}
			foreach ( $hosts as $host ) {
				// Staging can be a subdomain of live, or beside it.
				if ( 1 === preg_match( '/(^|\.)' . preg_quote( $own, '/' ) . '$/', $host ) || 1 === preg_match( '/\.' . preg_quote( $host, '/' ) . '$/', $own ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Whether a list in a setting is not about this site, told by the other numbers in it: many, fewer than one in ten
	 * of them a picture or file here, and at most half of them anything here. Such are the templates and help articles a
	 * plugin fetches from its maker, with their numbers there. A list that names pages, products or categories of this
	 * site beside its pictures is this site's own. A short list, or one with more pictures, says too little. All of
	 * those keep counting.
	 *
	 * @param int[] $others Numbers in the list besides the pictures looked for.
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	private static function is_about_something_else( array $others ): bool {
		global $wpdb;
		$others   = array_slice( $others, 0, self::OTHERS_READ );
		$pictures = 0;
		$here     = array();
		if ( count( $others ) < self::OTHERS ) {
			return false;
		}
		foreach ( array_chunk( $others, self::ROWS ) as $chunk ) {
			foreach ( self::rows( "SELECT ID AS id, post_type AS type FROM %i WHERE ID IN ( [ids] ) AND post_type <> 'revision'", array( $wpdb->posts ), $chunk ) as $row ) {
				$here[ (int) $row['id'] ] = true;
				$pictures                += 'attachment' === $row['type'] ? 1 : 0;
			}
			foreach ( self::rows( 'SELECT term_id AS id FROM %i WHERE term_id IN ( [ids] )', array( $wpdb->terms ), $chunk ) as $row ) {
				$here[ (int) $row['id'] ] = true;
			}
		}
		return 10 * $pictures < count( $others ) && 2 * count( $here ) <= count( $others );
	}

	/**
	 * Whether a text holds a whole ID or file name looked for, or could in a form that only NamedPictures reads. The
	 * database looks for parts only, and reading a text in full takes ten times as long as this.
	 *
	 * @param string $text Text.
	 * @param array  $look What to look for (look()).
	 * @phpstan-param array{ids: array<int, true>, paths: array<string, int>, numbers: list<string>, folders: list<string>, names: array<int|string, true>} $look
	 */
	private static function may_name( string $text, array $look ): bool {
		if ( isset( $look['names'][''] ) || false !== strpos( $text, '%' ) ) {
			// A name that starts with a letter of another alphabet, or something encoded.
			return true;
		}
		preg_match_all( '/\d+/', $text, $numbers );
		foreach ( $numbers[0] as $number ) {
			if ( isset( $look['ids'][ (int) $number ] ) ) {
				return true;
			}
		}
		// What follows a slash, up to the first character that can be written in more than one way.
		preg_match_all( '#/([A-Za-z0-9._-]+)#', $text, $names );
		foreach ( $names[1] as $name ) {
			// The dot or dash behind it can belong to the sentence.
			if ( isset( $look['names'][ $name ] ) || isset( $look['names'][ rtrim( $name, '._-' ) ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A file name up to its first character that can be written in more than one way.
	 *
	 * @param string $name File name.
	 */
	private static function plain( string $name ): string {
		return substr( $name, 0, strspn( $name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-' ) );
	}

	/**
	 * These uses with the names people know.
	 *
	 * @param array<int, array<string, array{0: string, 1: string}>> $found What uses each picture.
	 * @return array<int, list<SiteUse>>
	 * @throws DatabaseUnavailable When the names cannot be read.
	 */
	private static function named( array $found ): array {
		global $wpdb;
		$owners = array(
			NamesUses::BY_POST => array(),
			NamesUses::BY_TERM => array(),
		);
		foreach ( $found as $users ) {
			foreach ( $users as list( $of, $key ) ) {
				if ( NamesUses::BY_OPTION !== $of ) {
					$owners[ $of ][ (int) $key ] = '';
				}
			}
		}
		foreach ( array(
			NamesUses::BY_POST => array( 'SELECT ID AS id, post_title AS name FROM %i WHERE ID IN ( [ids] )', $wpdb->posts ),
			NamesUses::BY_TERM => array( 'SELECT term_id AS id, name FROM %i WHERE term_id IN ( [ids] )', $wpdb->terms ),
		) as $of => list( $sql, $table ) ) {
			foreach ( array_chunk( array_keys( $owners[ $of ] ), self::ROWS ) as $chunk ) {
				$owners[ $of ] = array_column( self::rows( $sql, array( $table ), $chunk ), 'name', 'id' ) + $owners[ $of ];
			}
		}
		$uses = array();
		foreach ( $found as $picture => $users ) {
			foreach ( $users as list( $of, $key ) ) {
				if ( NamesUses::BY_OPTION !== $of ) {
					$uses[ $picture ][] = self::used( 'shows', $of, array( $key ), (string) $owners[ $of ][ (int) $key ] );
					continue;
				}
				// WordPress keeps the site logo in the settings of the theme too, and changes both together.
				$keys               = 0 === strpos( $key, 'theme_mods_' ) ? array( $key, 'site_logo' ) : array( $key );
				$uses[ $picture ][] = self::used( 'setting', $of, $keys, '' );
			}
		}
		return $uses;
	}

	/**
	 * Fields of these rows that Advanced Custom Fields describes: it stores the key of a field's definition beside
	 * it, under its name with "_" in front. The name of such a field says nothing about it.
	 *
	 * @param string                                           $of    Whose fields: a BY_ constant.
	 * @param non-empty-array<int, array<string, string|null>> $batch Rows with their owner and field name.
	 * @return array<string, true> Owner and name of the describing field.
	 * @throws DatabaseUnavailable When they cannot be read.
	 */
	private static function described( string $of, array $batch ): array {
		global $wpdb;
		list( $table, $column ) = NamesUses::BY_TERM === $of ? array( $wpdb->termmeta, 'term_id' ) : array( $wpdb->postmeta, 'post_id' );
		$rows                   = self::rows( "SELECT %i AS owner, meta_key AS name FROM %i WHERE %i IN ( [ids] ) AND meta_key LIKE '\\_%%' AND meta_value LIKE 'field\\_%%'", array( $column, $table, $column ), array_values( array_unique( array_map( 'intval', array_column( $batch, 'owner' ) ) ) ) );
		$found                  = array();
		foreach ( $rows as $row ) {
			$found[ $row['owner'] . ' ' . $row['name'] ] = true;
		}
		return $found;
	}

	/**
	 * Files of these pictures as portable paths, each with its picture.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array<string, int>
	 * @throws DatabaseUnavailable When they cannot be read.
	 */
	private static function paths( array $ids ): array {
		global $wpdb;
		$paths = array();
		foreach ( array_chunk( $ids, self::ROWS ) as $chunk ) {
			$files = array();
			$sizes = array();
			foreach ( self::rows( "SELECT post_id AS id, meta_key AS name, meta_value AS value FROM %i WHERE post_id IN ( [ids] ) AND meta_key IN ( '_wp_attached_file', '_wp_attachment_metadata' )", array( $wpdb->postmeta ), $chunk ) as $row ) {
				if ( '_wp_attached_file' === $row['name'] ) {
					$files[ (int) $row['id'] ] = (string) $row['value'];
				} elseif ( is_serialized( (string) $row['value'] ) ) {
					$metadata                  = @unserialize( (string) $row['value'], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- WordPress attachment metadata, which may be broken; objects are disabled.
					$sizes[ (int) $row['id'] ] = is_array( $metadata ) ? $metadata : array();
				}
			}
			foreach ( array_filter( $files ) as $id => $file ) {
				foreach ( GeneratedFiles::media_paths( $file, $sizes[ $id ] ?? array() ) as $path ) {
					$paths[ 'uploads/' . $path ] = $id;
				}
			}
		}
		return $paths;
	}

	/**
	 * What to look for in the database to find these numbers: their first digits when they are many, because the
	 * pictures of one pull follow each other.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return list<string>
	 */
	private static function numbers( array $ids ): array {
		$numbers = array_values( $ids );
		$count   = count( $numbers );
		while ( $count > self::NEEDLES && max( $numbers ) >= 10 ) {
			$shorter = array();
			foreach ( $numbers as $number ) {
				$number             = $number >= 10 ? intdiv( $number, 10 ) : $number;
				$shorter[ $number ] = $number;
			}
			$numbers = array_values( $shorter );
			$count   = count( $numbers );
		}
		return array_map( 'strval', $numbers );
	}

	/**
	 * What to look for in the database to find these files: their folder, as an address, inside JSON and encoded. A
	 * file at the top of the uploads folder is looked for by its name. Both only up to the first character that can
	 * be written in more than one way. When that makes too many texts, only what several of them begin with is
	 * looked for, down to the uploads folder itself.
	 *
	 * @param string[] $paths Portable paths.
	 * @return list<string>
	 */
	private static function folders( array $paths ): array {
		$starts = array();
		foreach ( $paths as $path ) {
			$folder = dirname( $path );
			$inside = 'uploads' === $folder ? $path : $folder . '/';
			$start  = array();
			foreach ( explode( '/', substr( $inside, 8 ) ) as $part ) {
				$start[] = self::plain( $part );
				if ( self::plain( $part ) !== $part ) {
					break;
				}
			}
			$starts[ 'uploads/' . implode( '/', $start ) ] = true;
		}
		if ( array() === $starts ) {
			return array();
		}
		foreach ( array( PHP_INT_MAX, 32, 20, 15, 12 ) as $length ) {
			$short = array();
			foreach ( array_keys( $starts ) as $start ) {
				$short[ substr( $start, 0, $length ) ] = true;
			}
			if ( 4 * count( $short ) <= self::FOLDERS ) {
				$needles = array();
				foreach ( array_keys( $short ) as $start ) {
					foreach ( array( '/', '\\/', '%2F', '%2f' ) as $slash ) {
						$needles[] = str_replace( '/', $slash, $start );
					}
				}
				return $needles;
			}
		}
		return array( 'uploads' );
	}

	/**
	 * The rows that hold one of these texts, by ID, in batches of a bounded size.
	 *
	 * @param string           $sql     Query with [needles] for the condition.
	 * @param string           $column  The text it looks in.
	 * @param list<int|string> $tables  Its tables, then the values that stand before the texts.
	 * @param string[]         $needles Texts.
	 * @return \Generator<int, non-empty-array<int, array<string, string|null>>>
	 * @throws DatabaseUnavailable When the site cannot be read.
	 */
	private static function holding( string $sql, string $column, array $tables, array $needles ): \Generator {
		$seen = array();
		foreach ( array_chunk( $needles, 50 ) as $chunk ) {
			// Compared byte by byte: faster than by the rules of a language, and an address has no other spelling.
			$where = implode( ' OR ', array_fill( 0, count( $chunk ), 'LOCATE( %s, CAST( ' . $column . ' AS BINARY ) ) > 0' ) );
			$batch = array();
			$bytes = 0;
			foreach ( self::query( str_replace( '[needles]', $where, $sql ), array_merge( $tables, $chunk ) ) as $row ) {
				$id = (int) $row['id'];
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				if ( array() !== $batch && ( $bytes + (int) $row['bytes'] > self::BYTES || count( $batch ) >= self::ROWS ) ) {
					yield $batch;
					$batch = array();
					$bytes = 0;
				}
				$batch[ $id ] = $row;
				$bytes       += (int) $row['bytes'];
			}
			if ( array() !== $batch ) {
				yield $batch;
			}
		}
	}

	/**
	 * One use.
	 *
	 * @param string   $how  How it is used.
	 * @param string   $of   A BY_ constant.
	 * @param string[] $keys Local keys the user may have.
	 * @param string   $name Its name.
	 * @return SiteUse
	 */
	private static function used( string $how, string $of, array $keys, string $name ): array {
		return array(
			'as'   => $how,
			'of'   => $of,
			'keys' => $keys,
			'name' => $name,
		);
	}

	/**
	 * Valid IDs, each once.
	 *
	 * @param mixed[] $ids IDs.
	 * @return list<int>
	 */
	private static function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Rows of one query over a list.
	 *
	 * @param string           $sql    Query with %i for each table or column and [ids] or [texts] for the list.
	 * @param string[]         $tables Tables and columns, in the order of the query.
	 * @param list<int|string> $values The list, never empty.
	 * @return list<array<string, string|null>>
	 * @throws DatabaseUnavailable When the read fails.
	 */
	private static function rows( string $sql, array $tables, array $values ): array {
		$sql = str_replace( array( '[ids]', '[texts]' ), array( implode( ', ', array_fill( 0, count( $values ), '%d' ) ), implode( ', ', array_fill( 0, count( $values ), '%s' ) ) ), $sql );
		return self::query( $sql, array_merge( $tables, $values ) );
	}

	/**
	 * Rows of one prepared query.
	 *
	 * @param string           $sql    Query.
	 * @param list<int|string> $values Its values.
	 * @return list<array<string, string|null>>
	 * @throws DatabaseUnavailable When the read fails.
	 */
	private static function query( string $sql, array $values ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed queries of this class, identifiers and values prepared here.
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			throw new DatabaseUnavailable( 'What uses a page or picture could not be read.' );
		}
		return $rows;
	}
}
