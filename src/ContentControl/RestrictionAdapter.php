<?php
/**
 * Content Control rules.
 *
 * @package StageBridge
 */

namespace StageBridge\ContentControl;

use StageBridge\WordPress\Adapters\PluginPostRecords;
use StageBridge\WordPress\Portable;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * A Content Control rule (a "restriction") is a post of the hidden type cc_restriction: its message is
 * the content, on or off is the status and its priority the menu order. Who may see what is the array
 * in the post meta restriction_settings, with the IDs of the pages, posts and terms it protects.
 *
 * Those IDs travel as references. A rule that names an item the receiving site does not have is not
 * written at all (IdReferences): with one item missing it would protect less than it says.
 *
 * Read in Content Control 2.7.6: classes/Controllers/PostTypes.php (post type and fields),
 * inc/functions/install.php (the settings), classes/RuleEngine/Rules.php (the names of the rules and
 * what each selects) and classes/Models/RuleEngine/ (the query they are kept in).
 */
final class RestrictionAdapter extends PluginPostRecords {

	public const TYPE = 'content_control_rule';

	public const POST_TYPE = 'cc_restriction';

	/** Main file. Content Control Pro adds to it and needs it. */
	public const PLUGIN = 'content-control/content-control.php';

	public const META_SETTINGS = 'restriction_settings';

	public const META_VERSION = 'data_version';

	/** Data version of a rule without one: Content Control stores it the first time it reads the rule. */
	private const DEFAULT_VERSION = 2;

	/** Settings that hold a page ID, 0 for none. */
	private const PAGES = array( 'replacementPage', 'archiveReplacementPage' );

	/** How deep groups of rules may nest. */
	private const MAX_DEPTH = 20;

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * Content Control's post type.
	 */
	protected function post_type(): string {
		return self::POST_TYPE;
	}

	/**
	 * Main file.
	 *
	 * @return non-empty-list<string>
	 */
	protected static function plugin_files(): array {
		return array( self::PLUGIN );
	}

	/**
	 * Name.
	 */
	protected function plugin_name(): string {
		return 'Content Control';
	}

	/**
	 * Records.
	 */
	protected function records_name(): string {
		return __( 'Content Control rules', 'stagebridge' );
	}

	/**
	 * The plugin on this site, with the version of its rules: 1 until it moved the rules of before 2.0 to posts.
	 *
	 * @return array<string, string>
	 */
	public function platform(): array {
		$versions = get_option( 'content_control_data_versioning', array() );
		return array( 'rules' => (string) ( is_array( $versions ) && is_scalar( $versions['restrictions'] ?? null ) ? $versions['restrictions'] : self::DEFAULT_VERSION ) ) + parent::platform();
	}

	/**
	 * On on both sites, with the rules kept the same way.
	 *
	 * @param array<string, string> $source Platform of the source site.
	 */
	public function requirement( array $source ): ?string {
		$requirement = parent::requirement( $source );
		if ( null === $requirement && ( $source['rules'] ?? '' ) !== $this->platform()['rules'] ) {
			return __( 'Content Control rules are not copied, because one of the sites still keeps its rules the way Content Control did before version 2. Open Content Control on that site and let it finish its own upgrade, then check again.', 'stagebridge' );
		}
		return $requirement;
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param array<string, list<string>> $pending Waiting references, none for rules.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Post $post, array $pending ): array {
		unset( $pending );
		$version = get_post_meta( $post->ID, self::META_VERSION, true );
		return array(
			'data_version' => is_scalar( $version ) && (int) $version > 0 ? (int) $version : self::DEFAULT_VERSION,
			'description'  => $post->post_excerpt,
			'message'      => $post->post_content,
			'priority'     => (int) $post->menu_order,
			'settings'     => $this->translate( get_post_meta( $post->ID, self::META_SETTINGS, true ), true ),
			'status'       => $post->post_status,
			'title'        => $post->post_title,
		);
	}

	/**
	 * Write a rule. Its items are matched first, so nothing is saved when one is not here.
	 *
	 * The settings go in with the row, so a rule is never on for a moment without them: Content Control
	 * reads a rule without conditions as one for all content.
	 *
	 * @param \WP_Post|null        $existing     Rule to replace.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Unused: a rule never waits for a reference.
	 * @param string               $operation_id Operation ID.
	 */
	protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int {
		unset( $unresolved );
		$settings = $this->translate( $payload['settings'] ?? array(), false );
		$fields   = array(
			'post_status'  => (string) ( $payload['status'] ?? 'draft' ),
			'post_title'   => (string) ( $payload['title'] ?? '' ),
			'post_content' => (string) ( $payload['message'] ?? '' ),
			'post_excerpt' => (string) ( $payload['description'] ?? '' ),
			'menu_order'   => (int) ( $payload['priority'] ?? 0 ),
		);
		if ( null === $existing ) {
			// Off until its settings are there.
			$id = $this->save_record( array( 'post_status' => 'draft' ) + $fields, null, $operation_id );
		} else {
			$id = $existing->ID;
		}
		if ( get_post_meta( $id, self::META_SETTINGS, true ) !== $settings ) {
			update_post_meta( $id, self::META_SETTINGS, wp_slash( $settings ) );
		}
		update_post_meta( $id, self::META_VERSION, (int) ( $payload['data_version'] ?? self::DEFAULT_VERSION ) );
		return $this->save_record( $fields, get_post( $id ), $operation_id );
	}

	/**
	 * A rule's settings with the IDs in them as references, or back.
	 *
	 * @param mixed $settings Settings.
	 * @param bool  $export   Whether to export this site's IDs. Import markers otherwise.
	 * @return array<mixed>
	 */
	private function translate( $settings, bool $export ): array {
		if ( ! is_array( $settings ) || ( $export && ! Portable::is_portable( $settings ) ) ) {
			return array();
		}
		foreach ( self::PAGES as $name ) {
			if ( isset( $settings[ $name ] ) ) {
				$settings[ $name ] = $export ? $this->ids->export( $settings[ $name ], false ) : (int) ( $this->ids->import( $settings[ $name ] )[0] ?? 0 );
			}
		}
		if ( isset( $settings['conditions'] ) && is_array( $settings['conditions'] ) ) {
			$settings['conditions'] = $this->query( $settings['conditions'], $export, 0 );
		}
		return $settings;
	}

	/**
	 * A query: rules and groups of rules, each group with a query of its own.
	 *
	 * @param array<mixed> $query  Query.
	 * @param bool         $export Direction.
	 * @param int          $depth  Depth.
	 * @return array<mixed>
	 */
	private function query( array $query, bool $export, int $depth ): array {
		foreach ( $depth < self::MAX_DEPTH && is_array( $query['items'] ?? null ) ? $query['items'] : array() as $index => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( is_array( $item['query'] ?? null ) ) {
				$query['items'][ $index ]['query'] = $this->query( $item['query'], $export, $depth + 1 );
				continue;
			}
			$term = self::selects_terms( (string) ( $item['name'] ?? '' ) );
			if ( null === $term || ! is_array( $item['options'] ?? null ) || ! isset( $item['options']['selected'] ) ) {
				continue;
			}
			$selected                                        = $item['options']['selected'];
			$query['items'][ $index ]['options']['selected'] = $export ? $this->ids->export( $selected, $term ) : self::stored( (string) $item['name'], $this->ids->import( $selected ) );
		}
		return $query;
	}

	/**
	 * IDs as Content Control stores them for a rule: text for the rules a person types IDs in, a list otherwise.
	 *
	 * @param string $name Rule name.
	 * @param int[]  $ids  IDs.
	 * @return list<int>|string
	 */
	private static function stored( string $name, array $ids ) {
		return 1 === preg_match( '/_with_id$/', $name ) ? implode( ',', $ids ) : array_values( $ids );
	}

	/**
	 * Whether a rule selects terms (true), posts (false) or nothing by ID (null), from its name (Rules.php).
	 *
	 * @param string $name Rule name.
	 */
	private static function selects_terms( string $name ): ?bool {
		if ( 1 === preg_match( '/^content_is_(?:(?:selected|child_of|ancestor_of)_tax_.+|tax_.+_with_id)$/', $name ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^content_is_(?:(?:selected|child_of|ancestor_of)_.+|.+_with_id)$/', $name ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^content_is_.+_with_template$/', $name ) ) {
			return null;
		}
		return 1 === preg_match( '/^content_is_.+_with_.+$/', $name ) ? true : null;
	}

	/**
	 * What to know before a rule is copied.
	 *
	 * @param string $local_key Post ID.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		$post = $this->load( $local_key );
		return null === $post ? array() : array(
			'publish' === $post->post_status
				? __( 'This rule decides who can see your content. After it is copied, open one of the protected pages while logged out to check it.', 'stagebridge' )
				: __( 'This rule is switched off, so it protects nothing on the receiving site.', 'stagebridge' ),
		);
	}

	/**
	 * Content Control reads its rules from the posts: nothing to rebuild.
	 *
	 * @param string[] $local_keys Post IDs written or removed.
	 */
	public function regenerate( array $local_keys ): void {
	}

	/**
	 * Kind of the rows.
	 */
	public function type_label(): string {
		return __( 'Content Control rule', 'stagebridge' );
	}

	/**
	 * Field labels.
	 *
	 * @return array<string, string>
	 */
	public function field_labels(): array {
		return array(
			'title'        => __( 'Title', 'stagebridge' ),
			'status'       => __( 'On or off', 'stagebridge' ),
			'settings'     => __( 'Who can see what', 'stagebridge' ),
			'message'      => __( 'Message', 'stagebridge' ),
			'description'  => __( 'Description', 'stagebridge' ),
			'priority'     => __( 'Priority', 'stagebridge' ),
			'data_version' => __( 'Data version', 'stagebridge' ),
		);
	}
}
