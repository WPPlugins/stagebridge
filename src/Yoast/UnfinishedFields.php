<?php
/**
 * Waiting Yoast fields that could not be finished when their target arrived.
 *
 * @package StageBridge
 */

namespace StageBridge\Yoast;

use StageBridge\Kernel\Contracts\UserFacingFailure;
use StageBridge\WordPress\CombinesPendingFailures;

defined( 'ABSPATH' ) || exit;

/**
 * The arriving category or image item fails with this note, naming the pages
 * whose fields wait. Several pages waiting for one arrival make one note.
 *
 * Another SEO overlay (Rank Math) extends it with its own wording only
 * (sentences()); failures are combined per class, so each plugin's pages are
 * named in that plugin's own note.
 */
class UnfinishedFields extends \RuntimeException implements CombinesPendingFailures, UserFacingFailure {

	/**
	 * Plain titles of the pages whose fields wait.
	 *
	 * @var list<string>
	 */
	private $titles;

	/**
	 * Constructor.
	 *
	 * @param string[]        $titles   Page titles, as WordPress returns them.
	 * @param \Throwable|null $previous Cause, chained and never shown.
	 */
	final public function __construct( array $titles = array(), ?\Throwable $previous = null ) {
		$plain = array();
		foreach ( $titles as $title ) {
			// Shown as text: entities WordPress adds to titles are decoded; escaping happens where the note is shown.
			$plain[] = html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' );
		}
		$this->titles = $plain;
		parent::__construct( self::note( $plain ), 0, $previous );
	}

	/**
	 * Titles named by this failure.
	 *
	 * @return list<string>
	 */
	public function titles(): array {
		return $this->titles;
	}

	/**
	 * One note naming every page of several failures.
	 *
	 * @param \Throwable[] $failures Failures of this class.
	 */
	public static function combine( array $failures ): \RuntimeException {
		$titles = array();
		foreach ( $failures as $failure ) {
			if ( $failure instanceof static ) {
				$titles = array_merge( $titles, $failure->titles() );
			}
		}
		return new static( $titles, $failures[0] ?? null );
	}

	/**
	 * Translated note: up to three titles, then how many more.
	 *
	 * @param string[] $titles Plain titles.
	 */
	private static function note( array $titles ): string {
		$sentences = static::sentences();
		$quoted    = array_map(
			static function ( string $title ): string {
				/* translators: %s: page or post title. */
				return sprintf( __( '“%s”', 'stagebridge' ), $title );
			},
			array_slice( $titles, 0, 3 )
		);
		$more      = count( $titles ) - count( $quoted );
		if ( array() === $quoted ) {
			$pages = __( 'a page', 'stagebridge' );
		} elseif ( $more > 0 ) {
			/* translators: 1: comma separated quoted page titles, 2: number of further pages. */
			$pages = sprintf( _n( '%1$s and %2$d more page', '%1$s and %2$d more pages', $more, 'stagebridge' ), implode( ', ', $quoted ), $more );
		} elseif ( 1 === count( $quoted ) ) {
			$pages = $quoted[0];
		} else {
			$last = (string) array_pop( $quoted );
			/* translators: 1: the first thing, 2: the second thing. */
			$pages = sprintf( __( '%1$s and %2$s', 'stagebridge' ), implode( ', ', $quoted ), $last );
		}
		return sprintf( count( $titles ) > 1 ? $sentences['many'] : $sentences['one'], $pages );
	}

	/**
	 * The translated note, with %s for the page or pages: 'one' for a single page, 'many' for several.
	 *
	 * @return array{one:string,many:string}
	 */
	protected static function sentences(): array {
		return array(
			/* translators: %s: the page, for example “Spring sale”. */
			'one'  => __( 'The category or image arrived, but the Yoast SEO fields of %s that wait for it could not be finished. To finish them, change one of that page’s SEO fields on the source; the next copy then finishes the waiting fields too.', 'stagebridge' ),
			/* translators: %s: the pages, for example “Spring sale”, “About” and 2 more pages. */
			'many' => __( 'The category or image arrived, but the Yoast SEO fields of %s that wait for it could not be finished. To finish them, change one SEO field of each of these pages on the source; the next copy then finishes the waiting fields too.', 'stagebridge' ),
		);
	}
}
