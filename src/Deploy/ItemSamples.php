<?php
/**
 * Sample entries for the items summary of a job, for testers who have no database access.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Kernel\Storage\WpdbResourceTable;
use StageBridge\Kernel\SyncKernel;
use StageBridge\Staging\StagingScope;
use StageBridge\WordPress\ContentPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the raw samples of WpdbJobStore::summarize_items() (UUID and recorded keys) into
 * entries a person can read: for posts, the post ID on live and on staging, type, status,
 * the language each site stores and whether the post exists now on live and on staging.
 * A key whose name looks like a secret (ContentPolicy::is_secret_name()) is blanked. Read
 * only. Never a title, content or meta value. At most the samples the store kept (5 per
 * group, first 20 groups), so the extra work is bounded, and a sample that cannot be read
 * stays as its UUID and key.
 */
final class ItemSamples {

	/**
	 * Where a site's key came from: the item's own plan.
	 */
	private const FROM_PLAN = 'plan';

	/**
	 * Where a site's key came from: the site's identity row now.
	 */
	private const FROM_IDENTITY = 'identity';

	/**
	 * Where a site's key came from: the newest earlier job of the pair that recorded one.
	 */
	private const FROM_EARLIER_JOB = 'earlier_job';

	/**
	 * Live identities.
	 *
	 * @var WpdbResourceTable|null
	 */
	private $live;

	/**
	 * Staging identities.
	 *
	 * @var WpdbResourceTable|null
	 */
	private $staging;

	/**
	 * Scope that runs code against staging.
	 *
	 * @var StagingScope|null
	 */
	private $scope;

	/**
	 * Last keys an earlier job recorded for a UUID, or null.
	 *
	 * @var callable|null
	 */
	private $last_known;

	/**
	 * Constructor.
	 *
	 * @param WpdbResourceTable|null $live       Live identities, null when the pair is gone.
	 * @param WpdbResourceTable|null $staging    Staging identities.
	 * @param StagingScope|null      $scope      Staging scope.
	 * @param callable|null          $last_known function ( string $uuid ): array{live: ?string, staging: ?string}, the keys an earlier job recorded.
	 */
	public function __construct( ?WpdbResourceTable $live, ?WpdbResourceTable $staging, ?StagingScope $scope, ?callable $last_known = null ) {
		$this->live       = $live;
		$this->staging    = $staging;
		$this->scope      = $scope;
		$this->last_known = $last_known;
	}

	/**
	 * Shape the samples of every group; posts get what they hold now.
	 *
	 * @param list<array<string, mixed>> $groups    Groups from summarize_items().
	 * @param string                     $direction Push or pull, to tell which site recorded a key.
	 * @return list<array<string, mixed>>
	 */
	public function shape( array $groups, string $direction ): array {
		foreach ( $groups as $at => $group ) {
			if ( ! isset( $group['samples'] ) ) {
				continue;
			}
			$samples = array();
			foreach ( (array) $group['samples'] as $raw ) {
				$key    = $raw['source_key'] ?? $raw['destination_key'] ?? null;
				$hidden = null !== $key && self::looks_secret( (string) $key );
				$sample = array(
					'uuid'             => (string) $raw['uuid'],
					'local_key'        => $hidden ? null : $key,
					'local_key_hidden' => $hidden,
				);
				if ( 'post' === ( $group['resource_type'] ?? '' ) ) {
					$sample = array_merge( $sample, $this->post( $sample['uuid'], $raw['source_key'] ?? null, $raw['destination_key'] ?? null, $direction ) );
				}
				$samples[] = $sample;
			}
			$groups[ $at ]['samples'] = $samples;
		}
		return $groups;
	}

	/**
	 * Whether a key looks like the name of a secret or is a credential itself.
	 *
	 * @param string $key Local key.
	 */
	private static function looks_secret( string $key ): bool {
		try {
			return ContentPolicy::is_secret_name( $key ) || ContentPolicy::is_credential_string( $key );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/**
	 * What a post is now, on each site. Null where it cannot be told (no ID known for that site).
	 *
	 * A site's post ID comes from the item's plan, else from the site's identity row, else from the
	 * newest earlier job of the pair that recorded one (a baseline only item records no key, and a
	 * deletion clears the identity's key); keys_from says which.
	 *
	 * @param string      $uuid            Resource UUID.
	 * @param string|null $source_key      Key the job item recorded on its source.
	 * @param string|null $destination_key Key the job item recorded on its destination.
	 * @param string      $direction       Push or pull.
	 * @return array<string, mixed>
	 */
	private function post( string $uuid, ?string $source_key, ?string $destination_key, string $direction ): array {
		$out = array(
			'live_post_id'     => null,
			'staging_post_id'  => null,
			'keys_from'        => array(
				'live'    => null,
				'staging' => null,
			),
			'post_type'        => null,
			'post_status'      => null,
			'language_live'    => null,
			'language_staging' => null,
			'exists_live'      => null,
			'exists_staging'   => null,
		);
		if ( null === $this->live || null === $this->staging || null === $this->scope ) {
			return $out;
		}
		try {
			// A pull reads live (source) and writes staging; a push the other way round.
			$keys = array(
				'live'    => null,
				'staging' => null,
			);
			if ( SyncKernel::DIRECTION_PULL === $direction ) {
				$keys = array(
					'live'    => $source_key,
					'staging' => $destination_key,
				);
			} elseif ( SyncKernel::DIRECTION_PUSH === $direction ) {
				$keys = array(
					'live'    => $destination_key,
					'staging' => $source_key,
				);
			}
			$ids     = array();
			$earlier = null;
			foreach ( array(
				'live'    => $this->live,
				'staging' => $this->staging,
			) as $site => $identities ) {
				$from = null === $this->post_id( $keys[ $site ] ) ? null : self::FROM_PLAN;
				$key  = $keys[ $site ];
				if ( null === $from ) {
					$key  = $identities->local_key_for( $uuid );
					$from = null === $this->post_id( $key ) ? null : self::FROM_IDENTITY;
				}
				if ( null === $from && null !== $this->last_known ) {
					$earlier = $earlier ?? (array) ( $this->last_known )( $uuid );
					$key     = $earlier[ $site ] ?? null;
					$from    = null === $this->post_id( $key ) ? null : self::FROM_EARLIER_JOB;
				}
				$ids[ $site ]              = null === $from ? null : $this->post_id( $key );
				$out['keys_from'][ $site ] = $from;
			}
			$out['live_post_id']    = $ids['live'];
			$out['staging_post_id'] = $ids['staging'];

			$live = null;
			if ( null !== $ids['live'] ) {
				$live               = self::read( $ids['live'] );
				$out['exists_live'] = null !== $live;
			}
			$staged = null;
			if ( null !== $ids['staging'] ) {
				$staging_id            = $ids['staging'];
				$staged                = $this->scope->run(
					static function () use ( $staging_id ): ?array {
						return self::read( $staging_id );
					}
				);
				$out['exists_staging'] = null !== $staged;
			}
			$out['language_live']    = null === $live ? null : $live['language'];
			$out['language_staging'] = null === $staged ? null : $staged['language'];
			$shown                   = $live ?? $staged;
			if ( null !== $shown ) {
				$out['post_type']   = $shown['type'];
				$out['post_status'] = $shown['status'];
			}
		} catch ( \Throwable $e ) {
			// A sample that cannot be read stays as its UUID and key.
			return $out;
		}
		return $out;
	}

	/**
	 * A post ID from a local key.
	 *
	 * @param string|null $key Local key.
	 */
	private function post_id( ?string $key ): ?int {
		return null !== $key && ctype_digit( $key ) && (int) $key > 0 ? (int) $key : null;
	}

	/**
	 * The type, status and language of a post on the site WordPress is on now, or null when it is not there.
	 *
	 * The language is read from this site's own tables, as Polylang stores it (a term of the language
	 * taxonomy), never from Polylang's cache, which belongs to live even inside the staging scope.
	 *
	 * @param int $id Post ID.
	 * @return array{type: string, status: string, language: ?string}|null
	 */
	private static function read( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read now, on the site the scope is on: no object cache.
			$wpdb->prepare( 'SELECT post_type, post_status FROM %i WHERE ID = %d', $wpdb->posts, $id ),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		$language = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read now, on the site the scope is on: no object cache.
			$wpdb->prepare(
				'SELECT t.slug FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i t ON t.term_id = tt.term_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_taxonomy_id LIMIT 1',
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$wpdb->terms,
				$id,
				'language'
			)
		);
		return array(
			'type'     => (string) $row['post_type'],
			'status'   => (string) $row['post_status'],
			'language' => is_string( $language ) && '' !== $language ? $language : null,
		);
	}
}
