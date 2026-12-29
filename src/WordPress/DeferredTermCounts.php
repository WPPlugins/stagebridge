<?php
/**
 * Term counts of the site that runs a job, counted once per request instead of after every post.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Kernel\FailedReads;
use StageBridge\Staging\StagingScope;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress counts the posts of each term after every post it saves and after every status change.
 * A pull that writes thousands of posts spent about a tenth of its time on those counts. While a job
 * step runs, the counts of this site's terms are collected and counted once when the step ends.
 *
 * WordPress's own wp_defer_term_counting() keeps one list for the whole request, which the staging
 * scope would mix with staging's terms, so the counts are collected here, one list for each site. What a
 * push writes inside the staging scope is counted in that scope when the step ends, with its note in
 * staging's own options, where staging's admin screens and the next push find it. A count on any other
 * database is done at once.
 *
 * Counts never stay wrong: the taxonomies that owe a count are written down before the first count
 * is put off, under a name of this request and with the time until which it may still be running.
 * The counts run when the step ends, in a finally block and at shutdown, and the request then takes
 * away only its own note. A request killed before any of those ran leaves its note behind. Once that
 * note's time has passed, the next step, or an admin screen opened by a person who may run jobs,
 * counts every term of those taxonomies again. The note of a request that may still be running is
 * never taken, and a visitor who is not signed in never starts a repair.
 */
final class DeferredTermCounts {

	/**
	 * Taxonomies whose term counts a killed request may have left wrong, autoloaded so the check costs no query.
	 */
	public const OWED_OPTION = 'stagebridge_term_counts_owed';

	/**
	 * Seconds a request's note counts as possibly still running: far longer than a step's budget and
	 * job lease, and than most hosts let a request run.
	 */
	public const RUNNING_SECONDS = 600;

	/**
	 * Term taxonomy IDs to count by taxonomy, or null when nothing is collected.
	 *
	 * @var array<string, array<int, true>>|null
	 */
	private static $pending = null;

	/**
	 * The database of the site whose counts are collected.
	 *
	 * @var \wpdb|null
	 */
	private static $site = null;

	/**
	 * What is put off for staging sites, by scope: the scope, the term taxonomy IDs by taxonomy, the taxonomies
	 * its note names, and the old notes of killed requests that this step counts too.
	 *
	 * @var array<int, array{scope: StagingScope, pending: array<string, array<int, true>>, owed: array<string, true>, old: array<string, true>}>
	 */
	private static $staging = array();

	/**
	 * Count callbacks the taxonomies had before collecting started, by taxonomy.
	 *
	 * @var array<string, mixed>
	 */
	private static $callbacks = array();

	/**
	 * Taxonomies already written down as owing a count in this request.
	 *
	 * @var array<string, true>
	 */
	private static $owed = array();

	/**
	 * This request's name in the note, set when collecting starts.
	 *
	 * @var string
	 */
	private static $token = '';

	/**
	 * Whether the shutdown count is registered.
	 *
	 * @var bool
	 */
	private static $shutdown = false;

	/**
	 * Start collecting this site's term counts. Counts a killed request left owed first.
	 */
	public static function start(): void {
		if ( null !== self::$pending ) {
			return;
		}
		self::repair();
		self::$pending   = array();
		self::$site      = $GLOBALS['wpdb'];
		self::$staging   = array();
		self::$owed      = array();
		self::$token     = bin2hex( random_bytes( 8 ) );
		self::$callbacks = array();
		foreach ( get_taxonomies( array(), 'objects' ) as $name => $taxonomy ) {
			self::$callbacks[ (string) $name ] = $taxonomy->update_count_callback;
			$taxonomy->update_count_callback   = array( self::class, 'collect' );
		}
		if ( ! self::$shutdown ) {
			self::$shutdown = true;
			register_shutdown_function( array( self::class, 'finish' ) );
		}
	}

	/**
	 * Whether counts are being collected.
	 */
	public static function collecting(): bool {
		return null !== self::$pending;
	}

	/**
	 * The count callback while collecting: put off a count of this site or of the staging scope, count any other at once.
	 *
	 * @param int[]        $tt_ids   Term taxonomy IDs.
	 * @param \WP_Taxonomy $taxonomy Taxonomy.
	 */
	public static function collect( $tt_ids, $taxonomy ): void {
		$name = (string) $taxonomy->name;
		if ( null !== self::$pending && ( $GLOBALS['wpdb'] ?? null ) !== self::$site ) {
			$scope = StagingScope::current();
			if ( null !== $scope && $scope->db() === ( $GLOBALS['wpdb'] ?? null ) ) {
				self::collect_there( $scope, (array) $tt_ids, $name );
				return;
			}
		}
		if ( null === self::$pending || ( $GLOBALS['wpdb'] ?? null ) !== self::$site ) {
			self::count_now( (array) $tt_ids, $taxonomy );
			return;
		}
		if ( ! isset( self::$owed[ $name ] ) ) {
			self::$owed[ $name ] = true;
			self::note( self::stored_notes() ?? self::notes(), self::$owed );
		}
		foreach ( (array) $tt_ids as $tt_id ) {
			self::$pending[ $name ][ (int) $tt_id ] = true;
		}
	}

	/**
	 * Put off a count of the staging site the request is in. The first one also takes on what a killed step left owed there.
	 *
	 * @param StagingScope $scope  Scope, entered.
	 * @param int[]        $tt_ids Term taxonomy IDs.
	 * @param string       $name   Taxonomy.
	 */
	private static function collect_there( StagingScope $scope, array $tt_ids, string $name ): void {
		$id = spl_object_id( $scope );
		if ( ! isset( self::$staging[ $id ] ) ) {
			self::$staging[ $id ] = array(
				'scope'   => $scope,
				'pending' => array(),
				'owed'    => array(),
				'old'     => array(),
			);

			list( $old, $names ) = self::left_owed( self::notes() );
			$terms               = self::terms_of( $names );
			if ( null !== $terms ) {
				self::$staging[ $id ]['old'] = $old;
				foreach ( $terms as $taxonomy => $ids ) {
					self::$staging[ $id ]['pending'][ $taxonomy ] = array_fill_keys( $ids, true );
				}
			}
		}
		if ( ! isset( self::$staging[ $id ]['owed'][ $name ] ) ) {
			self::$staging[ $id ]['owed'][ $name ] = true;
			self::note( self::stored_notes() ?? self::notes(), self::$staging[ $id ]['owed'] );
		}
		foreach ( $tt_ids as $tt_id ) {
			self::$staging[ $id ]['pending'][ $name ][ (int) $tt_id ] = true;
		}
	}

	/**
	 * Count what was collected and stop collecting. Safe to call more than once.
	 */
	public static function finish(): void {
		if ( null === self::$pending ) {
			return;
		}
		$pending       = self::$pending;
		$staging       = self::$staging;
		self::$staging = array();
		if ( ( $GLOBALS['wpdb'] ?? null ) !== self::$site ) {
			// Never count this site's terms on another site's tables: the note makes the next request count them.
			self::$pending = null;
			self::restore();
			return;
		}
		self::$pending = null;
		self::restore();
		$counted = self::count_all( $pending );
		$own     = array( self::$token => true );
		if ( $counted && array() !== self::$owed ) {
			// Only this request's own note goes: another step may still be running.
			self::take_away( $own );
		}
		self::$owed  = array();
		self::$token = '';
		foreach ( $staging as $there ) {
			try {
				$there['scope']->run(
					static function () use ( $there, $own ): void {
						if ( self::count_all( $there['pending'] ) ) {
							self::take_away( $own + $there['old'] );
						} elseif ( array() !== $there['old'] ) {
							self::put_off( $own + $there['old'] );
						}
					}
				);
			} catch ( \Exception $e ) {
				// The step's own result stands. Staging's note stays, so the counts are done later.
				continue;
			}
		}
	}

	/**
	 * Count terms of the site the request is on, a bounded number at a time.
	 *
	 * WordPress stores 0 for a term when the database refuses its count, and themes leave a category without posts
	 * out of their lists. Such a page of terms is counted once more, and when that is refused too the note stays.
	 *
	 * @param array<string, array<int, true>> $pending Term taxonomy IDs by taxonomy.
	 * @return bool Whether every count was made and stored.
	 */
	private static function count_all( array $pending ): bool {
		$counted = true;
		foreach ( $pending as $name => $ids ) {
			foreach ( array_chunk( array_keys( $ids ), 500 ) as $chunk ) {
				$counted = ( self::count_chunk( $chunk, (string) $name ) || self::count_chunk( $chunk, (string) $name ) ) && $counted;
			}
		}
		return $counted;
	}

	/**
	 * Count some terms.
	 *
	 * @param int[]  $tt_ids Term taxonomy IDs.
	 * @param string $name   Taxonomy.
	 * @return bool Whether the database refused nothing of the count, by WordPress's own list of failed queries. A query of
	 *              another plugin's own tables that fails on every count is no reason to count again.
	 * @phpstan-impure
	 */
	private static function count_chunk( array $tt_ids, string $name ): bool {
		global $wpdb, $EZSQL_ERROR; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- WordPress's own list.
		$before = is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- WordPress's own list.
		wp_update_term_count_now( $tt_ids, $name );
		foreach ( array_slice( is_array( $EZSQL_ERROR ) ? $EZSQL_ERROR : array(), $before ) as $error ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- WordPress's own list.
			$query = (string) ( $error['query'] ?? '' );
			if ( ! FailedReads::lasting( (string) ( $error['error_str'] ?? '' ) ) && ( false !== strpos( $query, $wpdb->term_taxonomy ) || false !== strpos( $query, $wpdb->term_relationships ) || false !== strpos( $query, $wpdb->termmeta ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Take notes away, read again first: another step may have written its own meanwhile.
	 *
	 * @param array<string, true> $tokens Names of the notes.
	 */
	private static function take_away( array $tokens ): void {
		$notes = self::stored_notes();
		if ( null !== $notes ) {
			self::save_notes( array_diff_key( $notes, $tokens ) );
		}
	}

	/**
	 * Make one note of those whose counts were refused again, for a later request. Each further try waits longer, up to
	 * a day, so a query that fails on every count never makes each admin screen count every term.
	 *
	 * @param array<string, true> $tokens Names of the notes.
	 */
	private static function put_off( array $tokens ): void {
		$notes = self::stored_notes();
		if ( null === $notes ) {
			return;
		}
		$names = array();
		$tries = 0;
		foreach ( array_intersect_key( $notes, $tokens ) as $note ) {
			$names += (array) ( $note['taxonomies'] ?? array() );
			$tries  = max( $tries, (int) ( $note['tries'] ?? 0 ) );
		}
		if ( array() === $names ) {
			return;
		}
		$notes = array_diff_key( $notes, $tokens );

		$notes[ bin2hex( random_bytes( 8 ) ) ] = array(
			'until'      => time() + min( DAY_IN_SECONDS, self::RUNNING_SECONDS * ( 2 ** min( 8, $tries ) ) ),
			'taxonomies' => $names,
			'tries'      => $tries + 1,
		);
		self::save_notes( $notes );
	}

	/**
	 * The repair on admin screens: only for a person who may run jobs (manage_options and
	 * unfiltered_html). admin-ajax.php and admin-post.php fire admin_init before any login check.
	 */
	public static function repair_for_person(): void {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
			return;
		}
		self::repair();
	}

	/**
	 * Count every term of the taxonomies that killed requests left owed, then take their notes away.
	 * A note whose request may still be running is left alone.
	 */
	public static function repair(): void {
		if ( null !== self::$pending ) {
			return;
		}
		$notes = self::notes();
		if ( array() === $notes ) {
			return;
		}
		list( $done, $names ) = self::left_owed( $notes );
		if ( array() === $done ) {
			return;
		}
		$terms = self::terms_of( $names );
		if ( null === $terms ) {
			// Not read: the notes stay for the next request.
			return;
		}
		$counted = true;
		foreach ( $terms as $name => $ids ) {
			$counted = self::count_all( array( $name => array_fill_keys( $ids, true ) ) ) && $counted;
		}
		if ( $counted ) {
			self::take_away( $done );
		} else {
			self::put_off( $done );
		}
	}

	/**
	 * Notes whose request can no longer be running, and the taxonomies they name.
	 *
	 * @param array<string, array<string, mixed>> $notes Notes.
	 * @return array{array<string, true>, array<string, true>} Names of the notes, taxonomies.
	 */
	private static function left_owed( array $notes ): array {
		$now   = time();
		$names = array();
		$done  = array();
		foreach ( $notes as $token => $note ) {
			if ( (int) ( $note['until'] ?? 0 ) >= $now ) {
				continue;
			}
			$done[ $token ] = true;
			foreach ( array_keys( (array) ( $note['taxonomies'] ?? array() ) ) as $name ) {
				$names[ (string) $name ] = true;
			}
		}
		return array( $done, $names );
	}

	/**
	 * Every term of some taxonomies on the site the request is on, or null when they cannot be read.
	 *
	 * @param array<string, true> $names Taxonomies.
	 * @return array<string, list<int>>|null Term taxonomy IDs by taxonomy.
	 */
	private static function terms_of( array $names ): ?array {
		global $wpdb;
		$terms = array();
		foreach ( array_keys( $names ) as $name ) {
			if ( ! taxonomy_exists( $name ) ) {
				continue;
			}
			// Not get_terms(): it answers "none" when the database refuses the question, and keeps that in its cache.
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT term_taxonomy_id FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Must never be a cached answer.
			if ( '' !== $wpdb->last_error ) {
				return null;
			}
			$terms[ $name ] = array_map( 'intval', $ids );
		}
		return $terms;
	}

	/**
	 * Write this request's note into the options of the site it is on.
	 *
	 * @param array<string, array<string, mixed>> $notes Notes there now.
	 * @param array<string, true>                 $owed  Taxonomies this request owes there.
	 */
	private static function note( array $notes, array $owed ): void {
		$notes[ self::$token ] = array(
			'until'      => self::running_until(),
			'taxonomies' => $owed,
		);
		update_option( self::OWED_OPTION, $notes, true );
	}

	/**
	 * The notes of requests that owe counts, by request name.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function notes(): array {
		return self::read_notes( get_option( self::OWED_OPTION, array() ) );
	}

	/**
	 * The notes as they are in the database now, or null when it does not answer: "none" would lose the notes of others.
	 *
	 * @return array<string, array<string, mixed>>|null
	 */
	private static function stored_notes(): ?array {
		global $wpdb;
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( self::OWED_OPTION, 'options' );
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OWED_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Must never be a cached answer.
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		// On staging no class is built.
		return self::read_notes( null === $stored ? array() : StagingValues::read( $stored ) );
	}

	/**
	 * Notes from what the option holds.
	 *
	 * @param mixed $stored Value of the option.
	 * @return array<string, array<string, mixed>>
	 */
	private static function read_notes( $stored ): array {
		$notes = array();
		foreach ( is_array( $stored ) ? $stored : array() as $token => $note ) {
			if ( is_array( $note ) ) {
				$notes[ (string) $token ] = $note;
			}
		}
		return $notes;
	}

	/**
	 * Store the notes, or remove the option when none is left.
	 *
	 * @param array<string, array<string, mixed>> $notes Notes.
	 */
	private static function save_notes( array $notes ): void {
		if ( array() === $notes ) {
			delete_option( self::OWED_OPTION );
			return;
		}
		update_option( self::OWED_OPTION, $notes, true );
	}

	/**
	 * Until when this request may still be running.
	 */
	private static function running_until(): int {
		$limit = (int) ini_get( 'max_execution_time' );
		return time() + max( self::RUNNING_SECONDS, $limit + 60 );
	}

	/**
	 * Count at once with the taxonomy's own callback.
	 *
	 * @param int[]        $tt_ids   Term taxonomy IDs.
	 * @param \WP_Taxonomy $taxonomy Taxonomy.
	 */
	private static function count_now( array $tt_ids, $taxonomy ): void {
		$name                            = (string) $taxonomy->name;
		$collector                       = $taxonomy->update_count_callback;
		$taxonomy->update_count_callback = self::$callbacks[ $name ] ?? '';
		try {
			wp_update_term_count_now( $tt_ids, $name );
		} finally {
			$taxonomy->update_count_callback = $collector;
		}
	}

	/**
	 * Give the taxonomies their own count callbacks back.
	 */
	private static function restore(): void {
		foreach ( self::$callbacks as $name => $callback ) {
			$taxonomy = get_taxonomy( $name );
			if ( $taxonomy instanceof \WP_Taxonomy && array( self::class, 'collect' ) === $taxonomy->update_count_callback ) {
				$taxonomy->update_count_callback = $callback;
			}
		}
		self::$callbacks = array();
	}
}
