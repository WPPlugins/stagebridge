<?php
/**
 * Readable names a module adapter gives the review.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Translated names for the review screen of a module adapter's rows.
 *
 * Declarations only: no method reads resource data or storage. The review
 * records them on each item when planning finishes, so showing the review
 * needs neither site. A row of an
 * adapter with field labels and fields to choose from shows a checkbox per
 * field, which narrows the approved fields (SelectedFields).
 */
interface ReviewLabels {

	/**
	 * Translated kind shown on the row, for example "Product". An empty string uses the generic kind.
	 */
	public function type_label(): string;

	/**
	 * Translated label per field key.
	 *
	 * @return array<string,string>
	 */
	public function field_labels(): array;

	/**
	 * Translated heading of the field checkboxes, a whole sentence such as
	 * "Product fields to copy". An empty string uses "Fields to copy".
	 */
	public function legend(): string;
}
