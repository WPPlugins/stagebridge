<?php
/**
 * Contract of a bucketed adapter that can confirm what it scanned.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\IncompleteWork;

defined( 'ABSPATH' ) || exit;

/**
 * A bucketed adapter that keeps the resources its scan found in a place other
 * requests write too, such as a file list on disk.
 *
 * Another request that read the same bucket a moment earlier may save its
 * older list after this scan. The summaries would then be new and the
 * resources behind them old: a change would be missed, or a file whose hash
 * the other request never finished would look deleted.
 */
interface ConfirmsBuckets extends BucketedAdapter {

	/**
	 * Make sure the resources discover_bucket() and bucket_identities() give next are the ones behind a summary.
	 *
	 * When they are not, the bucket is scanned again. The bucket stays loaded
	 * until another one is asked for, so nothing can come in between.
	 *
	 * @param string $bucket  Bucket name from buckets().
	 * @param string $summary Its summary from buckets().
	 * @return string|null The same summary, the new one after another scan, or null when the bucket is empty now.
	 * @throws IncompleteWork When the new scan needs another request.
	 */
	public function confirm_bucket( string $bucket, string $summary ): ?string;
}
