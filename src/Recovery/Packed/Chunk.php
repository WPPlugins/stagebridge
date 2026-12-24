<?php
/** Exact database JSON envelopes.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Storage\Packs\Format;

defined( 'ABSPATH' ) || exit;

/** One bounded chunk; raw rows never enter the job cursor. */
final class Chunk {
	/** Prefix.
	 *
	 * @var string
	 */
	private $prefix;
	/** Body.
	 *
	 * @var string
	 */
	private $body = '';
	/** Rows.
	 *
	 * @var int
	 */
	private $rows = 0;
	/** Limit.
	 *
	 * @var int
	 */
	private $limit;
	/** Value references of the admitted rows.
	 *
	 * @var int
	 */
	private $large = 0;
	/** Key columns that must be unique in this chunk, or none.
	 *
	 * @var list<string>
	 */
	private $keys;
	/** Keys admitted so far, when the key columns are checked.
	 *
	 * @var array<string,true>
	 */
	private $seen = array();
	/**
	 * Bind the registered dependencies.
	 *
	 * @param string   $table Exact source table.
	 * @param int      $limit Exact byte ceiling.
	 * @param string[] $keys  Key columns whose values must never repeat in the chunk (capture only).
	 */
	public function __construct( string $table, int $limit = Format::PACK_DATABASE_CHUNK_BYTES, array $keys = array() ) {
		$this->keys   = $keys;
		$this->prefix = '{"table":' . Catalogue::encode( $table ) . ',"rows":[';
		$this->limit  = $limit;
		Format::check( strlen( $this->prefix ) + 2 <= $limit );
	}
	/**
	 * Admit.
	 *
	 * @param array<string,mixed> $row Admitted encoded row.
	 * @throws \RuntimeException When the bounded operation cannot continue safely.
	 */
	public function admit( array $row ): bool {
		$json = Catalogue::encode( $row );
		if ( array() !== $this->keys ) {
			// Fail closed: a backup that holds one key twice cannot be restored as it was, so it is never written.
			$id = '';
			foreach ( $this->keys as $key ) {
				$value = $row[ $key ] ?? null;
				$id   .= bin2hex( is_array( $value ) ? (string) hex2bin( (string) ( $value['x'] ?? '' ) ) : (string) $value ) . ( is_array( $value ) && isset( $value['t'] ) ? '@' . $value['t'] : '' ) . ',';
			}
			if ( isset( $this->seen[ $id ] ) ) {
				throw new \RuntimeException( function_exists( '__' ) ? __( 'The same table row was read twice while the backup was made, so the backup was stopped instead of saving a damaged copy. Try again.', 'stagebridge' ) : 'The same table row was read twice while the backup was made.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
			}
			$this->seen[ $id ] = true;
		}
		if ( strlen( $this->prefix ) + strlen( $this->body ) + strlen( $json ) + ( $this->rows > 0 ? 1 : 0 ) + 2 > $this->limit ) {
			if ( 0 === $this->rows ) {
				throw new \RuntimeException( 'A database row exceeds the restore chunk byte limit.' );
			}
			return false;
		}
		$this->body .= ( $this->rows > 0 ? ',' : '' ) . $json;
		++$this->rows;
		$this->large += count( self::references( $row ) );
		return true;
	}
	/** Final exact bytes, including the envelope. */
	public function bytes(): string {
		return $this->prefix . $this->body . ']}';
	}
	/** Rows admitted. */
	public function count(): int {
		return $this->rows;
	}
	/** Value references of the admitted rows. */
	public function large(): int {
		return $this->large;
	}
	/**
	 * Values of a stored row saved as their own entries, in column order: {"l": reference}.
	 *
	 * @param array<string,mixed> $row Stored row.
	 * @return array<string,array<string,mixed>> Reference by column.
	 */
	public static function references( array $row ): array {
		$refs = array();
		foreach ( $row as $column => $value ) {
			if ( is_array( $value ) && array_key_exists( 'l', $value ) ) {
				Format::check( 1 === count( $value ) && is_array( $value['l'] ) );
				$refs[ (string) $column ] = $value['l'];
			}
		}
		return $refs;
	}
}
