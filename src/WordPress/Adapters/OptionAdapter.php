<?php
/**
 * Selected portable options.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Database\SureOption;
use StageBridge\Kernel\Contracts\NamesOtherResources;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\Kernel\SettingTargets;
use StageBridge\Kernel\Uuid;
use StageBridge\WordPress\ContentPolicy;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\PendingReferences;
use StageBridge\WordPress\Portable;
use StageBridge\WordPress\References;
use StageBridge\WordPress\RewritesPending;
use StageBridge\WordPress\StoredOption;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Site settings from the content policy's allow list, keyed by option name.
 *
 * Secrets, environment values (site URL, home, admin email, indexing) and
 * security settings are never discovered, exported or written, whatever the
 * filters say. Options that hold post or term IDs travel as UUIDs.
 *
 * Payload fields: name and value. Scalar values travel as strings, the way
 * WordPress stores them, so a value read from the cache and one read from the
 * database have the same fingerprint.
 *
 * Values are read and written as stored (StoredOption), never through the
 * filters that change how an option reads: with a current language Polylang
 * shows that language's translation of page_on_front, page_for_posts and
 * default_category, so a filtered read would differ between WP-Cron, REST
 * and admin requests. Writing default_category on a Polylang site makes
 * Polylang create translations of that category for its other languages by
 * itself: those exist only on the destination and are preserved.
 */
final class OptionAdapter implements ResourceAdapter, RewritesPending, \StageBridge\Kernel\Contracts\ReadsCreateTarget, NamesOtherResources, \StageBridge\WordPress\ReadsStoredSettings {

	/**
	 * Last operation applied per option.
	 */
	public const OPERATIONS_OPTION = 'stagebridge_option_ops';

	/**
	 * Namespace of option UUIDs. An option is identified by its name, so every
	 * site derives the same UUID for it without coordination.
	 */
	public const UUID_NAMESPACE = '6f1c3c0e-5b8e-4f43-9a37-1d2f0c9e7b21';

	/**
	 * Options that change rewrite rules.
	 */
	private const REWRITE_OPTIONS = array( 'permalink_structure', 'category_base', 'tag_base' );

	/**
	 * The homepage and the posts page: visitors must be able to open them, and one page is never both.
	 */
	private const COUNTERPARTS = array(
		'page_on_front'  => 'page_for_posts',
		'page_for_posts' => 'page_on_front',
	);

	/**
	 * Settings WordPress clears when the page they name goes to the trash.
	 */
	private const PAGE_OPTIONS = array( 'page_on_front', 'page_for_posts', 'wp_page_for_privacy_policy' );

	/**
	 * The site.
	 *
	 * @var LocalSite
	 */
	private $site;

	/**
	 * Constructor.
	 *
	 * @param LocalSite $site The site.
	 */
	public function __construct( LocalSite $site ) {
		$this->site = $site;
		$site->pending()->register( PendingReferences::KIND_OPTION, $this );
	}

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return 'option';
	}

	/**
	 * An option is one value.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_WHOLE;
	}

	/**
	 * UUID of an option on every site.
	 *
	 * @param string $name Option name.
	 */
	public static function uuid( string $name ): string {
		return Uuid::derive( self::UUID_NAMESPACE, $name );
	}

	/**
	 * Every portable option that exists on this site, mapped to its name based UUID.
	 *
	 * @return \Generator<int, DiscoveredResource>
	 */
	public function discover(): iterable {
		foreach ( array_keys( $this->site->policy()->options() ) as $name ) {
			$payload = $this->payload( $name );
			if ( null !== $payload ) {
				$this->site->references()->map_discovered( self::uuid( $name ), $this->get_type(), $name );
				yield new DiscoveredResource( $name, Fingerprint::of( $payload ) );
			}
		}
	}

	/**
	 * Current fingerprint, or null when the option is missing or not portable.
	 *
	 * @param string $local_key Option name.
	 */
	public function fingerprint( string $local_key ): ?string {
		$payload = $this->payload( $local_key );
		return null === $payload ? null : Fingerprint::of( $payload );
	}

	/**
	 * Field fingerprints.
	 *
	 * @param string $local_key Option name.
	 * @return array<string, string>
	 */
	public function field_fingerprints( string $local_key ): array {
		$payload = $this->payload( $local_key );
		return null === $payload ? array() : Fingerprint::fields( $payload );
	}

	/**
	 * Portable payload.
	 *
	 * @param string $local_key Option name.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the option is missing or not portable.
	 */
	public function export( string $local_key ): array {
		$payload = $this->payload( $local_key );
		if ( null === $payload ) {
			throw new \RuntimeException( sprintf( 'No portable option %s.', $local_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $payload;
	}

	/**
	 * The option itself (ReadsStoredSettings).
	 *
	 * @param string|null $local_key Local key.
	 * @return list<string>
	 */
	public function setting_names( ?string $local_key ): array {
		return null === $local_key ? array() : array( $local_key );
	}

	/**
	 * The option a create of this one would write: apply() writes over one that exists (D2).
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return array{key: string, fingerprint: string|null}|null
	 */
	public function create_target( array $payload ): ?array {
		$name = (string) ( $payload['name'] ?? '' );
		return ! $this->site->policy()->is_portable_option( $name ) || ! $this->exists( $name ) ? null : array(
			'key'         => $name,
			'fingerprint' => $this->fingerprint( $name ),
		);
	}

	/**
	 * Write an option. Idempotent per operation ID.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Option name, or null when new here.
	 * @param array<string, mixed> $payload      Portable payload.
	 * @param string               $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the option is not portable on this site.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		$name = (string) ( $payload['name'] ?? '' );
		if ( ( null !== $local_key && $local_key !== $name ) || self::uuid( $name ) !== $uuid || ! $this->site->policy()->is_portable_option( $name ) ) {
			throw new \InvalidArgumentException( sprintf( 'Option "%s" is not portable on this site.', $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$operations = get_option( self::OPERATIONS_OPTION, array() );
		$operations = is_array( $operations ) ? $operations : array();
		if ( ( $operations[ $name ] ?? '' ) !== $operation_id ) {
			$this->write( $name, $this->site->tokens()->detokenize( $payload['value'] ?? null ) );
			$operations[ $name ] = $operation_id;
			update_option( self::OPERATIONS_OPTION, $operations, false );
		}

		$this->site->references()->map( $uuid, $this->get_type(), $name );
		return $name;
	}

	/**
	 * Delete the option.
	 *
	 * @param string $local_key    Option name.
	 * @param string $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the option is not portable on this site.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		if ( ! $this->site->policy()->is_portable_option( $local_key ) ) {
			throw new \InvalidArgumentException( sprintf( 'Option "%s" is not portable on this site.', $local_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$waiting = $this->site->pending()->waiting_options();
		delete_option( $local_key );
		SureOption::written( $local_key, true );
		$this->site->pending()->set( PendingReferences::KIND_OPTION, $local_key, array(), $waiting );
	}

	/**
	 * Write a waiting option again so references that arrived since are filled in.
	 *
	 * @param string $local_key Option name.
	 */
	public function rewrite_pending( string $local_key ): bool {
		if ( ! $this->site->policy()->is_portable_option( $local_key ) || ! $this->exists( $local_key ) ) {
			return false;
		}
		$pending = $this->site->pending()->get( PendingReferences::KIND_OPTION, $local_key );
		$this->write( $local_key, $this->read( $local_key, $pending ) );
		return true;
	}

	/**
	 * Why this site cannot use the page, picture or category a payload names (SettingTargets), or ''.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 */
	public function target_problem( array $payload ): string {
		$name = (string) ( $payload['name'] ?? '' );
		$uuid = $payload['value'] ?? null;
		if ( array() !== $this->lacks( $payload ) ) {
			return SettingTargets::MISSING;
		}
		if ( ! isset( self::COUNTERPARTS[ $name ] ) || ! is_string( $uuid ) || '' === $uuid ) {
			return '';
		}
		return 'publish' !== get_post_status( (int) $this->local_target( $name, $uuid ) ) ? SettingTargets::UNPUBLISHED : '';
	}

	/**
	 * UUIDs a setting's payload names that are not here.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function lacks( array $payload ): array {
		$name  = (string) ( $payload['name'] ?? '' );
		$lacks = array();
		foreach ( '' === $this->reference( $name ) ? array() : (array) ( $payload['value'] ?? array() ) as $uuid ) {
			if ( is_string( $uuid ) && '' !== $uuid && null === $this->local_target( $name, $uuid ) ) {
				$lacks[] = $uuid;
			}
		}
		return $lacks;
	}

	/**
	 * Names of what a setting names here, by UUID.
	 *
	 * @param string $local_key Option name.
	 * @return array<string, string>
	 */
	public function targets( string $local_key ): array {
		$kind    = $this->reference( $local_key );
		$payload = '' === $kind ? null : $this->payload( $local_key );
		$names   = array();
		foreach ( (array) ( $payload['value'] ?? array() ) as $uuid ) {
			if ( ! is_string( $uuid ) || '' === $uuid ) {
				continue;
			}
			$id             = $this->local_target( $local_key, $uuid );
			$names[ $uuid ] = null === $id ? '' : (string) ( ContentPolicy::REF_TERM === $kind ? get_term_field( 'name', $id, '', 'raw' ) : get_post_field( 'post_title', $id, 'raw' ) );
		}
		return $names;
	}

	/**
	 * Whether a setting that names one resource holds an ID here that cannot be read, such as a page in the trash.
	 *
	 * @param string $local_key Option name.
	 */
	public function points_nowhere( string $local_key ): bool {
		return $this->points( $local_key ) && ContentPolicy::REF_POSTS !== $this->reference( $local_key ) && null === ( $this->payload( $local_key )['value'] ?? null );
	}

	/**
	 * Settings name pages, pictures and categories, which StageBridge carries.
	 *
	 * @param string $local_key Option name.
	 */
	public function opens_uncarried( string $local_key ): string {
		unset( $local_key );
		return '';
	}

	/**
	 * The same (opens_uncarried()).
	 *
	 * @param string $local_key Option name.
	 */
	public function target_is_there( string $local_key ): bool {
		unset( $local_key );
		return false;
	}

	/**
	 * Whether a setting holds the ID of a page, picture or category here.
	 *
	 * @param string $local_key Option name.
	 */
	public function points( string $local_key ): bool {
		if ( '' === $this->reference( $local_key ) || ! $this->site->policy()->is_portable_option( $local_key ) ) {
			return false;
		}
		return ContentPolicy::REF_POSTS === $this->reference( $local_key ) ? array() !== array_filter( (array) StoredOption::get( $local_key ) ) : $this->stored_id( $local_key ) > 0;
	}

	/**
	 * The posts page for the homepage and the other way round, '' for any other setting.
	 *
	 * @param string $local_key Option name.
	 */
	public function counterpart( string $local_key ): string {
		return self::COUNTERPARTS[ $local_key ] ?? '';
	}

	/**
	 * The homepage and the posts page, for the setting that switches this site from its latest posts to a fixed
	 * homepage. The posts page only when one is stored here: that page would show the list of posts instead of its text.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function relies_on( array $payload ): array {
		if ( 'show_on_front' !== ( $payload['name'] ?? '' ) || 'page' !== ( $payload['value'] ?? null ) || 'page' === StoredOption::get( 'show_on_front' ) ) {
			return array();
		}
		$old = $this->stored_id( 'page_for_posts' );
		return $old > 0 && ! in_array( get_post_status( $old ), array( false, 'trash' ), true ) ? array( 'page_on_front', 'page_for_posts' ) : array( 'page_on_front' );
	}

	/**
	 * Whether the homepage and the posts page would be one page here.
	 *
	 * @param array<string, mixed>      $payload     Payload of the one that would be written.
	 * @param array<string, mixed>|null $counterpart Payload the other will have, null when it stays as it is here.
	 */
	public function names_same( array $payload, ?array $counterpart ): bool {
		$name  = (string) ( $payload['name'] ?? '' );
		$uuid  = $payload['value'] ?? null;
		$other = $this->counterpart( $name );
		if ( '' === $other || ! is_string( $uuid ) || '' === $uuid ) {
			return false;
		}
		if ( null !== $counterpart ) {
			return ( $counterpart['value'] ?? null ) === $uuid;
		}
		$id = $this->local_target( $name, $uuid );
		return null !== $id && $this->stored_id( $other ) === $id;
	}

	/**
	 * Pages the settings here name, by "type:local key" (NamesOtherResources).
	 *
	 * @return array<string, list<string>> Option names.
	 */
	public function named_pages(): array {
		$pages = array();
		foreach ( self::PAGE_OPTIONS as $name ) {
			$id = $this->site->policy()->is_portable_option( $name ) ? $this->stored_id( $name ) : 0;
			if ( $id > 0 ) {
				$pages[ References::TYPE_POST . ':' . $id ][] = $name;
			}
		}
		return $pages;
	}

	/**
	 * Kind of reference a setting holds, '' when it holds none.
	 *
	 * @param string $name Option name.
	 */
	private function reference( string $name ): string {
		$kind = $this->site->policy()->options()[ $name ] ?? ContentPolicy::REF_NONE;
		return in_array( $kind, array( ContentPolicy::REF_POST, ContentPolicy::REF_POSTS, ContentPolicy::REF_TERM ), true ) ? $kind : '';
	}

	/**
	 * Local ID of what a setting's payload names, null when it is not here.
	 *
	 * @param string $name Option name.
	 * @param string $uuid UUID.
	 */
	private function local_target( string $name, string $uuid ): ?int {
		return ContentPolicy::REF_TERM === $this->reference( $name ) ? $this->site->references()->local_term( $uuid ) : $this->site->references()->local_post( $uuid );
	}

	/**
	 * The ID a setting holds here as stored, 0 for none.
	 *
	 * @param string $name Option name.
	 */
	private function stored_id( string $name ): int {
		$value = StoredOption::get( $name );
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Payload with URL tokens, or null when the option is missing or not portable.
	 *
	 * @param string $name Option name.
	 * @return array{name: string, value: mixed}|null
	 */
	private function payload( string $name ): ?array {
		if ( ! $this->site->policy()->is_portable_option( $name ) || ! $this->exists( $name ) || ! Portable::is_portable( StoredOption::get( $name ) ) ) {
			return null;
		}
		$pending = $this->site->pending()->get( PendingReferences::KIND_OPTION, $name );
		return array(
			'name'  => $name,
			'value' => $this->site->tokens()->tokenize( $this->read( $name, $pending ) ),
		);
	}

	/**
	 * Portable value: references as UUIDs, scalars as stored strings.
	 *
	 * @param string                      $name    Option name.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return mixed
	 */
	private function read( string $name, array $pending ) {
		$value = StoredOption::get( $name );

		switch ( $this->site->policy()->options()[ $name ] ?? ContentPolicy::REF_NONE ) {
			case ContentPolicy::REF_POST:
				return $this->site->post_ref( is_numeric( $value ) ? (int) $value : 0, $pending, 'value' );
			case ContentPolicy::REF_TERM:
				return $this->site->term_ref( is_numeric( $value ) ? (int) $value : 0, $pending, 'value' );
			case ContentPolicy::REF_POSTS:
				$uuids = $pending['value'] ?? array();
				foreach ( is_array( $value ) ? $value : array() as $id ) {
					$uuid = is_numeric( $id ) ? $this->site->references()->post_uuid( (int) $id ) : null;
					if ( null !== $uuid ) {
						$uuids[] = $uuid;
					}
				}
				$uuids = array_values( array_unique( $uuids ) );
				sort( $uuids, SORT_STRING );
				return $uuids;
			default:
				return self::stored( $value );
		}
	}

	/**
	 * Write a value with this site's URLs, translating references to local IDs.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 */
	private function write( string $name, $value ): void {
		$unresolved = new Unresolved();
		// Asked before anything is written: without an answer this setting stays as it is.
		$waiting = $this->site->pending()->waiting_options();

		switch ( $this->site->policy()->options()[ $name ] ?? ContentPolicy::REF_NONE ) {
			case ContentPolicy::REF_POST:
				$value = (string) $this->site->import_post( $value, 'value', $unresolved );
				break;
			case ContentPolicy::REF_TERM:
				$value = (string) $this->site->import_term( $value, 'value', $unresolved );
				break;
			case ContentPolicy::REF_POSTS:
				$ids = array();
				foreach ( is_array( $value ) ? $value : array() as $uuid ) {
					$local = $this->site->import_post( $uuid, 'value', $unresolved );
					if ( $local > 0 ) {
						$ids[] = $local;
					}
				}
				sort( $ids );
				$value = $ids;
				break;
		}

		if ( ! $this->exists( $name ) ) {
			StoredOption::sure_missing( $name );
			StoredOption::add( $name, $value );
		} elseif ( self::stored( StoredOption::get( $name ) ) !== self::stored( $value ) ) {
			StoredOption::update( $name, $value );
			SureOption::written( $name, false );
		}
		$this->site->pending()->set( PendingReferences::KIND_OPTION, $name, $unresolved->all(), $waiting );

		if ( in_array( $name, self::REWRITE_OPTIONS, true ) ) {
			// WordPress rebuilds the rules on the next request.
			delete_option( 'rewrite_rules' );
		}
	}

	/**
	 * Whether an option row exists.
	 *
	 * @param string $name Option name.
	 */
	private function exists( string $name ): bool {
		return StoredOption::exists( $name );
	}

	/**
	 * A value as WordPress stores it: scalars as strings, arrays as they are.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function stored( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}
		if ( null === $value ) {
			return '';
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		return is_array( $value ) ? $value : '';
	}
}
