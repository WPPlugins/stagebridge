<?php
/**
 * A menu or menu link that stays because of links only this site has.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\Contracts\StillUsed;
use StageBridge\Kernel\SettingTargets;

defined( 'ABSPATH' ) || exit;

/**
 * Removing a menu removes every link in it, and removing a link leaves the links below it without a place. Links that
 * came from the other site are removed before, so what is left was added here, or was left out by the person.
 */
final class MenuLinksLeft extends \RuntimeException implements StillUsed {

	/**
	 * Names listed in one message.
	 */
	private const NAMED = 5;

	/**
	 * How it is used, one of the SettingTargets states.
	 *
	 * @var string
	 */
	private $state;

	/**
	 * Names of the links.
	 *
	 * @var string
	 */
	private $links;

	/**
	 * Build the failure.
	 *
	 * @param string $state   State.
	 * @param string $links   Names of the links.
	 * @param string $message Message for an Undo.
	 */
	private function __construct( string $state, string $links, string $message ) {
		parent::__construct( $message );
		$this->state = $state;
		$this->links = $links;
	}

	/**
	 * How it is used.
	 */
	public function use_state(): string {
		return $this->state;
	}

	/**
	 * The links that are left.
	 */
	public function use_names(): string {
		return $this->links;
	}

	/**
	 * The menu still has links.
	 *
	 * @param int[] $links Menu item IDs.
	 */
	public static function in_menu( array $links ): self {
		$names = self::names( $links );
		/* translators: %s: names of menu links. */
		return new self( SettingTargets::HAS_LINKS, $names, sprintf( __( 'This menu stays, because it still has links on this site: %s.', 'stagebridge' ), $names ) );
	}

	/**
	 * The link still has links below it.
	 *
	 * @param int[] $links Menu item IDs.
	 */
	public static function below( array $links ): self {
		$names = self::names( $links );
		/* translators: %s: names of menu links. */
		return new self( SettingTargets::LINKS_BELOW, $names, sprintf( __( 'This menu link stays, because other links on this site are still below it: %s.', 'stagebridge' ), $names ) );
	}

	/**
	 * Links as people know them: their own title, or that of what they open.
	 *
	 * @param int[] $links Menu item IDs.
	 */
	private static function names( array $links ): string {
		$names = array();
		foreach ( array_slice( array_values( $links ), 0, self::NAMED ) as $id ) {
			$post = get_post( $id );
			$name = $post instanceof \WP_Post ? $post->post_title : '';
			if ( '' === $name && $post instanceof \WP_Post ) {
				$target = (int) get_post_meta( $id, '_menu_item_object_id', true );
				$type   = get_post_meta( $id, '_menu_item_type', true );
				if ( 'post_type' === $type ) {
					$name = (string) get_post_field( 'post_title', $target, 'raw' );
				} elseif ( 'taxonomy' === $type ) {
					$name = get_term_field( 'name', $target, '', 'raw' );
					$name = is_string( $name ) ? $name : '';
				}
			}
			/* translators: %d: number of a menu link that has no name. */
			$names[] = '' !== $name ? '"' . wp_strip_all_tags( $name ) . '"' : sprintf( __( 'link %d', 'stagebridge' ), $id );
		}
		$list = implode( ', ', $names );
		$more = count( $links ) - count( $names );
		if ( $more > 0 ) {
			/* translators: 1: comma separated names, 2: how many more there are. */
			$list = sprintf( _n( '%1$s and %2$s more', '%1$s and %2$s more', $more, 'stagebridge' ), $list, number_format_i18n( $more ) );
		}
		return $list;
	}
}
