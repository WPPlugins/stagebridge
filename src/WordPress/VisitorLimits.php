<?php
/**
 * Pages that a members plugin keeps from visitors.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\Answered;

defined( 'ABSPATH' ) || exit;

/**
 * StageBridge does not copy the limits of these plugins, so a page limited on staging only is open to everyone on live
 * after a pull. The review asks here which pages that is. Read only, one question per active plugin.
 *
 * Content Control is not here: its rules are copied (ContentControl\RestrictionAdapter). Each plugin is known by where it
 * keeps its limits, read in Members 3.3.8, Ultimate Member 2.14.4, Restrict Content 4.0.8, User Access Manager 2.3.23,
 * Simple Membership 4.9.5 and Paid Memberships Pro 3.2.2. "Has a field StageBridge does not know" would not do: Ultimate
 * Member writes its field on every page a person saves.
 */
final class VisitorLimits {

	/** Names by plugin folder. */
	private const PLUGINS = array(
		'members'              => 'Members',
		'ultimate-member'      => 'Ultimate Member',
		'restrict-content'     => 'Restrict Content (Kadence Memberships)',
		'user-access-manager'  => 'User Access Manager',
		'simple-membership'    => 'Simple Membership',
		'paid-memberships-pro' => 'Paid Memberships Pro',
	);

	/** The tables, without the site prefix, in which a plugin keeps its limits by page number, with the columns read here. */
	private const TABLES = array(
		'user-access-manager'  => array(
			'uam_accessgroup_to_object' => array( 'object_id', 'general_object_type', 'group_id', 'group_type' ),
			'uam_accessgroups'          => array( 'id', 'read_access' ),
		),
		'simple-membership'    => array( 'swpm_membership_tbl' => array( 'id', 'page_list', 'post_list', 'custom_post_list', 'category_list' ) ),
		'paid-memberships-pro' => array(
			'pmpro_memberships_pages'      => array( 'page_id' ),
			'pmpro_memberships_categories' => array( 'category_id' ),
		),
	);

	/** Post fields that hold a limit. */
	private const FIELDS = array(
		'members'          => array( '_members_access_role' ),
		'ultimate-member'  => array( 'um_content_restriction' ),
		'restrict-content' => array( 'rcp_subscription_level', 'rcp_access_level', 'rcp_user_level', '_is_paid', 'rcUserLevel' ),
	);

	/** Fields of a category, tag or other term that hold a limit on all that is in it. Members has none. */
	private const TERM_FIELDS = array(
		'ultimate-member'  => 'um_content_restriction',
		'restrict-content' => 'rcp_restricted_meta',
	);

	/**
	 * Which of some posts of the current site visitors can open, but for a limit of a members plugin.
	 *
	 * A draft, a private post and one with a password are left out: WordPress itself keeps those closed on live too.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, string> Name of the plugin by post ID.
	 */
	public static function of( array $ids ): array {
		global $wpdb;
		$plugins = self::active();
		$found   = array();
		$tables  = array();
		foreach ( array() === $ids ? array() : array_intersect( $plugins, array_keys( self::TABLES ) ) as $folder ) {
			$tables[ $folder ] = self::by_table( $folder );
		}
		foreach ( array() === $plugins ? array() : array_chunk( $ids, 500 ) as $chunk ) {
			$open = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One question for a whole review.
				$wpdb->prepare(
					'SELECT ID FROM %i WHERE post_status IN (\'publish\', \'future\') AND post_password = \'\' AND ID IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are generated.
					array_merge( array( $wpdb->posts ), $chunk )
				)
			);
			Answered::check( $wpdb );
			$open = array_map( 'intval', $open );
			foreach ( array() === $open ? array() : $plugins as $folder ) {
				foreach ( array_intersect( $open, isset( self::FIELDS[ $folder ] ) ? self::by_field( $folder, $open ) : $tables[ $folder ] ) as $id ) {
					$found[ $id ] = $found[ $id ] ?? self::PLUGINS[ $folder ];
				}
			}
		}
		return $found;
	}

	/**
	 * What some posts of the current site are in, where a plugin may limit them all: categories and other terms, the terms
	 * just above those and further up, and the pages above a page. Drafts and the like are left out as in of().
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, array{id: int, type: string, terms: list<int>, parents: list<int>, above: list<int>, pages: list<int>}>
	 */
	public static function places( array $ids ): array {
		global $wpdb;
		$places = array();
		$posts  = self::rows( 'SELECT ID, post_type, post_parent FROM %i WHERE post_status IN (\'publish\', \'future\') AND post_password = \'\' AND ID', array( $wpdb->posts ), $ids );
		$terms  = self::rows( 'SELECT r.object_id, t.term_id, t.parent FROM %i r INNER JOIN %i t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id', array( $wpdb->term_relationships, $wpdb->term_taxonomy ), array_column( $posts, 0 ) );
		$pages  = self::up( 'SELECT ID, post_parent FROM %i WHERE ID', $wpdb->posts, array_column( $posts, 2 ) );
		$up     = self::up( 'SELECT term_id, parent FROM %i WHERE term_id', $wpdb->term_taxonomy, array_column( $terms, 2 ) );
		foreach ( $posts as $post ) {
			$places[ (int) $post[0] ] = array(
				'id'      => (int) $post[0],
				'type'    => (string) $post[1],
				'terms'   => array(),
				'parents' => array(),
				'above'   => array(),
				'pages'   => self::chain( (int) $post[2], $pages ),
			);
		}
		foreach ( $terms as $term ) {
			$place            = &$places[ (int) $term[0] ];
			$place['terms'][] = (int) $term[1];
			$chain            = self::chain( (int) $term[2], $up );
			$place['parents'] = array_merge( $place['parents'], array_slice( $chain, 0, 1 ) );
			$place['above']   = array_merge( $place['above'], array_slice( $chain, 1 ) );
			unset( $place );
		}
		return $places;
	}

	/**
	 * The same for some categories or other terms themselves: where something stands that is in one of them and nowhere else.
	 *
	 * @param int[] $ids Term IDs.
	 * @return array<int, array{id: int, type: string, terms: list<int>, parents: list<int>, above: list<int>, pages: list<int>}>
	 */
	public static function term_places( array $ids ): array {
		global $wpdb;
		$places = array();
		$up     = self::up( 'SELECT term_id, parent FROM %i WHERE term_id', $wpdb->term_taxonomy, $ids );
		foreach ( array_unique( $ids ) as $id ) {
			$chain = self::chain( (int) $id, $up );
			if ( array() !== $chain ) {
				$places[ (int) $id ] = array(
					'id'      => 0,
					'type'    => 'post',
					'terms'   => array_slice( $chain, 0, 1 ),
					'parents' => array_slice( $chain, 1, 1 ),
					'above'   => array_slice( $chain, 2 ),
					'pages'   => array(),
				);
			}
		}
		return $places;
	}

	/**
	 * Places of the current site as they arrive on the other one: a page below one in the trash arrives without it.
	 *
	 * @param array<int, array{id: int, type: string, terms: list<int>, parents: list<int>, above: list<int>, pages: list<int>}> $places Places (places()).
	 * @return array<int, array{id: int, type: string, terms: list<int>, parents: list<int>, above: list<int>, pages: list<int>}>
	 */
	public static function arriving( array $places ): array {
		global $wpdb;
		$above   = self::pages_above( $places );
		$trashed = array_fill_keys( array_map( 'intval', array_column( self::rows( 'SELECT ID FROM %i WHERE post_status = \'trash\' AND ID', array( $wpdb->posts ), $above ), 0 ) ), true );
		foreach ( array() === $trashed ? array() : $places as $id => $place ) {
			foreach ( $place['pages'] as $at => $page ) {
				if ( isset( $trashed[ $page ] ) ) {
					$places[ $id ]['pages'] = array_slice( $place['pages'], 0, $at );
					break;
				}
			}
		}
		return $places;
	}

	/**
	 * Pages above some places, each number once: thousands of pages under the same ones would make a list of millions.
	 *
	 * @param array<int, array{id: int, type: string, terms: list<int>, parents: list<int>, above: list<int>, pages: list<int>}> $places Places (places()).
	 * @return list<int>
	 */
	private static function pages_above( array $places ): array {
		$above = array();
		foreach ( $places as $place ) {
			foreach ( $place['pages'] as $page ) {
				$above[ $page ] = $page;
			}
		}
		return array_values( $above );
	}

	/**
	 * Which of some places a plugin of the current site limits through a category or a page above, read as the plugin does.
	 *
	 * Members and User Access Manager close the pages below a page they limit. User Access Manager closes what is in the
	 * categories below a category too, Simple Membership one level down.
	 *
	 * @param array<int, array{id: int, type: string, terms: list<int>, parents: list<int>, above: list<int>, pages: list<int>}> $places Places with the numbers of the current site (places()).
	 * @return array<int, string> Name of the plugin by the key of the place.
	 */
	public static function within( array $places ): array {
		global $wpdb;
		$found = array();
		foreach ( array() === $places ? array() : self::active() as $folder ) {
			$own   = array();
			$pages = array();
			if ( isset( self::TERM_FIELDS[ $folder ] ) ) {
				$terms = array();
				foreach ( self::rows( 'SELECT term_id, meta_value FROM %i WHERE meta_key = %s AND term_id', array( $wpdb->termmeta, self::TERM_FIELDS[ $folder ] ), array_merge( ...array_column( $places, 'terms' ) ) ) as $row ) {
					if ( self::limits( self::TERM_FIELDS[ $folder ], (string) $row[1] ) ) {
						$terms[] = (int) $row[0];
					}
				}
			} else {
				$terms = isset( self::TABLES[ $folder ] ) ? self::by_table( $folder, true ) : array();
			}
			if ( 'ultimate-member' === $folder && array() !== $terms ) {
				// A page with settings of its own does not follow its categories, such as a free lesson.
				$own = array_column( self::rows( 'SELECT post_id FROM %i WHERE meta_key = \'um_content_restriction\' AND meta_value REGEXP \'"_um_custom_access_settings";(b:1|i:1|s:1:"1");\' AND post_id', array( $wpdb->postmeta ), array_column( $places, 'id' ) ), 0 );
			} elseif ( 'user-access-manager' === $folder ) {
				if ( ! self::recursive() ) {
					continue;
				}
				$pages = self::by_table( $folder );
			} elseif ( 'members' === $folder ) {
				$pages = self::pages_above( $places );
				$pages = array() === $pages ? array() : self::by_field( $folder, $pages );
			}
			// Looked up by number: a site can have tens of thousands of limited pages.
			$own   = array_fill_keys( array_map( 'intval', $own ), true );
			$terms = array_fill_keys( $terms, true );
			$pages = array_fill_keys( $pages, true );
			foreach ( $places as $key => $place ) {
				if ( isset( $own[ $place['id'] ] ) || ( 'paid-memberships-pro' === $folder && 'post' !== $place['type'] ) ) {
					continue;
				}
				$in = array_merge( $place['terms'], isset( self::TERM_FIELDS[ $folder ] ) || 'paid-memberships-pro' === $folder ? array() : $place['parents'], 'user-access-manager' === $folder ? $place['above'] : array() );
				if ( array() !== array_intersect_key( array_fill_keys( $in, true ), $terms ) || array() !== array_intersect_key( array_fill_keys( $place['pages'], true ), $pages ) ) {
					$found[ $key ] = $found[ $key ] ?? self::PLUGINS[ $folder ];
				}
			}
		}
		return $found;
	}

	/**
	 * Names of plugins that close something on the current site through a category it is in or a page above it. Leaving
	 * out, moving or removing one of those can open what is below it.
	 *
	 * @return list<string>
	 */
	public static function through(): array {
		global $wpdb;
		$names = array();
		foreach ( self::active() as $folder ) {
			$found = false;
			if ( 'user-access-manager' === $folder && ! self::recursive() ) {
				continue;
			}
			if ( isset( self::TERM_FIELDS[ $folder ] ) ) {
				$values = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta_value FROM %i WHERE meta_key = %s', $wpdb->termmeta, self::TERM_FIELDS[ $folder ] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One question for a whole review.
				Answered::check( $wpdb );
				foreach ( $values as $value ) {
					$found = $found || self::limits( self::TERM_FIELDS[ $folder ], (string) $value );
				}
			} elseif ( isset( self::TABLES[ $folder ] ) ) {
				$found = array() !== self::by_table( $folder, true );
			}
			if ( ! $found && in_array( $folder, array( 'members', 'user-access-manager' ), true ) ) {
				$found = self::has_below( 'members' === $folder ? self::by_field( $folder ) : self::by_table( $folder ) );
			}
			if ( $found ) {
				$names[] = self::PLUGINS[ $folder ];
			}
		}
		return $names;
	}

	/**
	 * Whether one of some posts has a page below it that visitors can open. Asked from the few limited ones on: a list of
	 * everything that has something below it takes seconds on a large site.
	 *
	 * @param int[] $ids Post IDs.
	 */
	private static function has_below( array $ids ): bool {
		global $wpdb;
		// Every page at the top has the parent 0, and a row left over in a table can name a post 0.
		foreach ( array_chunk( array_filter( $ids ), 500 ) as $chunk ) {
			$one = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_parent IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND post_status IN (\'publish\', \'future\') AND post_type <> \'product_variation\' LIMIT 1', array_merge( array( $wpdb->posts ), $chunk ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are generated.
			Answered::check( $wpdb );
			if ( null !== $one ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether User Access Manager closes what is below a page or category it limits. A person can switch that off.
	 */
	private static function recursive(): bool {
		$options = get_option( 'uamAdminOptions' );
		return ! is_array( $options ) || ! in_array( $options['lock_recursive'] ?? true, array( false, 'false', '0', '' ), true );
	}

	/**
	 * Rows of a question about some IDs, 500 at a time.
	 *
	 * @param string $sql  Question up to the column that holds the IDs.
	 * @param array  $args Its values.
	 * @param array  $ids  IDs.
	 * @phpstan-param list<string>    $args
	 * @phpstan-param array<int|string> $ids
	 * @return list<list<string>>
	 */
	private static function rows( string $sql, array $args, array $ids ): array {
		global $wpdb;
		$rows = array();
		foreach ( array_chunk( array_unique( array_filter( array_map( 'intval', $ids ) ) ), 500 ) as $chunk ) {
			$rows = array_merge( $rows, (array) $wpdb->get_results( $wpdb->prepare( $sql . ' IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( $args, $chunk ) ), ARRAY_N ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The questions above, only placeholders are generated.
			Answered::check( $wpdb );
		}
		return $rows;
	}

	/**
	 * What is above some pages or terms, up to the top.
	 *
	 * @param string $sql   Question for the ID and the one above it.
	 * @param string $table Table.
	 * @param array  $ids   Where to start.
	 * @phpstan-param array<int|string> $ids
	 * @return array<int, int> The one above by ID.
	 */
	private static function up( string $sql, string $table, array $ids ): array {
		$up = array();
		while ( array() !== $ids ) {
			$next = array();
			foreach ( self::rows( $sql, array( $table ), $ids ) as $row ) {
				$up[ (int) $row[0] ] = (int) $row[1];
				$next[]              = (int) $row[1];
			}
			$ids = array_diff( $next, array_keys( $up ) );
		}
		return $up;
	}

	/**
	 * One ID and all above it.
	 *
	 * @param int             $id ID, 0 for none.
	 * @param array<int, int> $up What up() found.
	 * @return list<int>
	 */
	private static function chain( int $id, array $up ): array {
		$chain = array();
		while ( isset( $up[ $id ] ) && ! in_array( $id, $chain, true ) ) {
			$chain[] = $id;
			$id      = $up[ $id ];
		}
		return $chain;
	}

	/**
	 * Which of some posts of the current site are variations, which visitors see on their product. No plugin above limits a
	 * variation by its own number, so the limit of the product is the one that counts.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, int> Product by variation.
	 */
	public static function products( array $ids ): array {
		global $wpdb;
		$products = array();
		foreach ( array() === $ids || array() === self::active() ? array() : array_chunk( $ids, 500 ) as $chunk ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One question for a whole review.
				$wpdb->prepare(
					'SELECT ID, post_parent FROM %i WHERE post_type = \'product_variation\' AND post_parent > 0 AND ID IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are generated.
					array_merge( array( $wpdb->posts ), $chunk )
				),
				ARRAY_A
			);
			Answered::check( $wpdb );
			foreach ( (array) $rows as $row ) {
				$products[ (int) $row['ID'] ] = (int) $row['post_parent'];
			}
		}
		return $products;
	}

	/**
	 * Names of active plugins whose limits cannot be read here: an older or newer version keeps them in another way.
	 *
	 * @return list<string>
	 */
	public static function unread(): array {
		$names = array();
		foreach ( array_intersect( self::active(), array_keys( self::TABLES ) ) as $folder ) {
			if ( ! self::readable( $folder ) ) {
				$names[] = self::PLUGINS[ $folder ];
			}
		}
		return $names;
	}

	/**
	 * Names of plugins that arrive with a table of limits, which names pages by the numbers they have on this site.
	 *
	 * @param string[] $packages Plugins whose tables come along (plugins/folder).
	 * @return list<string>
	 */
	public static function numbered( array $packages ): array {
		$names = array();
		foreach ( array_keys( self::TABLES ) as $folder ) {
			if ( in_array( 'plugins/' . $folder, $packages, true ) && ( array() !== self::by_table( $folder ) || array() !== self::by_table( $folder, true ) ) ) {
				$names[] = self::PLUGINS[ $folder ];
			}
		}
		return $names;
	}

	/**
	 * Folders of the plugins that limit pages on this site now.
	 *
	 * @return list<string>
	 */
	public static function active(): array {
		$active = array();
		foreach ( (array) Answered::by( static fn() => get_option( 'active_plugins', array() ) ) as $file ) {
			$active[] = is_string( $file ) ? explode( '/', $file )[0] : '';
		}
		$active  = array_values( array_intersect( array_keys( self::PLUGINS ), $active ) );
		$members = get_option( 'members_settings' );
		// Members can be used for roles alone, with its limits on pages switched off.
		return is_array( $members ) && empty( $members['content_permissions'] ?? true ) ? array_values( array_diff( $active, array( 'members' ) ) ) : $active;
	}

	/**
	 * Posts whose fields of a plugin hold a limit.
	 *
	 * @param string     $folder Plugin.
	 * @param int[]|null $ids    Post IDs, null for all of the site.
	 * @return list<int>
	 */
	private static function by_field( string $folder, ?array $ids = null ): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One question for a whole review, past other plugins' filters.
			$wpdb->prepare(
				'SELECT post_id, meta_key, meta_value FROM %i WHERE ' . ( null === $ids ? '' : 'post_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND ' ) . 'meta_key IN (' . implode( ', ', array_fill( 0, count( self::FIELDS[ $folder ] ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are generated.
				array_merge( array( $wpdb->postmeta ), $ids ?? array(), self::FIELDS[ $folder ] )
			),
			ARRAY_A
		);
		Answered::check( $wpdb );
		$found = array();
		foreach ( (array) $rows as $row ) {
			if ( self::limits( (string) $row['meta_key'], (string) $row['meta_value'] ) ) {
				$found[] = (int) $row['post_id'];
			}
		}
		return $found;
	}

	/**
	 * Whether a field, as it is stored, keeps visitors out. Never unserialized: only what it says is looked at.
	 *
	 * @param string $key   Field.
	 * @param string $value Stored value.
	 */
	private static function limits( string $key, string $value ): bool {
		if ( 'um_content_restriction' === $key ) {
			// Its own switch is on, and it is for signed in people (2). 0 is everyone, 1 is only visitors.
			return 1 === preg_match( '/"_um_custom_access_settings";(?:b:1|i:1|s:1:"1");/', $value ) && 1 === preg_match( '/"_um_accessible";(?:i:2|s:1:"2");/', $value );
		}
		if ( in_array( $key, array( 'rcp_user_level', 'rcUserLevel', 'rcp_access_level' ), true ) ) {
			return 1 !== preg_match( '/^(?:|none|all|a:0:\{\}|a:1:\{i:0;s:3:"all";\})$/i', $value );
		}
		return ! in_array( $value, array( '', '0', 'a:0:{}', 'a:1:{s:12:"access_level";s:4:"None";}' ), true );
	}

	/**
	 * Whether the tables of a plugin are here, with the columns that are read. Asking for others would be an error that
	 * stops every check of the site.
	 *
	 * @param string $folder Plugin.
	 */
	private static function readable( string $folder ): bool {
		global $wpdb;
		foreach ( self::TABLES[ $folder ] as $name => $columns ) {
			$table = $wpdb->prefix . $name;
			$there = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Another plugin's table.
			Answered::check( $wpdb );
			if ( null === $there ) {
				return false;
			}
			$has = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
			Answered::check( $wpdb );
			if ( array() !== array_diff( $columns, array_map( 'strtolower', $has ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Posts, or categories and other terms, that the table of a plugin limits. Only a site that uses the plugin has many, so all.
	 *
	 * @param string $folder Plugin.
	 * @param bool   $terms  Whether to ask for terms.
	 * @return list<int>
	 */
	private static function by_table( string $folder, bool $terms = false ): array {
		global $wpdb;
		if ( ! self::readable( $folder ) ) {
			return array();
		}
		$table = $wpdb->prefix . array_keys( self::TABLES[ $folder ] )[0];
		if ( 'user-access-manager' === $folder ) {
			// A group can limit editing alone.
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT o.object_id FROM %i o LEFT JOIN %i g ON g.ID = o.group_id AND o.group_type = \'UserGroup\' WHERE o.general_object_type = %s AND ( g.ID IS NULL OR g.read_access <> \'all\' )', $table, $wpdb->prefix . 'uam_accessgroups', $terms ? '_term_' : '_post_' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		} elseif ( 'paid-memberships-pro' === $folder ) {
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i', $terms ? 'category_id' : 'page_id', $terms ? $wpdb->prefix . 'pmpro_memberships_categories' : $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		} else {
			// Level 1 stands for "protected", with a list of page numbers for each kind.
			$lists = $wpdb->get_row( $wpdb->prepare( 'SELECT page_list, post_list, custom_post_list, category_list FROM %i WHERE id = 1', $table ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
			preg_match_all( '/i:\d+;(?:i:|s:\d+:")(\d+)/', implode( ' ', $terms ? array_slice( (array) $lists, 3 ) : array_slice( (array) $lists, 0, 3 ) ), $found );
			$ids = $found[1];
		}
		Answered::check( $wpdb );
		return array_values( array_map( 'intval', $ids ) );
	}
}
