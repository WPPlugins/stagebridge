<?php
/**
 * Backup Selector Modal — shown before any backup starts.
 * JS populates the file tree and table list dynamically.
 */
if ( ! defined( 'ABSPATH' ) ) exit;
?>
<div id="stagebridge-selector-modal" class="stagebridge-selector-modal" style="display:none;" role="dialog" aria-modal="true">
    <div class="stagebridge-sel-inner">

        <div class="stagebridge-sel-header">
            <h2 class="stagebridge-sel-title">Configure Backup</h2>
            <button class="stagebridge-sel-close-x" id="stagebridge-sel-close-x" title="Cancel">&times;</button>
        </div>

        <!-- Tabs -->
        <div class="stagebridge-sel-tabs" id="stagebridge-sel-tabs">
            <button class="stagebridge-sel-tab active" data-tab="files">
                &#128193; Files
                <span class="stagebridge-sel-tab-badge" id="stagebridge-sel-files-badge"></span>
            </button>
            <button class="stagebridge-sel-tab" data-tab="db">
                &#128451; Database
                <span class="stagebridge-sel-tab-badge" id="stagebridge-sel-db-badge"></span>
            </button>
        </div>

        <!-- Files panel -->
        <div class="stagebridge-sel-panel" id="stagebridge-sel-files-panel">
            <div class="stagebridge-sel-toolbar">
                <button class="button button-small" id="stagebridge-sel-files-all">Select All</button>
                <button class="button button-small" id="stagebridge-sel-files-none">Deselect All</button>
                <button class="button button-small" id="stagebridge-sel-tree-toggle">Show File Tree</button>
                <span class="stagebridge-sel-hint">Unchecked choices are remembered separately for this operation.</span>
                <span class="stagebridge-sel-count" id="stagebridge-sel-files-count"></span>
            </div>
            <div class="stagebridge-sel-size-note" id="stagebridge-sel-size-note">Calculating file size...</div>
            <div class="stagebridge-sel-tree-wrap">
                <div id="stagebridge-sel-tree" class="stagebridge-sel-tree">
                    <div class="stagebridge-sel-loading">&#8987; Loading file tree...</div>
                </div>
            </div>
        </div>

        <!-- Database panel -->
        <div class="stagebridge-sel-panel" id="stagebridge-sel-db-panel" style="display:none;">
            <div class="stagebridge-sel-toolbar">
                <button class="button button-small" id="stagebridge-sel-db-all">Select All</button>
                <button class="button button-small" id="stagebridge-sel-db-none">Deselect All</button>
                <button class="button button-small" id="stagebridge-sel-reset-preferences">Reset Remembered Choices</button>
                <span class="stagebridge-sel-hint">Operational, large, and remembered exclusions stay unchecked until you choose otherwise.</span>
                <span class="stagebridge-sel-count" id="stagebridge-sel-db-count"></span>
            </div>
            <div class="stagebridge-sel-table-wrap">
                <table class="stagebridge-sel-table widefat" id="stagebridge-sel-table-list">
                    <thead>
                        <tr>
                            <th style="width:36px;"></th>
                            <th>Table</th>
                            <th>Rows</th>
                            <th>Size</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr><td colspan="4" class="stagebridge-sel-loading">&#8987; Loading tables...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Preview panel -->
        <div class="stagebridge-sel-panel stagebridge-sel-preview-panel" id="stagebridge-sel-preview-panel" style="display:none;">
            <div class="stagebridge-preview-body" id="stagebridge-preview-body">
                <div class="stagebridge-preview-loading">
                    <span class="stagebridge-pm-status-icon stagebridge-pm-spinner" aria-hidden="true"></span>
                    <span>Preparing preview...</span>
                </div>
            </div>
        </div>

        <!-- Footer -->
        <div class="stagebridge-sel-footer">
            <div class="stagebridge-sel-footer-meta">
                <span class="stagebridge-sel-summary" id="stagebridge-sel-summary"></span>
                <label class="stagebridge-pre-backup-option" id="stagebridge-sync-pre-backup-option" style="display:none;">
                    <input type="checkbox" id="stagebridge-sync-pre-backup" checked>
                    Take safety backup before sync
                </label>
                <label class="stagebridge-large-files-option" id="stagebridge-large-files-option" style="display:none;">
                    <input type="checkbox" id="stagebridge-include-large-files">
                    <span id="stagebridge-large-files-label">Include large files</span>
                    <small id="stagebridge-large-files-note">Large files are omitted by default to reduce server timeout and storage pressure.</small>
                </label>
                <label class="stagebridge-large-files-option" id="stagebridge-large-tables-option" style="display:none;">
                    <input type="checkbox" id="stagebridge-include-large-tables">
                    <span id="stagebridge-large-tables-label">Include large database tables</span>
                    <small id="stagebridge-large-tables-note">Large tables are unchecked by default to reduce database load and timeout risk.</small>
                </label>
            </div>
            <div class="stagebridge-sel-footer-actions">
                <button class="button" id="stagebridge-sel-cancel">Cancel</button>
                <button class="button" id="stagebridge-sel-preview-back" style="display:none;">Back</button>
                <button class="button" id="stagebridge-sel-preview" style="display:none;">Preview</button>
                <button class="button button-primary" id="stagebridge-sel-start">Start Backup &rarr;</button>
                <button class="button button-primary" id="stagebridge-sel-preview-continue" style="display:none;">Continue</button>
            </div>
        </div>

    </div>
</div>
