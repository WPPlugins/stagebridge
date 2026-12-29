<?php
/**
 * Upload folders that only staging closes to visitors.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Files\Filesystem;
use StageBridge\Files\PortableName;
use StageBridge\Staging\Configure\StagingWriter;

defined( 'ABSPATH' ) || exit;

/**
 * A plugin often keeps private files in a folder of uploads that it closes with an .htaccess or a web.config,
 * such as the files of paid downloads. StageBridge never copies those two files between the sites, so on live
 * the files of such a folder could be opened by anyone until the plugin closes it there too. The review of a
 * pull says so (DeploymentService::mark_closed_folders()).
 *
 * It reads the rules that decide about one file, from the uploads folder down to the folder it is in, on both
 * sites. It follows the usual ways to close a folder and writes nothing. A rule it does not know closes nothing.
 */
final class ClosedFolders {

	private const LOCATION = 'uploads/';

	/**
	 * Patterns of one rule file PHP may give up on, and seconds its patterns may take together. Anyone who can write
	 * in uploads can fill a rule file with slow ones.
	 */
	private const GIVEN_UP = 20;
	private const SECONDS  = 1.0;

	/**
	 * Patterns PHP gave up on, and seconds spent on patterns, in the rule file that is read now.
	 *
	 * @var array{given_up: int, seconds: float}
	 */
	private static $spent = array(
		'given_up' => 0,
		'seconds'  => 0.0,
	);

	/**
	 * Uploads folder and reader per site.
	 *
	 * @var array{staging: array{root: string, reader: StagingWriter}, live: array{root: string, reader: StagingWriter}}
	 */
	private $sites;

	/**
	 * Rules read, by site and folder.
	 *
	 * @var array<string, array{htaccess: string, config: string}>
	 */
	private $rules = array();

	/**
	 * Constructor.
	 *
	 * @param string     $staging    Staging's uploads folder.
	 * @param string     $live       Live's uploads folder.
	 * @param Filesystem $filesystem Filesystem both are read through.
	 */
	public function __construct( string $staging, string $live, Filesystem $filesystem ) {
		$this->sites = array(
			'staging' => self::site( $staging, $filesystem ),
			'live'    => self::site( $live, $filesystem ),
		);
	}

	/**
	 * The folder staging closes a file with when live does not close it, or null.
	 *
	 * @param string $path Portable path, such as "uploads/private/order.pdf".
	 * @return string|null Portable folder, such as "uploads/private".
	 */
	public function of( string $path ): ?string {
		if ( 0 !== strpos( $path, self::LOCATION ) ) {
			return null;
		}
		// The folders on disk and the rules in them know the real names.
		$relative = PortableName::decode( substr( $path, strlen( self::LOCATION ) ) );
		$folder   = $this->closed_by( 'staging', $relative );
		if ( null === $folder || null !== $this->closed_by( 'live', $relative ) ) {
			return null;
		}
		return PortableName::encode( rtrim( self::LOCATION . $folder, '/' ) );
	}

	/**
	 * The folder whose rules close a file on one site, or null when it is open.
	 *
	 * @param string $site     A key of $sites.
	 * @param string $relative Path of the file in uploads.
	 */
	private function closed_by( string $site, string $relative ): ?string {
		$parts  = explode( '/', $relative );
		$folder = '';
		$closed = null;
		$count  = count( $parts );
		for ( $level = 0; $level < $count; $level++ ) {
			$rules   = $this->rules( $site, $folder );
			$rest    = implode( '/', array_slice( $parts, $level ) );
			$answers = array();
			foreach ( array( 'htaccess', 'config' ) as $kind ) {
				$answer = 'htaccess' === $kind ? self::htaccess( $rules[ $kind ], $rest ) : self::web_config( $rules[ $kind ], $rest );
				// Rules that were not all tried say nothing for sure: then the review rather warns once too often.
				$answers[] = self::stopped() ? 'staging' === $site : $answer;
			}
			if ( in_array( true, $answers, true ) ) {
				$closed = $folder;
			} elseif ( in_array( false, $answers, true ) ) {
				// A folder further down may open again what one above it closes.
				$closed = null;
			}
			$folder = ltrim( $folder . '/' . $parts[ $level ], '/' );
		}
		return $closed;
	}

	/**
	 * Whether the rules of an .htaccess close a file: true, false when they open it, null when they say nothing.
	 *
	 * @param string $rules Contents of the .htaccess.
	 * @param string $path  Path of the file from the folder the .htaccess is in.
	 */
	public static function htaccess( string $rules, string $path ): ?bool {
		self::start_file();
		$name       = PortableName::last( $path );
		$folder     = null;
		$file       = null;
		$rewritten  = false;
		$conditions = array();
		// Sections the current line is in: whether each one is about this file.
		$sections = array();
		$rules    = (string) preg_replace( '/\\\\\r?\n/', ' ', $rules );
		foreach ( (array) preg_split( '/\R/', $rules ) as $line ) {
			$line = trim( (string) preg_replace( '/\s+/', ' ', (string) $line ) );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			if ( 1 === preg_match( '#^</#', $line ) ) {
				array_pop( $sections );
				continue;
			}
			if ( 1 === preg_match( '/^<\s*(\w+)\s*(.*?)\s*>$/', $line, $found ) ) {
				$sections[] = self::section( strtolower( $found[1] ), $found[2], $name );
				continue;
			}
			if ( in_array( 'no', $sections, true ) ) {
				continue;
			}
			if ( 1 === preg_match( '/^RewriteCond (.+)$/i', $line, $found ) ) {
				$conditions[] = $found[1];
				continue;
			}
			if ( 1 === preg_match( '/^RewriteRule ("[^"]*"|\S+) (.+)$/i', $line, $found ) ) {
				$rewritten  = $rewritten || self::rewritten( trim( $found[1], '"' ), $found[2], $conditions, $path );
				$conditions = array();
				continue;
			}
			$answer = self::access( $line, $path, in_array( 'file', $sections, true ) ? $file : $folder );
			if ( null === $answer ) {
				continue;
			}
			// What a section says about the file wins over what is said about the whole folder.
			if ( in_array( 'file', $sections, true ) ) {
				$file = $answer;
			} else {
				$folder = $answer;
			}
		}
		return $rewritten ? true : ( $file ?? $folder );
	}

	/**
	 * Whether the rules of a web.config close a file: true, or null when they say nothing.
	 *
	 * @param string $rules Contents of the web.config.
	 * @param string $path  Path of the file from the folder the web.config is in.
	 */
	public static function web_config( string $rules, string $path ): ?bool {
		self::start_file();
		// No "<" can stand inside a tag, and what is never closed goes to the end: so no text is read again and again.
		$rules = (string) preg_replace( array( '/<!--.*?(?:-->|\z)/s', '#<location\b[^<>]*\bpath\s*=\s*"[^".<>][^"<>]*"[^<>]*(?:(?<=/)>|(?<!/)>.*?(?:</location>|\z))#is' ), '', $rules );
		if ( '' === trim( $rules ) ) {
			return null;
		}
		if ( 1 === preg_match( '/<deny\b[^<>]*\busers\s*=\s*"[^"]*[*?]/i', $rules ) || 1 === preg_match( '/<remove\b[^<>]*\busers\s*=\s*"\*"/i', $rules ) ) {
			return true;
		}
		if ( 1 === preg_match( '/<add\b(?=[^<>]*\baccessType\s*=\s*"Deny")(?=[^<>]*\busers\s*=\s*"[^"]*[*?])/i', $rules ) ) {
			return true;
		}
		$extension = strtolower( (string) strrchr( PortableName::last( $path ), '.' ) );
		if ( 1 === preg_match( '#<fileExtensions\b[^<>]*\ballowUnlisted\s*=\s*"false"[^<>]*?(/>|>(.*?)(?:</fileExtensions>|\z))#is', $rules, $found ) ) {
			return 1 === preg_match( '/<add\b(?=[^<>]*\bfileExtension\s*=\s*"' . preg_quote( $extension, '/' ) . '")(?=[^<>]*\ballowed\s*=\s*"true")/i', $found[2] ?? '' ) ? null : true;
		}
		foreach ( (array) preg_split( '/<rule\b/i', $rules ) as $rule ) {
			if ( 1 === preg_match( '/<action\b[^<>]*\btype\s*=\s*"(AbortRequest|CustomResponse)"/i', (string) $rule ) && 1 === preg_match( '/<match\b[^<>]*\burl\s*=\s*"([^"]*)"/i', (string) $rule, $found ) && self::matches( html_entity_decode( $found[1], ENT_QUOTES ), $path, true ) ) {
				return true;
			}
		}
		return null;
	}

	/**
	 * What a section means for a file: "file" when it is about this file, "no" when its rules do not count here,
	 * "all" when it changes nothing, such as IfModule.
	 *
	 * @param string $kind Section, lower case.
	 * @param string $what What it is about.
	 * @param string $name File name.
	 */
	private static function section( string $kind, string $what, string $name ): string {
		if ( 'filesmatch' === $kind || ( 'files' === $kind && 0 === strpos( $what, '~' ) ) ) {
			return self::matches( trim( ltrim( $what, '~' ), ' "\'' ), $name, false ) ? 'file' : 'no';
		}
		if ( 'files' === $kind ) {
			$pattern = strtr(
				preg_quote( trim( $what, ' "\'' ), '#' ),
				array(
					'\*' => '.*',
					'\?' => '.',
				)
			);
			return self::matches( '^' . $pattern . '$', $name, false ) ? 'file' : 'no';
		}
		if ( 'limit' === $kind ) {
			return 1 === preg_match( '/\bGET\b/i', $what ) ? 'all' : 'no';
		}
		return in_array( $kind, array( 'limitexcept', 'if', 'elseif', 'else', 'requirenone' ), true ) ? 'no' : 'all';
	}

	/**
	 * What one access rule says: true when it closes, false when it opens, null for any other line.
	 *
	 * @param string    $line Rule.
	 * @param string    $path Path of the file.
	 * @param bool|null $now  What the rules before it say.
	 */
	private static function access( string $line, string $path, ?bool $now ): ?bool {
		if ( 1 === preg_match( '/^(deny from all|Require all denied)$/i', $line ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^(allow from all|Require all granted)$/i', $line ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^Order allow ?, ?deny$/i', $line ) ) {
			// Nobody gets in unless a rule lets them.
			return $now ?? true;
		}
		if ( 1 === preg_match( '/^Require (valid-user|user|group|ip|host|forward-dns|local|expr|env)\b/i', $line ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^Redirect(?:Match)? (?:403|404|410|gone) (\S+)/i', $line, $found ) ) {
			$pattern = trim( $found[1], '"' );
			return '/' === $pattern || ( 0 === stripos( $line, 'RedirectMatch' ) && self::matches( $pattern, '/' . $path, false ) ) ? true : null;
		}
		return null;
	}

	/**
	 * Whether a rewrite rule refuses a file or hands it to a script that decides who gets it.
	 *
	 * @param string   $pattern    Pattern of the rule.
	 * @param string   $rest       Target and flags.
	 * @param string[] $conditions Conditions before it.
	 * @param string   $path       Path of the file.
	 */
	private static function rewritten( string $pattern, string $rest, array $conditions, string $path ): bool {
		$flags   = self::flags( $rest );
		$refuses = 1 === preg_match( '/[\[,] ?(?:F|G|forbidden|gone|R=40[0-9]|R=410)(?: ?,|\]$)/i', $flags );
		$script  = 1 === preg_match( '/^\S*\.php\b/i', $rest );
		$negated = 0 === strpos( $pattern, '!' );
		$any     = 1 === preg_match( '/[\[,] ?(?:NC|nocase)(?: ?,|\]$)/i', $flags );
		if ( ( ! $refuses && ! $script ) || self::matches( $negated ? substr( $pattern, 1 ) : $pattern, $path, $any ) === $negated ) {
			return false;
		}
		$conditions = implode( "\n", $conditions );
		if ( '' === $conditions ) {
			return true;
		}
		if ( $script ) {
			// Not one that makes a missing file, or picks another picture format for a browser.
			return 1 !== preg_match( '/ !-[fs]\b|HTTP_ACCEPT/i', $conditions );
		}
		// One that asks who the visitor is. A rule against links from other sites still opens a typed address.
		return 1 === preg_match( '/HTTP_COOKIE|REMOTE_ADDR|REMOTE_USER|HTTP_REFERER/i', $conditions ) && 1 !== preg_match( '/HTTP_REFERER\S* !\^\$/i', $conditions );
	}

	/**
	 * The flags at the end of a rewrite rule with their brackets, such as "[F,L]", or an empty string.
	 *
	 * Found without a pattern: one that looks for the first bracket takes minutes on a long line of them.
	 *
	 * @param string $rest Target and flags.
	 */
	private static function flags( string $rest ): string {
		if ( ']' !== substr( $rest, -1 ) ) {
			return '';
		}
		$before = strrpos( substr( $rest, 0, -1 ), ']' );
		return (string) strstr( false === $before ? $rest : substr( $rest, $before + 1 ), '[' );
	}

	/**
	 * Begin a rule file: none of its patterns was tried yet.
	 */
	private static function start_file(): void {
		self::$spent = array(
			'given_up' => 0,
			'seconds'  => 0.0,
		);
	}

	/**
	 * Whether the patterns of the rule file read last took too long, so the rest was not tried.
	 */
	private static function stopped(): bool {
		return self::$spent['given_up'] >= self::GIVEN_UP || self::$spent['seconds'] >= self::SECONDS;
	}

	/**
	 * Whether a pattern of a server rule matches. One PHP cannot read matches nothing, and neither does any more
	 * pattern of a file whose patterns took too long.
	 *
	 * @param string $pattern Regular expression without delimiters.
	 * @param string $text    Text.
	 * @param bool   $any     Whether small and capital letters are the same.
	 */
	private static function matches( string $pattern, string $text, bool $any ): bool {
		if ( self::stopped() ) {
			return false;
		}
		$start = microtime( true );
		$found = @preg_match( '#' . str_replace( '#', '\#', $pattern ) . '#' . ( $any ? 'i' : '' ), $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The pattern is a person's or a plugin's.
		// A pattern with a mistake in it costs next to nothing and does not count.
		if ( false === $found && ! in_array( preg_last_error(), array( PREG_NO_ERROR, PREG_INTERNAL_ERROR ), true ) ) {
			++self::$spent['given_up'];
		}
		self::$spent['seconds'] += microtime( true ) - $start;
		return 1 === $found;
	}

	/**
	 * Rules in one folder of a site. A file that cannot be read says nothing.
	 *
	 * @param string $site   A key of $sites.
	 * @param string $folder Folder in uploads, empty for uploads itself.
	 * @return array{htaccess: string, config: string}
	 */
	private function rules( string $site, string $folder ): array {
		$key = $site . ':' . $folder;
		if ( ! isset( $this->rules[ $key ] ) ) {
			$this->rules[ $key ] = array(
				'htaccess' => $this->read( $site, $folder, '.htaccess' ),
				'config'   => $this->read( $site, $folder, 'web.config' ),
			);
		}
		return $this->rules[ $key ];
	}

	/**
	 * Contents of one rule file, or an empty string.
	 *
	 * @param string $site   A key of $sites.
	 * @param string $folder Folder in uploads.
	 * @param string $name   File name.
	 */
	private function read( string $site, string $folder, string $name ): string {
		$place = $this->sites[ $site ];
		try {
			return (string) $place['reader']->read( $place['root'] . ( '' === $folder ? '' : '/' . $folder ) . '/' . $name );
		} catch ( \Exception $e ) {
			// A link, or a file PHP may not read: a check never fails for a note.
			unset( $e );
			return '';
		}
	}

	/**
	 * One site's uploads folder and its reader.
	 *
	 * @param string     $root       Uploads folder.
	 * @param Filesystem $filesystem Filesystem.
	 * @return array{root: string, reader: StagingWriter}
	 */
	private static function site( string $root, Filesystem $filesystem ): array {
		$root = rtrim( $root, '/' );
		return array(
			'root'   => $root,
			'reader' => new StagingWriter( $root, $filesystem ),
		);
	}
}
