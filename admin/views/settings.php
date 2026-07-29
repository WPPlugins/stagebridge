<?php
/**
 * Admin view: Settings
 */
if ( ! defined( 'ABSPATH' ) ) exit;

$stagebridge_excludes = (array) get_option( 'stagebridge_excludes', StageBridge_Filesystem::get_default_excludes() );
$stagebridge_is_staging = defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING;
$stagebridge_staging_exists = $stagebridge_is_staging || get_option( 'stagebridge_staging_exists', false );
$stagebridge_staging_slug = get_option( 'stagebridge_staging_slug', 'staging' );
$stagebridge_staging_url_mode = get_option( 'stagebridge_staging_url_mode', 'subdirectory' );
$stagebridge_staging_subdomain = get_option( 'stagebridge_staging_subdomain', 'staging' );
$stagebridge_retry_attempts = max( 1, min( 10, (int) get_option( 'stagebridge_retry_attempts', 3 ) ) );
$stagebridge_batch_size = max( 25, min( 1000, (int) get_option( 'stagebridge_file_batch_size', 150 ) ) );
$stagebridge_batch_cooldown = max( 0, min( 5000, (int) get_option( 'stagebridge_batch_cooldown_ms', 500 ) ) );
$stagebridge_large_file_threshold_mb = max( 1, min( 102400, (int) get_option( 'stagebridge_large_file_threshold_mb', 256 ) ) );
$stagebridge_large_table_threshold_mb = max( 1, min( 102400, (int) get_option( 'stagebridge_large_table_threshold_mb', 100 ) ) );
?>
<div class="wrap stagebridge-wrap">

    <div class="stagebridge-header">
        <div class="stagebridge-header-inner">
            <h1 class="stagebridge-title">&#9881; Settings</h1>
            <p class="stagebridge-subtitle"><a href="<?php echo esc_url( admin_url( 'admin.php?page=stagebridge' ) ); ?>">&larr; Back to Dashboard</a></p>
        </div>
    </div>

    <div id="stagebridge-notice" class="stagebridge-notice" style="display:none;"></div>

    <form id="stagebridge-settings-form">
        <?php wp_nonce_field( 'stagebridge_nonce', 'nonce' ); ?>

        <!-- Staging -->
        <div class="stagebridge-section">
            <h2>Staging Environment</h2>
            <p>
                <strong>Hosting requirement:</strong>
                StageBridge requires a conventional writable WordPress installation where staging can use its own <code>wp-config.php</code>. Flywheel and similar locked or split-filesystem platforms are not currently supported.
            </p>
            <table class="form-table">
                <tr>
                    <th><label for="stagebridge_staging_url_mode">Staging URL Type</label></th>
                    <td>
                        <select name="stagebridge_staging_url_mode" id="stagebridge_staging_url_mode" <?php disabled( $stagebridge_staging_exists ); ?>>
                            <option value="subdirectory" <?php selected( $stagebridge_staging_url_mode, 'subdirectory' ); ?>>Subfolder, e.g. example.com/staging</option>
                            <option value="subdomain" <?php selected( $stagebridge_staging_url_mode, 'subdomain' ); ?>>Subdomain, e.g. staging.example.com</option>
                        </select>
                        <?php if ( $stagebridge_staging_exists ) : ?>
                            <input type="hidden" name="stagebridge_staging_url_mode" value="<?php echo esc_attr( $stagebridge_staging_url_mode ); ?>">
                        <?php endif; ?>
                        <p class="description">Choose this before cloning. The choice is locked while a staging environment exists.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="stagebridge_staging_slug">Staging Folder</label></th>
                    <td>
                        <input type="text" name="stagebridge_staging_slug" id="stagebridge_staging_slug" value="<?php echo esc_attr( $stagebridge_staging_slug ); ?>" class="regular-text" <?php disabled( $stagebridge_staging_exists ); ?>>
                        <?php if ( $stagebridge_staging_exists ) : ?>
                            <input type="hidden" name="stagebridge_staging_slug" value="<?php echo esc_attr( $stagebridge_staging_slug ); ?>">
                            <p class="description">Locked because a staging environment already exists. Delete staging first if you need to use a different folder.</p>
                        <?php else : ?>
                            <p class="description">The folder where StageBridge will copy staging files, e.g. <code>staging</code>. For subdomains, point the subdomain document root to this folder.</p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr class="stagebridge-subdomain-row">
                    <th><label for="stagebridge_staging_subdomain">Staging Subdomain</label></th>
                    <td>
                        <input type="text" name="stagebridge_staging_subdomain" id="stagebridge_staging_subdomain" value="<?php echo esc_attr( $stagebridge_staging_subdomain ); ?>" class="regular-text" <?php disabled( $stagebridge_staging_exists ); ?>>
                        <?php if ( $stagebridge_staging_exists ) : ?>
                            <input type="hidden" name="stagebridge_staging_subdomain" value="<?php echo esc_attr( $stagebridge_staging_subdomain ); ?>">
                        <?php else : ?>
                            <p class="description">Use only the subdomain part, e.g. <code>staging</code>. The final URL will be like <code>staging.example.com</code>.</p>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>
        </div>

        <!-- Staging Safety -->
        <div class="stagebridge-section">
            <h2>Staging Safety</h2>
            <p>These protections prevent a staging store from contacting real customers or external services. They are enabled by default.</p>
            <table class="form-table">
                <tr>
                    <th>Outgoing Email</th>
                    <td><label><input type="checkbox" name="stagebridge_staging_block_emails" value="1" <?php checked( get_option( 'stagebridge_staging_block_emails', true ) ); ?>> Block email sent from staging</label></td>
                </tr>
                <tr>
                    <th>WooCommerce Webhooks</th>
                    <td><label><input type="checkbox" name="stagebridge_staging_block_webhooks" value="1" <?php checked( get_option( 'stagebridge_staging_block_webhooks', true ) ); ?>> Block webhook deliveries from staging</label></td>
                </tr>
                <tr>
                    <th>Scheduled Store Actions</th>
                    <td>
                        <label><input type="checkbox" name="stagebridge_staging_pause_actions" value="1" <?php checked( get_option( 'stagebridge_staging_pause_actions', true ) ); ?>> Pause Action Scheduler processing on staging</label>
                        <p class="description">Queued actions remain stored but do not run automatically while this protection is enabled.</p>
                    </td>
                </tr>
            </table>
        </div>

        <!-- Reliability -->
        <div class="stagebridge-section">
            <h2>Reliability</h2>
            <table class="form-table">
                <tr>
                    <th><label for="stagebridge_retry_attempts">Retry Attempts</label></th>
                    <td>
                        <input type="number" name="stagebridge_retry_attempts" id="stagebridge_retry_attempts" min="1" max="10" value="<?php echo esc_attr( $stagebridge_retry_attempts ); ?>" style="width:80px;">
                        <p class="description">How many times to retry temporary server errors during backup, clone, sync, push, restore, and related actions.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="stagebridge_file_batch_size">Files Per Batch</label></th>
                    <td>
                        <input type="number" name="stagebridge_file_batch_size" id="stagebridge_file_batch_size" min="25" max="1000" value="<?php echo esc_attr( $stagebridge_batch_size ); ?>" style="width:90px;">
                        <p class="description">Lower values are gentler on large/shared hosting sites. Recommended: 100-250.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="stagebridge_batch_cooldown_ms">Pause Between Batches</label></th>
                    <td>
                        <input type="number" name="stagebridge_batch_cooldown_ms" id="stagebridge_batch_cooldown_ms" min="0" max="5000" step="100" value="<?php echo esc_attr( $stagebridge_batch_cooldown ); ?>" style="width:90px;">
                        <span> ms</span>
                        <p class="description">Adds breathing room between file batches so large operations are less likely to overload the server.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="stagebridge_large_file_threshold_mb">Large File Threshold</label></th>
                    <td>
                        <input type="number" name="stagebridge_large_file_threshold_mb" id="stagebridge_large_file_threshold_mb" min="1" max="102400" step="1" value="<?php echo esc_attr( $stagebridge_large_file_threshold_mb ); ?>" style="width:110px;">
                        <span> MB</span>
                        <p class="description">Files at or above this size are omitted from clone, sync, push, and file backups unless you explicitly include large files before starting. Default: 256 MB.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="stagebridge_large_table_threshold_mb">Large Table Threshold</label></th>
                    <td>
                        <input type="number" name="stagebridge_large_table_threshold_mb" id="stagebridge_large_table_threshold_mb" min="1" max="102400" step="1" value="<?php echo esc_attr( $stagebridge_large_table_threshold_mb ); ?>" style="width:110px;">
                        <span> MB</span>
                        <p class="description">Database tables at or above this size are unchecked by default for clone, sync, push, and backups. You can explicitly include them before starting. Default: 100 MB.</p>
                    </td>
                </tr>
            </table>
        </div>

        <!-- Password Protection -->
        <div class="stagebridge-section">
            <h2>Staging Password Protection</h2>
            <table class="form-table">
                <tr>
                    <th>Enable Protection</th>
                    <td>
                        <label>
                            <input type="checkbox" name="stagebridge_staging_password_enabled" value="1" <?php checked( get_option( 'stagebridge_staging_password_enabled' ) ); ?>>
                            Password-protect the staging URL
                        </label>
                    </td>
                </tr>
                <tr>
                    <th><label for="stagebridge_staging_password_user">Username</label></th>
                    <td><input type="text" name="stagebridge_staging_password_user" id="stagebridge_staging_password_user" value="<?php echo esc_attr( get_option( 'stagebridge_staging_password_user', 'staging' ) ); ?>" class="regular-text"></td>
                </tr>
                <tr>
                    <th><label for="stagebridge_staging_password">Password</label></th>
                    <td>
                        <input type="password" name="stagebridge_staging_password" id="stagebridge_staging_password" value="<?php echo esc_attr( get_option( 'stagebridge_staging_password', '' ) ); ?>" class="regular-text">
                        <p class="description">Leave blank to keep existing password. Requires a re-clone or sync to apply.</p>
                    </td>
                </tr>
            </table>
        </div>

        <!-- Automatic Backups -->
        <div class="stagebridge-section">
            <h2>Automatic Backups</h2>
            <table class="form-table">
                <tr>
                    <th><label for="stagebridge_backup_schedule">Schedule</label></th>
                    <td>
                        <select name="stagebridge_backup_schedule" id="stagebridge_backup_schedule">
                            <?php
                            $stagebridge_schedule = get_option( 'stagebridge_backup_schedule', 'off' );
                            $stagebridge_options  = array( 'off' => 'Disabled', 'daily' => 'Daily', 'twicedaily' => 'Twice Daily', 'stagebridge_weekly' => 'Weekly' );
                            foreach ( $stagebridge_options as $stagebridge_val => $stagebridge_label ) {
                                echo '<option value="' . esc_attr( $stagebridge_val ) . '" ' . selected( $stagebridge_schedule, $stagebridge_val, false ) . '>' . esc_html( $stagebridge_label ) . '</option>';
                            }
                            ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><label for="stagebridge_backup_type">Backup Type</label></th>
                    <td>
                        <select name="stagebridge_backup_type" id="stagebridge_backup_type">
                            <?php
                            $stagebridge_btype = get_option( 'stagebridge_backup_type', 'full' );
                            foreach ( array( 'full' => 'Full (Files + DB)', 'db' => 'Database Only', 'files' => 'Files Only' ) as $stagebridge_val => $stagebridge_label ) {
                                echo '<option value="' . esc_attr( $stagebridge_val ) . '" ' . selected( $stagebridge_btype, $stagebridge_val, false ) . '>' . esc_html( $stagebridge_label ) . '</option>';
                            }
                            ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><label for="stagebridge_backup_retention">Keep Last</label></th>
                    <td>
                        <input type="number" name="stagebridge_backup_retention" id="stagebridge_backup_retention" min="1" max="30" value="<?php echo esc_attr( get_option( 'stagebridge_backup_retention', 7 ) ); ?>" style="width:80px;">
                        <span> automatic backups</span>
                    </td>
                </tr>
            </table>
        </div>

        <!-- Email Notifications -->
        <div class="stagebridge-section">
            <h2>Email Notifications</h2>
            <table class="form-table">
                <tr>
                    <th>Enable Notifications</th>
                    <td>
                        <label>
                            <input type="checkbox" name="stagebridge_notify_email_enabled" value="1" <?php checked( get_option( 'stagebridge_notify_email_enabled' ) ); ?>>
                            Send email notifications for backups, clones, and pushes
                        </label>
                    </td>
                </tr>
                <tr>
                    <th><label for="stagebridge_notify_email">Recipient Email</label></th>
                    <td>
                        <input type="email" name="stagebridge_notify_email" id="stagebridge_notify_email" value="<?php echo esc_attr( get_option( 'stagebridge_notify_email', get_option( 'admin_email' ) ) ); ?>" class="regular-text">
                    </td>
                </tr>
            </table>
        </div>

        <!-- Exclusions -->
        <div class="stagebridge-section">
            <h2>File Exclusions</h2>
            <p>Enter paths or filename patterns to exclude from cloning, sync, push, and file backups. One path or pattern per line. Prefer folder paths for backup/cache data, for example <code>wp-content/cache</code>, <code>wp-content/uploads/updraft</code>, or <code>wp-content/ai1wm-backups</code>.</p>
            <textarea name="stagebridge_excludes" rows="8" class="large-text code"><?php echo esc_textarea( implode( "\n", $stagebridge_excludes ) ); ?></textarea>
        </div>

        <div class="stagebridge-section">
            <button type="button" class="button button-primary" id="stagebridge-save-settings">Save Settings</button>
        </div>

    </form>

    <!-- Progress overlay -->
    <div id="stagebridge-progress" class="stagebridge-progress-overlay" style="display:none;">
        <div class="stagebridge-progress-inner">
            <div class="stagebridge-spinner"></div>
            <p id="stagebridge-progress-message">Saving...</p>
        </div>
    </div>

</div>
