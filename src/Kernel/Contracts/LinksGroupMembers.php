<?php
/**
 * Resources linked to each other in groups, such as translations.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A resource type whose resources a site links in groups through one export field, such as
 * translations linked to their original. Writing one member's link can change the group the
 * other members are in, so the planner ties a member's relinking to the removal or the
 * bring back of another member it depends on (Kernel\GroupFollowers), and withdraws an
 * offer to bring one back that the destination would refuse.
 */
interface LinksGroupMembers extends ResourceAdapter {

	/**
	 * Export field that carries the link, empty when this site links no groups.
	 */
	public function group_field(): string;

	/**
	 * UUIDs of the other members of a resource's group on this site that StageBridge manages. A member
	 * with no UUID yet is listed by another string that is no UUID, so it still counts as a member.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function group_members( string $local_key ): array;

	/**
	 * Local keys of the other members of a resource's group on this site, those in the trash
	 * included: the group's membership, which only a person changes (LinkOnlyChange). Also of a
	 * resource the site keeps removed (KeepsRemoved), whose group a retried Undo compares.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function group_member_keys( string $local_key ): array;

	/**
	 * A resource's payload with its link naming the member its group would be linked through on this
	 * site without some members, or with no link when that is the resource itself. The payload is
	 * returned unchanged when its link names none of those members.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Its payload, as export() gives it.
	 * @param string[]             $without   UUIDs of the members left out.
	 * @return array<string, mixed>
	 */
	public function link_without( string $local_key, array $payload, array $without ): array;

	/**
	 * A resource's payload with its link naming the member its group is held together by on this
	 * site, when writing the payload as it is would take the resource out of the group it holds
	 * together here and unlink the other members; null when the payload is written as it is. The
	 * other members whose link reads differently afterwards are listed, UUID to local key.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Its payload, as export() gives it.
	 * @return array{payload: array<string, mixed>, others: array<string, string>}|null
	 */
	public function link_kept( string $local_key, array $payload ): ?array;

	/**
	 * Why writing a payload would be refused on this site, for a person, or null when it would not.
	 *
	 * @param string|null          $local_key Local key of the resource written, null when it is new here.
	 * @param array<string, mixed> $payload   Payload.
	 */
	public function write_refusal( ?string $local_key, array $payload ): ?string;
}
