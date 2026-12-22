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
	 * Forget the marks of a post that left the trash: this one, and Undo's (PostRecords::UNDONE_META), which
	 * WordPress's own Restore would leave behind. A post a person trashes later is then their own trashed
	 * post, and keeps its categories and tags when a pull or push removes a term.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function forget( $post_id ): void {
		delete_post_meta( (int) $post_id, self::META );
		delete_post_meta( (int) $post_id, \StageBridge\WordPress\Adapters\PostRecords::UNDONE_META );
	}

	/**
	 * Whether a trashed post is still in the trash StageBridge put it in: a removal's mark no older than the
	 * newest time WordPress recorded for the trash, or an Undo mark that still holds. With no trash time
	 * the post counts as a person's: the term it uses is kept, and nothing is lost.
	 * A post that left the trash in any way and was trashed again later is a person's, also when a mark was
	 * left behind: WordPress adds a newer trash time. StageBridge marks again after each trash of its own.
	 * TermAdapter::in_use() reads the same rule in SQL.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function still_stagebridge_s( int $post_id ): bool {
		$marked = (int) get_post_meta( $post_id, self::META, true );
		$times  = array_map( 'intval', (array) get_post_meta( $post_id, '_wp_trash_meta_time', false ) );
		if ( $marked > 0 && array() !== $times && max( $times ) > 0 && max( $times ) <= $marked ) {
			return true;
		}
		return \StageBridge\WordPress\Adapters\PostRecords::undone_mark_holds( $post_id );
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
