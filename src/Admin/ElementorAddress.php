<?php
/**
 * The staging address recommended when live uses Elementor Pro.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Elementor counts a staging site in a subfolder as one more site of an Elementor Pro licence, and does
 * not count one on a subdomain such as staging.example.com (elementor.com/help/staging-site-license-activation/).
 *
 * Only a sentence and a filled in field: nothing here reads, checks or changes a licence, and the
 * subfolder stays chosen, because a subdomain first has to be made in the hosting panel.
 */
final class ElementorAddress {

	/**
	 * First parts of a host Elementor does not count: staging, staging with one digit, stage, dev, test and local.
	 */
	private const FIRST = '/^(?:staging[0-9]?|stage|dev|test|local)$/D';

	/**
	 * Ends of a host Elementor does not count: development domains and hosting companies' staging domains.
	 */
	private const LAST = '/\.(?:dev|local|test|staging|example|invalid|lh|wpengine\.com|kinsta\.cloud|pantheonsite\.io|cloudwaysapps\.com|myftpupload\.com)$/D';

	/**
	 * Hosting companies' other own domains, where nobody can add a subdomain.
	 */
	private const HOSTING = '/\.(?:wpenginepowered\.com|flywheelsites\.com)$/D';

	/**
	 * A whole domain name as the staging form accepts it (StagingRequest).
	 */
	private const DOMAIN = '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/D';

	/**
	 * Whether Elementor Pro is active on live.
	 *
	 * @var bool
	 */
	private $active;

	/**
	 * Live home address.
	 *
	 * @var string
	 */
	private $home;

	/**
	 * Constructor.
	 *
	 * @param bool|null   $active Whether Elementor Pro is active on live, read from WordPress when null.
	 * @param string|null $home   Live home address, read from WordPress when null.
	 */
	public function __construct( ?bool $active = null, ?string $home = null ) {
		$this->active = $active ?? defined( 'ELEMENTOR_PRO_VERSION' );
		$this->home   = $home ?? home_url();
	}

	/**
	 * The address to recommend, '' when live's own address gives none.
	 */
	public function suggested(): string {
		$host = self::host( $this->home );
		$host = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		if ( 1 !== preg_match( self::DOMAIN, $host ) || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		if ( self::not_counted( $host ) || 1 === preg_match( self::HOSTING, $host ) ) {
			return '';
		}
		$scheme = 'http' === wp_parse_url( $this->home, PHP_URL_SCHEME ) ? 'http' : 'https';
		return $scheme . '://staging.' . $host;
	}

	/**
	 * The create form's defaults with the recommended address filled in where none is remembered.
	 *
	 * @param array<string, string> $where StagingLocation::recall().
	 * @return array<string, string>
	 */
	public function fill( array $where ): array {
		if ( $this->active && '' === $where['url'] ) {
			$where['url'] = $this->suggested();
		}
		return $where;
	}

	/**
	 * The recommendation, '' when there is nothing to say.
	 *
	 * @param array<string, string> $where StagingLocation::recall().
	 */
	public function note( array $where ): string {
		$suggested = $this->active ? self::host( $this->suggested() ) : '';
		if ( '' === $suggested || ( 'subdomain' === $where['topology'] && self::not_counted( self::host( $where['url'] ) ) ) ) {
			return '';
		}
		return sprintf(
			/* translators: %s: recommended subdomain, such as staging.example.com. */
			__( 'This site uses Elementor Pro. Elementor counts a staging site in a subfolder as one more site on your Elementor licence once Elementor Pro is activated there. We recommend %s, which Elementor does not count. Add that subdomain in your hosting panel first. Then open "Change where and how staging is made", choose "A subdomain with its own folder" and use that address.', 'stagebridge' ),
			$suggested
		);
	}

	/**
	 * Whether Elementor counts no site for a host.
	 *
	 * @param string $host Lowercase host.
	 */
	private static function not_counted( string $host ): bool {
		if ( 1 === preg_match( self::LAST, $host ) ) {
			return true;
		}
		$parts = explode( '.', $host );
		// staging.com is a domain, not a staging address.
		return count( $parts ) > 2 && ( 1 === preg_match( self::FIRST, $parts[0] ) || in_array( 'staging', array_slice( $parts, 1, -1 ), true ) );
	}

	/**
	 * Lowercase host of an address, '' when it has none.
	 *
	 * @param string $url Address.
	 */
	private static function host( string $url ): string {
		return rtrim( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), '.' );
	}
}
