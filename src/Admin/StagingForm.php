<?php
/**
 * The form that says where and how a staging site is made.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

use StageBridge\Staging\Preflight\SystemHost;

defined( 'ABSPATH' ) || exit;

/**
 * Home's create form, also for another screen that makes staging sites (contract 1.6).
 *
 * The form only collects choices: Create staging sends them to POST /staging, which checks both
 * capabilities and the nonce and runs the preflight, whichever screen the form is on.
 */
final class StagingForm {

	/**
	 * The Create button, the preflight report and the progress, for a screen other than Home that shows
	 * render(): admin.js finds them by these IDs.
	 */
	public static function controls(): void {
		echo '<div class="sb-actions"><button type="button" class="sb-btn sb-btn-primary" id="stagebridge-create" data-stagebridge-create="1">' . esc_html__( 'Create staging', 'stagebridge' ) . '</button></div>';
		echo '<div id="stagebridge-preflight" class="sb-preflight" aria-live="polite"></div>';
		Admin::progress_area( true, 'card', '' );
	}

	/**
	 * The setup options, folded away: where staging goes, its database and email.
	 *
	 * The admin script reads this form when Create staging is pressed. Only the given defaults are filled in:
	 * a password is never prefilled. Another screen shows it inside an element with the class stagebridge,
	 * with controls() for the Create button, the preflight report and the progress, which Home draws in
	 * its own layout.
	 *
	 * @param array<string, string> $defaults topology, database, slug, url and path as StagingLocation::recall()
	 *                                        gives them, db_host and db_user of the live database, and label, a
	 *                                        suggested name (empty on Home).
	 */
	public static function render( array $defaults ): void {
		$where  = array_map( 'strval', $defaults ) + array(
			'topology' => '',
			'database' => '',
			'slug'     => '',
			'url'      => '',
			'path'     => '',
			'db_host'  => '',
			'db_user'  => '',
			'label'    => '',
		);
		$domain = 'subdomain' === $where['topology'];
		$base   = 'separate' === $where['database'] || 'prefix' === $where['database'] ? $where['database'] : 'auto';

		echo '<details class="sb-options"><summary>' . esc_html__( 'Change where and how staging is made', 'stagebridge' ) . '</summary>';
		echo '<form id="stagebridge-staging-form" class="sb-form" novalidate autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other">';

		echo '<fieldset><legend>' . esc_html__( 'Where', 'stagebridge' ) . '</legend>';
		echo '<label class="sb-choice"><input type="radio" name="topology" value="subfolder"' . checked( ! $domain, true, false ) . '> ' . esc_html__( 'A subfolder of this site', 'stagebridge' ) . '</label>';
		echo '<label class="sb-choice"><input type="radio" name="topology" value="subdomain"' . checked( $domain, true, false ) . '> ' . esc_html__( 'A subdomain with its own folder', 'stagebridge' ) . '</label>';
		echo '</fieldset>';

		self::field( 'slug', __( 'Subfolder name', 'stagebridge' ), 'text', '' !== $where['slug'] ? $where['slug'] : 'staging', __( 'Lowercase letters, digits, hyphens and underscores.', 'stagebridge' ) );
		self::field( 'url', __( 'Subdomain address', 'stagebridge' ), 'url', $where['url'], __( 'For example https://staging.example.com. The subdomain must already point at this server.', 'stagebridge' ) );
		self::field( 'path', __( 'Subdomain folder', 'stagebridge' ), 'text', $where['path'], __( 'The absolute folder the subdomain serves.', 'stagebridge' ) );

		echo '<div class="sb-field"><span class="sb-field-label">' . esc_html__( 'Database', 'stagebridge' ) . '</span>';
		echo '<p id="stagebridge-database-choice" class="sb-muted" role="status" aria-live="polite">' . esc_html__( 'Chosen for you: a separate database when your hosting allows it, otherwise this database with its own tables.', 'stagebridge' ) . '</p>';
		echo '<details class="stagebridge-advanced"><summary>' . esc_html__( 'Choose the database yourself', 'stagebridge' ) . '</summary>';
		echo '<fieldset><legend>' . esc_html__( 'Staging database', 'stagebridge' ) . '</legend>';
		echo '<label class="sb-choice"><input type="radio" name="database" value="auto"' . checked( 'auto' === $base, true, false ) . '> ' . esc_html__( 'Choose automatically (recommended)', 'stagebridge' ) . '</label>';
		echo '<label class="sb-choice"><input type="radio" name="database" value="separate"' . checked( 'separate' === $base, true, false ) . '> ' . esc_html__( 'A separate database I created in my hosting panel', 'stagebridge' ) . '</label>';
		echo '<label class="sb-choice"><input type="radio" name="database" value="prefix"' . checked( 'prefix' === $base, true, false ) . '> ' . esc_html__( 'This database with its own tables', 'stagebridge' ) . '</label>';
		echo '</fieldset>';
		echo '<p class="sb-muted sb-small stagebridge-field-db_note">' . esc_html__( 'Create the database and its user in your hosting panel first, then enter them here.', 'stagebridge' ) . '</p>';
		self::field( 'db_name', __( 'Database name', 'stagebridge' ), 'text', '', '', 'db_schema' );
		self::field( 'db_host', __( 'Database host', 'stagebridge' ), 'text', $where['db_host'], '', 'db_server' );
		self::field( 'db_user', __( 'Database user', 'stagebridge' ), 'text', $where['db_user'], '', 'db_ident' );
		echo '<fieldset class="stagebridge-field-db_use_live_password"><legend>' . esc_html__( 'Password', 'stagebridge' ) . '</legend><label class="sb-choice"><input type="checkbox" name="db_same_secret" data-rest-key="db_use_live_password" value="1" checked> ' . esc_html__( 'Use the live database password', 'stagebridge' ) . '</label></fieldset>';
		self::field( 'db_password', __( 'Database password', 'stagebridge' ), 'password', '', '', 'db_secret' );
		echo '</details></div>';

		self::field( 'label', __( 'Name', 'stagebridge' ), 'text', $where['label'], __( 'Optional. Shown on the staging card.', 'stagebridge' ), 'site_label' );

		echo '<fieldset><legend>' . esc_html__( 'Email on staging', 'stagebridge' ) . '</legend>';
		echo '<label class="sb-choice"><input type="radio" name="outbox" data-rest-key="email" value="suppress" checked> ' . esc_html__( 'Hold every email, send nothing', 'stagebridge' ) . '</label>';
		echo '<label class="sb-choice"><input type="radio" name="outbox" data-rest-key="email" value="redirect"> ' . esc_html__( 'Send every email to one address', 'stagebridge' ) . '</label>';
		echo '</fieldset>';

		self::field( 'email_redirect', __( 'Email address', 'stagebridge' ), 'email', '', '', 'outbox_to' );
		self::field( 'http_auth_user', __( 'Password protection user', 'stagebridge' ), 'text', '', self::password_help( ( new SystemHost() )->server_software() ), 'gate_ident' );
		self::field( 'http_auth_password', __( 'Password protection password', 'stagebridge' ), 'password', '', '', 'gate_secret' );

		echo '</form></details>';
	}

	/**
	 * What the password of a staging site covers, and what it does not.
	 *
	 * @param string $server Web server software, such as "Apache" or "nginx/1.25".
	 */
	public static function password_help( string $server ): string {
		$text = __( 'Optional. Visitors need this user and password to see the pages of staging. It covers pages only, not files: anyone who knows the address of a picture, document or other file on staging can open it without the password.', 'stagebridge' );
		if ( '' !== $server && 1 !== preg_match( '/apache|litespeed/i', $server ) ) {
			$text .= ' ' . __( 'This web server ignores .htaccess files, so this is also true for folders that a plugin closes with one, such as the files of paid downloads or of forms.', 'stagebridge' );
		}
		return $text;
	}

	/**
	 * One labelled input.
	 *
	 * @param string $name        REST argument it fills.
	 * @param string $label       Label.
	 * @param string $type        Input type.
	 * @param string $value       Default value.
	 * @param string $description Help text.
	 * @param string $html_name   Name in the page when it differs, so password managers do not take it for a login field.
	 */
	private static function field( string $name, string $label, string $type, string $value, string $description, string $html_name = '' ): void {
		$html_name    = '' === $html_name ? $name : $html_name;
		$id           = 'stagebridge-' . str_replace( '_', '-', $html_name );
		$autocomplete = 'password' === $type ? 'new-password' : 'off';
		echo '<div class="sb-field ' . esc_attr( 'stagebridge-field-' . $name ) . '"><label class="sb-field-label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<input class="sb-input" type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $html_name ) . '" data-rest-key="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" autocomplete="' . esc_attr( $autocomplete ) . '" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" spellcheck="false">';
		if ( '' !== $description ) {
			echo '<p class="sb-muted sb-small">' . esc_html( $description ) . '</p>';
		}
		echo '</div>';
	}
}
