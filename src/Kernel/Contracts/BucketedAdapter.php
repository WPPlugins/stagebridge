<?php
/**
 * Bucketed resource adapter contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Resources\DiscoveredResource;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter for many small resources grouped into buckets, such as files
 * grouped by folder (section 16.3).
 *
 * The planner compares bucket summaries first and only expands buckets whose
 * summary changed, so unchanged buckets cost no per resource work.
 *
 * Extra rules on top of ResourceAdapter:
 *
 * - Local keys are portable: the same resource has the same local key on
 *   every site, and identity() derives the same UUID from it everywhere.
 * - A bucket summary changes whenever a resource in the bucket is added,
 *   removed or changes fingerprint, and is equal on two sites exactly when
 *   the bucket holds the same resources with the same fingerprints.
 * - Empty buckets are not listed.
 */
interface BucketedAdapter extends ResourceAdapter {

	/**
	 * Summary of every non empty bucket, keyed by bucket name.
	 *
	 * @return array<string, string>
	 */
	public function buckets(): array;

	/**
	 * Resources in one bucket.
	 *
	 * @param string $bucket Bucket name from buckets().
	 * @return iterable<DiscoveredResource>
	 */
	public function discover_bucket( string $bucket ): iterable;

	/**
	 * UUIDs of the resources in one bucket, without loading their fingerprints.
	 *
	 * @param string $bucket Bucket name from buckets().
	 * @return list<string>
	 */
	public function bucket_identities( string $bucket ): array;

	/**
	 * UUID of a local key, the same on every site.
	 *
	 * @param string $local_key Local key.
	 */
	public function identity( string $local_key ): string;
}
