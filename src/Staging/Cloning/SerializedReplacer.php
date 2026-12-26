<?php
/**
 * Replacement inside PHP serialized data.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Cloning;

defined( 'ABSPATH' ) || exit;

/**
 * Applies a text replacement to a database value without breaking PHP
 * serialized data.
 *
 * Serialized values are parsed token by token and rebuilt, so every string
 * length prefix is recalculated. Nothing is ever unserialized: objects are
 * never created, so no constructor, wakeup or destructor can run, and object
 * properties are rewritten like array values. Array keys and property names
 * are kept as they are, the same way URL tokens leave keys alone.
 *
 * Custom serialized objects (C:) hold data only their class can read; they
 * are copied untouched. Values nested deeper than MAX_DEPTH are left
 * completely untouched, because rewriting them as text would corrupt their
 * lengths.
 *
 * A value that is not serialized never comes out as serialized data: only a
 * value that follows the format exactly is rebuilt, and one that begins like
 * serialized data without following it is left completely untouched, because
 * a text replacement could make a wrong length right. All other values are
 * plain text.
 */
final class SerializedReplacer {

	/**
	 * Deepest nesting that is parsed.
	 */
	public const MAX_DEPTH = 256;

	/**
	 * Not serialized data.
	 */
	private const NOT_SERIALIZED = 1;

	/**
	 * Serialized data nested too deeply.
	 */
	private const TOO_DEEP = 2;

	/**
	 * Start of a value PHP may read as serialized data holding text, also behind the spaces WordPress cuts off.
	 */
	private const BEGINS_SERIALIZED = '/^[ \n\r\t\x0B\0]*[aOCEsS]:\+?[0-9]+:["{]/';

	/**
	 * Text replacement.
	 *
	 * @var callable(string): string
	 */
	private $callback;

	/**
	 * Current nesting while rewriting serialized values held in strings.
	 *
	 * @var int
	 */
	private $nesting = 0;

	/**
	 * Constructor.
	 *
	 * @param callable(string): string $callback Replacement for one piece of text.
	 */
	public function __construct( callable $callback ) {
		$this->callback = $callback;
	}

	/**
	 * Replace in a value.
	 *
	 * @param string $value Database value.
	 */
	public function replace( string $value ): string {
		if ( '' === $value ) {
			return $value;
		}

		if ( self::looks_serialized( $value ) && $this->nesting < self::MAX_DEPTH ) {
			++$this->nesting;
			try {
				$offset = 0;
				$result = $this->value( $value, $offset, $this->nesting );
				if ( strlen( $value ) === $offset ) {
					return $result;
				}
			} catch ( \UnexpectedValueException $e ) {
				if ( self::TOO_DEEP === $e->getCode() ) {
					return $value;
				}
			} finally {
				--$this->nesting;
			}
		}

		if ( 1 === preg_match( self::BEGINS_SERIALIZED, $value ) ) {
			return $value;
		}

		return ( $this->callback )( $value );
	}

	/**
	 * Cheap test before parsing.
	 *
	 * @param string $value Value.
	 */
	private static function looks_serialized( string $value ): bool {
		if ( 'N;' === $value ) {
			return true;
		}
		$last = substr( $value, -1 );
		return strlen( $value ) >= 4 && ':' === $value[1] && false !== strpos( 'abidsOCrRE', $value[0] ) && ( ';' === $last || '}' === $last );
	}

	/**
	 * Parse one serialized value at an offset and return it rebuilt.
	 *
	 * @param string $data   Serialized data.
	 * @param int    $offset Offset, moved past the value.
	 * @param int    $depth  Nesting depth.
	 * @throws \UnexpectedValueException When the data is not serialized or too deep.
	 */
	private function value( string $data, int &$offset, int $depth ): string {
		if ( $depth > self::MAX_DEPTH ) {
			throw new \UnexpectedValueException( 'Too deep.', self::TOO_DEEP ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$type = $data[ $offset ] ?? '';
		if ( 'N' === $type ) {
			$this->expect( $data, $offset, 'N;' );
			return 'N;';
		}

		$this->expect( $data, $offset, $type . ':' );
		switch ( $type ) {
			case 'b':
			case 'i':
			case 'r':
			case 'R':
				$number = $this->until( $data, $offset, ';', '/^-?[0-9]+$/D' );
				return $type . ':' . $number . ';';

			case 'd':
				$number = $this->until( $data, $offset, ';', '/^(-?[0-9]+(\.[0-9]+)?([eE][+-]?[0-9]+)?|-?INF|NAN)$/D' );
				return 'd:' . $number . ';';

			case 's':
				$text = $this->string( $data, $offset );
				$this->expect( $data, $offset, ';' );
				$text = $this->replace( $text );
				return 's:' . strlen( $text ) . ':"' . $text . '";';

			case 'E':
				$name = $this->string( $data, $offset );
				$this->expect( $data, $offset, ';' );
				return 'E:' . strlen( $name ) . ':"' . $name . '";';

			case 'a':
				$count = (int) $this->until( $data, $offset, ':', '/^[0-9]+$/D' );
				return 'a:' . $count . ':{' . $this->members( $data, $offset, $count, $depth ) . '}';

			case 'O':
				$class = $this->string( $data, $offset );
				$this->expect( $data, $offset, ':' );
				$count = (int) $this->until( $data, $offset, ':', '/^[0-9]+$/D' );
				return 'O:' . strlen( $class ) . ':"' . $class . '":' . $count . ':{' . $this->members( $data, $offset, $count, $depth ) . '}';

			case 'C':
				$start = $offset - 2;
				$this->string( $data, $offset );
				$this->expect( $data, $offset, ':' );
				$length = (int) $this->until( $data, $offset, ':', '/^[0-9]+$/D' );
				$this->expect( $data, $offset, '{' );
				if ( $offset + $length >= strlen( $data ) || '}' !== $data[ $offset + $length ] ) {
					throw new \UnexpectedValueException( 'Bad custom object.', self::NOT_SERIALIZED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
				}
				$offset += $length + 1;
				return substr( $data, $start, $offset - $start );
		}

		throw new \UnexpectedValueException( 'Unknown type.', self::NOT_SERIALIZED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
	}

	/**
	 * Parse the key and value pairs of an array or object and the closing brace.
	 *
	 * Keys are copied as they are.
	 *
	 * @param string $data   Serialized data.
	 * @param int    $offset Offset after the count.
	 * @param int    $count  Number of pairs.
	 * @param int    $depth  Nesting depth of the container.
	 * @throws \UnexpectedValueException When the data is not serialized or too deep.
	 */
	private function members( string $data, int &$offset, int $count, int $depth ): string {
		$this->expect( $data, $offset, '{' );
		$out = '';
		for ( $i = 0; $i < $count; $i++ ) {
			$type = $data[ $offset ] ?? '';
			if ( 'i' !== $type && 's' !== $type ) {
				throw new \UnexpectedValueException( 'Bad key.', self::NOT_SERIALIZED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
			$start = $offset;
			$this->expect( $data, $offset, $type . ':' );
			if ( 'i' === $type ) {
				$this->until( $data, $offset, ';', '/^-?[0-9]+$/D' );
			} else {
				$this->string( $data, $offset );
				$this->expect( $data, $offset, ';' );
			}
			$out .= substr( $data, $start, $offset - $start );
			$out .= $this->value( $data, $offset, $depth + 1 );
		}
		$this->expect( $data, $offset, '}' );
		return $out;
	}

	/**
	 * Parse a length prefixed, double quoted string: 12:"...".
	 *
	 * @param string $data   Serialized data.
	 * @param int    $offset Offset of the length.
	 * @return string The string's bytes.
	 * @throws \UnexpectedValueException When the data is not serialized.
	 */
	private function string( string $data, int &$offset ): string {
		$length = (int) $this->until( $data, $offset, ':', '/^[0-9]+$/D' );
		$this->expect( $data, $offset, '"' );
		if ( $offset + $length + 1 > strlen( $data ) || '"' !== $data[ $offset + $length ] ) {
			throw new \UnexpectedValueException( 'Bad string length.', self::NOT_SERIALIZED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$text    = (string) substr( $data, $offset, $length );
		$offset += $length + 1;
		return $text;
	}

	/**
	 * Read up to a delimiter, check the text and move past the delimiter.
	 *
	 * Patterns need the D flag: without it "$" also matches before a line break at the end.
	 *
	 * @param string $data      Serialized data.
	 * @param int    $offset    Offset.
	 * @param string $delimiter Delimiter.
	 * @param string $pattern   Pattern the text must match.
	 * @throws \UnexpectedValueException When the delimiter is missing or the text does not match.
	 */
	private function until( string $data, int &$offset, string $delimiter, string $pattern ): string {
		$end = strpos( $data, $delimiter, $offset );
		if ( false === $end || $end - $offset > 32 ) {
			throw new \UnexpectedValueException( 'Missing delimiter.', self::NOT_SERIALIZED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$text = substr( $data, $offset, $end - $offset );
		if ( 1 !== preg_match( $pattern, $text ) ) {
			throw new \UnexpectedValueException( 'Bad token.', self::NOT_SERIALIZED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$offset = $end + 1;
		return $text;
	}

	/**
	 * Move past an expected literal.
	 *
	 * @param string $data     Serialized data.
	 * @param int    $offset   Offset.
	 * @param string $expected Literal.
	 * @throws \UnexpectedValueException When it is not there.
	 */
	private function expect( string $data, int &$offset, string $expected ): void {
		if ( substr( $data, $offset, strlen( $expected ) ) !== $expected ) {
			throw new \UnexpectedValueException( 'Unexpected token.', self::NOT_SERIALIZED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$offset += strlen( $expected );
	}
}
