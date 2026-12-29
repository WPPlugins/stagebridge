<?php
/**
 * A full backup made while the private folder had another path, whose files are not here.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

defined( 'ABSPATH' ) || exit;

/**
 * The index of the backup names another folder and its files are not in this
 * one. That says nothing about the files: it is never recorded as damage, and
 * the backup works again when they are back. A backup whose files moved along
 * with the site is read as usual.
 *
 * With the code ANOTHER_SITE the files were not looked for: the folder used now is another site's.
 */
final class FolderMoved extends \RuntimeException {

	/**
	 * The private folder used now belongs to another site.
	 */
	public const ANOTHER_SITE = 1;
}
