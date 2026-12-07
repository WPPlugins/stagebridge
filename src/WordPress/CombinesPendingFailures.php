<?php
/**
 * Failures of waiting-reference rewrites that read better as one.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * An exception a RewritesPending handler throws when it could not finish a
 * waiting resource. When several resources waiting for one arrival fail with
 * the same class, PendingReferences::resolve() asks that class for one
 * combined failure, for example a note naming every page.
 */
interface CombinesPendingFailures {

	/**
	 * One failure standing for several of this class.
	 *
	 * @param \Throwable[] $failures Failures of this class, in the order they happened.
	 */
	public static function combine( array $failures ): \RuntimeException;
}
