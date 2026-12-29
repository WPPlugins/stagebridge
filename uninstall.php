<?php
/**
 * Removes StageBridge's data when the plugin is deleted from the Plugins screen.
 *
 * Removed: the six StageBridge tables, every option StageBridge 2.0 writes
 * (StoredNames::OPTIONS, plus the markers, nonces and records of interrupted work
 * listed narrowly in StoredNames::DYNAMIC_OPTIONS), working tables left by crashed
 * copies and restores (StoredNames::WORKING_TABLES), the color scheme preference
 * in user meta, the daily clean up schedule and the protected storage folder
 * wp-content/uploads/stagebridge-private, unless another site may use that
 * folder too (StorageOwner). Nothing else is touched: posts,
 * media, other plugins' data, StageBridge 1.x options, tables and backups,
 * staging sites with their databases and files, and StageBridge's markers in
 * post meta all stay. One of those markers keeps a picture StageBridge moved to
 * the trash out of WordPress's clean up while its file is used (HeldTrash).
 *
 * On multisite only the current site is cleaned: there is no network wide
 * clean up, other sites keep their StageBridge data, and user meta (shared by
 * the whole network) stays.
 *
 * @package StageBridge
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Autoloader.php';

( new StageBridge\Autoloader( 'StageBridge\\', __DIR__ . '/src' ) )->register();

// WordPress would delete a file still in use together with a picture StageBridge moved to the trash. Usually done when it was switched off.
StageBridge\WordPress\HeldTrash::hold();

// Storage first: whose it is can only be told while the options are there. A symlinked folder is refused and left as
// it is, and so is one that another site may use, for example the site this one was copied from.
( static function (): void {
	$base = wp_get_upload_dir()['basedir'] . '/' . StageBridge\Storage\ProtectedStorage::FOLDER;
	$live = StageBridge\Staging\LiveEnvironment::for_current_site();
	$own  = StageBridge\Storage\StorageOwner::OWN === StageBridge\Storage\StorageOwner::state( $base, $live, $GLOBALS['wpdb'] );
	if ( $own && ! StageBridge\Storage\StorageOwner::has_guests( $base, $live ) ) {
		StageBridge\Storage\ProtectedStorage::destroy( $base, new StageBridge\Files\NativeFilesystem() );
		return;
	}
	if ( ! $own ) {
		StageBridge\Storage\StorageOwner::forget_guest( $base, $live );
	}
	StageBridge\DebugLog::write( 'StageBridge was deleted and left its private folder, because another site may use it.' );
} )();

StageBridge\Database\Installer::for_wpdb( $GLOBALS['wpdb'] )->uninstall();
