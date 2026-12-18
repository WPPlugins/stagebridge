<?php
/**
 * Posts StageBridge moved to the trash.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

/**
 * Remembers which posts in the trash StageBridge put there, until they leave the trash.
 *
 * A pull that removes a post moves it to the trash, and Undo takes it out again. Two things
 * need to tell such a post from one a person trashed:
 *
 * - Removing a category or tag keeps the term while a post of the site's own still uses it,
 *   one in the trash included (a trashed post keeps its identity). A post StageBridge trashed
 *   because it is gone on the source does not hold the term back.
 * - WordPress's daily clean up deletes trashed posts for good, with their comments, once
 *   EMPTY_TRASH_DAYS have passed, which the recovery copy does not hold. A post StageBridge
 *   trashed stays in the trash for as long as recovery copies are kept, so Undo brings it back
 *   whole. A site with the trash switched off would otherwise lose it within a day.
 */
final class RemovedPosts {

	/**
	 * Post meta: when StageBridge moved the post to the trash. Never portable, never compared.
	 */
	public const META = '_stagebridge_removed_at';

	/**
	 * Hook the clean up guard and forget the mark when a post leaves the trash.
	 */
	public static function watch(): void {
		add_action( 'untrashed_post', array( self::class, 'forget' ) );
		add_filter( 'pre_delete_post', array( self::class, 'keep_in_clean_up' ), 10, 2 );
	}

	/**
	 * Mark a post StageBridge just moved to the trash.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function mark( int $post_id ): void {
		update_post_meta( $post_id, self::META, time() );
	}

	/**
	 * Forget the mark of a post that left the trash.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function forget( $post_id ): void {
		delete_post_meta( (int) $post_id, self::META );
	}

	/**
	 * Whether StageBridge moved a post in the trash there.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function by_stagebridge( int $post_id ): bool {
		return '' !== (string) get_post_meta( $post_id, self::META, true );
	}

	/**
	 * Keep a post StageBridge trashed out of WordPress's daily clean up while its recovery copy is kept.
	 *
	 * @param mixed $delete Whether to go on, null to let WordPress decide.
	 * @param mixed $post   Post, as WordPress passes it.
	 * @return mixed
	 */
	public static function keep_in_clean_up( $delete, $post ) {
		if ( null !== $delete || ! $post instanceof \WP_Post || 'trash' !== $post->post_status || ! doing_action( 'wp_scheduled_delete' ) ) {
			return $delete;
		}
		$at = (int) get_post_meta( (int) $post->ID, self::META, true );
		if ( $at < 1 ) {
			return $delete;
		}
		return $at + \StageBridge\Recovery\RecoverySettings::retention() > time() ? false : $delete;
	}
}
