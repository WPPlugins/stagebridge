<?php
/**
 * The files a site runs its theme and plugins from.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * For the adapters of the active theme and of switched on plugins. Names what the site runs exactly as WordPress
 * stores it, also where StageBridge itself never switches it, such as a folder name with a space or a theme one
 * folder deeper: Undo asks this before it removes code, and must not miss one.
 */
interface NamesFilesInUse {

	/**
	 * Main file of the active theme and its parent, or of every plugin that is on, as portable paths by local
	 * name, such as "akismet/akismet.php" => "plugins/akismet/akismet.php". Null when the site does not say.
	 *
	 * @return array<string, string>|null
	 */
	public function files_in_use(): ?array;
}
