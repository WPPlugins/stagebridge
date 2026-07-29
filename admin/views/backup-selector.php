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
                <button class="button button-small" id="stagebridge-sel-tree-toggle">Show File Tree</button>
                <button class="button button-small" id="stagebridge-sel-files-all">Select All</button>
                <button class="button button-small" id="stagebridge-sel-files-none">Deselect All</button>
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
                <button class="button-link stagebridge-sel-reset-preferences" id="stagebridge-sel-reset-preferences">Reset remembered choices</button>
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

        <div class="stagebridge-sel-panel stagebridge-sel-exclusions-panel" id="stagebridge-sel-exclusions-panel" style="display:none;">
            <div class="stagebridge-sel-exclusions-header">
                <div>
                    <h3>Excluded From This Operation</h3>
                    <p>Automatic safety rules are shown separately from your remembered choices.</p>
                </div>
                <button class="button" id="stagebridge-sel-exclusions-back">Back</button>
            </div>
            <div class="stagebridge-sel-exclusions-grid">
                <section>
                    <h4>Files and folders</h4>
                    <div id="stagebridge-sel-excluded-files"></div>
                </section>
                <section>
                    <h4>Database tables</h4>
                    <div id="stagebridge-sel-excluded-tables"></div>
                </section>
            </div>
        </div>

        <!-- Selection summary and optional safety controls -->
        <div class="stagebridge-sel-options" id="stagebridge-sel-options">
            <div class="stagebridge-sel-summary-row">
                <span class="stagebridge-sel-summary" id="stagebridge-sel-summary"></span>
                <button type="button" class="button-link stagebridge-sel-view-excluded" id="stagebridge-sel-view-excluded">View all excluded items</button>
            </div>
            <div class="stagebridge-sel-primary-options" id="stagebridge-sel-primary-options" style="display:none;">
                <label class="stagebridge-pre-backup-option" id="stagebridge-sync-pre-backup-option" style="display:none;">
                    <input type="checkbox" id="stagebridge-sync-pre-backup" checked>
                    Take safety backup before sync
                </label>
            </div>
            <details class="stagebridge-sel-advanced-options" id="stagebridge-sel-advanced-options" style="display:none;">
                <summary>
                    <span>Large-item safety options</span>
                    <small id="stagebridge-sel-advanced-summary"></small>
                </summary>
                <div class="stagebridge-sel-advanced-body">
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
            </details>
        </div>

        <!-- Footer -->
        <div class="stagebridge-sel-footer">
            <div class="stagebridge-sel-footer-actions">
                <button class="button" id="stagebridge-sel-cancel">Cancel</button>
                <button class="button" id="stagebridge-sel-preview-back" style="display:none;">Back</button>
                <button class="button" id="stagebridge-sel-preview" style="display:none;" disabled aria-disabled="true">Preview</button>
                <button class="button button-primary" id="stagebridge-sel-start" disabled aria-disabled="true">Start Backup &rarr;</button>
                <button class="button button-primary" id="stagebridge-sel-preview-continue" style="display:none;">Continue</button>
            </div>
        </div>

    </div>
</div>
