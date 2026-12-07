<?php
/**
 * Suggested privacy policy text for Settings, Privacy.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Tells site owners what StageBridge keeps, so they can add it to their own policy.
 */
final class PrivacyPolicy {

	/**
	 * Hook the suggested text into the Privacy Policy guide.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'add' ) );
	}

	/**
	 * Offer the text to the Privacy Policy guide.
	 */
	public static function add(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'StageBridge', wp_kses_post( self::content() ) );
	}

	/**
	 * The suggested text, as paragraphs.
	 */
	public static function content(): string {
		$paragraphs = array(
			__( 'StageBridge copies your site to a staging site on the same server and brings changes back. It does not send any data to other services or third parties. The only requests it makes are between your live site and your own staging site.', 'stagebridge' ),
			__( 'A staging copy holds a full copy of your database and your files. That includes your users, their email addresses, comments, orders and anything else stored on your site. The staging site stays on your own server, in its own folder and database or tables.', 'stagebridge' ),
			__( 'StageBridge also keeps backup copies of what a pull or push changed, so that you can undo it. These can contain the same personal data. They are stored on your server in wp-content/uploads/stagebridge-private, a folder StageBridge protects from direct web access, and they are removed when they expire or when you delete StageBridge.', 'stagebridge' ),
			__( 'If someone asks you to erase their personal data, remember that the staging site and the backup copies hold copies of it too. Delete the staging site and the backups in StageBridge after you have removed the data from your live site.', 'stagebridge' ),
		);
		return '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text for your privacy policy.', 'stagebridge' ) . '</p><div class="wp-suggested-text">' . implode(
			'',
			array_map(
				static function ( string $text ): string {
					return '<p>' . esc_html( $text ) . '</p>';
				},
				$paragraphs
			)
		) . '</div>';
	}
}
