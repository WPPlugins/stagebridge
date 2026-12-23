<?php
/**
 * Whether live changed one page after the two sites last matched.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Schema;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Elementor\Adapters\DocumentAdapter;
use StageBridge\Elementor\Adapters\TemplateAdapter;
use StageBridge\Kernel\Resources\BaselineEntry;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Kernel\Storage\WpdbJobStore;
use StageBridge\Kernel\Storage\WpdbResourceTable;
use StageBridge\WordPress\EventPosts;
use StageBridge\WordPress\OlderForm;
use StageBridge\WordPress\References;
use StageBridge\WordPress\ResourceAdapters;

defined( 'ABSPATH' ) || exit;

/**
 * Compares live's page with the pair's baseline, the way a check does, for one page only.
 *
 * Runs on live when staging asks, because someone opened the page in staging's editor (Daniel, 2026-12-22).
 * It reads live only: staging is not opened, nothing is planned and no identity or baseline is written.
 * Products are left out: a check compares only the fields staging may carry (FieldSelection), so an order
 * that lowers the stock would be called a change here.
 */
final class LiveVersion {

	/**
	 * Live matches the baseline, or nothing can be said about the page.
	 */
	public const SAME = 'same';

	/**
	 * Changed on live after the two sites last matched.
	 */
	public const CHANGED = 'changed';

	/**
	 * Deleted or in the trash on live, and it was there when the two sites last matched.
	 */
	public const DELETED = 'deleted';

	/**
	 * Resource types a person opens in an editor and that are compared as a whole.
	 */
	public const TYPES = array( References::TYPE_POST, TemplateAdapter::TYPE );

	/**
	 * Live database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Schema.
	 *
	 * @var Schema
	 */
	private $schema;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param \wpdb  $wpdb   Live database.
	 * @param Schema $schema Schema.
	 * @param Clock  $clock  Clock.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, Clock $clock ) {
		$this->wpdb   = $wpdb;
		$this->schema = $schema;
		$this->clock  = $clock;
	}

	/**
	 * What happened to a page on live since the two sites last matched.
	 *
	 * @param Pair   $pair Live pair.
	 * @param string $uuid Resource UUID of the page.
	 * @return string One of the constants above.
	 */
	public function state( Pair $pair, string $uuid ): string {
		$table = WpdbResourceTable::for_schema( $this->wpdb, $this->schema, $pair->id, $this->clock );
		$entry = $table->get( $uuid );
		if ( null === $entry || $entry->is_tombstoned() || ! in_array( $entry->type(), self::TYPES, true ) || $this->running( $pair ) ) {
			return self::SAME;
		}
		$key = $table->local_key_for( $uuid );
		if ( null === $key ) {
			return self::DELETED;
		}

		// The addresses PairSites gives live's adapters, so both read the page alike.
		$target   = (array) ( $pair->security_meta['target'] ?? array() );
		$staging  = is_string( $target['url'] ?? null ) ? $target['url'] : '';
		$adapters = ( new ResourceAdapters() )->for_site(
			new ReadOnlyIdentities( $table ),
			null,
			true,
			null,
			'',
			array(
				'home'    => $staging,
				'siteurl' => $staging,
			),
			array(
				'home'    => (string) get_option( 'home' ),
				'siteurl' => (string) get_option( 'siteurl' ),
			)
		);
		$adapter  = $adapters->get( $entry->type() );
		if ( null === $adapter ) {
			return self::SAME;
		}
		if ( null === $adapter->fingerprint( $key ) ) {
			// A page that StageBridge does not carry (any more), such as an event, never leads to a choice, so nothing is said, in the trash or not.
			$left_out = in_array( get_post_type( (int) $key ), EventPosts::left_out(), true );
			return ! $left_out && in_array( get_post_status( (int) $key ), array( false, 'trash' ), true ) ? self::DELETED : self::SAME;
		}
		if ( self::changed( $adapter, $key, $entry ) ) {
			return self::CHANGED;
		}
		// The page's Elementor design is a resource of its own.
		$designs = $adapters->get( DocumentAdapter::TYPE );
		$design  = null === $designs ? null : $table->get( DocumentAdapter::uuid( $uuid ) );
		return null !== $designs && null !== $design && ! $design->is_tombstoned() && self::changed( $designs, $key, $design ) ? self::CHANGED : self::SAME;
	}

	/**
	 * Whether live's resource differs from its baseline.
	 *
	 * A field live holds in place of the baseline's (BaselineEntry::held()) counts as the baseline's, as in
	 * Planner::held_side(). An empty held value stands for a field live does not have.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string          $key     Local key on live.
	 * @param BaselineEntry   $entry   Baseline.
	 */
	private static function changed( ResourceAdapter $adapter, string $key, BaselineEntry $entry ): bool {
		if ( ! self::differs( $adapter, $key, $entry ) ) {
			return false;
		}
		// A baseline an earlier version made is of an older form of the content (OlderForm): nothing changed when live still reads as that.
		return OlderForm::run(
			static function () use ( $adapter, $key, $entry ): bool {
				return self::differs( $adapter, $key, $entry );
			}
		);
	}

	/**
	 * Whether live's resource, as it is read now, differs from its baseline.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string          $key     Local key on live.
	 * @param BaselineEntry   $entry   Baseline.
	 */
	private static function differs( ResourceAdapter $adapter, string $key, BaselineEntry $entry ): bool {
		if ( $adapter->fingerprint( $key ) === $entry->fingerprint() ) {
			return false;
		}
		$held = $entry->held()['live'] ?? array();
		if ( array() === $held ) {
			return true;
		}
		$base   = $entry->fields();
		$fields = $adapter->field_fingerprints( $key );
		foreach ( $held as $field => $hash ) {
			if ( ( $fields[ $field ] ?? '' ) === $hash ) {
				unset( $fields[ $field ], $base[ $field ] );
			}
		}
		ksort( $fields, SORT_STRING );
		ksort( $base, SORT_STRING );
		return $fields !== $base;
	}

	/**
	 * Whether a pull, push or undo of the pair is changing the sites now: what is read then is neither the old nor the new state.
	 *
	 * @param Pair $pair Live pair.
	 */
	private function running( Pair $pair ): bool {
		return array() !== WpdbJobStore::for_schema( $this->wpdb, $this->schema )->latest( array_merge( DeploymentService::JOB_TYPES, array( Rollback::JOB_TYPE ) ), array( JobStatus::READY, JobStatus::RUNNING ), $pair->id, 1 );
	}
}
