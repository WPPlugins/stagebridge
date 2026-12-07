<?php
/**
 * Resources that belong to a plugin or theme folder.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an adapter: its resources belong to a plugin or theme folder (a plugin's settings, whether a
 * plugin is switched on, the active theme). While such a folder is held because a file in it keeps changing,
 * they stay items the review holds with the folder, so a check never records a baseline for them. Resources of
 * every other type are recorded as usual.
 */
interface HeldWithPackage extends ResourceAdapter {
}
