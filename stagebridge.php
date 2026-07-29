<?php
/**
 * Plugin Name: StageBridge
 * Description: WordPress staging workflow manager. Clone, sync, push, and backup your site with confidence.
 * Version:     1.7.4
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Tested up to: 7.0
 * Author:      Daniel Emunot
 * License:     GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: stagebridge
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'STAGEBRIDGE_VERSION', '1.7.4' );
define( 'STAGEBRIDGE_PLUGIN_FILE',   __FILE__ );
define( 'STAGEBRIDGE_PLUGIN_DIR',    plugin_dir_path( __FILE__ ) );
define( 'STAGEBRIDGE_PLUGIN_URL',    plugin_dir_url( __FILE__ ) );
define( 'STAGEBRIDGE_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

function stagebridge_site_root_path() {
    $root_path = '';

    if ( function_exists( 'get_home_path' ) ) {
        $home_path = get_home_path();
        if ( $home_path ) {
            $root_path = trailingslashit( wp_normalize_path( $home_path ) );
        }
    }

    /**
     * Filters the detected WordPress site root path.
     *
     * This is useful on unusual hosting layouts where the HTTP document root
     * differs from the WordPress application root.
     *
     * @param string $root_path Detected root path with trailing slash.
     */
    $root_path = wp_normalize_path( apply_filters( 'stagebridge_site_root_path', $root_path ) );

    return '' === $root_path ? '' : trailingslashit( $root_path );
}

function stagebridge_uploads_base_dir() {
    $uploads = wp_upload_dir( null, false );
    if ( ! empty( $uploads['basedir'] ) ) {
        return trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
    }

    return trailingslashit( wp_normalize_path( get_temp_dir() ) );
}

function stagebridge_include_wp_admin_file( $relative_path ) {
    $root_path = stagebridge_site_root_path();
    if ( '' === $root_path ) {
        return false;
    }

    $file_path = trailingslashit( $root_path ) . 'wp-admin/' . ltrim( (string) $relative_path, '/' );
    if ( ! is_readable( $file_path ) ) {
        return false;
    }

    require_once $file_path;
    return true;
}

function stagebridge_content_relative_path() {
    $root        = wp_normalize_path( stagebridge_site_root_path() );
    $content_dir = defined( 'WP_CONTENT_DIR' )
        ? wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) )
        : wp_normalize_path( untrailingslashit( dirname( stagebridge_uploads_base_dir() ) ) );

    if ( $root && $content_dir && 0 === strpos( $content_dir, $root ) ) {
        $relative = trim( substr( $content_dir, strlen( $root ) ), '/' );
        if ( '' !== $relative ) {
            return $relative;
        }
    }

    return trim( wp_basename( $content_dir ), '/' );
}

function stagebridge_uploads_relative_path( $path = '' ) {
    $root    = wp_normalize_path( stagebridge_site_root_path() );
    $uploads = wp_upload_dir( null, false );
    $basedir = ! empty( $uploads['basedir'] ) ? wp_normalize_path( untrailingslashit( $uploads['basedir'] ) ) : '';

    if ( $root && $basedir && 0 === strpos( $basedir, $root ) ) {
        $relative = trim( substr( $basedir, strlen( $root ) ), '/' );
    } else {
        $relative = trailingslashit( stagebridge_content_relative_path() ) . 'uploads';
    }

    $path = trim( (string) $path, '/' );
    return '' === $path ? $relative : trailingslashit( $relative ) . $path;
}

function stagebridge_runtime_exclude_paths() {
    return array(
        stagebridge_uploads_relative_path( 'stagebridge' ),
        stagebridge_uploads_relative_path( 'stagebridge/backups' ),
        stagebridge_uploads_relative_path( 'stagebridge/autologin' ),
        trailingslashit( stagebridge_content_relative_path() ) . 'uploads/stagebridge',
    );
}

function stagebridge_get_universal_selection_preferences() {
    $stored = get_option( 'stagebridge_selection_preferences', array() );
    $stored = is_array( $stored ) ? $stored : array();

    if ( isset( $stored['excluded_paths'] ) || isset( $stored['excluded_table_suffixes'] ) ) {
        $preferences = $stored;
    } elseif ( isset( $stored['universal'] ) && is_array( $stored['universal'] ) ) {
        $preferences = $stored['universal'];
    } else {
        $preferences = array(
            'excluded_paths'          => array(),
            'excluded_table_suffixes' => array(),
        );
        foreach ( $stored as $legacy_preferences ) {
            if ( ! is_array( $legacy_preferences ) ) {
                continue;
            }
            $preferences['excluded_paths'] = array_merge(
                $preferences['excluded_paths'],
                (array) ( $legacy_preferences['excluded_paths'] ?? array() )
            );
            $preferences['excluded_table_suffixes'] = array_merge(
                $preferences['excluded_table_suffixes'],
                (array) ( $legacy_preferences['excluded_table_suffixes'] ?? array() )
            );
        }
    }

    $paths = array();
    foreach ( (array) ( $preferences['excluded_paths'] ?? array() ) as $path ) {
        $path = trim( wp_normalize_path( (string) $path ), '/' );
        if ( '' !== $path && false === strpos( $path, '..' ) ) {
            $paths[] = $path;
        }
    }

    $suffixes = array();
    foreach ( (array) ( $preferences['excluded_table_suffixes'] ?? array() ) as $suffix ) {
        $suffix = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $suffix );
        if ( '' !== $suffix ) {
            $suffixes[] = $suffix;
        }
    }

    return array(
        'excluded_paths'          => array_values( array_unique( $paths ) ),
        'excluded_table_suffixes' => array_values( array_unique( $suffixes ) ),
    );
}

function stagebridge_universal_excluded_paths() {
    $preferences = stagebridge_get_universal_selection_preferences();
    return $preferences['excluded_paths'];
}

function stagebridge_universal_excluded_table_suffixes() {
    $preferences = stagebridge_get_universal_selection_preferences();
    return $preferences['excluded_table_suffixes'];
}

function stagebridge_content_code_relative_prefixes() {
    $content = trim( stagebridge_content_relative_path(), '/' );

    return array(
        trailingslashit( $content . '/plugins' ),
        trailingslashit( $content . '/themes' ),
        trailingslashit( $content . '/mu-plugins' ),
    );
}

function stagebridge_content_code_relative_pattern() {
    $prefixes = array_map( static function( $prefix ) {
        return preg_quote( trim( $prefix, '/' ), '#' );
    }, stagebridge_content_code_relative_prefixes() );

    return '#^(' . implode( '|', $prefixes ) . ')/#';
}

function stagebridge_htpasswd_line( $user, $password ) {
    return sanitize_user( $user ) . ':' . password_hash( (string) $password, PASSWORD_BCRYPT ) . "\n";
}

function stagebridge_read_local_file( $path ) {
    $filesystem = stagebridge_wp_filesystem();
    if ( ! is_wp_error( $filesystem ) && $filesystem->is_file( $path ) ) {
        $content = $filesystem->get_contents( $path );
        return false === $content ? '' : (string) $content;
    }

    return '';
}

function stagebridge_read_local_file_tail( $path, $bytes = 12000 ) {
    $content = stagebridge_read_local_file( $path );
    if ( '' === $content ) {
        return '';
    }

    return substr( $content, -1 * absint( $bytes ) );
}

function stagebridge_write_local_file( $path, $content, $flags = 0 ) {
    wp_mkdir_p( dirname( $path ) );
    $filesystem = stagebridge_wp_filesystem();
    if ( is_wp_error( $filesystem ) ) {
        return false;
    }

    if ( $flags & FILE_APPEND ) {
        $existing = $filesystem->is_file( $path ) ? $filesystem->get_contents( $path ) : '';
        if ( false === $existing ) {
            $existing = '';
        }
        $content = (string) $existing . (string) $content;
    }

    return $filesystem->put_contents( $path, $content, FS_CHMOD_FILE );
}

function stagebridge_append_local_file( $path, $content ) {
    return stagebridge_write_local_file( $path, $content, FILE_APPEND | LOCK_EX );
}

function stagebridge_write_local_file_atomic( $path, $content ) {
    wp_mkdir_p( dirname( $path ) );
    $filesystem = stagebridge_wp_filesystem();
    if ( is_wp_error( $filesystem ) ) {
        return false;
    }
    $temporary = $path . '.tmp-' . wp_generate_password( 10, false );
    if ( ! $filesystem->put_contents( $temporary, (string) $content, FS_CHMOD_FILE ) ) {
        return false;
    }
    if ( ! $filesystem->move( $temporary, $path, true ) ) {
        $filesystem->delete( $temporary, false, 'f' );
        return false;
    }
    return true;
}

function stagebridge_local_file_size( $path ) {
    $filesystem = stagebridge_wp_filesystem();
    if ( ! is_wp_error( $filesystem ) && method_exists( $filesystem, 'size' ) && $filesystem->exists( $path ) ) {
        $size = $filesystem->size( $path );
        if ( false !== $size ) {
            return (int) $size;
        }
    }

    clearstatcache( true, $path );
    return is_file( $path ) ? (int) filesize( $path ) : 0;
}

function stagebridge_wp_filesystem() {
    global $wp_filesystem;

    if ( function_exists( 'WP_Filesystem' ) && is_object( $wp_filesystem ) ) {
        return $wp_filesystem;
    }

    if ( ! function_exists( 'WP_Filesystem' ) ) {
        if ( ! stagebridge_include_wp_admin_file( 'includes/file.php' ) ) {
            return new WP_Error( 'filesystem_api_missing', 'WordPress filesystem API file is unavailable.' );
        }
    }

    if ( ! WP_Filesystem() || ! is_object( $wp_filesystem ) ) {
        return new WP_Error( 'filesystem_unavailable', 'WordPress filesystem API is unavailable.' );
    }

    return $wp_filesystem;
}

function stagebridge_sql_identifier( $identifier ) {
    $identifier = (string) $identifier;
    if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $identifier ) ) {
        return '';
    }

    return $identifier;
}

// Autoload core classes.
foreach ( array(
    'includes/class-stagebridge-logger.php',
    'includes/class-stagebridge-progress.php',
    'includes/class-stagebridge-operation-lock.php',
    'includes/class-stagebridge-request-budget.php',
    'includes/class-stagebridge-woocommerce.php',
    'includes/class-stagebridge-database.php',
    'includes/class-stagebridge-filesystem.php',
    'includes/class-stagebridge-cloner.php',
    'includes/class-stagebridge-backup.php',
    'includes/class-stagebridge-sync.php',
    'includes/class-stagebridge-push.php',
    'includes/class-stagebridge-scheduler.php',
    'includes/class-stagebridge-core.php',
) as $stagebridge_file ) {
    require_once STAGEBRIDGE_PLUGIN_DIR . $stagebridge_file;
}

if ( is_admin() ) {
    require_once STAGEBRIDGE_PLUGIN_DIR . 'admin/class-stagebridge-admin.php';
}

register_activation_hook( __FILE__,   array( 'StageBridge_Core', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'StageBridge_Core', 'deactivate' ) );
register_uninstall_hook( __FILE__,    array( 'StageBridge_Core', 'uninstall' ) );

/**
 * Returns the main plugin instance.
 */
function stagebridge_instance() {
    return StageBridge_Core::instance();
}
add_action( 'plugins_loaded', 'stagebridge_instance' );

function stagebridge_record_content_change( $post_id ) {
    $post_id = absint( $post_id );
    if ( ! $post_id ) {
        return;
    }
    $journal = get_option( 'stagebridge_content_change_journal', array() );
    $journal = is_array( $journal ) ? $journal : array();
    if ( isset( $journal['*'] ) ) {
        return;
    }
    $journal[ (string) $post_id ] = time();
    if ( count( $journal ) > 10000 ) {
        $journal = array( '*' => time() );
    }
    update_option( 'stagebridge_content_change_journal', $journal, false );
}

function stagebridge_record_global_content_change( ...$args ) {
    $journal = get_option( 'stagebridge_content_change_journal', array() );
    $journal = is_array( $journal ) ? $journal : array();
    $journal['*'] = time();
    update_option( 'stagebridge_content_change_journal', $journal, false );
}

function stagebridge_record_saved_post( $post_id, $post = null ) {
    if ( $post instanceof WP_Post && 'revision' === $post->post_type && $post->post_parent ) {
        $post_id = $post->post_parent;
    }
    stagebridge_record_content_change( $post_id );
}

function stagebridge_record_meta_change( $meta_id, $post_id ) {
    stagebridge_record_content_change( $post_id );
}

function stagebridge_record_term_change( $object_id ) {
    stagebridge_record_content_change( $object_id );
}

add_action( 'save_post', 'stagebridge_record_saved_post', 10, 2 );
add_action( 'before_delete_post', 'stagebridge_record_content_change' );
add_action( 'delete_attachment', 'stagebridge_record_content_change' );
add_action( 'wp_trash_post', 'stagebridge_record_content_change' );
add_action( 'untrash_post', 'stagebridge_record_content_change' );
add_action( 'added_post_meta', 'stagebridge_record_meta_change', 10, 2 );
add_action( 'updated_post_meta', 'stagebridge_record_meta_change', 10, 2 );
add_action( 'deleted_post_meta', 'stagebridge_record_meta_change', 10, 2 );
add_action( 'set_object_terms', 'stagebridge_record_term_change', 10, 1 );
add_action( 'created_term', 'stagebridge_record_global_content_change' );
add_action( 'edited_term', 'stagebridge_record_global_content_change' );
add_action( 'delete_term', 'stagebridge_record_global_content_change' );
