<?php
/**
 * Plugin Name:       StageBridge
 * Plugin URI:        https://emunot.com/stagebridge/
 * Description:       Same host staging, push and pull with confirmed deletions, conflict review and undo.
 * Version:           2.3.4
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Daniel Emunot
 * Author URI:        https://profiles.wordpress.org/emunot/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       stagebridge
 * Domain Path:       /languages
 *
 * @package StageBridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'STAGEBRIDGE_VERSION' ) ) {
	return;
}

define( 'STAGEBRIDGE_VERSION', '2.3.4' );
define( 'STAGEBRIDGE_FILE', __FILE__ );
define( 'STAGEBRIDGE_DIR', __DIR__ );

require_once __DIR__ . '/src/Autoloader.php';

( new StageBridge\Autoloader( 'StageBridge\\', __DIR__ . '/src' ) )->register();

StageBridge\Plugin::bootstrap( __FILE__ );
