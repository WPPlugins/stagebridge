<?php
/**
 * Tags of content written without a picture that is not here yet.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Content that names a picture the site does not have is written without it, and what the tag said in the
 * payload is kept in the waiting references of the resource (PendingReferences), as pairs of the tag as written
 * and the tag as it was. Reading the resource puts the tags back, so the site still reads as the payload, and
 * the picture is filled in when it arrives. A tag a person changed or copied since is left as they made it.
 */
final class HeldTags {

	/** Field of the waiting references, followed by the part of the resource. */
	public const FIELD = 'tags:';

	/** Field of the tags of content about to be written (before_write()), after a checksum of that content. */
	private const NEXT = 'next tags:';

	/**
	 * Tags in order: as written, as the payload had it, and whether something was left out.
	 *
	 * @var list<array{string, string, bool}>
	 */
	private $tags = array();

	/**
	 * Note one tag.
	 *
	 * @param string $payload Tag in the payload.
	 * @param string $written Tag as written.
	 * @param bool   $omitted Whether something was left out of it.
	 */
	public function add( string $payload, string $written, bool $omitted ): void {
		$this->tags[] = array( $written, $payload, $omitted );
	}

	/**
	 * Whether something was left out of any tag.
	 */
	public function holds(): bool {
		return in_array( true, array_column( $this->tags, 2 ), true );
	}

	/**
	 * What to keep: every tag that reads as one something was left out of, in order, so each can be told apart.
	 *
	 * @return list<string>
	 */
	public function stored(): array {
		$held = array();
		foreach ( $this->tags as $tag ) {
			if ( $tag[2] ) {
				$held[ $tag[0] ] = true;
			}
		}
		$stored = array();
		foreach ( $this->tags as $tag ) {
			if ( isset( $held[ $tag[0] ] ) ) {
				$stored[] = (string) wp_json_encode( array( $tag[0], $tag[1] ) );
			}
		}
		return $stored;
	}

	/**
	 * Waiting references to store right before content is written over other content: those the resource has, and
	 * apart from them the kept tags of the new content with the content they belong to. A request that dies after that
	 * write leaves content that reads as the payload, one that dies before it content that reads as it did. The end of
	 * the write stores the record without them. Null when neither content has kept tags.
	 *
	 * @param array<string, list<string>> $pending  Waiting references of the resource now.
	 * @param array<string, list<string>> $refs     What the write leaves waiting.
	 * @param array<string, string>       $contents New content by part of the resource.
	 * @return array<string, list<string>>|null
	 */
	public static function before_write( array $pending, array $refs, array $contents ): ?array {
		$found = false;
		foreach ( $contents as $part => $content ) {
			$lines = $refs[ self::FIELD . $part ] ?? array();
			unset( $pending[ self::NEXT . $part ] );
			if ( array() !== $lines || isset( $pending[ self::FIELD . $part ] ) ) {
				$pending[ self::NEXT . $part ] = array_merge( array( sha1( $content ) ), $lines );
				$found                         = true;
			}
		}
		return $found ? $pending : null;
	}

	/**
	 * Content with the kept tags put back.
	 *
	 * @param string                      $content Stored content.
	 * @param array<string, list<string>> $pending Waiting references of the resource.
	 * @param string                      $part    Part of the resource this content is.
	 */
	public static function restore( string $content, array $pending, string $part ): string {
		$lines = $pending[ self::FIELD . $part ] ?? array();
		$next  = $pending[ self::NEXT . $part ] ?? array();
		if ( array() !== $next && array_shift( $next ) === sha1( $content ) ) {
			// The write that brought this content did not come to its end.
			$lines = $next;
		}
		$tags = array();
		foreach ( $lines as $stored ) {
			$pair = json_decode( $stored, true );
			if ( is_array( $pair ) && isset( $pair[0], $pair[1] ) && is_string( $pair[0] ) && '' !== $pair[0] && is_string( $pair[1] ) ) {
				$tags[ $pair[0] ][] = $pair[1];
			}
		}
		foreach ( $tags as $written => $payload ) {
			$around = explode( (string) $written, $content );
			if ( count( $around ) !== count( $payload ) + 1 ) {
				continue;
			}
			$content = (string) array_shift( $around );
			foreach ( $around as $at => $rest ) {
				$content .= $payload[ $at ] . $rest;
			}
		}
		return $content;
	}
}
