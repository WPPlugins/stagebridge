<?php
/**
 * Progress modal partial.
 * Include at the bottom of any admin view that triggers long-running operations.
 */
if ( ! defined( 'ABSPATH' ) ) exit;
?>
<div id="stagebridge-progress-modal" class="stagebridge-progress-modal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="stagebridge-pm-title-el">

    <div class="stagebridge-pm-inner">

        <!-- Header: status icon + title -->
        <div class="stagebridge-pm-header">
            <div class="stagebridge-pm-status-icon stagebridge-pm-spinner" aria-hidden="true"></div>
            <div class="stagebridge-pm-heading">
                <p class="stagebridge-pm-title" id="stagebridge-pm-title-el">Working...</p>
                <p class="stagebridge-pm-subtitle">Starting...</p>
            </div>
        </div>

        <!-- Progress bar -->
        <div class="stagebridge-pm-bar-wrap">
            <div class="stagebridge-pm-bar-track">
                <div class="stagebridge-pm-bar-fill"></div>
            </div>
            <div class="stagebridge-pm-bar-meta">
                <span class="stagebridge-pm-step">Starting...</span>
                <span class="stagebridge-pm-pct">0%</span>
            </div>
            <div class="stagebridge-pm-phase" aria-live="polite">Preparing...</div>
        </div>

        <!-- Live log window -->
        <div class="stagebridge-pm-log-wrap stagebridge-pm-log-collapsed">
            <button type="button" class="stagebridge-pm-log-toggle" aria-expanded="false" aria-controls="stagebridge-pm-log-panel">
                <span class="stagebridge-pm-log-caret" aria-hidden="true"></span>
                <span>Live activity log</span>
                <span class="stagebridge-pm-log-count">0</span>
            </button>
            <div id="stagebridge-pm-log-panel" class="stagebridge-pm-log-panel" hidden>
                <div class="stagebridge-pm-log" aria-live="polite" aria-atomic="false"></div>
            </div>
        </div>

        <!-- Footer: close button (only shown on error or when done) -->
        <div class="stagebridge-pm-footer">
            <div class="stagebridge-pm-result" style="display:none;" aria-live="polite"></div>
            <div class="stagebridge-pm-actions">
                <button id="stagebridge-pm-stop" class="button stagebridge-pm-stop-btn" type="button">Stop Operation</button>
                <button id="stagebridge-pm-close" class="button stagebridge-pm-close-btn" type="button">Close</button>
            </div>
        </div>

    </div>

</div>

<div id="stagebridge-notice-modal" class="stagebridge-notice-modal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="stagebridge-notice-modal-title">
    <div class="stagebridge-notice-modal-inner">
        <div class="stagebridge-notice-modal-icon" aria-hidden="true"></div>
        <div class="stagebridge-notice-modal-body">
            <h3 id="stagebridge-notice-modal-title">Notice</h3>
            <p class="stagebridge-notice-modal-message"></p>
        </div>
        <button type="button" class="stagebridge-notice-modal-close" aria-label="Close notice">&times;</button>
        <div class="stagebridge-notice-modal-actions">
            <button type="button" class="button button-primary stagebridge-notice-modal-ok">OK</button>
        </div>
    </div>
</div>

<div id="stagebridge-restore-confirm" class="stagebridge-push-confirm" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="stagebridge-restore-confirm-title">
    <div class="stagebridge-confirm-box">
        <button type="button" class="stagebridge-push-confirm-close" id="stagebridge-restore-confirm-close" aria-label="Close restore confirmation">&times;</button>
        <h3 id="stagebridge-restore-confirm-title">Confirm Backup Restore</h3>
        <p id="stagebridge-restore-confirm-message">Restoring this backup will overwrite the selected environment with the saved backup data.</p>
        <div class="stagebridge-confirm-options">
            <label><input type="checkbox" id="stagebridge-restore-pre-backup" checked> <span id="stagebridge-restore-pre-backup-label">Take safety backup before restore</span></label>
            <p class="stagebridge-force-note" id="stagebridge-restore-pre-backup-note">Recommended. This creates a full backup of the target environment before the restore starts.</p>
        </div>
        <input type="hidden" id="stagebridge-restore-backup-id" value="">
        <input type="hidden" id="stagebridge-restore-backup-source" value="production">
        <div class="stagebridge-confirm-actions">
            <button type="button" class="button button-primary" id="stagebridge-restore-go">Restore Backup</button>
            <button type="button" class="button" id="stagebridge-restore-cancel">Cancel</button>
        </div>
    </div>
</div>
