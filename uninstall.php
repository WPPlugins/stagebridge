<?php
/**
 * Removes StageBridge's data when the plugin is deleted from the Plugins screen.
 *
 * Removed: the six StageBridge tables, every option StageBridge 2.0 writes
 * (Installer::OPTIONS, plus the markers, nonces and records of interrupted work
 * listed narrowly in Installer::DYNAMIC_OPTIONS), working tables left by crashed
 * copies and restores (Installer::WORKING_TABLES), the color scheme preference
 * in user meta, the daily clean up schedule and the protected storage folder
 * wp-content/uploads/stagebridge-private. Nothing else is touched: posts,
 * media, other plugins' data, StageBridge 1.x options, tables and backups,
 * staging sites with their databases and files, and StageBridge's markers in
 * post meta all stay.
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

// Storage first: it needs nothing from the tables or options. A symlinked folder is refused and left as it is.
StageBridge\Storage\ProtectedStorage::destroy(
	wp_get_upload_dir()['basedir'] . '/' . StageBridge\Storage\ProtectedStorage::FOLDER,
	new StageBridge\Files\NativeFilesystem()
);

StageBridge\Database\Installer::for_wpdb( $GLOBALS['wpdb'] )->uninstall();
