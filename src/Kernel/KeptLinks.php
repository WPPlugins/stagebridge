<?php
/**
 * A group a write would break apart on the destination stays as the destination keeps it.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\FillsUnsaidFields;
use StageBridge\Kernel\Contracts\LinksGroupMembers;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Resources\BaselineEntry;

defined( 'ABSPATH' ) || exit;

/**
 * A write of one group member never takes the other members out of their group on the destination
 * (rc.19, R18-2). Where a payload names no member to link through because the resource holds its
 * group together on the source, while the destination's own data (the members' dates) would hand
 * that role to another member there, the destination's adapter names the member that holds the
 * group together there instead (LinksGroupMembers::link_kept()). The write, a push, pull or undo,
 * then changes nothing in the group.
 *
 * The link the destination reads then differs from the source's, and the other members read their
 * link differently there too. Both are values StageBridge left on the destination in place of the
 * baseline's (BaselineEntry::HELD_PREFIX): the written resource's baseline records its link as held,
 * and so does each other member's whose link was the baseline's before the write. So neither
 * direction sees a change until a person makes one, and a later write of the other member, which
 * brings the dates together, ends it.
 */
final class KeptLinks {

	/**
	 * The payload to write and what it holds on the destination, or null to write the payload as it is.
	 *
	 * @param ResourceAdapter      $destination Destination adapter.
	 * @param string               $key         Destination local key of the resource written.
	 * @param array<string, mixed> $payload     Payload to write.
	 * @param bool                 $fill        Whether fields the payload says nothing about stay as the resource has
	 *                                          them here (FillsUnsaidFields). Not when an Undo takes back what the
	 *                                          deployment gave it.
	 * @return array{payload: array<string, mixed>, field: string, held: string, others: array<string, array{key: string, before: string}>}|null
	 */
	public static function prepare( ResourceAdapter $destination, string $key, array $payload, bool $fill = true ): ?array {
		if ( ! $destination instanceof LinksGroupMembers ) {
			return null;
		}
		$field = $destination->group_field();
		if ( '' === $field ) {
			return null;
		}
		$filled = $fill && $destination instanceof FillsUnsaidFields ? $destination->fill_unsaid( $key, $payload ) : $payload;
		$kept   = $destination->link_kept( $key, $filled ) ?? array(
			'payload' => $filled,
			'others'  => array(),
		);
		if ( $kept['payload'] === $payload ) {
			return null;
		}
		$others = array();
		foreach ( $kept['others'] as $uuid => $other ) {
			$others[ (string) $uuid ] = array(
				'key'    => (string) $other,
				'before' => self::field_hash( $destination, (string) $other, $field ),
			);
		}
		return array(
			'payload' => $kept['payload'],
			'field'   => $field,
			'held'    => Fingerprint::fields( $kept['payload'] )[ $field ] ?? '',
			'others'  => $others,
		);
	}

	/**
	 * Baseline fields with the written resource's link held by the destination.
	 *
	 * @param array<string, string> $fields Baseline fields the write commits.
	 * @param string                $site   Destination site name.
	 * @param array<string, mixed>  $kept   What prepare() returned, as kept in the item's result.
	 * @return array<string, string>
	 */
	public static function hold( array $fields, string $site, array $kept ): array {
		if ( '' !== (string) $kept['held'] ) {
			$fields[ BaselineEntry::held_key( $site, (string) $kept['field'] ) ] = (string) $kept['held'];
		}
		return $fields;
	}

	/**
	 * Record, in each other member's baseline, the link it reads on the destination after the write,
	 * where that link was the baseline's (or already held) before it. A member whose link a person
	 * changed there keeps reading as that person's change.
	 *
	 * @param SyncContext          $context     Sites and baseline.
	 * @param ResourceAdapter      $destination Destination adapter.
	 * @param array<string, mixed> $kept        What prepare() returned, as kept in the item's result.
	 */
	public static function hold_others( SyncContext $context, ResourceAdapter $destination, array $kept ): void {
		$field = (string) $kept['field'];
		$site  = $context->destination()->name();
		foreach ( (array) $kept['others'] as $uuid => $other ) {
			$entry = $context->baseline()->get( (string) $uuid );
			if ( null === $entry || $entry->is_tombstoned() || ! is_array( $other ) ) {
				continue;
			}
			$base   = $entry->fields()[ $field ] ?? '';
			$held   = $entry->held()[ $site ][ $field ] ?? null;
			$before = (string) ( $other['before'] ?? '' );
			if ( $before !== $base && $before !== $held ) {
				continue;
			}
			$after  = self::field_hash( $destination, (string) ( $other['key'] ?? '' ), $field );
			$fields = $entry->stored_fields();
			$key    = BaselineEntry::held_key( $site, $field );
			if ( $after === $base ) {
				unset( $fields[ $key ] );
			} else {
				$fields[ $key ] = $after;
			}
			if ( $fields !== $entry->stored_fields() ) {
				$context->baseline()->commit( BaselineEntry::active( $entry->uuid(), $entry->type(), $entry->fingerprint(), array_map( 'strval', $fields ), $entry->job_id() ) );
			}
		}
	}

	/**
	 * After a write that held no link, end the link held in another member's baseline where that
	 * member reads its baseline's link on the destination again: the write brought the group back
	 * as the baseline has it, so the hold has nothing left to stand in for. Only members whose
	 * baseline holds a link here are read.
	 *
	 * @param SyncContext     $context     Sites and baseline.
	 * @param ResourceAdapter $destination Destination adapter.
	 * @param string|null     $key         Destination local key of the resource written.
	 */
	public static function release( SyncContext $context, ResourceAdapter $destination, ?string $key ): void {
		if ( null === $key || ! $destination instanceof LinksGroupMembers || '' === $destination->group_field() || null === $destination->fingerprint( $key ) ) {
			return;
		}
		$field = $destination->group_field();
		$site  = $context->destination()->name();
		foreach ( $destination->group_members( $key ) as $uuid ) {
			$entry = $context->baseline()->get( $uuid );
			if ( null === $entry || $entry->is_tombstoned() || ! isset( $entry->held()[ $site ][ $field ] ) ) {
				continue;
			}
			$other = $context->destination()->identities()->local_key_for( $uuid );
			if ( null === $other || self::field_hash( $destination, $other, $field ) !== ( $entry->fields()[ $field ] ?? '' ) ) {
				continue;
			}
			$fields = $entry->stored_fields();
			unset( $fields[ BaselineEntry::held_key( $site, $field ) ] );
			$context->baseline()->commit( BaselineEntry::active( $entry->uuid(), $entry->type(), $entry->fingerprint(), array_map( 'strval', $fields ), $entry->job_id() ) );
		}
	}

	/**
	 * Whether a resource reads on a site as a deployment left it, once the values StageBridge left
	 * there in place of the baseline's are read as the baseline's (BaselineEntry::held()). So an
	 * Undo of one member that kept the group linked (prepare()) does not make the other members it
	 * relinked read as edited again since. Only for a deployment that wrote the baseline's own state.
	 *
	 * @param BaselineEntry|null $baseline Baseline of the resource.
	 * @param string             $site     Site name.
	 * @param ResourceAdapter    $adapter  The site's adapter.
	 * @param string             $key      Local key.
	 * @param string|null        $deployed Fingerprint the deployment left.
	 */
	public static function as_deployed( ?BaselineEntry $baseline, string $site, ResourceAdapter $adapter, string $key, ?string $deployed ): bool {
		if ( null === $baseline || null === $deployed || $baseline->is_tombstoned() || $baseline->fingerprint() !== $deployed ) {
			return false;
		}
		$held = $baseline->held()[ $site ] ?? array();
		if ( array() === $held || null === $adapter->fingerprint( $key ) ) {
			return false;
		}
		$base   = $baseline->fields();
		$fields = Fingerprint::fields( $adapter->export( $key ) );
		foreach ( $held as $field => $hash ) {
			if ( ( $fields[ $field ] ?? '' ) !== $hash ) {
				continue;
			}
			if ( isset( $base[ $field ] ) ) {
				$fields[ $field ] = $base[ $field ];
			} else {
				unset( $fields[ $field ] );
			}
		}
		ksort( $fields, SORT_STRING );
		ksort( $base, SORT_STRING );
		return $fields === $base;
	}

	/**
	 * Fingerprint of one field of a resource here, empty when it has none.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string          $key     Local key.
	 * @param string          $field   Field.
	 */
	private static function field_hash( ResourceAdapter $adapter, string $key, string $field ): string {
		if ( '' === $key || null === $adapter->fingerprint( $key ) ) {
			return '';
		}
		return Fingerprint::fields( $adapter->export( $key ) )[ $field ] ?? '';
	}
}
