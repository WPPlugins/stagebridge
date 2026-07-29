<?php
/**
 * Admin view: Dashboard
 */
if ( ! defined( 'ABSPATH' ) ) exit;

$stagebridge_is_staging      = defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING;
$stagebridge_staging_exists  = (bool) get_option( 'stagebridge_staging_exists', false );
$stagebridge_has_staging_environment = $stagebridge_is_staging || $stagebridge_staging_exists;
$stagebridge_staging_slug    = get_option( 'stagebridge_staging_slug', 'staging' );
$stagebridge_staging_url_mode = get_option( 'stagebridge_staging_url_mode', 'subdirectory' );
$stagebridge_staging_subdomain = get_option( 'stagebridge_staging_subdomain', 'staging' );
$stagebridge_staging_url     = $stagebridge_is_staging ? get_option( 'siteurl', '' ) : get_option( 'stagebridge_staging_url', '' );
$stagebridge_staging_created = get_option( 'stagebridge_staging_created', '' );
$stagebridge_last_sync       = get_option( 'stagebridge_staging_last_sync', '' );
$stagebridge_next_backup     = stagebridge_instance()->scheduler->get_next_run();
$stagebridge_prod_url        = $stagebridge_is_staging
    ? ( defined( 'STAGEBRIDGE_PRODUCTION_URL' ) && STAGEBRIDGE_PRODUCTION_URL ? untrailingslashit( STAGEBRIDGE_PRODUCTION_URL ) : preg_replace( '#/' . preg_quote( $stagebridge_staging_slug, '#' ) . '/?$#', '', untrailingslashit( get_option( 'siteurl' ) ) ) )
    : get_option( 'siteurl' );

$stagebridge_backup  = new StageBridge_Backup();
$stagebridge_backups = $stagebridge_backup->list_backups();
$stagebridge_prod_prefix = $stagebridge_is_staging && defined( 'STAGEBRIDGE_PRODUCTION_PREFIX' )
    ? STAGEBRIDGE_PRODUCTION_PREFIX
    : $GLOBALS['wpdb']->prefix;
$stagebridge_woocommerce = StageBridge_WooCommerce::get_summary( $stagebridge_prod_prefix );
?>
<div class="wrap stagebridge-wrap">

    <div class="stagebridge-header">
        <div class="stagebridge-header-inner">
            <h1 class="stagebridge-title"><span class="stagebridge-logo">&#9654;</span> StageBridge</h1>
            <p class="stagebridge-subtitle">By Daniel Emunot &mdash; v<?php echo esc_html( STAGEBRIDGE_VERSION ); ?></p>
        </div>
        <div class="stagebridge-header-actions">
            <?php if ( ! $stagebridge_is_staging && $stagebridge_staging_url ) : ?>
                <a href="<?php echo esc_url( $stagebridge_staging_url ); ?>" class="button button-secondary">View Staging &rarr;</a>
            <?php elseif ( $stagebridge_is_staging && $stagebridge_prod_url ) : ?>
                <a href="<?php echo esc_url( $stagebridge_prod_url . '/wp-admin/' ); ?>" class="button button-secondary">&larr; Switch to Production</a>
            <?php endif; ?>
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=stagebridge-backups' ) ); ?>" class="button button-secondary">Backups (<?php echo esc_html( count( $stagebridge_backups ) ); ?>)</a>
        </div>
    </div>

    <div id="stagebridge-notice" class="stagebridge-notice" style="display:none;"></div>

    <div class="stagebridge-cards">

        <!-- Production -->
        <div class="stagebridge-card stagebridge-card-production">
            <div class="stagebridge-card-header">
                <span class="stagebridge-env-badge stagebridge-badge-prod">PRODUCTION</span>
                <h2><?php echo esc_html( wp_parse_url( $stagebridge_prod_url, PHP_URL_HOST ) ); ?></h2>
                <p class="stagebridge-url"><a href="<?php echo esc_url( $stagebridge_prod_url ); ?>"><?php echo esc_html( $stagebridge_prod_url ); ?></a></p>
            </div>
            <div class="stagebridge-card-body">
                <div class="stagebridge-stat">
                    <span class="stagebridge-stat-label">Next Scheduled Backup</span>
                    <span class="stagebridge-stat-value"><?php echo esc_html( $stagebridge_next_backup ); ?></span>
                </div>
                <div class="stagebridge-stat">
                    <span class="stagebridge-stat-label">Total Backups</span>
                    <span class="stagebridge-stat-value"><?php echo esc_html( count( $stagebridge_backups ) ); ?></span>
                </div>
            </div>
            <div class="stagebridge-card-actions">
                <?php if ( ! $stagebridge_is_staging ) : ?>
                <button class="button button-primary stagebridge-btn" data-action="stagebridge_backup_create"
                    data-backup_source="production" data-backup_type="full" data-backup_label="Manual Production Backup">
                    Backup Now
                </button>
                <?php else : ?>
                <a class="button button-primary" href="<?php echo esc_url( $stagebridge_prod_url . '/wp-admin/' ); ?>">Open Production Admin</a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Controls -->
        <div class="stagebridge-controls">
            <?php if ( ! $stagebridge_staging_exists && ! $stagebridge_is_staging ) : ?>
                <button class="button button-primary stagebridge-btn-clone-open" id="stagebridge-create-open" type="button">
                    &#9654; Create Staging
                </button>
            <?php elseif ( $stagebridge_has_staging_environment ) : ?>
                <div class="stagebridge-sync-controls">
                    <button class="button stagebridge-btn stagebridge-btn-sync" data-action="stagebridge_sync" title="Overwrite staging with current production">
                        &#8595; <?php echo esc_html( $stagebridge_is_staging ? 'Pull from Production' : 'Sync to Staging' ); ?>
                    </button>
                    <?php if ( ! $stagebridge_is_staging ) : ?>
                    <span class="stagebridge-arrow">&harr;</span>
                    <?php endif; ?>
                    <?php if ( $stagebridge_is_staging ) : ?>
                    <button class="button stagebridge-btn stagebridge-btn-push" data-action="stagebridge_push_init" title="Push staging changes to production">
                        &#8593; Push to Production
                    </button>
                    <?php endif; ?>
                </div>

                <div class="stagebridge-push-confirm" id="stagebridge-push-confirm" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="stagebridge-push-confirm-title">
                    <div class="stagebridge-confirm-box">
                        <button type="button" class="stagebridge-push-confirm-close" id="stagebridge-push-confirm-close" aria-label="Close push confirmation">&times;</button>
                        <h3 id="stagebridge-push-confirm-title">Confirm Push to Production</h3>
                        <p><strong>Safe push by default:</strong> StageBridge will push selected staging changes while protecting production files and database data that changed since the last clone, sync, or push.</p>
                        <div class="stagebridge-confirm-options">
                            <label><input type="checkbox" id="stagebridge-push-files" checked> Push Files</label>
                            <label><input type="checkbox" id="stagebridge-push-db"    checked> Push Database</label>
                            <label><input type="checkbox" id="stagebridge-push-pre-backup" checked> Take safety backup before push</label>
                        </div>
                        <?php if ( ! empty( $stagebridge_woocommerce['detected'] ) ) : ?>
                        <div class="stagebridge-woocommerce-protection">
                            <strong>WooCommerce protection is on</strong>
                            <span><?php echo esc_html( number_format_i18n( $stagebridge_woocommerce['orders'] ) ); ?> order records and <?php echo esc_html( number_format_i18n( $stagebridge_woocommerce['customers'] ) ); ?> customer records detected. Live orders, customers, stock, sessions, and payment settings stay on production during a Safe Push. <?php echo esc_html( $stagebridge_woocommerce['hpos'] ? 'HPOS detected.' : 'Legacy order storage detected.' ); ?></span>
                        </div>
                        <?php endif; ?>
                        <label class="stagebridge-force-overwrite-option">
                            <input type="checkbox" id="stagebridge-push-force-overwrite">
                            Force overwrite production changes
                            <span>Warning: this turns off safe push conflict protection and replaces matching production files/database data with staging. Use only when you are sure staging should win.</span>
                        </label>
                        <?php if ( ! empty( $stagebridge_woocommerce['detected'] ) ) : ?>
                        <label class="stagebridge-live-store-option" id="stagebridge-live-store-option" style="display:none;">
                            <input type="checkbox" id="stagebridge-push-include-live-store-data">
                            I understand that live store data may be replaced
                            <span>This includes production orders, customers, stock, sessions, webhooks, scheduled actions, and payment settings. A Force Overwrite cannot start until you confirm this separately.</span>
                        </label>
                        <?php endif; ?>
                        <input type="hidden" id="stagebridge-push-token" value="">
                        <input type="hidden" id="stagebridge-push-excluded-paths" value="[]">
                        <input type="hidden" id="stagebridge-push-selected-tables" value="">
                        <input type="hidden" id="stagebridge-push-include-large-files" value="0">
                        <input type="hidden" id="stagebridge-push-include-large-tables" value="0">
                        <div class="stagebridge-confirm-actions">
                            <button class="button" id="stagebridge-push-cancel">Cancel</button>
                            <button class="button button-primary stagebridge-btn" id="stagebridge-push-go">Confirm Push</button>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <?php if ( ! $stagebridge_staging_exists && ! $stagebridge_is_staging ) : ?>
        <div class="stagebridge-create-modal" id="stagebridge-create-modal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="stagebridge-create-title">
            <div class="stagebridge-create-box">
                <div class="stagebridge-create-header">
                    <h3 id="stagebridge-create-title">Create Staging Environment</h3>
                    <button type="button" class="stagebridge-create-close" id="stagebridge-create-close" aria-label="Close">&times;</button>
                </div>
                <div class="stagebridge-create-body">
                    <div class="stagebridge-segmented" role="group" aria-label="Staging URL type">
                        <button type="button" class="stagebridge-segment <?php echo esc_attr( 'subdirectory' === $stagebridge_staging_url_mode ? 'is-active' : '' ); ?>" data-mode="subdirectory">Subfolder</button>
                        <button type="button" class="stagebridge-segment <?php echo esc_attr( 'subdomain' === $stagebridge_staging_url_mode ? 'is-active' : '' ); ?>" data-mode="subdomain">Subdomain</button>
                    </div>
                    <input type="hidden" id="stagebridge-staging-url-mode" value="<?php echo esc_attr( $stagebridge_staging_url_mode ); ?>">

                    <div class="stagebridge-clone-folder-field">
                        <label for="stagebridge-staging-slug">Staging folder</label>
                        <input type="text" id="stagebridge-staging-slug" value="<?php echo esc_attr( $stagebridge_staging_slug ); ?>" placeholder="staging" class="regular-text" />
                        <p class="description">StageBridge will copy staging files into this folder.</p>
                    </div>

                    <div class="stagebridge-clone-subdomain-field">
                        <label for="stagebridge-staging-subdomain">Subdomain prefix</label>
                        <input type="text" id="stagebridge-staging-subdomain" value="<?php echo esc_attr( $stagebridge_staging_subdomain ); ?>" placeholder="staging" class="regular-text" />
                        <p class="description">Create the subdomain in your hosting panel first. StageBridge will use this prefix for the staging document-root folder.</p>
                    </div>

                    <p class="description">
                        <strong>Hosting requirement:</strong>
                        StageBridge requires a conventional writable WordPress installation where staging can use its own wp-config.php. Flywheel and similar locked or split-filesystem platforms are not currently supported.
                    </p>
                </div>
                <div class="stagebridge-create-actions">
                    <button type="button" class="button" id="stagebridge-create-cancel">Cancel</button>
                    <button type="button" class="button button-primary stagebridge-btn" data-action="stagebridge_clone">
                        Create Staging
                    </button>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Staging -->
        <div class="stagebridge-card stagebridge-card-staging <?php echo esc_attr( $stagebridge_has_staging_environment ? 'stagebridge-active' : 'stagebridge-inactive' ); ?>">
            <div class="stagebridge-card-header">
                <span class="stagebridge-env-badge stagebridge-badge-staging">STAGING</span>
                <?php if ( $stagebridge_has_staging_environment ) : ?>
                    <h2><?php echo esc_html( wp_parse_url( $stagebridge_staging_url, PHP_URL_HOST ) ?: wp_parse_url( $stagebridge_prod_url, PHP_URL_HOST ) . '/' . $stagebridge_staging_slug ); ?></h2>
                    <p class="stagebridge-url"><a href="<?php echo esc_url( $stagebridge_staging_url ); ?>"><?php echo esc_html( $stagebridge_staging_url ); ?></a></p>
                <?php else : ?>
                    <h2>No Staging Environment</h2>
                    <p class="stagebridge-url">Clone your site to create one.</p>
                <?php endif; ?>
            </div>
            <?php if ( $stagebridge_has_staging_environment ) : ?>
            <div class="stagebridge-card-body">
                <div class="stagebridge-stat">
                    <span class="stagebridge-stat-label">Created</span>
                    <span class="stagebridge-stat-value"><?php echo esc_html( $stagebridge_staging_created ? date_i18n( get_option( 'date_format' ), strtotime( $stagebridge_staging_created ) ) : 'Unknown' ); ?></span>
                </div>
                <div class="stagebridge-stat">
                    <span class="stagebridge-stat-label">Last Synced</span>
                    <span class="stagebridge-stat-value"><?php echo esc_html( $stagebridge_last_sync ? date_i18n( get_option( 'date_format' ), strtotime( $stagebridge_last_sync ) ) : 'Never' ); ?></span>
                </div>
            </div>
            <div class="stagebridge-card-actions">
                <?php if ( ! $stagebridge_is_staging ) : ?>
                <button class="button button-primary" id="stagebridge-switch-staging-btn" title="Log directly into your staging environment">
                    &#9654; Switch to Staging
                </button>
                <?php else : ?>
                <a class="button button-primary" href="<?php echo esc_url( $stagebridge_prod_url . '/wp-admin/' ); ?>">
                    &#9664; Switch to Production
                </a>
                <?php endif; ?>
                <button class="button button-secondary stagebridge-btn" data-action="stagebridge_backup_create"
                    data-backup_source="staging" data-backup_type="full" data-backup_label="Manual Staging Backup">
                    Backup Staging
                </button>
                <?php if ( ! $stagebridge_is_staging ) : ?>
                <button class="button stagebridge-btn stagebridge-btn-danger" data-action="stagebridge_delete_staging">
                    Delete Staging
                </button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

    </div><!-- .stagebridge-cards -->

    <!-- Recent Backups -->
    <?php if ( ! empty( $stagebridge_backups ) ) : ?>
    <div class="stagebridge-section">
        <h2>Recent Backups</h2>
        <table class="widefat stagebridge-table">
            <thead>
                <tr>
                    <th>Label</th>
                    <th>Type</th>
                    <th>Source</th>
                    <th>Created</th>
                    <th>Size</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( array_slice( $stagebridge_backups, 0, 5 ) as $stagebridge_backup_item ) : ?>
                <tr>
                    <td>
                        <?php echo esc_html( $stagebridge_backup_item['label'] ); ?>
                        <?php if ( ! empty( $stagebridge_backup_item['large_files_omitted']['count'] ) ) : ?>
                            <br><small class="stagebridge-backup-omission">
                                <?php
                                echo esc_html(
                                    sprintf(
                                        '%d large file(s) omitted',
                                        (int) $stagebridge_backup_item['large_files_omitted']['count']
                                    )
                                );
                                ?>
                            </small>
                        <?php endif; ?>
                        <?php if ( ! empty( $stagebridge_backup_item['large_tables_omitted']['count'] ) ) : ?>
                            <br><small class="stagebridge-backup-omission">
                                <?php
                                echo esc_html(
                                    sprintf(
                                        '%d large table(s) omitted',
                                        (int) $stagebridge_backup_item['large_tables_omitted']['count']
                                    )
                                );
                                ?>
                            </small>
                        <?php endif; ?>
                    </td>
                    <td><span class="stagebridge-badge stagebridge-badge-<?php echo esc_attr( $stagebridge_backup_item['type'] ); ?>"><?php echo esc_html( strtoupper( $stagebridge_backup_item['type'] ) ); ?></span></td>
                    <td><?php echo esc_html( ucfirst( $stagebridge_backup_item['source'] ) ); ?></td>
                    <td><?php echo esc_html( $stagebridge_backup_item['created_at'] ); ?></td>
                    <td><?php echo esc_html( $stagebridge_backup_item['size_formatted'] ); ?></td>
                    <td>
                        <button class="button button-small stagebridge-btn" data-action="stagebridge_backup_restore" data-backup_id="<?php echo esc_attr( $stagebridge_backup_item['id'] ); ?>" data-backup_source="<?php echo esc_attr( $stagebridge_backup_item['source'] ); ?>">Restore</button>
                        <button class="button button-small stagebridge-btn stagebridge-btn-danger" data-action="stagebridge_backup_delete" data-backup_id="<?php echo esc_attr( $stagebridge_backup_item['id'] ); ?>">Delete</button>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p style="margin-top:12px;"><a href="<?php echo esc_url( admin_url( 'admin.php?page=stagebridge-backups' ) ); ?>">View all backups &rarr;</a></p>
    </div>
    <?php endif; ?>

    <?php include STAGEBRIDGE_PLUGIN_DIR . 'admin/views/progress-modal.php'; ?>
    <?php include STAGEBRIDGE_PLUGIN_DIR . 'admin/views/backup-selector.php'; ?>

</div>
