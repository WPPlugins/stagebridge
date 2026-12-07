<?php
/**
 * Field-level recovery with protected destination-local material.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Selected fields whose exact prior storage cannot be rebuilt from the
 * portable export alone, for example a local URL spelling, an attachment ID
 * or pending reference state.
 *
 * Before the kernel overwrites approved fields it calls preserve_fields()
 * on the destination and keeps the returned material inside the protected
 * recovery copy. It records the material's hash (RecoveryMaterial::hash())
 * on the job item. Undo checks that hash, and that the material covers
 * every field of the mask (RecoveryMaterial::check()), before any write;
 * the destination runtime checks both again. Store each field's material
 * under RecoveryMaterial::field_key( $field ), using RecoveryMaterial::encode().
 */
interface RestoresSelectedFields extends SelectedFields {

	/**
	 * Keep the current destination-local storage of the approved fields.
	 *
	 * Must cover every field of the mask, including fields that are absent
	 * now, and must throw when that is not possible. Idempotent per operation.
	 *
	 * @param string   $local_key    Local key.
	 * @param string[] $fields       Approved mask.
	 * @param string   $operation_id Operation ID.
	 * @return array<string,int|string>
	 */
	public function preserve_fields( string $local_key, array $fields, string $operation_id ): array;

	/**
	 * Restore exactly the approved fields from checked recovery material.
	 *
	 * Preserve every unselected field and unknown sibling. Must validate the
	 * material for every field of the mask before writing anything.
	 *
	 * @param string                   $uuid         Resource UUID.
	 * @param string|null              $local_key    Destination key.
	 * @param array<string,mixed>      $payload      Selected portable before-image.
	 * @param string[]                 $fields       Approved mask.
	 * @param array<string,int|string> $material     Checked protected material.
	 * @param string                   $operation_id Recovery operation ID.
	 */
	public function restore_fields( string $uuid, ?string $local_key, array $payload, array $fields, array $material, string $operation_id ): string;
}
