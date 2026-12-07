<?php
/**
 * Fields a site cannot take part in for now.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Per-field admission for SelectedFields adapters, asked on both sites.
 *
 * Adapters admit data by validating the stored format, not by plugin
 * version. A field whose stored value this site does not recognise (or that
 * this site cannot take, such as a target it has no identity for) is
 * reported here. The kernel then never selects, writes, removes, verifies or
 * conflicts that field on either site; both sides keep their value and the
 * baseline keeps its last approved state. Every other field still flows.
 *
 * So that a change is never dropped silently: when the other site (the one
 * that can read the field) changed it since the baseline, the item shows a
 * row with these notes and no selectable field. An unchanged pair still
 * produces an empty plan, and a difference already shown in the deployment
 * that recorded the baseline is not shown again until a side changes it.
 * The review also lists both sites' notes as warnings of any row.
 *
 * Fields blocked for a whole pair (for example identities an older pair
 * never recorded) use the same mechanism: the planner passes them to
 * FieldSelection::compare() as pair-level blocked fields.
 */
interface UnsupportedFields {

	/**
	 * Fields this site cannot take part in, each with a translated note.
	 *
	 * Reads only this site's own storage and never returns the value.
	 *
	 * @param string $local_key Local key.
	 * @return array<string,string> Field to note.
	 */
	public function unsupported_fields( string $local_key ): array;
}
