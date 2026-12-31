<?php
/**
 * What the review and the result say about a link or setting that stays as it is.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

use StageBridge\Files\FileAdapter;
use StageBridge\Kernel\SettingTargets;
use StageBridge\WordPress\References;

defined( 'ABSPATH' ) || exit;

/**
 * Words for SettingTargets and AbsentLinks. Plain text, escaped where it is shown.
 */
final class TargetNotes {

	/**
	 * Why a setting, page or link is left as the destination has it, '' for an unknown state.
	 *
	 * @param string $state One of the SettingTargets states.
	 * @param string $name  Name of what it points at, '' when unknown.
	 * @param bool   $push  Whether live is written to.
	 * @param string $type  Resource type of the item.
	 */
	public static function text( string $state, string $name, bool $push, string $type = '' ): string {
		if ( References::TYPE_MENU_ITEM === $type && in_array( $state, array( SettingTargets::MISSING, SettingTargets::LOST, SettingTargets::UNCARRIED ), true ) ) {
			return self::menu_link( $state, $name, $push );
		}
		if ( SettingTargets::IN_USE === $state && in_array( $type, array( References::TYPE_ATTACHMENT, References::TYPE_TERM, FileAdapter::TYPE ), true ) ) {
			return $push
				? __( 'Something on live still uses this, so it stays.', 'stagebridge' )
				: __( 'Something on staging still uses this, so it stays.', 'stagebridge' );
		}
		switch ( $state ) {
			case SettingTargets::MISSING:
				if ( '' === $name ) {
					return $push
						? __( 'What this setting points at is not on live and is left out here, so live keeps the setting it has.', 'stagebridge' )
						: __( 'What this setting points at is not on staging and is left out here, so staging keeps the setting it has.', 'stagebridge' );
				}
				return sprintf(
					$push
						/* translators: %s: name of a page, picture or category. */
						? __( '“%s” is not on live and is left out here, so live keeps the setting it has.', 'stagebridge' )
						/* translators: %s: name of a page, picture or category. */
						: __( '“%s” is not on staging and is left out here, so staging keeps the setting it has.', 'stagebridge' ),
					$name
				);
			case SettingTargets::ABOVE:
				return __( 'The new page above it did not arrive on live. Without that page everyone could read this one, so it was left as it was. Check again once the page above it is there.', 'stagebridge' );
			case SettingTargets::HOMEPAGE:
				return $push
					? __( 'The new homepage or posts page does not come along here, so live keeps showing what it shows now.', 'stagebridge' )
					: __( 'The new homepage or posts page does not come along here, so staging keeps showing what it shows now.', 'stagebridge' );
			case SettingTargets::UNPUBLISHED:
				return sprintf(
					$push
						/* translators: %s: name of a page. */
						? __( '“%s” is not published on live, so live keeps the setting it has.', 'stagebridge' )
						/* translators: %s: name of a page. */
						: __( '“%s” is not published on staging, so staging keeps the setting it has.', 'stagebridge' ),
					$name
				);
			case SettingTargets::TAKEN:
				return $push
					? __( 'Live would use one page as both its homepage and its posts page, so live keeps the setting it has.', 'stagebridge' )
					: __( 'Staging would use one page as both its homepage and its posts page, so staging keeps the setting it has.', 'stagebridge' );
			case SettingTargets::LOST:
				return $push
					? __( 'On staging this setting points at something that is no longer there, so live keeps the setting it has.', 'stagebridge' )
					: __( 'On live this setting points at something that is no longer there, so staging keeps the setting it has.', 'stagebridge' );
			case SettingTargets::IN_USE:
				return $push
					? __( 'Live still uses this as its homepage, posts page or privacy page, so it stays.', 'stagebridge' )
					: __( 'Staging still uses this as its homepage, posts page or privacy page, so it stays.', 'stagebridge' );
			case SettingTargets::USED_BY:
				return sprintf(
					$push
						/* translators: %s: names of posts. */
						? __( 'It stays, because live still uses it for: %s.', 'stagebridge' )
						/* translators: %s: names of posts. */
						: __( 'It stays, because staging still uses it for: %s.', 'stagebridge' ),
					$name
				);
			case SettingTargets::USED_IN_TRASH:
				return sprintf(
					$push
						/* translators: %s: names of posts. */
						? __( 'It stays, because something in the trash of live still uses it: %s.', 'stagebridge' )
						/* translators: %s: names of posts. */
						: __( 'It stays, because something in the trash of staging still uses it: %s.', 'stagebridge' ),
					$name
				);
			case SettingTargets::HAS_BELOW:
				return sprintf(
					$push
						/* translators: %s: names of categories. */
						? __( 'It stays, because on live there is something below it: %s.', 'stagebridge' )
						/* translators: %s: names of categories. */
						: __( 'It stays, because on staging there is something below it: %s.', 'stagebridge' ),
					$name
				);
			case SettingTargets::IN_MENU:
				return sprintf(
					$push
						/* translators: %s: names of menus. */
						? __( 'It stays, because a menu on live still links to it: %s.', 'stagebridge' )
						/* translators: %s: names of menus. */
						: __( 'It stays, because a menu on staging still links to it: %s.', 'stagebridge' ),
					$name
				);
			case SettingTargets::IS_DEFAULT:
				return $push
					? __( 'It stays, because live uses it for content that has no other.', 'stagebridge' )
					: __( 'It stays, because staging uses it for content that has no other.', 'stagebridge' );
			case SettingTargets::HAS_LINKS:
				return sprintf(
					$push
						/* translators: %s: names of menu links. */
						? __( 'This menu stays, because it still has links on live: %s.', 'stagebridge' )
						/* translators: %s: names of menu links. */
						: __( 'This menu stays, because it still has links on staging: %s.', 'stagebridge' ),
					$name
				);
			case SettingTargets::LINKS_BELOW:
				return sprintf(
					$push
						/* translators: %s: names of menu links. */
						? __( 'This menu link stays, because other links on live are still below it: %s.', 'stagebridge' )
						/* translators: %s: names of menu links. */
						: __( 'This menu link stays, because other links on staging are still below it: %s.', 'stagebridge' ),
					$name
				);
			case SettingTargets::LINK:
				return $push
					? __( 'It links to something that is not on live, so live keeps the link it has.', 'stagebridge' )
					: __( 'It links to something that is not on staging, so staging keeps the link it has.', 'stagebridge' );
		}
		return '';
	}

	/**
	 * Why a menu link is left as the destination has it, or not made there.
	 *
	 * @param string $state MISSING, LOST or UNCARRIED.
	 * @param string $name  Name of what it opens, '' when unknown.
	 * @param bool   $push  Whether live is written to.
	 */
	private static function menu_link( string $state, string $name, bool $push ): string {
		if ( SettingTargets::LOST === $state ) {
			return $push
				? __( 'On staging this menu link opens something that is no longer there, so it is not copied to live.', 'stagebridge' )
				: __( 'On live this menu link opens something that is no longer there, so it is not copied to staging.', 'stagebridge' );
		}
		if ( SettingTargets::UNCARRIED === $state ) {
			return $push
				? __( 'This menu link opens something of a kind StageBridge does not copy, so nothing is changed on live. Make the menu link there yourself.', 'stagebridge' )
				: __( 'This menu link opens something of a kind StageBridge does not copy, so nothing is changed on staging. Make the menu link there yourself.', 'stagebridge' );
		}
		if ( '' === $name ) {
			return $push
				? __( 'What this menu link needs is not on live and is left out here, so the menu link waits for it.', 'stagebridge' )
				: __( 'What this menu link needs is not on staging and is left out here, so the menu link waits for it.', 'stagebridge' );
		}
		return sprintf(
			$push
				/* translators: %s: name of a page, category or menu link. */
				? __( '“%s” is not on live and is left out here, so this menu link waits for it.', 'stagebridge' )
				/* translators: %s: name of a page, category or menu link. */
				: __( '“%s” is not on staging and is left out here, so this menu link waits for it.', 'stagebridge' ),
			$name
		);
	}

	/**
	 * What the destination kept of an item that was copied, '' for nothing.
	 *
	 * @param string $fields Payload fields, separated by commas (DeploymentService::results()).
	 * @param bool   $push   Whether live was written to.
	 */
	public static function kept( string $fields, bool $push ): string {
		$names = array(
			'parent'           => __( 'parent', 'stagebridge' ),
			'featured_media'   => __( 'featured picture', 'stagebridge' ),
			'picture'          => __( 'picture', 'stagebridge' ),
			'terms'            => __( 'categories or tags', 'stagebridge' ),
			'event_venues'     => __( 'venue', 'stagebridge' ),
			'event_organizers' => __( 'organizers', 'stagebridge' ),
		);
		$kept  = array_values( array_intersect_key( $names, array_flip( explode( ',', $fields ) ) ) );
		if ( array() === $kept ) {
			return '';
		}
		return sprintf(
			$push
				/* translators: %s: what was kept, for example "parent, featured picture". */
				? __( 'Live kept its own: %s. The new one is not on live.', 'stagebridge' )
				/* translators: %s: what was kept, for example "parent, featured picture". */
				: __( 'Staging kept its own: %s. The new one is not on staging.', 'stagebridge' ),
			implode( ', ', $kept )
		);
	}
}
