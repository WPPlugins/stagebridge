<?php
/**
 * Translation groups of the records in the posts table.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\Contracts\UserFacingFailure;
use StageBridge\WordPress\ContentLanguages;

defined( 'ABSPATH' ) || exit;

/**
 * Kernel\Contracts\LinksGroupMembers for posts and media: what a multilingual module
 * (ContentLanguages) keeps of a record's translations. Without one, no record has a group.
 *
 * Used by adapters that extend PostRecords.
 */
trait LinksTranslations {

	/**
	 * With a multilingual module, the other members of the page's translation groups load
	 * together, not one by one as each anchor is chosen.
	 *
	 * @param int[] $ids Post IDs of the page.
	 */
	protected function prime_page( array $ids ): void {
		$languages = $this->site->languages();
		if ( null !== $languages ) {
			$languages->prime_posts( $ids );
		}
	}

	/**
	 * Translations are linked through their original (ContentLanguages::TRANSLATIONS).
	 */
	public function group_field(): string {
		return null === $this->site->languages() ? '' : ContentLanguages::TRANSLATIONS;
	}

	/**
	 * UUIDs of the other managed members of its translation group here.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function group_members( string $local_key ): array {
		$languages = $this->site->languages();
		$found     = $this->load( $local_key );
		return null === $languages || null === $found ? array() : $languages->group_members( (int) $found->ID, false );
	}

	/**
	 * Local keys of the other members of its translation group here, those in the trash included, also of a
	 * post in the trash itself.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function group_member_keys( string $local_key ): array {
		$languages = $this->site->languages();
		// In the trash too: a retried Undo compares the group of the post it trashed (Rollback::removed_as_reviewed()).
		$found = $this->load( $local_key ) ?? ( $this->kept_removed( $local_key ) ? $this->post( $local_key ) : null );
		return null === $languages || null === $found ? array() : array_map( 'strval', $languages->group_member_ids( (int) $found->ID, false ) );
	}

	/**
	 * Its payload linked as its translation group would be here without some members.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Payload.
	 * @param string[]             $without   UUIDs of the members left out.
	 * @return array<string, mixed>
	 */
	public function link_without( string $local_key, array $payload, array $without ): array {
		$languages = $this->site->languages();
		$found     = $this->load( $local_key );
		return null === $languages || null === $found ? $payload : $languages->link_without( (int) $found->ID, false, $payload, $without );
	}

	/**
	 * Its payload linked through the translation group this site keeps, when writing it as it is would unlink the others.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Payload.
	 * @return array{payload: array<string, mixed>, others: array<string, string>}|null
	 */
	public function link_kept( string $local_key, array $payload ): ?array {
		$languages = $this->site->languages();
		$found     = $this->load( $local_key );
		return null === $languages || null === $found ? null : $languages->link_kept( (int) $found->ID, false, $payload );
	}

	/**
	 * Why its languages would refuse a write here (TranslationRefused, LanguageMissing), or null.
	 *
	 * @param string|null          $local_key Local key, null when it is new here.
	 * @param array<string, mixed> $payload   Payload.
	 * @throws \RuntimeException When the check fails for another reason.
	 */
	public function write_refusal( ?string $local_key, array $payload ): ?string {
		$languages = $this->site->languages();
		if ( null === $languages ) {
			return null;
		}
		$found = null === $local_key ? null : $this->post( $local_key );
		try {
			$languages->check( $payload, false, null === $found ? 0 : (int) $found->ID );
		} catch ( \RuntimeException $e ) {
			if ( ! $e instanceof UserFacingFailure ) {
				throw $e;
			}
			// Its message is escaped for HTML; the review escapes what it shows.
			return wp_specialchars_decode( $e->getMessage(), ENT_QUOTES );
		}
		return null;
	}
}
