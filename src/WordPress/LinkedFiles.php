<?php
/**
 * Opens a site's own pages and checks their local files load.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Kernel\Contracts\ChecksLinkedFiles;

defined( 'ABSPATH' ) || exit;

/**
 * Opens a page of the destination with a server side request to its own
 * address, as a signed out visitor (no cookies or credentials of the
 * person), and checks that the style sheets, scripts, preloaded fonts and
 * styles it links, and the files those local style sheets link through
 * url(), load. Only URLs on the destination's own host and port under
 * wp-content/uploads, wp-content/plugins or wp-content/themes are ever
 * requested. Redirects are not followed by the transport: a page redirect
 * is followed by hand, at most three times, and only on the same host.
 *
 * A staging site behind StageBridge's own HTTP authentication gets the
 * credentials StageBridge keeps for it, only for URLs whose decoded path
 * stays under the staging path, and only over https or to the same server
 * as live. Paths with backslashes, encoded slashes or dot segments are never
 * requested. Every request stops at the deadline the check is given.
 */
final class LinkedFiles implements ChecksLinkedFiles {

	/** User agent prefix of every request. */
	public const AGENT = 'StageBridge page check';

	/** Seconds to wait for a page. */
	public const PAGE_TIMEOUT = 8;

	/** Seconds to wait for a file. */
	public const FILE_TIMEOUT = 5;

	/** Seconds pages opened at the same time may take before the server counts as slow. */
	public const SLOW_SECONDS = 3.0;

	/** Seconds below which no further request starts. */
	private const LEAST_SECONDS = 0.5;

	/** Most files of one page read from disk instead of asked for over HTTP. */
	private const MAX_DISK_READS = 400;

	/** Error code of a request that had no time left, or ran out of the time it was given. */
	private const LATE = 'stagebridge_late';

	/** Bytes of a page read. */
	private const PAGE_BYTES = 2097152;

	/** Bytes of a style sheet read for its url() references. */
	private const CSS_BYTES = 524288;

	/** Filters with which plugins change the address of a post or page. */
	private const ADDRESS_FILTERS = array( 'pre_post_link', 'post_link_category', 'post_link', 'post_type_link', '_get_page_link', 'page_link', 'user_trailingslashit', 'home_url' );

	/**
	 * Home URL of the destination.
	 *
	 * @var string
	 */
	private $home;

	/**
	 * HTTP authentication user of a staging site, or empty.
	 *
	 * @var string
	 */
	private $auth_user;

	/**
	 * HTTP authentication password of a staging site.
	 *
	 * @var string
	 */
	private $auth_password;

	/**
	 * Time (microtime) by which the current check's requests must have ended.
	 *
	 * @var float
	 */
	private $deadline = 0.0;

	/**
	 * Answers of pages opened ahead, by URL, each used once.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $opened = array();

	/**
	 * Files answered from disk.
	 *
	 * @var int
	 */
	private $from_disk = 0;

	/**
	 * Constructor.
	 *
	 * @param string $home          Home URL of the destination. Empty for this site's home_url().
	 * @param string $auth_user     StageBridge's HTTP authentication user for a staging site.
	 * @param string $auth_password Its password.
	 */
	public function __construct( string $home = '', string $auth_user = '', string $auth_password = '' ) {
		$this->home          = $home;
		$this->auth_user     = $auth_user;
		$this->auth_password = $auth_password;
	}

	/**
	 * Posts, pages and custom post types.
	 *
	 * @return list<string>
	 */
	public function types(): array {
		return array( References::TYPE_POST );
	}

	/**
	 * Where a page is.
	 *
	 * @param string $key Post ID or HOME.
	 * @return array{url: string, title: string, post: int}
	 */
	public function page( string $key ): array {
		$none = array(
			'url'   => '',
			'title' => '',
			'post'  => 0,
		);
		if ( self::HOME === $key ) {
			return array(
				'url'   => trailingslashit( $this->home() ),
				'title' => __( 'Home', 'stagebridge' ),
				'post'  => 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0,
			);
		}
		$id = (int) $key;
		if ( $id < 1 ) {
			return $none;
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password || 'attachment' === $post->post_type || ! is_post_type_viewable( $post->post_type ) ) {
			return $none;
		}
		$url = '' === $this->home ? (string) get_permalink( $post ) : $this->staging_address( $post );
		if ( '' === $url || null === $this->same_host( $url ) ) {
			return $none;
		}
		$title = trim( wp_strip_all_tags( $post->post_title ) );
		return array(
			'url'   => $url,
			/* translators: %d: post ID. */
			'title' => '' !== $title ? $title : sprintf( __( '#%d', 'stagebridge' ), $id ),
			'post'  => $id,
		);
	}

	/**
	 * Where a page of staging is, asked in a request of live.
	 *
	 * Live's plugins answer here, with what they read of live when they loaded: a multilingual plugin put its language
	 * folder before staging's own, which is an address of live. When a plugin changes the address, staging is asked
	 * for the page by its number, and its own plugins send the check on to the right one.
	 *
	 * @param \WP_Post $post Post of staging, inside the staging scope.
	 */
	private function staging_address( \WP_Post $post ): string {
		global $wp_filter;
		$url  = (string) get_permalink( $post );
		$held = array_intersect_key( $wp_filter, array_flip( self::ADDRESS_FILTERS ) );
		try {
			foreach ( array_keys( $held ) as $hook ) {
				unset( $wp_filter[ $hook ] );
			}
			$plain = (string) get_permalink( $post );
		} finally {
			foreach ( $held as $hook => $callbacks ) {
				$wp_filter[ $hook ] = $callbacks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Put back as it was.
			}
		}
		if ( $url === $plain ) {
			return $url;
		}
		$query = array( 'page' === $post->post_type ? 'page_id' : 'p' => $post->ID );
		if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			$query = array( 'post_type' => $post->post_type ) + $query;
		}
		return add_query_arg( $query, trailingslashit( $this->home() ) );
	}

	/**
	 * Most recently changed public pages and posts.
	 *
	 * @param int $limit Most pages.
	 * @return list<string>
	 */
	public function recent( int $limit ): array {
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		$ids   = get_posts(
			array(
				'post_type'    => $types,
				'post_status'  => 'publish',
				'has_password' => false,
				'orderby'      => 'modified',
				'order'        => 'DESC',
				'numberposts'  => $limit,
				'fields'       => 'ids',
			)
		);
		return array_values( array_map( 'strval', array_map( 'intval', $ids ) ) );
	}

	/**
	 * Open a few pages at the same time and keep them for check().
	 *
	 * Each goes out as request() would send it. Only an answer that says something about the page is kept (the page,
	 * a redirect, or not found). Any other may come from the load of opening several, so it counts for nothing.
	 *
	 * @param string[] $urls     Page URLs.
	 * @param float    $deadline When every request must have ended.
	 */
	public function open( array $urls, float $deadline ): bool {
		$this->opened = array();
		$seconds      = min( (float) self::PAGE_TIMEOUT, $deadline - microtime( true ) );
		if ( $seconds < self::LEAST_SECONDS || ! self::can_open_several( $urls ) ) {
			return false;
		}
		$requests = array();
		foreach ( $urls as $url ) {
			if ( null === $this->same_host( $url ) ) {
				return false;
			}
			$args  = $this->arguments( $url, 'GET', $seconds, self::PAGE_BYTES );
			$hooks = new \WpOrg\Requests\Hooks();
			$hooks->register(
				'curl.before_multi_add',
				static function ( &$handle ) use ( $args, $url ): void {
					// WordPress's library asks again and again without a pause: rest between, so waiting costs no processor time.
					curl_setopt( $handle, CURLOPT_NOPROGRESS, false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- On WordPress's own request.
					curl_setopt( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- As above.
						$handle,
						CURLOPT_PROGRESSFUNCTION,
						static function (): int {
							usleep( 2000 );
							return 0;
						}
					);
					/** This action is documented in wp-includes/class-wp-http-requests-hooks.php */
					do_action_ref_array( 'http_api_curl', array( &$handle, $args, $url ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core action, as WordPress runs it for one request.
				}
			);
			$requests[ $url ] = array(
				'url'     => $url,
				'headers' => $args['headers'],
				'data'    => array(),
				'type'    => 'GET',
				'options' => array(
					'timeout'          => $seconds,
					'useragent'        => $args['user-agent'],
					'follow_redirects' => false,
					'max_bytes'        => self::PAGE_BYTES,
					'hooks'            => $hooks,
				) + ( $args['sslverify'] ? array() : array(
					'verify'     => false,
					'verifyname' => false,
				) ),
			);
		}
		$began = microtime( true );
		try {
			$answers = \WpOrg\Requests\Requests::request_multiple( $requests );
		} catch ( \Throwable $e ) {
			return false;
		}
		$well = microtime( true ) - $began <= self::SLOW_SECONDS;
		foreach ( array_keys( $requests ) as $url ) {
			$answer = $answers[ $url ] ?? null;
			$code   = $answer instanceof \WpOrg\Requests\Response ? (int) $answer->status_code : 0;
			if ( $answer instanceof \WpOrg\Requests\Response && ( ( $code >= 200 && $code < 400 ) || 404 === $code || 410 === $code ) ) {
				$this->opened[ $url ] = ( new \WP_HTTP_Requests_Response( $answer ) )->to_array();
			} else {
				$well = false;
			}
		}
		return $well;
	}

	/**
	 * Whether a few requests can go out at the same time here, just as WordPress would send each alone.
	 *
	 * Not without curl, through a proxy, to a blocked address, or when something changes or answers requests.
	 *
	 * @param string[] $urls URLs.
	 */
	private static function can_open_several( array $urls ): bool {
		if ( ! \WpOrg\Requests\Transport\Curl::test() || ! function_exists( 'curl_multi_init' ) ) {
			return false;
		}
		foreach ( array( 'http_request_args', 'pre_http_request', 'https_ssl_verify', 'http_response' ) as $hook ) {
			if ( has_filter( $hook ) ) {
				return false;
			}
		}
		$proxy = new \WP_HTTP_Proxy();
		$http  = new \WP_Http();
		foreach ( $urls as $url ) {
			if ( $http->block_request( $url ) || ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Open a page and check its local files.
	 *
	 * @param string              $url   Page URL.
	 * @param int                 $limit Most file requests.
	 * @param array<string, true> $seen  Present keys found earlier in this job.
	 * @param float               $deadline When every request must have ended.
	 * @return array{status: string, missing: list<array{folder: string, kind: string}>, present: list<string>, requested: int, reason: string, partial: bool}
	 */
	public function check( string $url, int $limit, array $seen, float $deadline ): array {
		$this->deadline = $deadline;
		$result         = array(
			'status'    => self::CHECKED,
			'missing'   => array(),
			'present'   => array(),
			'requested' => 0,
			'reason'    => '',
			'partial'   => false,
		);
		$page           = $this->fetch_page( $url );
		if ( false === $page ) {
			$result['status']  = self::SKIPPED;
			$result['partial'] = true;
			return $result;
		}
		if ( is_string( $page ) ) {
			$result['status'] = self::UNREACHABLE;
			$result['reason'] = $page;
			return $result;
		}
		if ( null === $page ) {
			$result['status'] = self::SKIPPED;
			return $result;
		}

		$disk_reads = 0;
		$queue      = array();
		foreach ( $this->links( $page['body'], $page['url'] ) as $link => $kind ) {
			$queue[ $link ] = array( $kind, true );
		}
		while ( array() !== $queue && $result['requested'] < $limit ) {
			$file                 = (string) key( $queue );
			list( $kind, $parse ) = current( $queue );
			unset( $queue[ $file ] );
			$id = self::id( $file );
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$css = $parse && 'style' === $kind;
			if ( $this->deadline - microtime( true ) < self::LEAST_SECONDS || $disk_reads >= self::MAX_DISK_READS ) {
				// Out of time, or past what one page may read from disk: what is checked stands, as for HTTP.
				$result['partial'] = true;
				return $result;
			}
			$disk = $this->on_disk( $file, $css );
			if ( null !== $disk ) {
				++$disk_reads;
				// This site's own file, found where WordPress keeps it: no request to ourselves is needed.
				++$this->from_disk;
				$seen[ $id ]         = true;
				$result['present'][] = $id;
				foreach ( $css ? $this->css_links( $disk, $file ) : array() as $link => $link_kind ) {
					if ( ! isset( $queue[ $link ] ) ) {
						$queue[ $link ] = array( $link_kind, false );
					}
				}
				continue;
			}
			$response = $this->request( $file, $css ? 'GET' : 'HEAD', self::FILE_TIMEOUT, $css ? self::CSS_BYTES : 0 );
			if ( ! self::late( $response ) ) {
				++$result['requested'];
			}
			if ( ! $css && ! is_wp_error( $response ) && in_array( (int) wp_remote_retrieve_response_code( $response ), array( 403, 405, 501 ), true ) && $result['requested'] < $limit ) {
				// Some servers refuse HEAD: ask for the first byte instead.
				$response = $this->request( $file, 'GET', self::FILE_TIMEOUT, 1, array( 'Range' => 'bytes=0-0' ) );
				if ( ! self::late( $response ) ) {
					++$result['requested'];
				}
			}
			if ( self::late( $response ) ) {
				// Out of time: what is checked so far stands, the rest of the page is not checked.
				$result['partial'] = true;
				return $result;
			}
			if ( is_wp_error( $response ) ) {
				$result['status'] = self::UNREACHABLE;
				$result['reason'] = self::reason( $response );
				return $result;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 404 === $code || 410 === $code ) {
				$result['missing'][] = array(
					'folder' => self::folder( $file ),
					'kind'   => $kind,
				);
				continue;
			}
			$seen[ $id ]         = true;
			$result['present'][] = $id;
			if ( $css && 200 === $code ) {
				// One level deep: what this style sheet links is checked, not parsed again.
				foreach ( $this->css_links( wp_remote_retrieve_body( $response ), $file ) as $link => $link_kind ) {
					if ( ! isset( $queue[ $link ] ) ) {
						$queue[ $link ] = array( $link_kind, false );
					}
				}
			}
		}
		return $result;
	}

	/**
	 * Files found on disk instead of asked for over HTTP, since this object was made.
	 */
	public function from_disk(): int {
		return $this->from_disk;
	}

	/**
	 * Read a file of this very site from disk, when it is there.
	 *
	 * Only for the site WordPress is running as (not a staging site checked from live), only below
	 * wp-content/uploads, plugins or themes, and only for a real file that stays inside wp-content once
	 * links are resolved. Anything else, or a file that is not there, is asked for over HTTP as before,
	 * since a plugin may serve it by a rewrite rule.
	 *
	 * @param string $url Local file address, already tested by same_host() and local().
	 * @param bool   $css Whether the start of the file is wanted.
	 * @return string|null The file's start (empty unless $css), or null when it must be asked for.
	 */
	private function on_disk( string $url, bool $css ): ?string {
		if ( untrailingslashit( $this->home() ) !== untrailingslashit( home_url() ) || ! defined( 'WP_CONTENT_DIR' ) ) {
			return null;
		}
		$base = untrailingslashit( content_url() ) . '/';
		if ( 0 !== strpos( $url, $base ) ) {
			return null;
		}
		$relative = rawurldecode( (string) preg_split( '/[?#]/', substr( $url, strlen( $base ) ), 2 )[0] );
		if ( ! preg_match( '#^(?:uploads|plugins|themes)/#', $relative ) || false !== strpos( $relative, "\0" ) || false !== strpos( $relative, '..' ) ) {
			return null;
		}
		$root = realpath( WP_CONTENT_DIR );
		$path = realpath( WP_CONTENT_DIR . '/' . $relative );
		if ( false === $root || false === $path || 0 !== strpos( $path, $root . DIRECTORY_SEPARATOR ) || ! is_file( $path ) ) {
			return null;
		}
		if ( ! $css ) {
			return '';
		}
		$body = file_get_contents( $path, false, null, 0, self::CSS_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A bounded read of a file inside wp-content, checked above.
		return false === $body ? null : $body;
	}

	/**
	 * Whether a request had no time, or ran out of the time it was given.
	 *
	 * @param mixed $response Response.
	 */
	private static function late( $response ): bool {
		return $response instanceof \WP_Error && self::LATE === $response->get_error_code();
	}

	/**
	 * Translated note for a missing file.
	 *
	 * @param string $title  Page title.
	 * @param string $folder Folder.
	 * @param string $kind   Kind of file.
	 */
	public function missing_note( string $title, string $folder, string $kind ): string {
		switch ( $kind ) {
			case 'style':
				/* translators: 1: page title, 2: folder such as uploads/uag-plugin. */
				$text = __( 'The page %1$s links a style file in %2$s that does not exist. The plugin that made it may need to rebuild it.', 'stagebridge' );
				break;
			case 'script':
				/* translators: 1: page title, 2: folder such as plugins/example. */
				$text = __( 'The page %1$s links a script file in %2$s that does not exist. The plugin that made it may need to rebuild it.', 'stagebridge' );
				break;
			case 'font':
				/* translators: 1: page title, 2: folder such as uploads/fonts. */
				$text = __( 'The page %1$s links a font file in %2$s that does not exist. The plugin that made it may need to rebuild it.', 'stagebridge' );
				break;
			default:
				/* translators: 1: page title, 2: folder such as uploads/uag-plugin. */
				$text = __( 'The page %1$s links a file in %2$s that does not exist. The plugin that made it may need to rebuild it.', 'stagebridge' );
		}
		return sprintf( $text, $title, $folder );
	}

	/**
	 * Translated note for a skipped check.
	 *
	 * @param string $reason Translated reason.
	 */
	public function skipped_note( string $reason ): string {
		/* translators: %s: why, such as "the request timed out". */
		return sprintf( __( 'StageBridge could not open the changed pages on the destination to check that their style, script and font files load, because %s. This check was skipped. Your changes were applied.', 'stagebridge' ), $reason );
	}

	/**
	 * Home URL of the destination.
	 */
	private function home(): string {
		return untrailingslashit( '' !== $this->home ? $this->home : home_url() );
	}

	/**
	 * Fetch a page, following redirects within the destination by hand.
	 *
	 * @param string $url Page URL.
	 * @return array{body: string, url: string}|string|false|null The page, a reason the site cannot reach itself, false when out of time, or null to skip the page.
	 */
	private function fetch_page( string $url ) {
		for ( $hops = 0; $hops <= 3; $hops++ ) {
			$response = $this->opened[ $url ] ?? null;
			unset( $this->opened[ $url ] );
			if ( null === $response ) {
				if ( 0 === $hops ) {
					// A page opened again was rebuilt since: what was opened ahead may link files that rebuild replaced.
					$this->opened = array();
				}
				$response = $this->request( $url, 'GET', self::PAGE_TIMEOUT, self::PAGE_BYTES );
			}
			if ( self::late( $response ) ) {
				return false;
			}
			if ( is_wp_error( $response ) ) {
				return self::reason( $response );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 401 === $code || 403 === $code ) {
				/* translators: %d: HTTP status code. */
				return sprintf( __( 'the site refused the request with code %d', 'stagebridge' ), $code );
			}
			if ( $code >= 300 && $code < 400 ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				$next     = is_string( $location ) && '' !== $location ? $this->same_host( \WP_Http::make_absolute_url( $location, $url ) ) : null;
				if ( null === $next || ( '' !== $this->home && ! $this->below_home( $next ) ) ) {
					// Out of staging, also to live on the same host: that page is not the one to check.
					return null;
				}
				$url = $next;
				continue;
			}
			if ( 200 !== $code ) {
				return null;
			}
			return array(
				'body' => (string) wp_remote_retrieve_body( $response ),
				'url'  => $url,
			);
		}
		return null;
	}

	/**
	 * Local files a page links, with their kind.
	 *
	 * @param string $html Page.
	 * @param string $base Page URL.
	 * @return array<string, string> Kind by URL.
	 */
	private function links( string $html, string $base ): array {
		$found = array();
		$tags  = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			$tag  = $tags->get_tag();
			$kind = '';
			$ref  = null;
			if ( 'LINK' === $tag ) {
				$rel = ' ' . strtolower( (string) $tags->get_attribute( 'rel' ) ) . ' ';
				$as  = strtolower( (string) $tags->get_attribute( 'as' ) );
				if ( false !== strpos( $rel, ' stylesheet ' ) ) {
					$kind = 'style';
				} elseif ( false !== strpos( $rel, ' preload ' ) && in_array( $as, array( 'font', 'style' ), true ) ) {
					$kind = $as;
				}
				$ref = $tags->get_attribute( 'href' );
			} elseif ( 'SCRIPT' === $tag ) {
				$kind = 'script';
				$ref  = $tags->get_attribute( 'src' );
			}
			if ( '' === $kind || ! is_string( $ref ) || '' === trim( $ref ) ) {
				continue;
			}
			$url = $this->local( self::absolute( trim( $ref ), $base ) );
			if ( null !== $url && ! isset( $found[ $url ] ) ) {
				$found[ $url ] = $kind;
			}
		}
		return $found;
	}

	/**
	 * Local files a style sheet links through url().
	 *
	 * @param string $css  Style sheet.
	 * @param string $base Its URL.
	 * @return array<string, string> Kind by URL.
	 */
	private function css_links( string $css, string $base ): array {
		$found = array();
		if ( ! preg_match_all( '/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', $css, $matches ) ) {
			return $found;
		}
		foreach ( $matches[2] as $ref ) {
			$ref = trim( (string) $ref );
			if ( '' === $ref || 0 === stripos( $ref, 'data:' ) || '#' === $ref[0] ) {
				continue;
			}
			// Only Internet Explorer ever loaded .eot fonts: plugins have stopped shipping them while style sheets still name them.
			if ( 'eot' === strtolower( pathinfo( (string) wp_parse_url( $ref, PHP_URL_PATH ), PATHINFO_EXTENSION ) ) ) {
				continue;
			}
			$url = $this->local( self::absolute( $ref, $base ) );
			if ( null !== $url && ! isset( $found[ $url ] ) ) {
				$found[ $url ] = self::kind( $url );
			}
		}
		return $found;
	}

	/**
	 * A link made absolute against the page or style sheet it is in, as a browser does.
	 *
	 * WordPress's make_absolute_url() drops only some of the ../ segments of a deep relative link, so a
	 * theme's style sheet that links another plugin's file was read as a file of the theme. A relative
	 * path is joined to the base folder and its dot segments removed first (RFC 3986, section 5.2.4).
	 *
	 * @param string $ref  Link as written.
	 * @param string $base URL of the page or style sheet.
	 */
	private static function absolute( string $ref, string $base ): string {
		if ( '' === $ref || '/' === $ref[0] || '?' === $ref[0] || '#' === $ref[0] || preg_match( '#^[a-z][a-z0-9+.-]*:#i', $ref ) ) {
			return \WP_Http::make_absolute_url( $ref, $base );
		}
		$rest = '';
		$cut  = strcspn( $ref, '?#' );
		if ( $cut < strlen( $ref ) ) {
			$rest = substr( $ref, $cut );
			$ref  = substr( $ref, 0, $cut );
		}
		$folder = (string) wp_parse_url( $base, PHP_URL_PATH );
		$folder = substr( $folder, 0, (int) strrpos( '/' . $folder, '/' ) );
		$out    = array();
		foreach ( explode( '/', $folder . '/' . $ref ) as $segment ) {
			if ( '..' === $segment ) {
				array_pop( $out );
			} elseif ( '.' !== $segment && '' !== $segment ) {
				$out[] = $segment;
			}
		}
		$path = '/' . implode( '/', $out ) . ( '' !== $ref && in_array( substr( $ref, -1 ), array( '/' ), true ) ? '/' : '' );
		return \WP_Http::make_absolute_url( $path . $rest, $base );
	}

	/**
	 * The URL when it is on the destination's own host and port, without its fragment.
	 *
	 * @param string $url URL.
	 */
	private function same_host( string $url ): ?string {
		$url   = (string) preg_replace( '/#.*$/', '', $url );
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( $this->home() );
		if ( ! is_array( $parts ) || ! is_array( $home ) || ! isset( $parts['host'], $home['host'] ) ) {
			return null;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		if ( null === self::clean_path( (string) ( $parts['path'] ?? '/' ) ) ) {
			return null;
		}
		$port      = (int) ( $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
		$home_port = (int) ( $home['port'] ?? ( 'https' === strtolower( (string) ( $home['scheme'] ?? '' ) ) ? 443 : 80 ) );
		if ( strtolower( $parts['host'] ) !== strtolower( $home['host'] ) || $port !== $home_port ) {
			return null;
		}
		return $url;
	}

	/**
	 * A URL path decoded, or null when it hides anything: a backslash, an
	 * encoded slash or backslash, or a . or .. segment, plain or encoded.
	 *
	 * @param string $path Raw URL path.
	 */
	private static function clean_path( string $path ): ?string {
		if ( false !== strpos( $path, '\\' ) || preg_match( '/%(?:2f|5c|00)/i', $path ) ) {
			return null;
		}
		$decoded = rawurldecode( $path );
		if ( false !== strpos( $decoded, '\\' ) || false !== strpos( $decoded, "\0" ) || '' === $decoded || '/' !== $decoded[0] ) {
			return null;
		}
		foreach ( explode( '/', $decoded ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return null;
			}
		}
		return $decoded;
	}

	/**
	 * Whether the decoded path of a URL is the destination's home path or below it.
	 *
	 * @param string $url URL, already tested by same_host().
	 */
	private function below_home( string $url ): bool {
		$path = self::clean_path( (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? '/' ) );
		$base = self::clean_path( (string) ( wp_parse_url( $this->home(), PHP_URL_PATH ) ?? '/' ) );
		if ( null === $path || null === $base ) {
			return false;
		}
		$base = rtrim( $base, '/' );
		return '' === $base || $path === $base || 0 === strpos( $path, $base . '/' );
	}

	/**
	 * Whether StageBridge's staging HTTP authentication may go with a request:
	 * the URL is on the staging host, its decoded path stays under the
	 * staging path, and it goes over https or to the same server as live,
	 * so the credentials never travel in clear text to another host.
	 *
	 * @param string $url URL.
	 */
	private function sends_auth( string $url ): bool {
		if ( '' === $this->auth_user || null === $this->same_host( $url ) ) {
			return false;
		}
		if ( ! $this->below_home( $url ) ) {
			return false;
		}
		if ( 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return true;
		}
		$live = wp_parse_url( home_url() );
		$here = wp_parse_url( $url );
		return is_array( $live ) && is_array( $here ) && isset( $live['host'], $here['host'] ) && strtolower( $live['host'] ) === strtolower( $here['host'] );
	}

	/**
	 * The URL when it is a file under wp-content uploads, plugins or themes on the destination's own host.
	 *
	 * @param string $url URL.
	 */
	private function local( string $url ): ?string {
		$url = $this->same_host( $url );
		if ( null === $url ) {
			return null;
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return preg_match( '#/wp-content/(?:uploads|plugins|themes)/#', $path ) ? $url : null;
	}

	/**
	 * The folder a file belongs to, such as uploads/uag-plugin.
	 *
	 * @param string $url File URL.
	 */
	private static function folder( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( preg_match( '#/wp-content/(uploads|plugins|themes)/([^/]+)/#', $path, $match ) ) {
			return $match[1] . '/' . $match[2];
		}
		return preg_match( '#/wp-content/(uploads|plugins|themes)/#', $path, $match ) ? $match[1] : 'wp-content';
	}

	/**
	 * Kind of a file a style sheet links.
	 *
	 * @param string $url File URL.
	 */
	private static function kind( string $url ): string {
		$extension = strtolower( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		if ( 'css' === $extension ) {
			return 'style';
		}
		return in_array( $extension, array( 'woff', 'woff2', 'ttf', 'otf', 'eot' ), true ) ? 'font' : 'file';
	}

	/**
	 * Key of a file within a job: its path, without the version query.
	 *
	 * @param string $url File URL.
	 */
	private static function id( string $url ): string {
		return substr( md5( (string) wp_parse_url( $url, PHP_URL_PATH ) ), 0, 12 );
	}

	/**
	 * Whether a request failed by timing out.
	 *
	 * @param \WP_Error $error Error.
	 */
	private static function timed_out( \WP_Error $error ): bool {
		$message = strtolower( $error->get_error_message() );
		return false !== strpos( $message, 'timed out' ) || false !== strpos( $message, 'timeout' );
	}

	/**
	 * Plain words for a request that failed.
	 *
	 * @param \WP_Error $error Error.
	 */
	private static function reason( \WP_Error $error ): string {
		if ( self::timed_out( $error ) ) {
			return __( 'the request timed out', 'stagebridge' );
		}
		return __( 'the site cannot connect to itself', 'stagebridge' );
	}

	/**
	 * One request to the destination: no cookies, no redirects, a short timeout.
	 *
	 * @param string                $url     URL on the destination's own host.
	 * @param string                $method  GET or HEAD.
	 * @param int                   $timeout Most seconds, shortened to what is left before the deadline.
	 * @param int                   $bytes   Most bytes read, 0 for no body.
	 * @param array<string, string> $headers Extra headers.
	 * @return array<string, mixed>|\WP_Error A LATE error when no time was left or the shortened time ran out.
	 */
	private function request( string $url, string $method, int $timeout, int $bytes, array $headers = array() ) {
		if ( null === $this->same_host( $url ) ) {
			return new \WP_Error( 'stagebridge_not_local', 'Not on the destination.' );
		}
		$left = $this->deadline - microtime( true );
		if ( $left < self::LEAST_SECONDS ) {
			return new \WP_Error( self::LATE, 'No time left.' );
		}
		$seconds = min( (float) $timeout, $left );
		// The destination's own address: wp_safe_remote_request() would refuse a loopback by design.
		$response = wp_remote_request( $url, $this->arguments( $url, $method, $seconds, $bytes, $headers ) );
		if ( $seconds < $timeout && is_wp_error( $response ) && self::timed_out( $response ) ) {
			// The time this request was given ran out, not the site: partly checked, not unreachable.
			return new \WP_Error( self::LATE, 'Out of time.' );
		}
		return $response;
	}

	/**
	 * Arguments of a request to the destination.
	 *
	 * @param string                $url     URL, already tested by same_host().
	 * @param string                $method  GET or HEAD.
	 * @param float                 $seconds Most seconds.
	 * @param int                   $bytes   Most bytes read, 0 for no body.
	 * @param array<string, string> $headers Extra headers.
	 * @return array{method: string, timeout: float, redirection: int, user-agent: string, headers: array<string, string>, cookies: array<never>, sslverify: bool, limit_response_size?: int}
	 */
	private function arguments( string $url, string $method, float $seconds, int $bytes, array $headers = array() ): array {
		// Every request, redirects followed by hand included, is tested on its own URL.
		if ( $this->sends_auth( $url ) ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( $this->auth_user . ':' . $this->auth_password ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Same host staging HTTP authentication; never included in jobs or logs.
		}
		$args = array(
			'method'      => $method,
			'timeout'     => $seconds,
			'redirection' => 0,
			'user-agent'  => self::AGENT . '; StageBridge/' . ( defined( 'STAGEBRIDGE_VERSION' ) ? (string) STAGEBRIDGE_VERSION : '' ),
			'headers'     => $headers,
			'cookies'     => array(),
			/** This filter is documented in wp-includes/class-wp-http-streams.php */
			'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, as WordPress uses it for loopback requests.
		);
		if ( $bytes > 0 ) {
			$args['limit_response_size'] = $bytes;
		}
		return $args;
	}
}
