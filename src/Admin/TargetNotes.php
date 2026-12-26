<?php
/**
 * What the review and the result say about a link or setting that stays as it is.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

use StageBridge\Files\FileAdapter;
use StageBridge\Kernel\SettingTargets;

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
		if ( SettingTargets::IN_USE === $state && FileAdapter::TYPE === $type ) {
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
			case SettingTargets::HOMEPAGE:
				return $push
					? __( 'The new homepage does not come along here, so live keeps showing what it shows now.', 'stagebridge' )
					: __( 'The new homepage does not come along here, so staging keeps showing what it shows now.', 'stagebridge' );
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
			case SettingTargets::LINK:
				return $push
					? __( 'It links to something that is not on live, so live keeps the link it has.', 'stagebridge' )
					: __( 'It links to something that is not on staging, so staging keeps the link it has.', 'stagebridge' );
		}
		return '';
	}

	/**
	 * What the destination kept of an item that was copied, '' for nothing.
	 *
	 * @param string $fields Payload fields, separated by commas (DeploymentService::results()).
	 * @param bool   $push   Whether live was written to.
	 */
	public static function kept( string $fields, bool $push ): string {
		$names = array(
			'parent'         => __( 'parent', 'stagebridge' ),
			'featured_media' => __( 'featured picture', 'stagebridge' ),
			'terms'          => __( 'categories or tags', 'stagebridge' ),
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
