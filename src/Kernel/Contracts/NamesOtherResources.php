<?php
/**
 * Settings that name another resource.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose resource can be one reference and nothing else, such as the setting that
 * says which page is the homepage.
 *
 * Written while the page is not on the destination, such a setting would lose the good value it has there and
 * point at nothing. So the kernel leaves it as it is instead (Kernel\SettingTargets). Every method reads the
 * adapter's own site only.
 */
interface NamesOtherResources {

	/**
	 * Why this site cannot use what a payload names: SettingTargets::MISSING, SettingTargets::UNPUBLISHED, or ''
	 * when it can, or when the payload names nothing.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 */
	public function target_problem( array $payload ): string;

	/**
	 * UUIDs a payload names that this site does not have.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function lacks( array $payload ): array;

	/**
	 * Names of what a resource here names, by UUID.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, string>
	 */
	public function targets( string $local_key ): array;

	/**
	 * Whether a resource here holds a link that cannot be read, such as one to a page in the trash. Nobody cleared
	 * it, while its payload says it names nothing.
	 *
	 * @param string $local_key Local key.
	 */
	public function points_nowhere( string $local_key ): bool;

	/**
	 * Whether a resource here holds a link, readable or not.
	 *
	 * @param string $local_key Local key.
	 */
	public function points( string $local_key ): bool;

	/**
	 * Local key of the resource that must not name the same thing as this one, '' for none. The homepage and the
	 * posts page are such a pair: with one page for both, visitors see the list of posts as the homepage.
	 *
	 * @param string $local_key Local key.
	 */
	public function counterpart( string $local_key ): string;

	/**
	 * Local key of the setting without which a payload would bring up something old here, '' for none. A site that
	 * shows its latest posts can still have a homepage stored from years ago: switched to a fixed homepage without
	 * the new one, it would show that.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 */
	public function relies_on( array $payload ): string;

	/**
	 * Whether two resources would name the same thing here.
	 *
	 * @param array<string, mixed>      $payload     Payload of the one that would be written.
	 * @param array<string, mixed>|null $counterpart Payload its counterpart will have, null when it stays as it is here.
	 */
	public function names_same( array $payload, ?array $counterpart ): bool;

	/**
	 * Pages the settings here name, which WordPress would take out of those settings if they went to the trash.
	 *
	 * @return array<string, list<string>> Local keys of the settings, by the page's "type:local key".
	 */
	public function named_pages(): array;
}
