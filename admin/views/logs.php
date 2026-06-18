<?php
/**
 * Admin view: Logs
 */
if ( ! defined( 'ABSPATH' ) ) exit;

$stagebridge_level_icons = array( 'info' => '&#9432;', 'warning' => '&#9888;', 'error' => '&#10060;' );
?>
<div class="wrap stagebridge-wrap">

    <div class="stagebridge-header">
        <div class="stagebridge-header-inner">
            <h1 class="stagebridge-title">&#128196; Activity Logs</h1>
            <p class="stagebridge-subtitle"><a href="<?php echo esc_url( admin_url( 'admin.php?page=stagebridge' ) ); ?>">&larr; Back to Dashboard</a></p>
        </div>
        <div class="stagebridge-header-actions">
            <button class="button stagebridge-btn stagebridge-btn-danger" data-action="stagebridge_clear_logs">Clear All Logs</button>
        </div>
    </div>

    <div id="stagebridge-notice" class="stagebridge-notice" style="display:none;"></div>

    <div class="stagebridge-section">
        <?php if ( empty( $logs ) ) : ?>
            <p class="stagebridge-empty">No log entries yet.</p>
        <?php else : ?>
        <table class="widefat stagebridge-table stagebridge-logs-table">
            <thead>
                <tr>
                    <th style="width:40px;">#</th>
                    <th style="width:90px;">Level</th>
                    <th style="width:120px;">Context</th>
                    <th>Message</th>
                    <th style="width:160px;">Time</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $logs as $stagebridge_log ) : ?>
                <tr class="stagebridge-log-row stagebridge-log-<?php echo esc_attr( $stagebridge_log->level ); ?>">
                    <td><?php echo esc_html( $stagebridge_log->id ); ?></td>
                    <td>
                        <span class="stagebridge-level-badge stagebridge-level-<?php echo esc_attr( $stagebridge_log->level ); ?>">
                            <?php echo esc_html( $stagebridge_level_icons[ $stagebridge_log->level ] ?? '' ); ?>
                            <?php echo esc_html( strtoupper( $stagebridge_log->level ) ); ?>
                        </span>
                    </td>
                    <td><code class="stagebridge-code"><?php echo esc_html( $stagebridge_log->context ); ?></code></td>
                    <td><?php echo esc_html( $stagebridge_log->message ); ?></td>
                    <td><?php echo esc_html( $stagebridge_log->created_at ); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <?php include STAGEBRIDGE_PLUGIN_DIR . 'admin/views/progress-modal.php'; ?>

</div>
