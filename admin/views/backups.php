<?php
/**
 * Admin view: Backups
 */
if ( ! defined( 'ABSPATH' ) ) exit;
$stagebridge_is_staging = defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING;
$stagebridge_backups    = isset( $stagebridge_backups ) && is_array( $stagebridge_backups ) ? $stagebridge_backups : array();
?>
<div class="wrap stagebridge-wrap">

    <div class="stagebridge-header">
        <div class="stagebridge-header-inner">
            <h1 class="stagebridge-title">&#128190; Backups</h1>
            <p class="stagebridge-subtitle"><a href="<?php echo esc_url( admin_url( 'admin.php?page=stagebridge' ) ); ?>">&larr; Back to Dashboard</a></p>
        </div>
    </div>

    <div id="stagebridge-notice" class="stagebridge-notice" style="display:none;"></div>

    <div class="stagebridge-section">
        <h2>Create New Backup</h2>
        <table class="form-table">
            <tr>
                <th><label for="stagebridge-bk-source">Source</label></th>
                <td>
                    <select id="stagebridge-bk-source">
                        <option value="production">Production</option>
                        <?php if ( $stagebridge_is_staging || get_option( 'stagebridge_staging_exists' ) ) : ?>
                        <option value="staging">Staging</option>
                        <?php endif; ?>
                    </select>
                </td>
            </tr>
            <tr>
                <th><label for="stagebridge-bk-type">Type</label></th>
                <td>
                    <select id="stagebridge-bk-type">
                        <option value="full">Full (Files + Database)</option>
                        <option value="db">Database Only</option>
                        <option value="files">Files Only</option>
                    </select>
                </td>
            </tr>
            <tr>
                <th><label for="stagebridge-bk-label">Label (optional)</label></th>
                <td><input type="text" id="stagebridge-bk-label" class="regular-text" placeholder="e.g. Before major update"></td>
            </tr>
        </table>
        <button class="button button-primary" id="stagebridge-create-backup-btn">Create Backup</button>
    </div>

    <div class="stagebridge-section">
        <h2>All Backups</h2>
        <?php if ( empty( $stagebridge_backups ) ) : ?>
            <p class="stagebridge-empty">No backups yet.</p>
        <?php else : ?>
        <div class="stagebridge-bulk-actions">
            <button type="button" class="button button-small stagebridge-btn-danger" id="stagebridge-bulk-delete-backups" disabled>Delete Selected</button>
            <span id="stagebridge-bulk-selected-count" class="stagebridge-bulk-count">0 selected</span>
        </div>
        <table class="widefat stagebridge-table">
            <thead>
                <tr>
                    <th class="stagebridge-check-col"><input type="checkbox" id="stagebridge-select-all-backups" aria-label="Select all backups"></th>
                    <th>Label</th>
                    <th>Type</th>
                    <th>Source</th>
                    <th>Created</th>
                    <th>Size</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $stagebridge_backups as $stagebridge_backup_item ) : ?>
                <tr id="stagebridge-backup-row-<?php echo esc_attr( $stagebridge_backup_item['id'] ); ?>">
                    <td class="stagebridge-check-col"><input type="checkbox" class="stagebridge-backup-check" value="<?php echo esc_attr( $stagebridge_backup_item['id'] ); ?>" aria-label="Select backup <?php echo esc_attr( $stagebridge_backup_item['label'] ); ?>"></td>
                    <td>
                        <strong><?php echo esc_html( $stagebridge_backup_item['label'] ); ?></strong><br>
                        <code class="stagebridge-code"><?php echo esc_html( $stagebridge_backup_item['id'] ); ?></code>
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
                    <td class="stagebridge-row-actions">
                        <button class="button button-small stagebridge-btn" data-action="stagebridge_backup_restore" data-backup_id="<?php echo esc_attr( $stagebridge_backup_item['id'] ); ?>" data-backup_source="<?php echo esc_attr( $stagebridge_backup_item['source'] ); ?>">&#8635; Restore</button>
                        <button class="button button-small stagebridge-btn stagebridge-btn-danger" data-action="stagebridge_backup_delete" data-backup_id="<?php echo esc_attr( $stagebridge_backup_item['id'] ); ?>">&#128465; Delete</button>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <?php include STAGEBRIDGE_PLUGIN_DIR . 'admin/views/progress-modal.php'; ?>
    <?php include STAGEBRIDGE_PLUGIN_DIR . 'admin/views/backup-selector.php'; ?>

</div>
