<?php
/**
 * WordPress's save events for posts a job changed.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Kernel\Contracts\RebuildsOnSave;

defined( 'ABSPATH' ) || exit;

/**
 * Fires the save events WordPress fires when a person clicks Update
 * (save_post_{post_type}, save_post, wp_insert_post and wp_after_insert_post,
 * with the post and update true) for posts a push, pull or undo created or
 * updated, once all its items are applied. Plugins that rebuild generated
 * files on save, such as block and page builders writing their CSS, then
 * rebuild them from the final content and meta on the destination.
 *
 * The post is not written again: its modified date stays, and no revision is
 * created. What plugins write in reaction is their own state (internal
 * changes rule, docs/internal-changes.md), so recording of a person's
 * changes is paused while the events run. A plugin hook that throws or
 * raises an Error fails only that post, never the job.
 */
final class SaveEvents implements RebuildsOnSave {

	/**
	 * How many announcements are running now.
	 *
	 * @var int
	 */
	private static $running = 0;

	/**
	 * Whether StageBridge is firing save events now. Plugins may read it to
	 * tell these events from a person's save.
	 */
	public static function running(): bool {
		return self::$running > 0;
	}

	/**
	 * Post types the post adapter copies: posts, pages and custom post types.
	 *
	 * @return list<string>
	 */
	public function types(): array {
		return array( References::TYPE_POST );
	}

	/**
	 * Fire the save events for each post, one at a time.
	 *
	 * @param string[]   $keys  Post IDs.
	 * @param float|null $until Unused: hooks in this request cannot be bounded.
	 * @return array<string, string> Failure message per post ID.
	 */
	public function rebuild( array $keys, ?float $until = null ): array {
		unset( $until );
		return $this->rebuild_while( $keys )['failed'];
	}

	/**
	 * Fire the save events for posts in the order given, for as long as the caller allows.
	 *
	 * @param string[]      $keys Post IDs.
	 * @param callable|null $go   Called before each post with the posts ended and the failures so far; false stops before it.
	 * @phpstan-param (callable(int, array<string, string>): bool)|null $go
	 * @return array{ended: int, failed: array<string, string>} Posts that ended, worked or failed, and the messages of the failed ones by post ID.
	 */
	public function rebuild_while( array $keys, ?callable $go = null ): array {
		$ended  = 0;
		$failed = array();
		++self::$running;
		PersonChanges::pause();
		// The post is not saved again, so it gets no revision, whatever a plugin calls in reaction.
		add_filter( 'wp_revisions_to_keep', '__return_zero', PHP_INT_MAX );
		try {
			foreach ( $keys as $key ) {
				if ( null !== $go && ! $go( $ended, $failed ) ) {
					break;
				}
				try {
					$this->fire( (int) $key );
				} catch ( \Throwable $e ) {
					$failed[ (string) $key ] = \StageBridge\Kernel\Jobs\FailureDetails::clean( $e->getMessage() );
				}
				++$ended;
			}
		} finally {
			remove_filter( 'wp_revisions_to_keep', '__return_zero', PHP_INT_MAX );
			PersonChanges::resume();
			--self::$running;
		}
		return array(
			'ended'  => $ended,
			'failed' => $failed,
		);
	}

	/**
	 * Translated note for the job.
	 *
	 * @param int $failed Posts whose rebuild failed.
	 */
	public function note( int $failed ): string {
		return sprintf(
			/* translators: %d: number of pages or posts. */
			_n(
				'A plugin could not rebuild its generated files for %d page or post. Open it and click Update to rebuild them.',
				'A plugin could not rebuild its generated files for %d pages or posts. Open them and click Update to rebuild them.',
				$failed,
				'stagebridge'
			),
			$failed
		);
	}

	/** Translated note for a destination that could not run the save events. */
	public function unavailable_note(): string {
		return __( 'Plugins on the destination could not rebuild their generated files for the changed pages. Open them there and click Update to rebuild them.', 'stagebridge' );
	}

	/**
	 * Translated note naming a post a plugin changed in reaction.
	 *
	 * @param string $label Post title.
	 */
	public function drift_note( string $label ): string {
		/* translators: %s: page or post title. */
		return sprintf( __( 'A plugin changed "%s" right after the copy. Check it, and copy it again if the plugin removed something.', 'stagebridge' ), $label );
	}

	/**
	 * Fire the events for one post, as wp_insert_post() fires them for an update.
	 *
	 * @param int $id Post ID.
	 */
	private function fire( int $id ): void {
		if ( $id < 1 ) {
			return;
		}
		clean_post_cache( $id );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'revision' === $post->post_type || 'auto-draft' === $post->post_status ) {
			return;
		}
		/**
		 * Whether StageBridge fires the save events for a post a push, pull or
		 * undo changed. WordPress already fired them once while the post was
		 * written, before its meta and terms were, so integrations that send
		 * the post somewhere on save (webhooks, pings, social posting) may
		 * return false to run only once.
		 *
		 * @param bool     $fire Whether to fire the events.
		 * @param \WP_Post $post Post.
		 */
		if ( ! apply_filters( 'stagebridge_rebuild_on_save', true, $post ) ) {
			return;
		}
		/** This action is documented in wp-includes/post.php */
		do_action( "save_post_{$post->post_type}", $id, $post, true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as WordPress fires it.
		/** This action is documented in wp-includes/post.php */
		do_action( 'save_post', $id, $post, true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as WordPress fires it.
		/** This action is documented in wp-includes/post.php */
		do_action( 'wp_insert_post', $id, $post, true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as WordPress fires it.
		// Nothing changed in this save, so the post before it is the post itself.
		wp_after_insert_post( $post, true, $post );
	}
}
