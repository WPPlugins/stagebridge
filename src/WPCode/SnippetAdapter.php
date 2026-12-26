<?php
/**
 * WPCode snippets.
 *
 * @package StageBridge
 */

namespace StageBridge\WPCode;

use StageBridge\WordPress\Adapters\IdReferences;
use StageBridge\WordPress\Adapters\PluginPostRecords;
use StageBridge\WordPress\CodeSecrets;
use StageBridge\WordPress\ContentPolicy;
use StageBridge\WordPress\Portable;
use StageBridge\WordPress\StagingValues;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * A WPCode snippet is a post of the hidden type wpcode: the code is its content, on or off is its
 * status, and its kind of code, place on the page and tags are terms of three hidden taxonomies.
 * All of it moves as one item, with its rules and settings. WPCode's cache of the active ones is
 * never copied (Module::local_settings()): each site rebuilds its own (SnippetCache).
 *
 * Read in WPCode Lite 2.4.3: includes/post-type.php (post type, taxonomies and the write gate),
 * includes/class-wpcode-snippet.php (save(), the meta keys) and
 * includes/conditional-logic/class-wpcode-conditional-page.php (the rules that hold IDs).
 */
final class SnippetAdapter extends PluginPostRecords {

	public const TYPE = 'wpcode_snippet';

	public const POST_TYPE = 'wpcode';

	public const CODE_TYPE = 'wpcode_type';

	public const LOCATION = 'wpcode_location';

	public const TAGS = 'wpcode_tags';

	/** Start of every WPCode meta key. */
	public const META_PREFIX = '_wpcode_';

	/** Conditional logic rules, whose values may be IDs. */
	private const RULES = '_wpcode_conditional_logic';

	/** What WPCode notes about a snippet on one site: its last error, its copy in a library account and when it switched it off. */
	private const LOCAL_META = array( '_wpcode_last_error', '_wpcode_cloud_id', '_wpcode_recently_deactivated' );

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * WPCode's post type.
	 */
	protected function post_type(): string {
		return self::POST_TYPE;
	}

	/**
	 * WPCode Lite and WPCode Pro.
	 *
	 * @return non-empty-list<string>
	 */
	protected static function plugin_files(): array {
		return array( 'insert-headers-and-footers/ihaf.php', 'wpcode-premium/wpcode.php' );
	}

	/**
	 * Name.
	 */
	protected function plugin_name(): string {
		return 'WPCode';
	}

	/**
	 * Records.
	 */
	protected function records_name(): string {
		return __( 'WPCode snippets', 'stagebridge' );
	}

	/**
	 * Whether a meta key is one a snippet takes along.
	 *
	 * @param string $key Meta key.
	 */
	public static function carries_meta( string $key ): bool {
		if ( 0 !== strpos( $key, self::META_PREFIX ) ) {
			return false;
		}
		foreach ( self::LOCAL_META as $local ) {
			if ( 0 === strpos( $key, $local ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param array<string, list<string>> $pending Waiting references, none for snippets.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Post $post, array $pending ): array {
		unset( $pending );
		return array(
			'code'      => $post->post_content,
			'code_type' => self::terms( $post->ID, self::CODE_TYPE, 'slugs' ),
			'location'  => self::terms( $post->ID, self::LOCATION, 'slugs' ),
			'rules'     => $this->translate( get_post_meta( $post->ID, self::RULES, true ), true ),
			'settings'  => $this->read_meta( $post->ID, self::setting_keys( $post->ID ) ),
			'status'    => $post->post_status,
			'tags'      => self::terms( $post->ID, self::TAGS, 'names' ),
			'title'     => $post->post_title,
		);
	}

	/**
	 * Write a snippet. Its rules are matched first, so nothing is saved when one names an item not here.
	 *
	 * @param \WP_Post|null        $existing     Snippet to replace.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Unused: a snippet never waits for a reference.
	 * @param string               $operation_id Operation ID.
	 * @throws \RuntimeException When WordPress refuses a term, or a rule names an item this site does not have (MissingRuleTarget).
	 */
	protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int {
		unset( $unresolved );
		$rules = $this->translate( $payload['rules'] ?? array(), false );
		$id    = $this->trusted(
			function () use ( $existing, $payload, $operation_id ): int {
				return $this->save_record(
					array(
						'post_status'  => (string) ( $payload['status'] ?? 'draft' ),
						'post_title'   => (string) ( $payload['title'] ?? '' ),
						'post_content' => (string) ( $payload['code'] ?? '' ),
					),
					$existing,
					$operation_id
				);
			}
		);
		foreach ( array(
			self::CODE_TYPE => 'code_type',
			self::LOCATION  => 'location',
			self::TAGS      => 'tags',
		) as $taxonomy => $field ) {
			$terms  = array_map( 'strval', (array) ( $payload[ $field ] ?? array() ) );
			$result = wp_set_object_terms( $id, $terms, $taxonomy );
			if ( $result instanceof \WP_Error ) {
				throw new \RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
		}
		$settings = is_array( $payload['settings'] ?? null ) ? $payload['settings'] : array();
		$keys     = array_filter( array_map( 'strval', array_keys( $settings ) ), array( self::class, 'carries_meta' ) );
		$this->write_meta( $id, $settings, array_values( array_diff( array_unique( array_merge( $keys, self::setting_keys( $id ) ) ), array( self::RULES ) ) ) );
		if ( array() === $rules ) {
			delete_post_meta( $id, self::RULES );
		} elseif ( get_post_meta( $id, self::RULES, true ) !== $rules ) {
			update_post_meta( $id, self::RULES, wp_slash( $rules ) );
		}
		return $id;
	}

	/**
	 * Trash a snippet, past WPCode's write gate like a write.
	 *
	 * @param \WP_Post $post Post.
	 */
	protected function deactivate( \WP_Post $post ): void {
		$this->trusted(
			function () use ( $post ): int {
				parent::deactivate( $post );
				return (int) $post->ID;
			}
		);
	}

	/**
	 * Run a write WPCode refuses to a user without its own capability (wpcode_block_unauthorized_snippet_writes()),
	 * without the filter that adds rel="noopener" to links in saved content: before WordPress 6.7 it is on, and it
	 * would change links inside code. WPCode takes it off for its own saves too.
	 *
	 * Who may start a job is decided by the capability checks in front of the job runner. The capability
	 * WPCode asks for is one it gives administrators itself, which staging's copy or a background step may lack.
	 *
	 * @param callable(): int $write Write.
	 */
	private function trusted( callable $write ): int {
		$held = array();
		foreach ( array( 'title_save_pre', 'content_save_pre' ) as $hook ) {
			$priority = has_filter( $hook, 'wp_targeted_link_rel' );
			if ( false !== $priority ) {
				remove_filter( $hook, 'wp_targeted_link_rel', (int) $priority );
				$held[ $hook ] = (int) $priority;
			}
		}
		self::taxonomies();
		add_filter( 'wpcode_snippet_save_trusted_context', '__return_true', PHP_INT_MAX );
		try {
			return $write();
		} finally {
			foreach ( $held as $hook => $priority ) {
				if ( false === has_filter( $hook, 'wp_targeted_link_rel' ) ) {
					add_filter( $hook, 'wp_targeted_link_rel', $priority );
				}
			}
			remove_filter( 'wpcode_snippet_save_trusted_context', '__return_true', PHP_INT_MAX );
		}
	}

	/**
	 * Meta keys of a snippet's settings, without its rules.
	 *
	 * @param int $id Post ID.
	 * @return list<string>
	 */
	private static function setting_keys( int $id ): array {
		$keys = array();
		foreach ( array_keys( StagingValues::raw( $id ) ) as $key ) {
			if ( self::RULES !== $key && self::carries_meta( (string) $key ) ) {
				$keys[] = (string) $key;
			}
		}
		sort( $keys, SORT_STRING );
		return $keys;
	}

	/**
	 * WPCode's taxonomies, registered as it registers them where it is switched off: its snippets are
	 * still read for a check and an Undo, and WordPress reads no term of a taxonomy it does not know.
	 */
	private static function taxonomies(): void {
		foreach ( array( self::CODE_TYPE, self::LOCATION, self::TAGS ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				register_taxonomy( $taxonomy, self::POST_TYPE, array( 'public' => false ) );
			}
		}
	}

	/**
	 * Slugs or names of a snippet's terms, sorted.
	 *
	 * @param int    $id       Post ID.
	 * @param string $taxonomy Taxonomy.
	 * @param string $field    slugs or names.
	 * @return list<string>
	 * @throws \RuntimeException When WordPress cannot read them.
	 */
	private static function terms( int $id, string $taxonomy, string $field ): array {
		self::taxonomies();
		$terms = wp_get_object_terms( $id, $taxonomy, array( 'fields' => $field ) );
		if ( ! is_array( $terms ) ) {
			throw new \RuntimeException( 'The terms of a snippet could not be read.' );
		}
		$terms = array_values( array_filter( $terms, 'is_string' ) );
		sort( $terms, SORT_STRING );
		return $terms;
	}

	/**
	 * Conditional logic rules with the IDs in them as references, or back.
	 *
	 * The rules are groups of rows: type, option, relation and value. The values of taxonomy_term are
	 * term IDs, those of post_id post IDs and those of post_author user IDs (the last two are of WPCode Pro).
	 * Users are never copied, so a snippet that names one stays as it is on each site.
	 *
	 * @param mixed $rules  Rules.
	 * @param bool  $export Whether to export this site's IDs. Import markers otherwise.
	 * @return array<mixed>
	 */
	private function translate( $rules, bool $export ): array {
		if ( ! is_array( $rules ) || ( $export && ! Portable::is_portable( $rules ) ) ) {
			return array();
		}
		foreach ( is_array( $rules['groups'] ?? null ) ? $rules['groups'] : array() as $g => $group ) {
			foreach ( is_array( $group ) ? $group : array() as $r => $row ) {
				$option = is_array( $row ) ? (string) ( $row['option'] ?? '' ) : '';
				if ( ! is_array( $row ) || ! isset( $row['value'] ) || ! in_array( $option, array( 'taxonomy_term', 'post_id', 'post_author' ), true ) ) {
					continue;
				}
				if ( 'post_author' === $option ) {
					$value = $export ? IdReferences::not_copied( $row['value'], 'user' ) : $row['value'];
				} elseif ( $export ) {
					$value = $this->ids->export( $row['value'], 'taxonomy_term' === $option );
				} else {
					// As WPCode's form saves them: text.
					$value = array_map( 'strval', $this->ids->import( $row['value'] ) );
				}
				$rules['groups'][ $g ][ $r ]['value'] = $value;
			}
		}
		return $rules;
	}

	/**
	 * Whether the snippet holds what looks like a key or password, in its code or beside it. Its row then starts
	 * unticked, with a note, as a form's does.
	 *
	 * @param string $local_key Post ID.
	 */
	public function looks_secret( string $local_key ): bool {
		$post = $this->load( $local_key );
		return null !== $post && ( CodeSecrets::holds( $post->post_content ) || ContentPolicy::carries_credential( $this->read( $post, array() ) ) );
	}

	/**
	 * What to know before a snippet is copied.
	 *
	 * @param string $local_key Post ID.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		$post = $this->load( $local_key );
		if ( null === $post ) {
			return array();
		}
		$notes = array();
		if ( 'publish' === $post->post_status ) {
			$notes[] = __( 'This snippet is switched on, so its code runs on the receiving site as soon as it is copied.', 'stagebridge' );
		}
		if ( array() === self::terms( $post->ID, self::LOCATION, 'slugs' ) && '' === (string) get_post_meta( $post->ID, '_wpcode_custom_shortcode', true ) ) {
			$notes[] = __( 'If a page shows this snippet with a shortcode that holds its number, change the number on the receiving site: the snippet can have another one there.', 'stagebridge' );
		}
		return $notes;
	}

	/**
	 * WPCode runs its snippets from a cache: rebuild this site's own.
	 *
	 * @param string[] $local_keys Post IDs written or removed.
	 */
	public function regenerate( array $local_keys ): void {
		if ( array() !== $local_keys ) {
			SnippetCache::rebuild();
		}
	}

	/**
	 * Kind of the rows.
	 */
	public function type_label(): string {
		return __( 'WPCode snippet', 'stagebridge' );
	}

	/**
	 * Field labels.
	 *
	 * @return array<string, string>
	 */
	public function field_labels(): array {
		return array(
			'title'     => __( 'Title', 'stagebridge' ),
			'status'    => __( 'On or off', 'stagebridge' ),
			'code'      => __( 'Code', 'stagebridge' ),
			'code_type' => __( 'Kind of code', 'stagebridge' ),
			'location'  => __( 'Where it runs', 'stagebridge' ),
			'rules'     => __( 'Rules', 'stagebridge' ),
			'settings'  => __( 'Settings', 'stagebridge' ),
			'tags'      => __( 'Tags', 'stagebridge' ),
		);
	}
}
