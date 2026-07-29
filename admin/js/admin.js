/**
 * StageBridge Admin JS — v1.0.4
 *
 * File backups/clones use a chunked loop:
 *   1. stagebridge_backup_init  — scans files, returns job_id + total
 *   2. stagebridge_backup_chunk — called in a loop, 500 files per call
 *   3. stagebridge_backup_finish — resumable DB export, manifest, cleanup
 *
 * This keeps every HTTP request under ~5 seconds regardless of site size,
 * avoiding the 503/504 gateway timeouts that killed single long requests.
 *
 * Progress polling runs in parallel for operations that still use a single
 * long request (clone, sync, push).
 */

if ( typeof StageBridge === 'undefined' ) {
    window.StageBridge = {
        ajax_url: '',
        nonce: '',
        strings: {}
    };
}

/* ----------------------------------------------------------------
   State
   ---------------------------------------------------------------- */
var stagebridge_pollTimer    = null;
var stagebridge_lastLogCount = 0;
var stagebridge_opDone       = false;
var stagebridge_refreshPending = false;
var stagebridge_modalProgress = 0;
var stagebridge_modalPhaseComplete = false;
var stagebridge_modalPhaseState = { signature: '', values: [] };
var stagebridge_modalProgressTransform = null;
var stagebridge_modalTrickleTimer = null;
var stagebridge_stopRequested = false;
var stagebridge_activeOperation = { type: '', jobId: '' };
var stagebridge_retryStreak = {};
var stagebridge_retryDefaults = {
    attempts: ( typeof StageBridge !== 'undefined' && StageBridge.retry_attempts ) ? parseInt( StageBridge.retry_attempts, 10 ) : 3,
    delay: 3000,
    timeout: 600000
};
var stagebridge_batchCooldown = ( typeof StageBridge !== 'undefined' && StageBridge.batch_cooldown !== undefined )
    ? parseInt( StageBridge.batch_cooldown, 10 )
    : 500;
var stagebridge_cloneFinishStep = '';
var stagebridge_clonePhaseLabels = [ 'Scanning files', 'Copying files', 'Reconciling files', 'Cloning database', 'Updating URLs', 'Writing config', 'Checking generated files', 'Saving metadata' ];
var stagebridge_adaptiveStates = {};

function stagebridge_toggle_staging_url_mode() {
    var modeEl = document.getElementById( 'stagebridge-staging-url-mode' ) || document.getElementById( 'stagebridge_staging_url_mode' );
    var mode = modeEl ? modeEl.value : 'subdirectory';
    document.querySelectorAll( '.stagebridge-segment' ).forEach( function( el ) {
        el.classList.toggle( 'is-active', el.getAttribute( 'data-mode' ) === mode );
    } );
    document.querySelectorAll( '.stagebridge-clone-folder-field' ).forEach( function( el ) {
        el.style.display = mode === 'subdomain' ? 'none' : '';
    } );
    document.querySelectorAll( '.stagebridge-clone-subdomain-field, .stagebridge-subdomain-row' ).forEach( function( el ) {
        el.style.display = mode === 'subdomain' ? '' : 'none';
    } );
}

function stagebridge_set_staging_url_mode( mode ) {
    if ( mode !== 'subdomain' ) {
        mode = 'subdirectory';
    }
    var modeEl = document.getElementById( 'stagebridge-staging-url-mode' ) || document.getElementById( 'stagebridge_staging_url_mode' );
    if ( modeEl ) {
        modeEl.value = mode;
    }
    stagebridge_toggle_staging_url_mode();
}

function stagebridge_create_modal_open() {
    var modal = document.getElementById( 'stagebridge-create-modal' );
    if ( modal ) {
        modal.style.display = 'flex';
        stagebridge_toggle_staging_url_mode();
    }
}

function stagebridge_create_modal_close() {
    var modal = document.getElementById( 'stagebridge-create-modal' );
    if ( modal ) {
        modal.style.display = 'none';
    }
}

/* ----------------------------------------------------------------
   Utility: POST to admin-ajax.php
   ---------------------------------------------------------------- */
function stagebridge_post( params, options ) {
    options = options || {};
    var maxAttempts = options.retries === 0 ? 1 : ( options.retries || stagebridge_retryDefaults.attempts );
    var retryDelay  = options.retryDelay || stagebridge_retryDefaults.delay;
    var timeoutMs   = options.timeout || stagebridge_retryDefaults.timeout;
    var silent      = !! options.silent;
    var retryKey    = ( options.retryKey || params.action || 'request' );
    function attempt( attemptNumber ) {
        var controller = null;
        var timeoutHandle = null;
        if ( typeof options.beforeAttempt === 'function' ) {
            options.beforeAttempt( params, attemptNumber );
        }
        var body = new URLSearchParams();
        Object.keys( params ).forEach( function( k ) { body.append( k, params[k] ); } );
        var requestOptions = {
            method:  'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body:    body.toString(),
        };

        if ( timeoutMs > 0 && typeof AbortController !== 'undefined' ) {
            controller = new AbortController();
            requestOptions.signal = controller.signal;
            timeoutHandle = setTimeout( function() {
                controller.abort();
            }, timeoutMs );
        }

        return fetch( StageBridge.ajax_url, requestOptions ).then( function( r ) {
            if ( timeoutHandle ) clearTimeout( timeoutHandle );
            return r.text().then( function( text ) {
                if ( ! r.ok ) {
                    var responseMessage = '';
                    try {
                        var errorResponse = JSON.parse( text );
                        responseMessage = errorResponse && errorResponse.data && errorResponse.data.message
                            ? errorResponse.data.message
                            : '';
                    } catch ( ignored ) {}

                    var httpError = new Error( responseMessage || ( 'HTTP ' + r.status ) );
                    httpError.status = r.status;
                    var extraRetryStatuses = Array.isArray( options.retryHttpStatuses )
                        ? options.retryHttpStatuses
                        : [];
                    httpError.retryable = ! responseMessage && (
                        r.status === 408 ||
                        r.status === 429 ||
                        r.status >= 500 ||
                        extraRetryStatuses.indexOf( r.status ) !== -1
                    );
                    throw httpError;
                }

                try {
                    var parsed = JSON.parse( text );
                    stagebridge_retryStreak[ retryKey ] = 0;
                    return parsed;
                } catch ( e ) {
                    var parseError = new Error( 'Invalid server response.' );
                    parseError.retryable = true;
                    parseError.responseText = text ? text.slice( 0, 300 ) : '';
                    throw parseError;
                }
            } );
        } ).catch( function( err ) {
            if ( timeoutHandle ) clearTimeout( timeoutHandle );
            if ( err.name === 'AbortError' ) {
                err.message = 'Request timed out';
                err.retryable = true;
            }
            var retryable = err.retryable || err.name === 'TypeError' || err.name === 'AbortError';
            if ( retryable && attemptNumber < maxAttempts ) {
                if ( ! silent ) {
                    stagebridge_retryStreak[ retryKey ] = ( stagebridge_retryStreak[ retryKey ] || 0 ) + 1;
                    var retryNumber = stagebridge_retryStreak[ retryKey ];
                    if ( typeof options.onRetry === 'function' ) {
                        options.onRetry( err, retryNumber, maxAttempts );
                    }
                    stagebridge_log_retry( params.action, err, retryNumber, maxAttempts, retryDelay );
                }
                return new Promise( function( resolve ) {
                    setTimeout( resolve, retryDelay );
                } ).then( function() {
                    return attempt( attemptNumber + 1 );
                } );
            }

            if ( retryable && attemptNumber >= maxAttempts ) {
                err.message = err.message + ' after ' + maxAttempts + ' attempts';
            }
            stagebridge_retryStreak[ retryKey ] = 0;
            throw err;
        } );
    }

    return attempt( 1 );
}

function stagebridge_log_retry( action, err, retryNumber, maxAttempts, delay ) {
    var modal = document.getElementById( 'stagebridge-progress-modal' );
    if ( ! modal || modal.style.display === 'none' ) return;

    var seconds = Math.round( delay / 1000 );
    var message = 'Temporary server error while running ' + ( action || 'request' ) +
        ' (' + ( err.message || 'request failed' ) + '). Retrying in ' + seconds +
        's (retry ' + retryNumber + ' of ' + maxAttempts + ').';
    stagebridge_modal_append_log( stagebridge_time(), 'warning', message );
}

function stagebridge_adaptive_state( key, type ) {
    if ( stagebridge_adaptiveStates[ key ] ) return stagebridge_adaptiveStates[ key ];

    var safeFile = ( typeof StageBridge !== 'undefined' && StageBridge.file_batch_size )
        ? parseInt( StageBridge.file_batch_size, 10 )
        : 150;
    safeFile = Math.max( 25, safeFile || 150 );

    var safeDb = 25;
    var floor = type === 'db' ? safeDb : safeFile;
    var ceiling = type === 'db'
        ? Math.max( 1200, floor * 12 )
        : Math.max( 2500, floor * 12 );
    ceiling = Math.min( 5000, ceiling );

    stagebridge_adaptiveStates[ key ] = {
        key: key,
        type: type,
        floor: floor,
        ceiling: ceiling,
        batch: ceiling,
        cooldown: 0,
        failures: 0,
        successes: 0
    };
    return stagebridge_adaptiveStates[ key ];
}

function stagebridge_adaptive_retry( state, err ) {
    var before = state.batch;
    state.failures++;
    state.successes = 0;
    state.batch = Math.max( state.floor, Math.floor( state.batch / 2 ) );
    state.cooldown = Math.min( 5000, Math.max( stagebridge_batchCooldown, state.failures * 1000 ) );

    if ( before !== state.batch ) {
        stagebridge_modal_append_log(
            stagebridge_time(),
            'warning',
            'Server pushed back; reducing ' + state.type + ' batch size to ' + state.batch + ' and pausing ' + state.cooldown + 'ms between batches.'
        );
    }
}

function stagebridge_adaptive_success( state ) {
    state.successes++;
    if ( state.failures > 0 && state.successes >= 3 ) {
        state.failures = 0;
        state.successes = 0;
        state.batch = Math.min( state.ceiling, Math.max( state.batch + state.floor, Math.floor( state.batch * 1.5 ) ) );
        state.cooldown = Math.max( 0, Math.floor( state.cooldown / 2 ) );
        stagebridge_modal_append_log( stagebridge_time(), 'info', 'Server is stable again; increasing ' + state.type + ' batch size to ' + state.batch + '.' );
    }
}

function stagebridge_adaptive_delay( state ) {
    return new Promise( function( resolve ) {
        setTimeout( resolve, Math.max( 0, state.cooldown ) );
    } );
}

/* ----------------------------------------------------------------
   Progress modal
   ---------------------------------------------------------------- */
function stagebridge_modal_show( title ) {
    stagebridge_opDone       = false;
    stagebridge_lastLogCount = 0;
    stagebridge_retryStreak  = {};
    stagebridge_adaptiveStates = {};
    stagebridge_modalProgress = 0;
    stagebridge_modalPhaseComplete = false;
    stagebridge_modalProgressTransform = null;
    stagebridge_stopRequested = false;
    stagebridge_activeOperation = { type: '', jobId: '' };
    stagebridge_modalPhaseState = { signature: '', values: [] };
    stagebridge_modal_stop_trickle();

    var modal = document.getElementById( 'stagebridge-progress-modal' );
    if ( ! modal ) { return; }

    document.querySelector( '.stagebridge-pm-title'    ).textContent    = title || 'Working...';
    stagebridge_modal_set_subtitle( 'Starting...' );
    stagebridge_modal_set_phase( null );
    document.querySelector( '.stagebridge-pm-step'     ).textContent    = 'Starting...';
    var barFill = document.querySelector( '.stagebridge-pm-bar-fill' );
    if ( barFill ) {
        barFill.style.width = '0%';
        barFill.classList.remove( 'stagebridge-pm-bar-success', 'stagebridge-pm-bar-warning', 'stagebridge-pm-bar-error' );
    }
    document.querySelector( '.stagebridge-pm-pct'      ).textContent    = '0%';
    document.querySelector( '.stagebridge-pm-log'      ).innerHTML      = '';
    stagebridge_modal_set_log_collapsed( true );
    stagebridge_modal_update_log_count();
    var resultEl = document.querySelector( '.stagebridge-pm-result' );
    if ( resultEl ) {
        resultEl.textContent = '';
        resultEl.className = 'stagebridge-pm-result';
        resultEl.style.display = 'none';
    }
    var statusIcon = document.querySelector( '.stagebridge-pm-status-icon' );
    if ( statusIcon ) {
        statusIcon.className = 'stagebridge-pm-status-icon stagebridge-pm-spinner';
        statusIcon.textContent = '';
    }

    var closeBtn = document.getElementById( 'stagebridge-pm-close' );
    if ( closeBtn ) {
        closeBtn.textContent = 'Close';
        closeBtn.style.display = 'none';
        closeBtn.dataset.state = '';
    }
    stagebridge_modal_set_stop_visible( true );

    modal.style.display = 'flex';
    stagebridge_modal_start_trickle();
}

function stagebridge_modal_hide() {
    var modal = document.getElementById( 'stagebridge-progress-modal' );
    if ( modal ) modal.style.display = 'none';
    stagebridge_poll_stop();
    stagebridge_modal_stop_trickle();
}

function stagebridge_modal_continue( title ) {
    stagebridge_opDone = false;
    stagebridge_lastLogCount = 0;
    stagebridge_retryStreak = {};

    var modal = document.getElementById( 'stagebridge-progress-modal' );
    if ( ! modal || modal.style.display === 'none' ) {
        stagebridge_modal_show( title );
        return;
    }

    if ( title ) {
        var titleEl = document.querySelector( '.stagebridge-pm-title' );
        if ( titleEl ) titleEl.textContent = title;
    }

    var resultEl = document.querySelector( '.stagebridge-pm-result' );
    if ( resultEl ) {
        resultEl.textContent = '';
        resultEl.className = 'stagebridge-pm-result';
        resultEl.style.display = 'none';
    }

    var statusIcon = document.querySelector( '.stagebridge-pm-status-icon' );
    if ( statusIcon ) {
        statusIcon.className = 'stagebridge-pm-status-icon stagebridge-pm-spinner';
        statusIcon.textContent = '';
    }

    var closeBtn = document.getElementById( 'stagebridge-pm-close' );
    if ( closeBtn ) {
        closeBtn.textContent = 'Close';
        closeBtn.style.display = 'none';
        closeBtn.dataset.state = '';
    }
    stagebridge_modal_set_stop_visible( true );
}

function stagebridge_set_active_operation( type, jobId ) {
    stagebridge_activeOperation = {
        type: type || '',
        jobId: jobId || ''
    };
}

function stagebridge_modal_set_stop_visible( visible ) {
    var stopBtn = document.getElementById( 'stagebridge-pm-stop' );
    if ( stopBtn ) {
        stopBtn.style.display = visible ? 'inline-block' : 'none';
        stopBtn.disabled = false;
        stopBtn.textContent = 'Stop Operation';
    }
}

function stagebridge_modal_set_progress( pct, step, phasePct ) {
    var stepEl = document.querySelector( '.stagebridge-pm-step' );
    var displayPct = parseInt( pct, 10 );
    if ( isNaN( displayPct ) ) displayPct = 0;
    displayPct = Math.max( 0, Math.min( 100, displayPct ) );
    if ( phasePct !== undefined && phasePct !== null ) {
        var phaseEl = document.querySelector( '.stagebridge-pm-phase' );
        if ( phaseEl && phaseEl.dataset.phase ) {
            try {
                var phase = JSON.parse( phaseEl.dataset.phase );
                phase.percent = stagebridge_modal_remember_phase_progress(
                    phase,
                    parseInt( phase.current, 10 ) || 1,
                    Math.max( 0, Math.min( 100, parseInt( phasePct, 10 ) || 0 ) )
                );
                phaseEl.dataset.phase = JSON.stringify( phase );
            } catch ( e ) {}
        }
    }
    var overallFromPhase = stagebridge_modal_overall_progress_from_phase();
    if ( overallFromPhase !== null && ! stagebridge_modalPhaseComplete ) {
        displayPct = overallFromPhase;
    }
    stagebridge_modal_apply_progress( displayPct );
    if ( stepEl ) stepEl.textContent = step || '';
    stagebridge_modal_update_phase_bars();
}

function stagebridge_modal_apply_progress( pct ) {
    var fill = document.querySelector( '.stagebridge-pm-bar-fill' );
    var pctEl = document.querySelector( '.stagebridge-pm-pct' );
    var displayPct = parseFloat( pct );
    if ( isNaN( displayPct ) ) displayPct = 0;
    displayPct = Math.max( 0, Math.min( 100, displayPct ) );
    if ( displayPct < stagebridge_modalProgress ) {
        displayPct = stagebridge_modalProgress;
    } else {
        stagebridge_modalProgress = displayPct;
    }
    if ( fill ) fill.style.width = displayPct + '%';
    if ( pctEl ) pctEl.textContent = Math.round( displayPct ) + '%';
}

function stagebridge_modal_set_subtitle( text ) {
    var subtitle = document.querySelector( '.stagebridge-pm-subtitle' );
    if ( subtitle ) subtitle.textContent = text || '';
}

function stagebridge_progress_between( start, end, done, total ) {
    start = parseInt( start, 10 );
    end   = parseInt( end, 10 );
    done  = parseInt( done, 10 );
    total = parseInt( total, 10 );
    if ( ! total || total < 1 ) return start;
    var ratio = Math.max( 0, Math.min( 1, done / total ) );
    return Math.round( start + ( ( end - start ) * ratio ) );
}

function stagebridge_modal_set_phase( phase, complete ) {
    var phaseEl = document.querySelector( '.stagebridge-pm-phase' );
    if ( ! phaseEl ) return;
    stagebridge_modalPhaseComplete = !! complete;

    if ( ! phase || ! phase.current || ! phase.total ) {
        phaseEl.dataset.phase = '';
        phaseEl.dataset.signature = '';
        phaseEl.innerHTML = '<div class="stagebridge-pm-phase-empty">Preparing...</div>';
        stagebridge_modalPhaseState = { signature: '', values: [] };
        stagebridge_modal_set_subtitle( 'Starting...' );
        return;
    }

    var labels = Array.isArray( phase.labels ) && phase.labels.length ? phase.labels : [];
    if ( ! labels.length ) {
        for ( var i = 1; i <= phase.total; i++ ) {
            labels.push( i === phase.current ? ( phase.label || 'Working' ) : 'Step ' + i );
        }
    }
    phase.labels = labels;
    phase.total = labels.length;

    var signature = stagebridge_modal_phase_signature( labels );
    if ( stagebridge_modalPhaseState.signature !== signature ) {
        stagebridge_modalPhaseState = {
            signature: signature,
            values: labels.map( function() { return 0; } )
        };
    }

    if ( phase.percent !== null && phase.percent !== undefined ) {
        phase.percent = stagebridge_modal_remember_phase_progress(
            phase,
            parseInt( phase.current, 10 ) || 1,
            parseInt( phase.percent, 10 ) || 0
        );
    }

    phaseEl.dataset.phase = JSON.stringify( phase );
    stagebridge_modal_set_subtitle( 'Step ' + phase.current + ' of ' + phase.total + ' · ' + ( phase.label || labels[ phase.current - 1 ] || 'Working' ) );

    if ( phaseEl.dataset.signature !== signature || phaseEl.querySelectorAll( '.stagebridge-pm-phase-item' ).length !== labels.length ) {
        phaseEl.innerHTML = labels.map( function() {
            return '<span class="stagebridge-pm-phase-item">' +
                '<span class="stagebridge-pm-phase-fill" aria-hidden="true"></span>' +
                '<span class="stagebridge-pm-phase-text"></span>' +
            '</span>';
        } ).join( '' );
        phaseEl.dataset.signature = signature;
    }

    phaseEl.querySelectorAll( '.stagebridge-pm-phase-item' ).forEach( function( item, index ) {
        var num = index + 1;
        var state = complete || num < phase.current ? 'done' : ( num === phase.current ? 'active' : 'pending' );
        var itemPct = stagebridge_phase_item_progress( phase, num, state, complete );
        var text = item.querySelector( '.stagebridge-pm-phase-text' );
        item.className = 'stagebridge-pm-phase-item stagebridge-pm-phase-' + state;
        item.style.setProperty( '--stagebridge-phase-fill', itemPct + '%' );
        if ( text ) {
            text.textContent = ( labels[ index ] || '' ) + ( state === 'done' ? ' ✓' : '' );
        }
    } );
}

function stagebridge_modal_phase_signature( labels ) {
    return ( labels || [] ).map( function( label ) {
        return String( label || '' );
    } ).join( '\u001f' );
}

function stagebridge_modal_overall_progress_from_phase() {
    var phaseEl = document.querySelector( '.stagebridge-pm-phase' );
    if ( ! phaseEl || ! phaseEl.dataset.phase ) return null;

    try {
        var phase = JSON.parse( phaseEl.dataset.phase );
        if ( ! phase || ! phase.current || ! phase.total || phase.percent === undefined || phase.percent === null ) return null;
        var total = Math.max( 1, parseInt( phase.total, 10 ) || 1 );
        var current = Math.max( 1, Math.min( total, parseInt( phase.current, 10 ) || 1 ) );
        var phasePercent = Math.max( 0, Math.min( 100, parseInt( phase.percent, 10 ) || 0 ) );
        return Math.max( 0, Math.min( 100, Math.round( ( ( current - 1 + ( phasePercent / 100 ) ) / total ) * 100 ) ) );
    } catch ( e ) {
        return null;
    }
}

function stagebridge_phase_item_progress( phase, num, state, complete ) {
    if ( complete || state === 'done' ) return 100;
    if ( state === 'pending' ) return 0;
    if ( phase && phase.current && parseInt( phase.current, 10 ) === num && phase.percent !== null && phase.percent !== undefined ) {
        return stagebridge_modal_remember_phase_progress(
            phase,
            num,
            Math.max( 0, Math.min( 100, parseInt( phase.percent, 10 ) || 0 ) )
        );
    }

    var total = Math.max( 1, parseInt( phase.total, 10 ) || 1 );
    var overall = Math.max( 0, Math.min( 100, parseInt( stagebridge_modalProgress, 10 ) || 0 ) );
    var start = ( ( num - 1 ) / total ) * 100;
    var end = ( num / total ) * 100;
    var span = Math.max( 1, end - start );
    return stagebridge_modal_remember_phase_progress(
        phase,
        num,
        Math.max( 0, Math.min( 100, Math.round( ( ( overall - start ) / span ) * 100 ) ) )
    );
}

function stagebridge_modal_remember_phase_progress( phase, num, pct ) {
    var labels = phase && Array.isArray( phase.labels ) ? phase.labels : [];
    var signature = stagebridge_modal_phase_signature( labels );
    if ( signature && stagebridge_modalPhaseState.signature !== signature ) {
        stagebridge_modalPhaseState = {
            signature: signature,
            values: labels.map( function() { return 0; } )
        };
    }
    pct = Math.max( 0, Math.min( 100, parseInt( pct, 10 ) || 0 ) );
    var index = Math.max( 0, ( parseInt( num, 10 ) || 1 ) - 1 );
    var previous = parseInt( stagebridge_modalPhaseState.values[ index ], 10 ) || 0;
    var next = Math.max( previous, pct );
    stagebridge_modalPhaseState.values[ index ] = next;
    return next;
}

function stagebridge_modal_update_phase_bars() {
    var phaseEl = document.querySelector( '.stagebridge-pm-phase' );
    if ( ! phaseEl || ! phaseEl.dataset.phase ) return;

    var phase = null;
    try {
        phase = JSON.parse( phaseEl.dataset.phase );
    } catch ( e ) {
        return;
    }

    phaseEl.querySelectorAll( '.stagebridge-pm-phase-item' ).forEach( function( item, index ) {
        var state = item.classList.contains( 'stagebridge-pm-phase-done' )
            ? 'done'
            : ( item.classList.contains( 'stagebridge-pm-phase-active' ) ? 'active' : 'pending' );
        item.style.setProperty( '--stagebridge-phase-fill', stagebridge_phase_item_progress( phase, index + 1, state, stagebridge_modalPhaseComplete ) + '%' );
    } );
}

function stagebridge_modal_start_trickle() {
    stagebridge_modal_stop_trickle();
    stagebridge_modalTrickleTimer = setInterval( stagebridge_modal_trickle, 900 );
}

function stagebridge_modal_stop_trickle() {
    if ( stagebridge_modalTrickleTimer ) {
        clearInterval( stagebridge_modalTrickleTimer );
        stagebridge_modalTrickleTimer = null;
    }
}

function stagebridge_modal_trickle() {
    if ( stagebridge_opDone || stagebridge_modalPhaseComplete ) return;

    var modal = document.getElementById( 'stagebridge-progress-modal' );
    if ( ! modal || modal.style.display === 'none' ) return;

    var phaseEl = document.querySelector( '.stagebridge-pm-phase' );
    if ( ! phaseEl || ! phaseEl.dataset.phase ) {
        if ( stagebridge_modalProgress < 94 ) {
            stagebridge_modal_apply_progress( stagebridge_modalProgress + 0.35 );
        }
        return;
    }

    try {
        var phase = JSON.parse( phaseEl.dataset.phase );
        if ( ! phase || ! phase.current || ! phase.total ) return;
        var current = parseInt( phase.current, 10 ) || 1;
        var index = Math.max( 0, current - 1 );
        var currentPhasePct = parseInt( stagebridge_modalPhaseState.values[ index ], 10 ) || parseInt( phase.percent, 10 ) || 0;
        if ( currentPhasePct >= 94 ) return;

        phase.percent = stagebridge_modal_remember_phase_progress( phase, current, currentPhasePct + 2 );
        phaseEl.dataset.phase = JSON.stringify( phase );
        stagebridge_modal_update_phase_bars();

        var overall = stagebridge_modal_overall_progress_from_phase();
        if ( overall !== null ) {
            stagebridge_modal_apply_progress( overall );
        }
    } catch ( e ) {}
}

function stagebridge_modal_set_log_collapsed( collapsed ) {
    var wrap = document.querySelector( '.stagebridge-pm-log-wrap' );
    var toggle = document.querySelector( '.stagebridge-pm-log-toggle' );
    var panel = document.getElementById( 'stagebridge-pm-log-panel' );
    if ( ! wrap || ! toggle || ! panel ) return;

    wrap.classList.toggle( 'stagebridge-pm-log-collapsed', !! collapsed );
    toggle.setAttribute( 'aria-expanded', collapsed ? 'false' : 'true' );
    panel.hidden = !! collapsed;
}

function stagebridge_modal_toggle_log() {
    var wrap = document.querySelector( '.stagebridge-pm-log-wrap' );
    if ( ! wrap ) return;
    stagebridge_modal_set_log_collapsed( ! wrap.classList.contains( 'stagebridge-pm-log-collapsed' ) );
}

function stagebridge_modal_update_log_count() {
    var countEl = document.querySelector( '.stagebridge-pm-log-count' );
    var logEl = document.querySelector( '.stagebridge-pm-log' );
    if ( countEl && logEl ) {
        countEl.textContent = String( logEl.querySelectorAll( '.stagebridge-log-line' ).length );
    }
}

function stagebridge_modal_set_state( state ) {
    var fill = document.querySelector( '.stagebridge-pm-bar-fill' );
    if ( state !== 'running' ) {
        stagebridge_modal_stop_trickle();
    }
    if ( fill ) {
        fill.classList.remove( 'stagebridge-pm-bar-success', 'stagebridge-pm-bar-warning', 'stagebridge-pm-bar-error' );
        if ( state === 'success' ) fill.classList.add( 'stagebridge-pm-bar-success' );
        if ( state === 'warning' ) fill.classList.add( 'stagebridge-pm-bar-warning' );
        if ( state === 'error' ) fill.classList.add( 'stagebridge-pm-bar-error' );
    }
    if ( state === 'success' ) {
        var phaseEl = document.querySelector( '.stagebridge-pm-phase' );
        if ( phaseEl && phaseEl.dataset.phase ) {
            try {
                stagebridge_modal_set_phase( JSON.parse( phaseEl.dataset.phase ), true );
            } catch ( e ) {}
        }
        stagebridge_modalProgress = 100;
        var successFill = document.querySelector( '.stagebridge-pm-bar-fill' );
        var successPct = document.querySelector( '.stagebridge-pm-pct' );
        if ( successFill ) successFill.style.width = '100%';
        if ( successPct ) successPct.textContent = '100%';
    }
    var statusIcon = document.querySelector( '.stagebridge-pm-status-icon' );
    if ( statusIcon ) {
        if ( state === 'success' ) {
            statusIcon.className = 'stagebridge-pm-status-icon stagebridge-pm-check';
            statusIcon.textContent = '✓';
        } else if ( state === 'warning' ) {
            statusIcon.className = 'stagebridge-pm-status-icon stagebridge-pm-warning-icon';
            statusIcon.textContent = '!';
        } else if ( state === 'error' ) {
            statusIcon.className = 'stagebridge-pm-status-icon stagebridge-pm-error-icon';
            statusIcon.textContent = '!';
        } else {
            statusIcon.className = 'stagebridge-pm-status-icon stagebridge-pm-spinner';
            statusIcon.textContent = '';
        }
    }
    var closeBtn = document.getElementById( 'stagebridge-pm-close' );
    if ( state !== 'running' && closeBtn ) {
        closeBtn.textContent = state === 'success' || state === 'warning' ? 'OK' : 'Close';
        closeBtn.style.display = 'inline-block';
        closeBtn.dataset.state = state;
    }
    var stopBtn = document.getElementById( 'stagebridge-pm-stop' );
    if ( stopBtn ) {
        if ( state === 'success' || state === 'warning' ) {
            stopBtn.style.display = 'none';
        } else if ( state === 'error' ) {
            stopBtn.style.display = 'inline-block';
            stopBtn.textContent = 'Clear Stuck Operation';
            stopBtn.disabled = false;
        }
    }
}

function stagebridge_modal_append_log( time, level, message ) {
    var logEl = document.querySelector( '.stagebridge-pm-log' );
    if ( ! logEl ) return;
    var row   = document.createElement( 'div' );
    row.className = 'stagebridge-log-line stagebridge-log-line-' + ( level || 'info' );
    var t = document.createElement( 'span' ); t.className = 'stagebridge-ll-time';  t.textContent = time    || '';
    var l = document.createElement( 'span' ); l.className = 'stagebridge-ll-level'; l.textContent = ( level || 'info' ).toUpperCase();
    var m = document.createElement( 'span' ); m.className = 'stagebridge-ll-msg';   m.textContent = message || '';
    row.appendChild( t ); row.appendChild( l ); row.appendChild( m );
    logEl.appendChild( row );
    logEl.scrollTop = logEl.scrollHeight;
    stagebridge_modal_update_log_count();
}

function stagebridge_modal_update_from_progress( data ) {
    if ( ! data ) return;
    if ( typeof stagebridge_modalProgressTransform === 'function' ) {
        data = stagebridge_modalProgressTransform( data ) || data;
    }
    var phaseEl = document.querySelector( '.stagebridge-pm-phase' );
    if ( phaseEl && data.phase ) phaseEl.dataset.phase = JSON.stringify( data.phase );
    stagebridge_modal_set_phase( data.phase || null, data.status === 'complete' );
    stagebridge_modal_set_progress( data.percent || 0, data.step || '' );
    if ( data.status === 'complete' ) stagebridge_modal_set_state( 'success' );
    if ( data.status === 'failed'   ) stagebridge_modal_set_state( 'error' );
    var logs = data.logs || [];
    var newLines = logs.slice( stagebridge_lastLogCount );
    stagebridge_lastLogCount = logs.length;
    newLines.forEach( function( e ) { stagebridge_modal_append_log( e.time, e.level, e.message ); } );
}

function stagebridge_notice( message, type, options ) {
    options = options || {};
    type = type || 'info';

    var progressModal = document.getElementById( 'stagebridge-progress-modal' );
    var progressVisible = progressModal && progressModal.style.display !== 'none';
    if ( progressVisible ) {
        var resultEl = document.querySelector( '.stagebridge-pm-result' );
        if ( resultEl ) {
            resultEl.textContent = message || '';
            resultEl.className = 'stagebridge-pm-result stagebridge-pm-result-' + type;
            resultEl.style.display = 'block';
        }
        stagebridge_refreshPending = false;
        return;
    }

    var modal = document.getElementById( 'stagebridge-notice-modal' );
    if ( modal ) {
        stagebridge_show_notice_modal( modal, message, type, options );
        return;
    }

    var el = document.getElementById( 'stagebridge-notice' );
    if ( ! el ) return;

    stagebridge_refreshPending = !! options.refreshOnClose;
    el.innerHTML =
        '<span class="stagebridge-notice-message">' + stagebridge_escape_html( message || '' ) + '</span>' +
        '<button type="button" class="stagebridge-notice-close" aria-label="Dismiss notice">×</button>';
    el.className     = 'stagebridge-notice stagebridge-notice-' + type + ( stagebridge_refreshPending ? ' stagebridge-notice-refresh' : '' );
    el.style.display = 'block';

    var close = el.querySelector( '.stagebridge-notice-close' );
    if ( close ) {
        close.addEventListener( 'click', function() {
            el.style.display = 'none';
            if ( stagebridge_refreshPending ) {
                stagebridge_refreshPending = false;
                location.reload();
            }
        } );
    }

    window.scrollTo( { top: 0, behavior: 'smooth' } );
}

function stagebridge_show_notice_modal( modal, message, type, options ) {
    var titleEl = modal.querySelector( '#stagebridge-notice-modal-title' );
    var messageEl = modal.querySelector( '.stagebridge-notice-modal-message' );
    var closeEls = modal.querySelectorAll( '.stagebridge-notice-modal-close, .stagebridge-notice-modal-ok' );
    var title = type === 'success' ? 'Complete' : ( type === 'error' ? 'Something went wrong' : 'Notice' );

    stagebridge_refreshPending = !! options.refreshOnClose;
    modal.className = 'stagebridge-notice-modal stagebridge-notice-modal-' + ( type || 'info' );
    if ( titleEl ) titleEl.textContent = options.title || title;
    if ( messageEl ) messageEl.textContent = message || '';
    modal.style.display = 'flex';

    closeEls.forEach( function( btn ) {
        btn.onclick = function() {
            modal.style.display = 'none';
            if ( stagebridge_refreshPending ) {
                stagebridge_refreshPending = false;
                location.reload();
            }
        };
    } );
}

function stagebridge_modal_append_report( report ) {
    if ( ! report ) return;
    stagebridge_modal_append_log( stagebridge_time(), 'info', 'Activity report:' );
    if ( report.files_compared !== undefined && report.files_compared > 0 ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Files checked: ' + report.files_compared );
    if ( report.files_copied !== undefined ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Changed files copied: ' + report.files_copied );
    if ( report.generated_files_copied !== undefined ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Generated files copied: ' + report.generated_files_copied );
    if ( report.files_deleted !== undefined && report.files_deleted > 0 ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Stale files deleted: ' + report.files_deleted );
    if ( report.stale_files_skipped !== undefined && report.stale_files_skipped > 0 ) stagebridge_modal_append_log( stagebridge_time(), 'warning', 'Changed production files kept: ' + report.stale_files_skipped );
    if ( report.tables_synced !== undefined ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Tables synced: ' + report.tables_synced );
    if ( report.tables_removed !== undefined && report.tables_removed > 0 ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Stale tables removed: ' + report.tables_removed );
    if ( report.tables_pushed !== undefined && report.tables_pushed > 0 ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Database tables safely replaced: ' + report.tables_pushed );
    if ( report.backup_id ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Safety backup: ' + report.backup_id );
    if ( report.backup_type ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Backup type: ' + report.backup_type );
    if ( report.backup_taken ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Backup taken before operation.' );
    if ( report.files_skipped ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Files skipped.' );
    if ( report.database_skipped ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Database skipped.' );
    if ( report.conflicted_files_skipped ) stagebridge_modal_append_log( stagebridge_time(), 'warning', 'Conflicted files skipped: ' + report.conflicted_files_skipped );
    if ( report.force_overwrite ) stagebridge_modal_append_log( stagebridge_time(), 'warning', 'Force overwrite was enabled for this push.' );
    if ( report.woocommerce_protected ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'WooCommerce protection kept live store data on production.' );
    if ( report.woocommerce_tables_protected ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Protected WooCommerce tables skipped: ' + report.woocommerce_tables_protected );
    if ( report.production_locked ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Production was locked during push.' );
    if ( report.health_check === 'warning' ) stagebridge_modal_append_log( stagebridge_time(), 'warning', 'Production health could not be confirmed. Review the live site now.' );
    if ( report.db_rows_pushed ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Content rows pushed: ' + report.db_rows_pushed );
    if ( report.db_rows_skipped ) stagebridge_modal_append_log( stagebridge_time(), 'info', 'Production content preserved: ' + report.db_rows_skipped );
    if ( report.db_row_conflicts ) stagebridge_modal_append_log( stagebridge_time(), 'warning', 'Content conflicts skipped: ' + report.db_row_conflicts );
    if ( report.db_table_conflicts ) stagebridge_modal_append_log( stagebridge_time(), 'warning', 'Changed production tables skipped: ' + report.db_table_conflicts );
    if ( report.db_tables_untracked ) stagebridge_modal_append_log( stagebridge_time(), 'warning', 'Untracked tables skipped: ' + report.db_tables_untracked );
    if ( report.large_files_skipped ) {
        stagebridge_modal_append_log(
            stagebridge_time(),
            'warning',
            'Large files omitted: ' + report.large_files_skipped +
                ( report.large_files_skipped_size ? ' (' + stagebridge_fmt_size( report.large_files_skipped_size ) + ')' : '' )
        );
    }
}

function stagebridge_escape_html( text ) {
    return String( text ).replace( /[&<>"']/g, function( c ) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c];
    } );
}

function stagebridge_preview_operation( operation, excludedPaths, selectedTables, includeLargeFiles, includeLargeTables ) {
    return stagebridge_post( {
        action:          'stagebridge_operation_preview',
        nonce:           StageBridge.nonce,
        operation:       operation,
        excluded_paths:  JSON.stringify( excludedPaths || [] ),
        selected_tables: selectedTables !== null ? JSON.stringify( selectedTables ) : '',
        include_large_files: includeLargeFiles ? 1 : 0,
        include_large_tables: includeLargeTables ? 1 : 0,
    } ).then( function( data ) {
        if ( ! data.success ) throw new Error( ( data.data && data.data.message ) || 'Preview failed.' );
        return ( data.data && data.data.data ) ? data.data.data : data.data;
    } );
}

function stagebridge_selector_show_preview_loading( title ) {
    var selTitle = document.querySelector( '.stagebridge-sel-title' );
    var tabs = document.getElementById( 'stagebridge-sel-tabs' );
    var filesPanel = document.getElementById( 'stagebridge-sel-files-panel' );
    var dbPanel = document.getElementById( 'stagebridge-sel-db-panel' );
    var previewPanel = document.getElementById( 'stagebridge-sel-preview-panel' );
    var previewBody = document.getElementById( 'stagebridge-preview-body' );
    var startBtn = document.getElementById( 'stagebridge-sel-start' );
    var previewBtn = document.getElementById( 'stagebridge-sel-preview' );
    var continueBtn = document.getElementById( 'stagebridge-sel-preview-continue' );
    var backBtn = document.getElementById( 'stagebridge-sel-preview-back' );
    var optionsPanel = document.getElementById( 'stagebridge-sel-options' );
    var summary = document.getElementById( 'stagebridge-sel-summary' );

    stagebridge_sel.previewTitle = selTitle ? selTitle.textContent : '';
    if ( selTitle ) selTitle.textContent = title || 'Preparing Preview';
    if ( tabs ) tabs.style.display = 'none';
    if ( filesPanel ) filesPanel.style.display = 'none';
    if ( dbPanel ) dbPanel.style.display = 'none';
    if ( previewPanel ) previewPanel.style.display = '';
    if ( optionsPanel ) optionsPanel.style.display = 'none';
    if ( previewBody ) previewBody.innerHTML = '<div class="stagebridge-preview-loading"><span class="stagebridge-pm-status-icon stagebridge-pm-spinner" aria-hidden="true"></span><span>Preparing preview...</span></div>';
    if ( startBtn ) startBtn.style.display = 'none';
    if ( previewBtn ) previewBtn.style.display = 'none';
    if ( continueBtn ) continueBtn.style.display = 'none';
    if ( backBtn ) backBtn.style.display = '';
    if ( summary ) summary.textContent = 'Comparing selected files and tables...';
}

function stagebridge_selector_show_preview( preview, onContinue ) {
    var previewBody = document.getElementById( 'stagebridge-preview-body' );
    var continueBtn = document.getElementById( 'stagebridge-sel-preview-continue' );
    var summary = document.getElementById( 'stagebridge-sel-summary' );
    var files = preview.files || {};
    var db = preview.database || {};
    var woo = preview.woocommerce || {};
    var largeFiles = preview.large_files || {};
    var conflicts = files.conflicts || {};
    var isPush = preview.operation === 'push';
    var conflictCount = conflicts.both_changed || 0;

    stagebridge_sel.previewContinue = typeof onContinue === 'function' ? onContinue : null;

    if ( previewBody ) {
        previewBody.innerHTML =
            '<div class="stagebridge-preview-grid">' +
                stagebridge_preview_tile( 'Files scanned', files.total || 0 ) +
                stagebridge_preview_tile( 'New files', files.new || 0 ) +
                stagebridge_preview_tile( 'Changed files', files.changed || 0 ) +
                stagebridge_preview_tile( 'Stale files to remove', files.deleted || 0 ) +
                ( isPush ? stagebridge_preview_tile( 'File conflicts', conflictCount ) : '' ) +
                stagebridge_preview_tile( 'Tables selected', db.total || 0 ) +
                stagebridge_preview_tile( 'Changed tables', db.changed || 0 ) +
                ( isPush && woo.detected ? stagebridge_preview_tile( 'Live orders protected', woo.orders || 0 ) : '' ) +
                ( isPush && woo.detected ? stagebridge_preview_tile( 'Customers protected', woo.customers || 0 ) : '' ) +
            '</div>' +
            ( isPush && woo.detected ? stagebridge_preview_woocommerce_html( woo ) : '' ) +
            ( largeFiles.count ? '<div class="stagebridge-preview-warning"><strong>Large files omitted.</strong> ' +
                stagebridge_escape_html( largeFiles.count ) + ' file(s), totalling ' +
                stagebridge_escape_html( stagebridge_fmt_size( largeFiles.size || 0 ) ) +
                ', will not be copied unless “Include large files” is enabled.</div>' : '' ) +
            ( isPush ? stagebridge_preview_conflicts_html( conflicts ) : '' ) +
            stagebridge_preview_examples_html( 'File changes shown', ( files.examples || [] ).slice( 0, 8 ), function( item ) {
                return item.type + ': ' + item.path;
            }, ( files.new || 0 ) + ( files.changed || 0 ) + ( files.deleted || 0 ) ) +
            stagebridge_preview_examples_html( 'Changed tables shown', ( db.examples || [] ).slice( 0, 8 ), function( table ) {
                return table;
            }, db.changed || 0 );
    }
    if ( continueBtn ) continueBtn.style.display = '';
    if ( summary ) {
        summary.textContent = isPush && conflictCount > 0
            ? 'Conflicted files will be skipped to protect production changes.'
            : 'Review the preview, then continue or go back.';
    }
}

function stagebridge_preview_woocommerce_html( woo ) {
    var storage = woo.hpos ? 'HPOS order storage detected.' : 'Legacy order storage detected.';
    return '<div class="stagebridge-preview-woocommerce"><strong>WooCommerce protection is on.</strong> ' +
        'Live orders, customers, stock, sessions, and payment settings will stay on production. ' +
        stagebridge_escape_html( storage ) + '</div>';
}

function stagebridge_preview_tile( label, value ) {
    return '<div class="stagebridge-preview-tile"><span>' + stagebridge_escape_html( label ) + '</span><strong>' + stagebridge_escape_html( value ) + '</strong></div>';
}

function stagebridge_preview_examples_html( title, rows, formatter, total ) {
    if ( ! rows || ! rows.length ) return '';
    total = Number( total || rows.length );
    return '<div class="stagebridge-preview-examples"><h3>' + stagebridge_escape_html( title ) + '</h3><ul>' +
        rows.map( function( row ) {
            return '<li>' + stagebridge_escape_html( formatter( row ) ) + '</li>';
        } ).join( '' ) +
        '</ul>' +
        ( total > rows.length ? '<p class="stagebridge-preview-count">Showing ' + stagebridge_escape_html( rows.length ) + ' of ' + stagebridge_escape_html( total ) + ' changes.</p>' : '' ) +
        '</div>';
}

function stagebridge_preview_conflicts_html( conflicts ) {
    if ( ! conflicts || ! conflicts.baseline_available ) {
        return '<div class="stagebridge-preview-warning">No push baseline is available yet. Run a fresh sync before push for conflict detection.</div>';
    }
    if ( ! conflicts.both_changed ) return '';
    return '<div class="stagebridge-preview-warning"><strong>Production conflict detected.</strong> ' +
        stagebridge_escape_html( conflicts.both_changed ) +
        ' file(s) changed on both staging and production since the last clone/sync. These files will be skipped during push.</div>' +
        stagebridge_preview_examples_html( 'Conflicted file examples', ( conflicts.examples || [] ).slice( 0, 8 ), function( item ) {
            return item.path;
        } );
}

function stagebridge_selector_exit_preview() {
    var selTitle = document.querySelector( '.stagebridge-sel-title' );
    var tabs = document.getElementById( 'stagebridge-sel-tabs' );
    var previewPanel = document.getElementById( 'stagebridge-sel-preview-panel' );
    var startBtn = document.getElementById( 'stagebridge-sel-start' );
    var previewBtn = document.getElementById( 'stagebridge-sel-preview' );
    var continueBtn = document.getElementById( 'stagebridge-sel-preview-continue' );
    var backBtn = document.getElementById( 'stagebridge-sel-preview-back' );
    var optionsPanel = document.getElementById( 'stagebridge-sel-options' );

    if ( selTitle && stagebridge_sel.previewTitle ) selTitle.textContent = stagebridge_sel.previewTitle;
    if ( tabs ) tabs.style.display = '';
    if ( previewPanel ) previewPanel.style.display = 'none';
    if ( optionsPanel ) optionsPanel.style.display = '';
    if ( startBtn ) startBtn.style.display = '';
    if ( previewBtn ) previewBtn.style.display = stagebridge_sel.previewOperation ? '' : 'none';
    if ( continueBtn ) continueBtn.style.display = 'none';
    if ( backBtn ) backBtn.style.display = 'none';
    stagebridge_sel.previewContinue = null;
    stagebridge_sel.previewTitle = '';
    stagebridge_selector_show_tab( stagebridge_sel.backupType === 'db' ? 'db' : 'files' );
    stagebridge_selector_update_readiness();
}

/* ----------------------------------------------------------------
   Progress polling (for single-request operations: clone, sync, push)
   ---------------------------------------------------------------- */
function stagebridge_poll_start() {
    stagebridge_poll_stop();
    stagebridge_pollTimer = setInterval( function() {
        if ( stagebridge_opDone ) { stagebridge_poll_stop(); return; }
        stagebridge_post( { action: 'stagebridge_get_progress', nonce: StageBridge.nonce }, { retries: 0, silent: true } )
            .then( function( d ) { if ( d && d.success ) stagebridge_modal_update_from_progress( d.data ); } )
            .catch( function() {} );
    }, 1500 );
}

function stagebridge_poll_stop() {
    if ( stagebridge_pollTimer ) { clearInterval( stagebridge_pollTimer ); stagebridge_pollTimer = null; }
}

function stagebridge_stop_operation() {
    var message = 'Stop the current StageBridge operation and clear its running lock? This stops the browser from continuing queued steps and releases stale StageBridge locks. It cannot interrupt a PHP request that is already executing on the server.';
    if ( ! window.confirm( message ) ) return;

    stagebridge_stopRequested = true;
    stagebridge_opDone = true;
    stagebridge_poll_stop();
    stagebridge_modal_stop_trickle();

    var stopBtn = document.getElementById( 'stagebridge-pm-stop' );
    if ( stopBtn ) {
        stopBtn.disabled = true;
        stopBtn.textContent = 'Stopping...';
    }

    stagebridge_modal_append_log( stagebridge_time(), 'warning', 'Stop requested by administrator. Clearing StageBridge operation locks...' );
    stagebridge_post( {
        action: 'stagebridge_operation_kill',
        nonce: StageBridge.nonce,
        operation: stagebridge_activeOperation.type || '',
        job_id: stagebridge_activeOperation.jobId || ''
    }, { retries: 0, silent: true } )
        .then( function( response ) {
            if ( ! response.success ) {
                throw new Error( ( response.data && response.data.message ) || 'Could not clear the running operation.' );
            }
            stagebridge_modal_append_log( stagebridge_time(), 'warning', 'Running operation cleared. You can close this window and start again.' );
            stagebridge_modal_set_progress( stagebridge_modalProgress, 'Operation stopped. StageBridge lock cleared.' );
            stagebridge_modal_set_state( 'warning' );
        } )
        .catch( function( err ) {
            stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
            stagebridge_modal_set_progress( stagebridge_modalProgress, 'Failed to clear operation: ' + err.message );
            stagebridge_modal_set_state( 'error' );
        } );
}

/* ----------------------------------------------------------------
   Single-request operation runner (clone, sync, push)
   ---------------------------------------------------------------- */
function stagebridge_run( action, params, title, onSuccess, options ) {
    options = options || {};
    if ( options.continueModal ) {
        stagebridge_modal_continue( title );
    } else {
        stagebridge_modal_show( title );
    }
    var runnerJobId = params && ( params.file_job_id || params.job_id ) ? ( params.file_job_id || params.job_id ) : '';
    stagebridge_set_active_operation( String( action || '' ).replace( /^stagebridge_/, '' ), runnerJobId );
    stagebridge_poll_start();

    stagebridge_post(
        Object.assign( { action: action, nonce: StageBridge.nonce }, params || {} ),
        options.requestOptions || {}
    )
        .then( function( data ) {
            if ( stagebridge_stopRequested ) return;
            stagebridge_opDone = true;
            stagebridge_poll_stop();
            // One final poll to capture last log lines.
            stagebridge_post( { action: 'stagebridge_get_progress', nonce: StageBridge.nonce }, { retries: 0, silent: true } )
                .then( function( pd ) { if ( pd && pd.success ) stagebridge_modal_update_from_progress( pd.data ); } )
                .catch( function() {} )
                .finally( function() {
                    setTimeout( function() {
                        if ( data.success ) {
                            var payload = data.data || {};
                            var report  = payload.data || null;
                            if ( report && typeof report === 'object' && report.operation ) {
                                stagebridge_modal_append_report( report );
                            }
                            stagebridge_modal_set_state( 'success' );
                            stagebridge_modal_append_log( stagebridge_time(), 'info', 'Finished. Close the success message to refresh.' );
                            stagebridge_notice( payload.message || 'Done.', 'success', { refreshOnClose: true } );
                            if ( typeof onSuccess === 'function' ) onSuccess( data.data );
                        } else {
                            var msg = ( data.data && data.data.message ) || 'An error occurred. Check the Logs page.';
                            stagebridge_modal_set_progress( 0, 'Failed: ' + msg );
                            stagebridge_modal_set_state( 'error' );
                            if ( typeof options.onError === 'function' ) options.onError( msg );
                        }
                    }, 500 );
                } );
        } )
        .catch( function( err ) {
            if ( stagebridge_stopRequested ) return;
            stagebridge_opDone = true;
            stagebridge_poll_stop();
            stagebridge_modal_set_progress( 0, 'Network error: ' + err.message );
            stagebridge_modal_set_state( 'error' );
            if ( typeof options.onError === 'function' ) options.onError( err.message );
        } );
}

/* ----------------------------------------------------------------
   Chunked backup runner
   Drives the init → chunk loop → finish sequence entirely from JS.
   Each step is a short AJAX call, so the server never sees a long request.
   ---------------------------------------------------------------- */
function stagebridge_run_backup( backupType, backupSource, backupLabel, excludedPaths, selectedTables, includeLargeFiles, includeLargeTables ) {
    excludedPaths  = excludedPaths  || [];
    selectedTables = ( selectedTables !== undefined ) ? selectedTables : null;
    var activeJobId = '';

    stagebridge_modal_show( 'Creating ' + backupType + ' backup (' + backupSource + ')...' );
    stagebridge_set_active_operation( 'backup', '' );

    stagebridge_modal_set_phase( {
        current: 1,
        total: backupType === 'db' ? 2 : 3,
        label: backupType === 'db' ? 'Preparing database backup' : 'Scanning files',
        labels: backupType === 'db'
            ? [ 'Preparing database backup', 'Saving backup' ]
            : [ 'Scanning files', 'Compressing files', 'Saving backup' ],
        percent: 0
    } );
    stagebridge_modal_set_progress( 2, 'Scanning files...', 0 );
    stagebridge_modal_append_log( stagebridge_time(), 'info', 'Initialising backup job...' );

    stagebridge_post( {
        action:          'stagebridge_backup_init',
        nonce:           StageBridge.nonce,
        backup_type:     backupType,
        backup_source:   backupSource,
        backup_label:    backupLabel,
        excluded_paths:  JSON.stringify( excludedPaths ),
        selected_tables: selectedTables !== null ? JSON.stringify( selectedTables ) : '',
        include_large_files: includeLargeFiles ? 1 : 0,
        include_large_tables: includeLargeTables ? 1 : 0,
    } )
    .then( function( data ) {
        if ( stagebridge_stopRequested ) return Promise.resolve();
        if ( ! data.success ) throw new Error( ( data.data && data.data.message ) || 'Init failed.' );
        // send_result wraps the payload as { message, data: result }, so the actual
        // job object is at data.data.data, not data.data.
        var job = ( data.data && data.data.data ) ? data.data.data : data.data;
        activeJobId = job.job_id || '';
        stagebridge_set_active_operation( 'backup', activeJobId );
        stagebridge_modal_append_log( stagebridge_time(), 'info', ( job.total_files || 0 ) + ' files found for compression.' );
        if ( job.large_files_omitted && job.large_files_omitted.count ) {
            stagebridge_modal_append_log(
                stagebridge_time(),
                'warning',
                job.large_files_omitted.count + ' large file(s) omitted from this backup (' +
                    stagebridge_fmt_size( job.large_files_omitted.size || 0 ) + ').'
            );
        }
        if ( job.large_tables_omitted && job.large_tables_omitted.count ) {
            stagebridge_modal_append_log(
                stagebridge_time(),
                'warning',
                job.large_tables_omitted.count + ' large database table(s) omitted from this backup (' +
                    stagebridge_fmt_size( job.large_tables_omitted.size || 0 ) + ').'
            );
        }

        if ( ! job.needs_files || job.total_files === 0 ) {
            // Nothing to zip — go straight to finish.
            return stagebridge_backup_finish( job.job_id );
        }
        var manualPhaseLabels = Array.isArray( job.phase_labels ) && job.phase_labels.length
            ? job.phase_labels
            : [ 'Scanning files', 'Compressing files', 'Writing manifest', 'Final cleanup' ];
        stagebridge_modal_set_phase( {
            current: 2,
            total: manualPhaseLabels.length,
            label: 'Compressing files',
            labels: manualPhaseLabels,
            percent: 0
        } );
        return stagebridge_backup_chunk_loop( job.job_id, job.total_files, 0 );
    } )
    .catch( function( err ) {
        if ( stagebridge_stopRequested ) return Promise.resolve();
        return stagebridge_abort_backup_job( activeJobId ).then( function() {
            stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
            stagebridge_modal_set_state( 'error' );
        } );
    } );
}

function stagebridge_abort_backup_job( jobId ) {
    if ( ! jobId ) return Promise.resolve();
    return stagebridge_post( {
        action: 'stagebridge_backup_abort',
        nonce: StageBridge.nonce,
        job_id: jobId
    }, { retries: 0, silent: true } ).catch( function() {} );
}

function stagebridge_abort_clone_job( jobId ) {
    if ( ! jobId ) return Promise.resolve();
    return stagebridge_post( {
        action: 'stagebridge_clone_abort',
        nonce: StageBridge.nonce,
        job_id: jobId
    }, { retries: 0, silent: true } ).catch( function() {} );
}

function stagebridge_restore_source_key( source ) {
    return source === 'staging' ? 'staging' : 'production';
}

function stagebridge_restore_environment_label( source ) {
    return stagebridge_restore_source_key( source ) === 'staging' ? 'Staging' : 'Production';
}

function stagebridge_restore_safety_backup_label( source ) {
    return 'Pre-Restore ' + stagebridge_restore_environment_label( source ) + ' Safety Backup';
}

function stagebridge_restore_safety_phase_label( source ) {
    return 'Backing up ' + stagebridge_restore_environment_label( source ).toLowerCase();
}

function stagebridge_restore_confirm_open( backupId, backupSource ) {
    var modal = document.getElementById( 'stagebridge-restore-confirm' );
    var idInput = document.getElementById( 'stagebridge-restore-backup-id' );
    var sourceInput = document.getElementById( 'stagebridge-restore-backup-source' );
    var backupInput = document.getElementById( 'stagebridge-restore-pre-backup' );
    backupSource = stagebridge_restore_source_key( backupSource );
    var envLabel = stagebridge_restore_environment_label( backupSource );
    var title = document.getElementById( 'stagebridge-restore-confirm-title' );
    var message = document.getElementById( 'stagebridge-restore-confirm-message' );
    var checkboxLabel = document.getElementById( 'stagebridge-restore-pre-backup-label' );
    var checkboxNote = document.getElementById( 'stagebridge-restore-pre-backup-note' );
    var go = document.getElementById( 'stagebridge-restore-go' );

    if ( idInput ) idInput.value = backupId || '';
    if ( sourceInput ) sourceInput.value = backupSource;
    if ( backupInput ) backupInput.checked = true;
    if ( title ) title.textContent = 'Restore Backup to ' + envLabel;
    if ( message ) message.textContent = 'This will overwrite ' + envLabel.toLowerCase() + ' with the selected ' + envLabel.toLowerCase() + ' backup.';
    if ( checkboxLabel ) checkboxLabel.textContent = 'Take ' + envLabel.toLowerCase() + ' safety backup before restore';
    if ( checkboxNote ) checkboxNote.textContent = 'Recommended. This creates a full backup of ' + envLabel.toLowerCase() + ' before the restore starts.';
    if ( go ) go.textContent = 'Restore to ' + envLabel;

    if ( modal ) {
        modal.style.display = 'flex';
        if ( go ) go.focus();
    } else if ( window.confirm( StageBridge.strings.confirm_restore ) ) {
        stagebridge_run_restore( backupId, true, backupSource );
    }
}

function stagebridge_restore_confirm_close() {
    var modal = document.getElementById( 'stagebridge-restore-confirm' );
    if ( modal ) modal.style.display = 'none';
}

function stagebridge_restore_preflight( backupId ) {
    return stagebridge_post( {
        action: 'stagebridge_backup_restore_preflight',
        nonce: StageBridge.nonce,
        backup_id: backupId
    }, { retries: 0 } ).then( function( response ) {
        if ( ! response.success ) throw new Error( ( response.data && response.data.message ) || 'Could not inspect backup before restore.' );
        return response.data && response.data.data ? response.data.data : response.data;
    } );
}

var stagebridge_restoreSafetyBackupLabel = 'Backing up current site';
var stagebridge_restoreActiveSafetyBackupLabel = stagebridge_restoreSafetyBackupLabel;
var stagebridge_restoreDefaultPhaseLabels = [ 'Restoring files', 'Restoring database', 'Normalizing site data', 'Finishing restore' ];

function stagebridge_restore_phase_labels( restoreLabels, includeSafetyBackup ) {
    var safetyLabel = stagebridge_restoreActiveSafetyBackupLabel || stagebridge_restoreSafetyBackupLabel;
    var labels = Array.isArray( restoreLabels ) && restoreLabels.length
        ? restoreLabels.slice()
        : stagebridge_restoreDefaultPhaseLabels.slice();

    if ( includeSafetyBackup && labels[0] !== safetyLabel ) {
        labels.unshift( safetyLabel );
    }

    return labels;
}

function stagebridge_restore_progress_with_safety_backup( data ) {
    if ( ! data || ! data.phase ) return data;

    var phase = Object.assign( {}, data.phase );
    var safetyLabel = stagebridge_restoreActiveSafetyBackupLabel || stagebridge_restoreSafetyBackupLabel;
    var serverLabels = Array.isArray( phase.labels ) && phase.labels.length
        ? phase.labels.slice()
        : stagebridge_restoreDefaultPhaseLabels.slice();
    var alreadyPrefixed = serverLabels[0] === safetyLabel;
    var labels = alreadyPrefixed
        ? serverLabels
        : stagebridge_restore_phase_labels( serverLabels, true );

    phase.current = alreadyPrefixed
        ? ( parseInt( phase.current, 10 ) || 1 )
        : ( ( parseInt( phase.current, 10 ) || 1 ) + 1 );
    phase.total = labels.length;
    phase.current = Math.max( 1, Math.min( phase.total, phase.current ) );
    phase.labels = labels;
    phase.label = labels[ phase.current - 1 ] || phase.label || 'Restoring backup';

    return Object.assign( {}, data, { phase: phase } );
}

function stagebridge_run_restore( backupId, takeSafetyBackup, backupSource ) {
    takeSafetyBackup = takeSafetyBackup !== false;
    backupSource = stagebridge_restore_source_key( backupSource );
    stagebridge_modal_show( 'Restoring backup...' );
    stagebridge_modal_set_progress( 1, 'Checking selected backup...', 0 );
    stagebridge_modal_append_log( stagebridge_time(), 'info', 'Checking restore target from backup manifest...' );

    return stagebridge_restore_preflight( backupId ).then( function( preflight ) {
        backupSource = stagebridge_restore_source_key( preflight && preflight.source ? preflight.source : backupSource );
        var envLabel = stagebridge_restore_environment_label( backupSource );
        var baseLabels = preflight && Array.isArray( preflight.phase_labels ) && preflight.phase_labels.length
            ? preflight.phase_labels.slice()
            : null;
        stagebridge_restoreActiveSafetyBackupLabel = stagebridge_restore_safety_phase_label( backupSource );
        var restoreLabels = stagebridge_restore_phase_labels( baseLabels, takeSafetyBackup );

        stagebridge_modal_append_log( stagebridge_time(), 'info', 'Restore target confirmed: ' + envLabel + '.' );
        stagebridge_modal_set_phase( {
            current: 1,
            total: restoreLabels.length,
            label: takeSafetyBackup ? stagebridge_restoreActiveSafetyBackupLabel : restoreLabels[0],
            labels: restoreLabels,
            percent: 0
        } );

        if ( takeSafetyBackup ) {
            stagebridge_modal_set_progress( 1, 'Starting ' + envLabel.toLowerCase() + ' safety backup...', 0 );
            return stagebridge_run_background_backup( 'full', backupSource, stagebridge_restore_safety_backup_label( backupSource ), [], null )
                .then( function( manifest ) {
                    if ( stagebridge_stopRequested ) return Promise.resolve();
                    stagebridge_modalProgressTransform = stagebridge_restore_progress_with_safety_backup;
                    restoreLabels = stagebridge_restore_phase_labels( baseLabels, true );
                    stagebridge_modal_set_phase( {
                        current: 2,
                        total: restoreLabels.length,
                        label: restoreLabels[1] || 'Restoring backup',
                        labels: restoreLabels,
                        percent: 0
                    } );
                    stagebridge_modal_set_progress( stagebridge_modalProgress, 'Safety backup complete. Preparing restore...', 0 );
                    return stagebridge_start_restore_job( backupId, manifest && manifest.id ? manifest.id : '', { safetyBackup: true, phaseLabels: baseLabels } );
                } );
        }

        stagebridge_modalProgressTransform = null;
        return stagebridge_start_restore_job( backupId, '', { safetyBackup: false, phaseLabels: baseLabels } );
    } ).catch( function( err ) {
        if ( stagebridge_stopRequested ) return Promise.resolve();
        stagebridge_modalProgressTransform = null;
        stagebridge_opDone = true;
        stagebridge_poll_stop();
        stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
        stagebridge_modal_set_progress( 0, 'Failed: ' + err.message );
        stagebridge_modal_set_state( 'error' );
    } );
}

function stagebridge_start_restore_job( backupId, preRestoreBackupId, options ) {
    options = options || {};
    stagebridge_set_active_operation( 'restore', '' );
    stagebridge_modal_set_progress( 1, 'Preparing resumable restore...', 0 );
    stagebridge_modal_append_log( stagebridge_time(), 'info', 'Preparing restore job...' );
    stagebridge_modalProgressTransform = options.safetyBackup ? stagebridge_restore_progress_with_safety_backup : null;
    return stagebridge_post( {
        action: 'stagebridge_backup_restore_init',
        nonce: StageBridge.nonce,
        backup_id: backupId,
        pre_restore_backup_id: preRestoreBackupId || ''
    }, { retries: 0 } ).then( function( response ) {
        if ( stagebridge_stopRequested ) return Promise.resolve();
        if ( ! response.success ) throw new Error( ( response.data && response.data.message ) || 'Could not prepare restore.' );
        var job = response.data && response.data.data ? response.data.data : response.data;
        stagebridge_set_active_operation( 'restore', job.job_id || '' );
        if ( job.phase_labels || options.phaseLabels ) {
            var labels = stagebridge_restore_phase_labels( job.phase_labels || options.phaseLabels, !! options.safetyBackup );
            var current = options.safetyBackup ? 2 : 1;
            stagebridge_modal_set_phase( {
                current: current,
                total: labels.length,
                label: labels[ current - 1 ] || labels[0],
                labels: labels,
                percent: 0
            } );
        }
        stagebridge_poll_start();
        return stagebridge_restore_step_loop( job.job_id );
    } ).catch( function( err ) {
        if ( stagebridge_stopRequested ) return;
        stagebridge_modalProgressTransform = null;
        stagebridge_opDone = true;
        stagebridge_poll_stop();
        stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
        stagebridge_modal_set_progress( 0, 'Failed: ' + err.message );
        stagebridge_modal_set_state( 'error' );
    } );
}

function stagebridge_restore_step_loop( jobId ) {
    if ( stagebridge_stopRequested ) return Promise.resolve();
    var state = stagebridge_adaptive_state( 'restore:' + jobId, 'file' );
    return stagebridge_post( {
        action: 'stagebridge_backup_restore_step',
        nonce: StageBridge.nonce,
        job_id: jobId,
        batch_size: state.batch
    }, {
        retryKey: 'restore-step:' + jobId,
        beforeAttempt: function( requestParams ) { requestParams.batch_size = state.batch; },
        onRetry: function( err ) { stagebridge_adaptive_retry( state, err ); }
    } ).then( function( response ) {
        if ( stagebridge_stopRequested ) return Promise.resolve();
        if ( ! response.success ) throw new Error( ( response.data && response.data.message ) || 'Restore step failed.' );
        stagebridge_adaptive_success( state );
        var step = response.data && response.data.data ? response.data.data : response.data;
        if ( step.progress ) stagebridge_modal_update_from_progress( step.progress );
        if ( step.finished ) {
            stagebridge_opDone = true;
            stagebridge_poll_stop();
            stagebridge_modal_set_progress( 100, 'Restore complete.', 100 );
            stagebridge_modal_set_state( 'success' );
            stagebridge_modalProgressTransform = null;
            stagebridge_notice( 'Backup restored successfully.', 'success', { refreshOnClose: true } );
            return step;
        }
        return stagebridge_adaptive_delay( state ).then( function() {
            return stagebridge_restore_step_loop( jobId );
        } );
    } ).catch( function( err ) {
        if ( stagebridge_stopRequested ) return Promise.resolve();
        return stagebridge_post( {
            action: 'stagebridge_backup_restore_abort',
            nonce: StageBridge.nonce,
            job_id: jobId
        }, { retries: 0, silent: true } ).catch( function() {} ).then( function() {
            throw err;
        } );
    } );
}

/** Recursively calls backup_chunk until files_done, then calls finish. */
function stagebridge_backup_chunk_loop( job_id, total, done ) {
    if ( stagebridge_stopRequested ) return Promise.resolve();
    var state = stagebridge_adaptive_state( 'backup:' + job_id, 'file' );
    var pct  = stagebridge_progress_between( 4, 92, done, total );
    stagebridge_modal_set_progress( pct, 'Zipping files: ' + done + ' / ' + total + ' (batch ' + state.batch + ')', total ? Math.round( ( done / total ) * 100 ) : 0 );

    return stagebridge_post( { action: 'stagebridge_backup_chunk', nonce: StageBridge.nonce, job_id: job_id, batch_size: state.batch }, {
        beforeAttempt: function( requestParams ) { requestParams.batch_size = state.batch; },
        onRetry: function( err ) { stagebridge_adaptive_retry( state, err ); }
    } )
        .then( function( data ) {
            if ( stagebridge_stopRequested ) return Promise.resolve();
            if ( ! data.success ) throw new Error( ( data.data && data.data.message ) || 'Chunk failed.' );
            stagebridge_adaptive_success( state );
            var chunk = ( data.data && data.data.data ) ? data.data.data : data.data;

            // Log every ~2000 files so the log window stays useful but not spammy.
            if ( chunk.done_files % 2000 < 500 || chunk.files_done ) {
                stagebridge_modal_append_log( stagebridge_time(), 'info',
                    'Zipped ' + chunk.done_files + ' / ' + chunk.total_files + ' files...' );
            }

            if ( chunk.files_done ) {
                stagebridge_modal_append_log( stagebridge_time(), 'info', 'File zipping complete.' );
                return stagebridge_backup_finish( job_id );
            }
            // Next chunk — small delay to let the browser breathe.
            return stagebridge_adaptive_delay( state )
                .then( function() { return stagebridge_backup_chunk_loop( job_id, chunk.total_files, chunk.done_files ); } );
        } );
}

/* ================================================================
   CLONE RUNNER
   Uses clone_init/chunk/finish. The server-side chunk step performs the
   same filesystem transfer used by production-to-staging sync.
   ================================================================ */

function stagebridge_run_clone( stagingSlug, excludedPaths, selectedTables, stagingUrlMode, stagingSubdomain, includeLargeFiles, includeLargeTables ) {
    excludedPaths = excludedPaths || [];
    stagingUrlMode = stagingUrlMode || 'subdirectory';
    stagingSubdomain = stagingSubdomain || 'staging';
    stagebridge_cloneFinishStep = '';
    var activeJobId = '';

    var targetLabel = stagingUrlMode === 'subdomain' ? stagingSubdomain + ' subdomain' : '/' + stagingSlug;
    stagebridge_modal_show( 'Cloning site to ' + targetLabel + '...' );
    stagebridge_set_active_operation( 'clone', '' );
    stagebridge_poll_start();
    stagebridge_modal_set_progress( 2, 'Scanning files...' );
    stagebridge_modal_set_phase( {
        current: 1,
        total: stagebridge_clonePhaseLabels.length,
        label: 'Scanning files',
        labels: stagebridge_clonePhaseLabels
    } );
    stagebridge_modal_append_log( stagebridge_time(), 'info', 'Initialising clone job...' );

    stagebridge_post( {
        action:         'stagebridge_clone_init',
        nonce:          StageBridge.nonce,
        staging_slug:   stagingSlug,
        staging_url_mode: stagingUrlMode,
        staging_subdomain: stagingSubdomain,
        excluded_paths: JSON.stringify( excludedPaths ),
        selected_tables: selectedTables !== null ? JSON.stringify( selectedTables ) : '',
        include_large_files: includeLargeFiles ? 1 : 0,
        include_large_tables: includeLargeTables ? 1 : 0,
    } )
    .then( function( data ) {
        if ( ! data.success ) throw new Error( ( data.data && data.data.message ) || 'Init failed.' );
        var job = ( data.data && data.data.data ) ? data.data.data : data.data;
        activeJobId = job.job_id || '';
        stagebridge_set_active_operation( 'clone', activeJobId );
        stagebridge_modal_append_log( stagebridge_time(), 'info', ( job.total_files || 0 ) + ' files to copy.' );
        if ( job.large_tables_skipped && job.large_tables_skipped.count ) {
            stagebridge_modal_append_log(
                stagebridge_time(),
                'warning',
                job.large_tables_skipped.count + ' large database table(s) omitted from this clone (' +
                    stagebridge_fmt_size( job.large_tables_skipped.size || 0 ) + ').'
            );
        }
        stagebridge_modal_set_phase( {
            current: 2,
            total: stagebridge_clonePhaseLabels.length,
            label: 'Copying files',
            labels: stagebridge_clonePhaseLabels
        } );

        return stagebridge_clone_chunk_loop( job.job_id, job.total_files, 0 );
    } )
    .catch( function( err ) {
        return stagebridge_abort_clone_job( activeJobId ).then( function() {
            stagebridge_poll_stop();
            stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
            stagebridge_modal_set_state( 'error' );
        } );
    } );
}

function stagebridge_clone_chunk_loop( job_id, total, done ) {
    if ( stagebridge_stopRequested ) return Promise.resolve();
    var state = stagebridge_adaptive_state( 'clone-files:' + job_id, 'file' );
    var pct = stagebridge_progress_between( 5, 75, done, total );
    stagebridge_modal_set_progress( pct, 'Copying files: ' + done + ' / ' + total + ' (batch ' + state.batch + ')', total ? Math.round( ( done / total ) * 100 ) : 0 );

    return stagebridge_post( { action: 'stagebridge_clone_chunk', nonce: StageBridge.nonce, job_id: job_id, batch_size: state.batch }, {
        beforeAttempt: function( requestParams ) { requestParams.batch_size = state.batch; },
        onRetry: function( err ) { stagebridge_adaptive_retry( state, err ); }
    } )
        .then( function( data ) {
            if ( stagebridge_stopRequested ) return Promise.resolve();
            if ( ! data.success ) throw new Error( ( data.data && data.data.message ) || 'Chunk failed.' );
            stagebridge_adaptive_success( state );
            var chunk = ( data.data && data.data.data ) ? data.data.data : data.data;

            if ( chunk.done_files % 2000 < 500 || chunk.files_done ) {
                stagebridge_modal_append_log( stagebridge_time(), 'info',
                    'Copied ' + chunk.done_files + ' / ' + chunk.total_files + ' files...' );
            }

            if ( chunk.files_done ) {
                stagebridge_modal_append_log( stagebridge_time(), 'info', 'File copy complete.' );
                stagebridge_cloneFinishStep = '';
                return stagebridge_clone_finish( job_id );
            }
            return stagebridge_adaptive_delay( state )
                .then( function() { return stagebridge_clone_chunk_loop( job_id, chunk.total_files, chunk.done_files ); } );
        } );
}

function stagebridge_clone_finish( job_id ) {
    if ( stagebridge_stopRequested ) return Promise.resolve();
    var state = stagebridge_adaptive_state( 'clone-db:' + job_id, 'db' );
    if ( ! stagebridge_cloneFinishStep ) {
        stagebridge_clone_finish_update_ui( 'database' );
    }

    return stagebridge_post( { action: 'stagebridge_clone_finish', nonce: StageBridge.nonce, job_id: job_id, batch_size: state.batch }, {
        beforeAttempt: function( requestParams ) { requestParams.batch_size = state.batch; },
        onRetry: function( err ) { stagebridge_adaptive_retry( state, err ); },
        retryHttpStatuses: [ 400 ]
    } )
        .then( function( data ) {
            if ( stagebridge_stopRequested ) return Promise.resolve();
            if ( ! data.success ) throw new Error( ( data.data && data.data.message ) || 'Finish failed.' );
            stagebridge_adaptive_success( state );
            var result = ( data.data && data.data.data ) ? data.data.data : data.data;
            if ( ! result || ! result.finished ) {
                stagebridge_clone_finish_update_ui(
                    result && result.next_step ? result.next_step : result.step,
                    result && result.progress_percent ? result.progress_percent : null,
                    result && result.progress_label ? result.progress_label : null
                );
                return stagebridge_adaptive_delay( state )
                    .then( function() { return stagebridge_clone_finish( job_id ); } );
            }
            stagebridge_clone_finish_update_ui( 'complete' );
            stagebridge_poll_stop();
            stagebridge_modal_set_progress( 100, 'Clone complete.' );
            stagebridge_modal_append_log( stagebridge_time(), 'info', 'Clone complete.' );
            stagebridge_modal_set_state( 'success' );
            stagebridge_modal_append_log( stagebridge_time(), 'info', 'Finished. Close the success message to refresh.' );
            stagebridge_notice( 'Staging site created successfully.', 'success', { refreshOnClose: true } );
        } );
}

function stagebridge_clone_finish_update_ui( step, progressPercent, progressLabel ) {
    var map = {
        reconcile:    { current: 3, pct: 76, label: 'Reconciling files', message: 'Checking late file changes...' },
        database:     { current: 4, pct: 78, label: 'Cloning database', message: 'Cloning database tables...' },
        urls:         { current: 5, pct: 82, label: 'Updating URLs', message: 'Updating URLs and paths...' },
        capabilities: { current: 5, pct: 91, label: 'Updating URLs', message: 'Fixing user capabilities...' },
        config:       { current: 6, pct: 94, label: 'Writing config', message: 'Writing configuration files...' },
        final_files:  { current: 7, pct: 96, label: 'Checking generated files', message: 'Checking generated files...' },
        metadata:          { current: 8, pct: 97, label: 'Saving metadata', message: 'Saving staging metadata...' },
        metadata_options:  { current: 8, pct: 97, label: 'Saving metadata', message: 'Saving staging details...' },
        metadata_files:    { current: 8, pct: 98, label: 'Saving metadata', message: 'Building file safety baseline...' },
        metadata_database: { current: 8, pct: 99, label: 'Saving metadata', message: 'Building database safety baseline...' },
        metadata_content:  { current: 8, pct: 99, label: 'Saving metadata', message: 'Building content safety baseline...' },
        metadata_complete: { current: 8, pct: 99, label: 'Saving metadata', message: 'Finalising staging metadata...' },
        complete:     { current: 8, pct: 100, label: 'Saving metadata', message: '' }
    };
    var phase = map[ step ] || map.database;
    var complete = step === 'complete';

    stagebridge_modal_set_phase( {
        current: phase.current,
        total: stagebridge_clonePhaseLabels.length,
        label: phase.label,
        labels: stagebridge_clonePhaseLabels,
        percent: complete ? 100 : ( progressPercent ? Math.max( 0, Math.min( 100, Math.round( ( progressPercent - ( ( phase.current - 1 ) * ( 100 / stagebridge_clonePhaseLabels.length ) ) ) / ( 100 / stagebridge_clonePhaseLabels.length ) * 100 ) ) ) : 0 )
    }, complete );
    stagebridge_modal_set_progress( progressPercent || phase.pct, progressLabel || phase.message || phase.label );

    if ( phase.message && stagebridge_cloneFinishStep !== step ) {
        stagebridge_modal_append_log( stagebridge_time(), 'info', phase.message );
    }
    stagebridge_cloneFinishStep = step || '';
}

/** Finish: export DB if needed, write manifest, and clean up in resumable steps. */
function stagebridge_backup_finish( job_id, options ) {
    options = options || {};
    var state = stagebridge_adaptive_state( ( options.retryKey || 'backup-finish:' ) + job_id, 'db' );
    if ( options.managePhase !== false ) {
        stagebridge_modal_set_progress( 93, 'Preparing database export...', 0 );
    }
    return stagebridge_backup_finish_loop( job_id, state, options );
}

function stagebridge_backup_finish_loop( job_id, state, options ) {
    options = options || {};
    if ( stagebridge_stopRequested ) return Promise.resolve();

    return stagebridge_post( {
        action: 'stagebridge_backup_finish',
        nonce: StageBridge.nonce,
        job_id: job_id,
        batch_size: state.batch
    }, {
        beforeAttempt: function( requestParams ) { requestParams.batch_size = state.batch; },
        onRetry: function( err ) { stagebridge_adaptive_retry( state, err ); },
        retryKey: ( options.retryKey || 'backup-finish:' ) + job_id
    } ).then( function( data ) {
        if ( stagebridge_stopRequested ) return Promise.resolve();
        if ( ! data.success ) {
            throw new Error( ( data.data && data.data.message ) || 'Finish failed.' );
        }

        stagebridge_adaptive_success( state );
        var payload = ( data.data && data.data.data ) ? data.data.data : data.data;

        if ( options.managePhase !== false && payload.phase ) {
            stagebridge_modal_set_phase( payload.phase );
        }

        var currentPctText = document.querySelector( '.stagebridge-pm-pct' );
        var currentPct = currentPctText ? parseInt( currentPctText.textContent, 10 ) : 0;
        var nextPct = payload.progress_percent !== undefined ? payload.progress_percent : 95;
        if ( ! isNaN( currentPct ) ) {
            nextPct = Math.max( currentPct, nextPct );
        }

        stagebridge_modal_set_progress(
            nextPct,
            payload.progress_label || 'Finalising backup...',
            payload.phase_percent !== undefined ? payload.phase_percent : 0
        );

        if ( payload.log_message ) {
            stagebridge_modal_append_log( stagebridge_time(), 'info', payload.log_message );
        }

        if ( payload.done ) {
            if ( options.background ) {
                stagebridge_modal_append_log( stagebridge_time(), 'info', 'Safety backup complete: ' + ( payload.manifest && payload.manifest.id ? payload.manifest.id : job_id ) );
                return payload.manifest || {};
            }

            stagebridge_modal_set_progress( 100, 'Backup complete.', 100 );
            stagebridge_modal_append_log( stagebridge_time(), 'info', 'Backup complete.' );
            stagebridge_modal_set_state( 'success' );
            stagebridge_modal_append_log( stagebridge_time(), 'info', 'Finished. Close the success message to refresh.' );
            stagebridge_notice( 'Backup created successfully.', 'success', { refreshOnClose: true } );
            return payload.manifest || {};
        }

        return stagebridge_adaptive_delay( state ).then( function() {
            return stagebridge_backup_finish_loop( job_id, state, options );
        } );
    } ).catch( function( err ) {
        if ( stagebridge_stopRequested ) return Promise.resolve();
        stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
        stagebridge_modal_set_state( 'error' );
        throw err;
    } );
}

function stagebridge_run_background_backup( backupType, backupSource, backupLabel, excludedPaths, selectedTables, includeLargeFiles, includeLargeTables ) {
    excludedPaths  = excludedPaths || [];
    selectedTables = selectedTables !== undefined ? selectedTables : null;
    var activeJobId = '';

    stagebridge_modal_append_log( stagebridge_time(), 'info', 'Starting full safety backup in batches...' );
    return stagebridge_post( {
        action:          'stagebridge_backup_init',
        nonce:           StageBridge.nonce,
        backup_type:     backupType,
        backup_source:   backupSource,
        backup_label:    backupLabel,
        excluded_paths:  JSON.stringify( excludedPaths ),
        selected_tables: selectedTables !== null ? JSON.stringify( selectedTables ) : '',
        include_large_files: includeLargeFiles ? 1 : 0,
        include_large_tables: includeLargeTables ? 1 : 0,
    } ).then( function( data ) {
        if ( stagebridge_stopRequested ) return Promise.resolve();
        if ( ! data.success ) throw new Error( ( data.data && data.data.message ) || 'Backup initialisation failed.' );
        var job = ( data.data && data.data.data ) ? data.data.data : data.data;
        activeJobId = job.job_id || '';
        stagebridge_set_active_operation( 'backup', activeJobId );
        stagebridge_modal_append_log( stagebridge_time(), 'info', ( job.total_files || 0 ) + ' files to compress.' );
        if ( job.large_files_omitted && job.large_files_omitted.count ) {
            stagebridge_modal_append_log(
                stagebridge_time(),
                'warning',
                job.large_files_omitted.count + ' large file(s) omitted from the safety backup (' +
                    stagebridge_fmt_size( job.large_files_omitted.size || 0 ) + ').'
            );
        }
        if ( job.large_tables_omitted && job.large_tables_omitted.count ) {
            stagebridge_modal_append_log(
                stagebridge_time(),
                'warning',
                job.large_tables_omitted.count + ' large database table(s) omitted from the safety backup (' +
                    stagebridge_fmt_size( job.large_tables_omitted.size || 0 ) + ').'
            );
        }
        if ( ! job.needs_files || job.total_files === 0 ) {
            return stagebridge_finish_background_backup( job.job_id );
        }
        return stagebridge_background_backup_chunk_loop( job.job_id, job.total_files, 0 );
    } ).catch( function( err ) {
        if ( stagebridge_stopRequested ) return Promise.resolve();
        return stagebridge_abort_backup_job( activeJobId ).then( function() {
            throw err;
        } );
    } );
}

function stagebridge_background_backup_chunk_loop( job_id, total, done ) {
    if ( stagebridge_stopRequested ) return Promise.resolve();
    var state = stagebridge_adaptive_state( 'background-backup:' + job_id, 'file' );
    var pct = stagebridge_progress_between( 2, 96, done, total );
    stagebridge_modal_set_progress( pct, 'Compressing files: ' + done + ' / ' + total + ' (batch ' + state.batch + ')', total ? Math.round( ( done / total ) * 100 ) : 0 );

    return stagebridge_post( { action: 'stagebridge_backup_chunk', nonce: StageBridge.nonce, job_id: job_id, batch_size: state.batch }, {
        beforeAttempt: function( requestParams ) { requestParams.batch_size = state.batch; },
        onRetry: function( err ) { stagebridge_adaptive_retry( state, err ); }
    } )
        .then( function( data ) {
            if ( stagebridge_stopRequested ) return Promise.resolve();
            if ( ! data.success ) throw new Error( ( data.data && data.data.message ) || 'Backup chunk failed.' );
            stagebridge_adaptive_success( state );
            var chunk = ( data.data && data.data.data ) ? data.data.data : data.data;
            if ( chunk.done_files % 2000 < parseInt( StageBridge.file_batch_size || 150, 10 ) || chunk.files_done ) {
                stagebridge_modal_append_log( stagebridge_time(), 'info', 'Compressed ' + chunk.done_files + ' / ' + chunk.total_files + ' files...' );
            }
            if ( chunk.files_done ) {
                return stagebridge_finish_background_backup( job_id );
            }
            return stagebridge_adaptive_delay( state )
                .then( function() { return stagebridge_background_backup_chunk_loop( job_id, chunk.total_files, chunk.done_files ); } );
        } );
}

function stagebridge_finish_background_backup( job_id ) {
    stagebridge_modal_set_progress( 96, 'Finalising safety backup...', 100 );
    return stagebridge_backup_finish( job_id, {
        background: true,
        managePhase: false,
        retryKey: 'background-backup-finish:'
    } );
}

var stagebridge_syncActiveFileJobId = '';

function stagebridge_prepare_sync_files( excludedPaths, includeLargeFiles ) {
    return stagebridge_post( {
        action: 'stagebridge_sync_files_init',
        nonce: StageBridge.nonce,
        excluded_paths: JSON.stringify( excludedPaths || [] ),
        include_large_files: includeLargeFiles ? 1 : 0
    } ).then( function( response ) {
        if ( ! response.success ) {
            throw new Error( ( response.data && response.data.message ) || 'Could not prepare the sync file transfer.' );
        }
        var job = response.data && response.data.data ? response.data.data : response.data;
        stagebridge_syncActiveFileJobId = job.job_id || '';
        stagebridge_set_active_operation( 'sync', job.job_id || '' );
        stagebridge_modal_append_log(
            stagebridge_time(),
            'info',
            ( job.files_total || 0 ) + ' changed file(s) queued for resumable sync.'
        );
        return stagebridge_sync_file_step_loop( job.job_id, job.files_total || 0, 0 )
            .then( function() { return job.job_id; } );
    } );
}

function stagebridge_sync_file_step_loop( jobId, total, done, jobStage, baselineTotal, baselineDone ) {
    if ( stagebridge_stopRequested ) return Promise.resolve();
    var state = stagebridge_adaptive_state( 'sync-files:' + jobId, 'file' );
    if ( jobStage === 'baseline' ) {
        var currentBaselineTotal = baselineTotal || 0;
        var currentBaselineDone = baselineDone || 0;
        stagebridge_modal_set_progress(
            stagebridge_progress_between( 47, 50, currentBaselineDone, currentBaselineTotal ),
            'Building file safety baseline: ' + currentBaselineDone + ' / ' + currentBaselineTotal,
            currentBaselineTotal ? Math.round( ( currentBaselineDone / currentBaselineTotal ) * 100 ) : 100
        );
    } else {
        var pct = stagebridge_progress_between( 5, 47, done, total );
        stagebridge_modal_set_progress(
            pct,
            'Copying changed files: ' + done + ' / ' + total + ' (batch ' + state.batch + ')',
            total ? Math.round( ( done / total ) * 100 ) : 100
        );
    }

    return stagebridge_post( {
        action: 'stagebridge_sync_files_step',
        nonce: StageBridge.nonce,
        job_id: jobId,
        batch_size: state.batch
    }, {
        retryKey: 'sync-files:' + jobId,
        beforeAttempt: function( requestParams ) { requestParams.batch_size = state.batch; },
        onRetry: function( err ) { stagebridge_adaptive_retry( state, err ); }
    } ).then( function( response ) {
        if ( stagebridge_stopRequested ) return;
        if ( ! response.success ) {
            throw new Error( ( response.data && response.data.message ) || 'Sync file batch failed.' );
        }
        stagebridge_adaptive_success( state );
        var result = response.data && response.data.data ? response.data.data : response.data;
        if ( result.files_done ) {
            stagebridge_modal_set_progress( 50, 'Changed file transfer complete.', 100 );
            return;
        }
        if ( result.stage === 'baseline' ) {
            var baselineTotal = result.baseline_total || 0;
            var baselineDone = result.baseline_done || 0;
            var baselinePct = baselineTotal ? Math.round( ( baselineDone / baselineTotal ) * 100 ) : 100;
            stagebridge_modal_set_progress(
                stagebridge_progress_between( 47, 50, baselineDone, baselineTotal ),
                'Building file safety baseline: ' + baselineDone + ' / ' + baselineTotal,
                baselinePct
            );
        }
        return stagebridge_adaptive_delay( state ).then( function() {
            return stagebridge_sync_file_step_loop(
                jobId,
                result.total_files,
                result.done_files,
                result.stage,
                result.baseline_total,
                result.baseline_done
            );
        } );
    } );
}

function stagebridge_abort_sync_files( jobId ) {
    if ( ! jobId ) return Promise.resolve();
    return stagebridge_post( {
        action: 'stagebridge_sync_files_abort',
        nonce: StageBridge.nonce,
        job_id: jobId
    }, { retries: 0, silent: true } )
        .catch( function() {} )
        .finally( function() {
            if ( stagebridge_syncActiveFileJobId === jobId ) {
                stagebridge_syncActiveFileJobId = '';
            }
        } );
}

function stagebridge_run_sync_safe( excludedPaths, selectedTables, takeBackup, includeLargeFiles, includeLargeTables ) {
    takeBackup = takeBackup !== false;
    var fileJobId = '';
    var phaseLabels = takeBackup
        ? [ 'Backing up staging', 'Checking file changes', 'Syncing database', 'Writing config', 'Checking generated files', 'Saving metadata' ]
        : [ 'Checking file changes', 'Syncing database', 'Writing config', 'Checking generated files', 'Saving metadata' ];

    stagebridge_modal_show( 'Syncing production to staging...' );
    stagebridge_set_active_operation( 'sync', '' );
    stagebridge_poll_start();
    stagebridge_modal_set_phase( {
        current: 1,
        total: phaseLabels.length,
        label: phaseLabels[0],
        labels: phaseLabels
    } );

    if ( ! takeBackup ) {
        stagebridge_prepare_sync_files( excludedPaths, includeLargeFiles )
            .then( function( preparedJobId ) {
                fileJobId = preparedJobId;
                stagebridge_run( 'stagebridge_sync', {
                    backup_first:    0,
                    pre_backup_id:   '',
                    file_job_id:     fileJobId,
                    excluded_paths:  JSON.stringify( excludedPaths || [] ),
                    selected_tables: selectedTables !== null ? JSON.stringify( selectedTables ) : '',
                    include_large_files: includeLargeFiles ? 1 : 0,
                }, 'Syncing production to staging...', function() {
                    stagebridge_syncActiveFileJobId = '';
                }, {
                    continueModal: true,
                    requestOptions: { retries: 0 },
                    onError: function() { stagebridge_abort_sync_files( fileJobId ); }
                } );
            } )
            .catch( function( err ) {
                if ( stagebridge_stopRequested ) return;
                stagebridge_abort_sync_files( fileJobId || stagebridge_syncActiveFileJobId );
                stagebridge_poll_stop();
                stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
                stagebridge_modal_set_progress( 0, 'Failed: ' + err.message );
                stagebridge_modal_set_state( 'error' );
            } );
        return;
    }

    stagebridge_run_background_backup( 'full', 'staging', 'Pre-Sync Staging Backup', [], null, includeLargeFiles, includeLargeTables )
        .then( function( manifest ) {
            if ( stagebridge_stopRequested ) return;
            stagebridge_modal_set_phase( {
                current: 2,
                total: phaseLabels.length,
                label: 'Checking file changes',
                labels: phaseLabels
            } );
            return stagebridge_prepare_sync_files( excludedPaths, includeLargeFiles ).then( function( preparedJobId ) {
                fileJobId = preparedJobId;
                stagebridge_run( 'stagebridge_sync', {
                    backup_first:    0,
                    pre_backup_id:   manifest.id || '',
                    file_job_id:     fileJobId,
                    excluded_paths:  JSON.stringify( excludedPaths || [] ),
                    selected_tables: selectedTables !== null ? JSON.stringify( selectedTables ) : '',
                    include_large_files: includeLargeFiles ? 1 : 0,
                }, 'Syncing production to staging...', function() {
                    stagebridge_syncActiveFileJobId = '';
                }, {
                    continueModal: true,
                    requestOptions: { retries: 0 },
                    onError: function() { stagebridge_abort_sync_files( fileJobId ); }
                } );
            } );
        } )
        .catch( function( err ) {
            if ( stagebridge_stopRequested ) return;
            stagebridge_abort_sync_files( fileJobId || stagebridge_syncActiveFileJobId );
            stagebridge_poll_stop();
            stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
            stagebridge_modal_set_progress( 0, 'Failed: ' + err.message );
            stagebridge_modal_set_state( 'error' );
        } );
}

function stagebridge_run_push_safe( params ) {
    params = params || {};
    stagebridge_set_active_operation( 'push', '' );
    if ( ! params._resume_checked ) {
        params._resume_checked = true;
        stagebridge_post( { action: 'stagebridge_push_resume_status', nonce: StageBridge.nonce } )
            .then( function( response ) {
                if ( stagebridge_stopRequested ) return;
                if ( response.success && response.data && response.data.job_id ) {
                    stagebridge_modal_show( 'Resuming staging push...' );
                    stagebridge_modal_append_log( stagebridge_time(), 'info', 'Found an unfinished push. Resuming from its last completed step.' );
                    return stagebridge_post( { action: 'stagebridge_push_request', nonce: StageBridge.nonce } )
                        .then( function( tokenResponse ) {
                            if ( stagebridge_stopRequested ) return;
                            if ( ! tokenResponse.success ) {
                                throw new Error( ( tokenResponse.data && tokenResponse.data.message ) || 'Could not prepare push token.' );
                            }
                            params.token = tokenResponse.data.token;
                            params.skip_pre_backup = 1;
                            params.pre_backup_id = '';
                            params.pre_backup_dir = '';
                            delete params._resume_checked;
                            return stagebridge_run_push_job( params, { continueModal: true } );
                        } );
                }
                stagebridge_run_push_safe( params );
            } )
            .catch( function( err ) {
                if ( stagebridge_stopRequested ) return;
                stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
                stagebridge_modal_set_progress( 0, 'Failed: ' + err.message );
                stagebridge_modal_set_state( 'error' );
            } );
        return;
    }
    delete params._resume_checked;
    var takeBackup = params.take_pre_backup !== false;
    delete params.take_pre_backup;
    var hasDbSelection = !! params.push_db;
    var phaseLabels = [ 'Backing up production', 'Locking production' ];
    if ( params.push_files ) {
        phaseLabels.push( 'Checking file changes' );
    }
    if ( hasDbSelection ) {
        phaseLabels.push( 'Applying database changes' );
    }
    if ( params.push_files ) {
        phaseLabels.push( 'Checking generated files' );
    }
    phaseLabels.push( 'Finishing push' );

    if ( ! takeBackup ) {
        stagebridge_modal_show( 'Pushing staging to production...' );
        stagebridge_modal_set_progress( 1, 'Preparing push confirmation...', 0 );
        stagebridge_post( { action: 'stagebridge_push_request', nonce: StageBridge.nonce } )
            .then( function( tokenResponse ) {
                if ( stagebridge_stopRequested ) return;
                if ( ! tokenResponse.success ) {
                    throw new Error( ( tokenResponse.data && tokenResponse.data.message ) || 'Could not prepare push token.' );
                }
                params.token = tokenResponse.data.token;
                params.skip_pre_backup = 1;
                params.pre_backup_id = '';
                params.pre_backup_dir = '';
                stagebridge_modal_append_log( stagebridge_time(), 'warning', 'Safety backup skipped by user choice.' );
                return stagebridge_run_push_job( params, { continueModal: true } );
            } )
            .catch( function( err ) {
                if ( stagebridge_stopRequested ) return;
                stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
                stagebridge_modal_set_progress( 0, 'Failed: ' + err.message );
                stagebridge_modal_set_state( 'error' );
            } );
        return;
    }

    stagebridge_modal_show( 'Pushing staging to production...' );
    stagebridge_modal_set_phase( {
        current: 1,
        total: phaseLabels.length,
        label: 'Backing up production',
        labels: phaseLabels
    } );

    stagebridge_run_background_backup( 'full', 'production', 'Pre-Push Production Backup', [], null, !! params.include_large_files, !! params.include_large_tables )
        .then( function( manifest ) {
            if ( stagebridge_stopRequested ) return;
            stagebridge_set_active_operation( 'push', '' );
            return stagebridge_post( { action: 'stagebridge_push_request', nonce: StageBridge.nonce } )
                .then( function( tokenResponse ) {
                    if ( stagebridge_stopRequested ) return;
                    if ( ! tokenResponse.success ) {
                        throw new Error( ( tokenResponse.data && tokenResponse.data.message ) || 'Could not prepare push token.' );
                    }
                    params.token = tokenResponse.data.token;
                    params.skip_pre_backup = 1;
                    params.pre_backup_id = manifest.id || '';
                    params.pre_backup_dir = manifest.backup_dir || '';
                    return stagebridge_run_push_job( params, { continueModal: true } );
                } );
        } )
        .catch( function( err ) {
            if ( stagebridge_stopRequested ) return;
            stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
            stagebridge_modal_set_progress( 0, 'Failed: ' + err.message );
            stagebridge_modal_set_state( 'error' );
        } );
}

function stagebridge_run_push_job( params, options ) {
    options = options || {};
    if ( options.continueModal ) {
        stagebridge_modal_continue( 'Pushing staging to production...' );
    } else {
        stagebridge_modal_show( 'Pushing staging to production...' );
    }
    stagebridge_set_active_operation( 'push', params && params.job_id ? params.job_id : '' );
    stagebridge_poll_start();
    stagebridge_modal_set_progress( 2, 'Preparing push job...' );
    if ( ! options.continueModal ) {
        var initialPushLabels = [ 'Locking production' ];
        if ( params.push_files ) initialPushLabels.push( 'Checking file changes' );
        if ( params.push_db ) initialPushLabels.push( 'Applying database changes' );
        if ( params.push_files ) initialPushLabels.push( 'Checking generated files' );
        initialPushLabels.push( 'Finishing push' );
        stagebridge_modal_set_phase( {
            current: 1,
            total: initialPushLabels.length,
            label: 'Locking production',
            labels: initialPushLabels
        } );
    }
    stagebridge_modal_append_log( stagebridge_time(), 'info', 'Initialising push job...' );

    return stagebridge_post( Object.assign( { action: 'stagebridge_push_init', nonce: StageBridge.nonce }, params || {} ) )
        .then( function( data ) {
            if ( stagebridge_stopRequested ) return;
            if ( ! data.success ) throw new Error( ( data.data && data.data.message ) || 'Push initialisation failed.' );
            var job = ( data.data && data.data.data ) ? data.data.data : data.data;
            stagebridge_set_active_operation( 'push', job.job_id || '' );
            if ( job.phase_labels ) {
                var currentPhase = job.current_phase ? parseInt( job.current_phase, 10 ) : 1;
                currentPhase = Math.max( 1, Math.min( currentPhase, job.phase_labels.length || 1 ) );
                stagebridge_modal_set_phase( {
                    current: currentPhase,
                    total: job.phase_labels.length,
                    label: job.phase_labels[ currentPhase - 1 ] || job.phase_labels[0],
                    labels: job.phase_labels
                } );
            }
            stagebridge_modal_append_log( stagebridge_time(), 'info', 'Push job ready. ' + ( job.whole_tables || 0 ) + ' table(s) need safe swapping.' );
            return stagebridge_push_step_loop( job.job_id );
        } )
        .catch( function( err ) {
            if ( stagebridge_stopRequested ) return;
            stagebridge_poll_stop();
            stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
            stagebridge_modal_set_progress( 0, 'Failed: ' + err.message );
            stagebridge_modal_set_state( 'error' );
        } );
}

function stagebridge_push_step_loop( job_id ) {
    if ( stagebridge_stopRequested ) return Promise.resolve();
    var state = stagebridge_adaptive_state( 'push-db:' + job_id, 'db' );
    return stagebridge_post( { action: 'stagebridge_push_step', nonce: StageBridge.nonce, job_id: job_id, batch_size: state.batch }, {
        beforeAttempt: function( requestParams ) { requestParams.batch_size = state.batch; },
        onRetry: function( err ) { stagebridge_adaptive_retry( state, err ); }
    } )
        .then( function( data ) {
            if ( stagebridge_stopRequested ) return Promise.resolve();
            if ( ! data.success ) throw new Error( ( data.data && data.data.message ) || 'Push step failed.' );
            stagebridge_adaptive_success( state );
            var step = ( data.data && data.data.data ) ? data.data.data : data.data;
            if ( step.progress ) {
                stagebridge_modal_update_from_progress( step.progress );
            }
            if ( step.whole_total ) {
                stagebridge_modal_append_log( stagebridge_time(), 'info', 'Database tables swapped: ' + step.whole_done + ' / ' + step.whole_total + '.' );
            }

            if ( step.finished ) {
                stagebridge_opDone = true;
                stagebridge_poll_stop();
                return stagebridge_post( { action: 'stagebridge_get_progress', nonce: StageBridge.nonce }, { retries: 0, silent: true } )
                    .then( function( pd ) { if ( pd && pd.success ) stagebridge_modal_update_from_progress( pd.data ); } )
                    .catch( function() {} )
                    .finally( function() {
                        var report = step.report || null;
                        if ( report && typeof report === 'object' && report.operation ) {
                            stagebridge_modal_append_report( report );
                        }
                        var pushWarning = !! step.warning;
                        stagebridge_modal_set_progress( 100, pushWarning ? 'Push finished with a health warning.' : 'Push complete. Production has been updated.' );
                        stagebridge_modal_set_state( pushWarning ? 'warning' : 'success' );
                        stagebridge_modal_append_log( stagebridge_time(), 'info', 'Finished. Close the success message to refresh.' );
                        stagebridge_notice(
                            pushWarning ? 'Push finished, but production health could not be confirmed. Review the site now.' : 'Staging pushed to production.',
                            pushWarning ? 'warning' : 'success',
                            { refreshOnClose: true }
                        );
                    } );
            }

            return stagebridge_adaptive_delay( state )
                .then( function() { return stagebridge_push_step_loop( job_id ); } );
        } )
        .catch( function( err ) {
            if ( stagebridge_stopRequested ) return;
            stagebridge_opDone = true;
            stagebridge_poll_stop();
            stagebridge_modal_append_log( stagebridge_time(), 'error', err.message );
            stagebridge_modal_set_progress( 0, 'Failed: ' + err.message );
            stagebridge_modal_set_state( 'error' );
        } );
}

function stagebridge_time() {
    var d = new Date();
    return ( '0' + d.getHours()   ).slice(-2) + ':' +
           ( '0' + d.getMinutes() ).slice(-2) + ':' +
           ( '0' + d.getSeconds() ).slice(-2);
}

function stagebridge_update_live_store_consent() {
    var force = document.getElementById( 'stagebridge-push-force-overwrite' );
    var option = document.getElementById( 'stagebridge-live-store-option' );
    var consent = document.getElementById( 'stagebridge-push-include-live-store-data' );
    var pushDatabase = document.getElementById( 'stagebridge-push-db' );
    var confirmButton = document.getElementById( 'stagebridge-push-go' );

    if ( ! option || ! consent ) return;

    var forceEnabled = !! ( force && force.checked && ( ! pushDatabase || pushDatabase.checked ) );
    option.style.display = forceEnabled ? 'block' : 'none';
    if ( ! forceEnabled ) consent.checked = false;
    if ( confirmButton ) confirmButton.disabled = forceEnabled && ! consent.checked;
}

/* ----------------------------------------------------------------
   DOM ready
   ---------------------------------------------------------------- */
document.addEventListener( 'DOMContentLoaded', function() {
    document.addEventListener( 'keydown', function( event ) {
        if ( event.key !== 'Escape' ) return;
        var pushConfirm = document.getElementById( 'stagebridge-push-confirm' );
        if ( pushConfirm && pushConfirm.style.display !== 'none' ) {
            pushConfirm.style.display = 'none';
        }
        var restoreConfirm = document.getElementById( 'stagebridge-restore-confirm' );
        if ( restoreConfirm && restoreConfirm.style.display !== 'none' ) {
            restoreConfirm.style.display = 'none';
        }
    } );
    /* Close button */
    var closeBtn = document.getElementById( 'stagebridge-pm-close' );
    if ( closeBtn ) {
        closeBtn.addEventListener( 'click', function() {
            var shouldReload = closeBtn.dataset.state === 'success' && ! stagebridge_refreshPending;
            stagebridge_modal_hide();
            if ( shouldReload ) location.reload();
        } );
    }

    var stopBtn = document.getElementById( 'stagebridge-pm-stop' );
    if ( stopBtn ) {
        stopBtn.addEventListener( 'click', stagebridge_stop_operation );
    }

    var logToggle = document.querySelector( '.stagebridge-pm-log-toggle' );
    if ( logToggle ) {
        logToggle.addEventListener( 'click', stagebridge_modal_toggle_log );
    }

    var forceOverwrite = document.getElementById( 'stagebridge-push-force-overwrite' );
    var liveStoreConsent = document.getElementById( 'stagebridge-push-include-live-store-data' );
    var pushDatabase = document.getElementById( 'stagebridge-push-db' );
    if ( forceOverwrite ) forceOverwrite.addEventListener( 'change', stagebridge_update_live_store_consent );
    if ( liveStoreConsent ) liveStoreConsent.addEventListener( 'change', stagebridge_update_live_store_consent );
    if ( pushDatabase ) pushDatabase.addEventListener( 'change', stagebridge_update_live_store_consent );

    /* Delegated click handler */
    document.body.addEventListener( 'click', function( e ) {
        try {
            if ( e.target && e.target.id === 'stagebridge-push-confirm' ) {
                e.target.style.display = 'none';
                return;
            }
            if ( e.target && e.target.id === 'stagebridge-restore-confirm' ) {
                e.target.style.display = 'none';
                return;
            }
            var pushBtn = e.target.closest( '#stagebridge-push-go, #stagebridge-push-cancel, #stagebridge-push-confirm-close' );
            if ( pushBtn && pushBtn.id === 'stagebridge-push-go' ) {
                var token  = document.getElementById( 'stagebridge-push-token' ).value;
                var pf     = document.getElementById( 'stagebridge-push-files' );
                var pd     = document.getElementById( 'stagebridge-push-db' );
                var fo     = document.getElementById( 'stagebridge-push-force-overwrite' );
                var liveStore = document.getElementById( 'stagebridge-push-include-live-store-data' );
                var pb     = document.getElementById( 'stagebridge-push-pre-backup' );
                var ep     = document.getElementById( 'stagebridge-push-excluded-paths' );
                var st     = document.getElementById( 'stagebridge-push-selected-tables' );
                var ilf    = document.getElementById( 'stagebridge-push-include-large-files' );
                var ilt    = document.getElementById( 'stagebridge-push-include-large-tables' );
                var box2   = document.getElementById( 'stagebridge-push-confirm' );
                if ( pb && ! pb.checked && ! window.confirm( 'Continue without a safety backup? If the push is interrupted, StageBridge may not be able to restore production automatically.' ) ) {
                    return;
                }
                if ( box2 ) box2.style.display = 'none';
                stagebridge_run_push_safe( {
                    token:           '',
                    push_files:      pf && pf.checked ? 1 : 0,
                    push_db:         pd && pd.checked ? 1 : 0,
                    force_overwrite: fo && fo.checked ? 1 : 0,
                    include_live_store_data: liveStore && liveStore.checked ? 1 : 0,
                    take_pre_backup: ! pb || pb.checked,
                    pre_backup_dir:  '',
                    excluded_paths:  ep ? ep.value : '[]',
                    selected_tables: st ? st.value : '',
                    include_large_files: ilf && ilf.value === '1' ? 1 : 0,
                    include_large_tables: ilt && ilt.value === '1' ? 1 : 0,
                } );
                return;
            }

            var restoreBtn = e.target.closest( '#stagebridge-restore-go, #stagebridge-restore-cancel, #stagebridge-restore-confirm-close' );
            if ( restoreBtn && restoreBtn.id === 'stagebridge-restore-go' ) {
                var restoreBackupId = document.getElementById( 'stagebridge-restore-backup-id' );
                var restoreSource = document.getElementById( 'stagebridge-restore-backup-source' );
                var restoreBackup = document.getElementById( 'stagebridge-restore-pre-backup' );
                var backupId = restoreBackupId ? restoreBackupId.value : '';
                var source = stagebridge_restore_source_key( restoreSource ? restoreSource.value : 'production' );
                var takeBackup = ! restoreBackup || restoreBackup.checked;
                var restoreEnvLabel = stagebridge_restore_environment_label( source ).toLowerCase();

                if ( ! takeBackup && ! window.confirm( 'Continue without a safety backup? The current ' + restoreEnvLabel + ' site state will be overwritten by the selected backup.' ) ) {
                    return;
                }

                stagebridge_restore_confirm_close();
                stagebridge_run_restore( backupId, takeBackup, source );
                return;
            }

            if ( restoreBtn && ( restoreBtn.id === 'stagebridge-restore-cancel' || restoreBtn.id === 'stagebridge-restore-confirm-close' ) ) {
                stagebridge_restore_confirm_close();
                return;
            }

            if ( pushBtn && ( pushBtn.id === 'stagebridge-push-cancel' || pushBtn.id === 'stagebridge-push-confirm-close' ) ) {
                var bx = document.getElementById( 'stagebridge-push-confirm' );
                if ( bx ) bx.style.display = 'none';
                return;
            }

            if ( e.target && e.target.closest( '#stagebridge-bulk-delete-backups' ) ) {
                stagebridge_delete_selected_backups();
                return;
            }

            if ( e.target && e.target.closest( '#stagebridge-create-close, #stagebridge-create-cancel' ) ) {
                stagebridge_create_modal_close();
                return;
            }

            if ( e.target && e.target.closest( '#stagebridge-create-open' ) ) {
                stagebridge_create_modal_open();
                return;
            }

            var segment = e.target.closest( '.stagebridge-segment' );
            if ( segment ) {
                stagebridge_set_staging_url_mode( segment.getAttribute( 'data-mode' ) || 'subdirectory' );
                return;
            }

            var btn = e.target.closest( '[data-action]' );
            if ( ! btn ) return;
            var action = btn.getAttribute( 'data-action' );

            if ( action === 'stagebridge_clone' ) {
                var slugEl = document.getElementById( 'stagebridge-staging-slug' );
                var slug   = slugEl ? slugEl.value.trim() : 'staging';
                var modeEl = document.getElementById( 'stagebridge-staging-url-mode' );
                var mode   = modeEl ? modeEl.value : 'subdirectory';
                var subEl  = document.getElementById( 'stagebridge-staging-subdomain' );
                var subdomain = subEl ? subEl.value.trim() : 'staging';
                if ( mode === 'subdomain' ) {
                    if ( ! subdomain ) { stagebridge_notice( 'Please enter a subdomain prefix.', 'error' ); return; }
                    slug = subdomain;
                }
                if ( ! slug ) { stagebridge_notice( 'Please enter a staging folder.', 'error' ); return; }

                stagebridge_create_modal_close();
                stagebridge_selector_open( 'full', 'production', '', function( excludedPaths, selectedTables, includeLargeFiles, includeLargeTables ) {
                    stagebridge_selector_close();
                    stagebridge_run_clone( slug, excludedPaths, selectedTables, mode, subdomain, includeLargeFiles, includeLargeTables );
                }, 'clone' );
                var selTitle   = document.querySelector( '.stagebridge-sel-title' );
                var startBtnEl = document.getElementById( 'stagebridge-sel-start' );
                if ( selTitle   ) selTitle.textContent   = 'Select Files & Tables to Clone';
                if ( startBtnEl ) startBtnEl.textContent = 'Start Clone \u2192';
                return;
            }

            if ( action === 'stagebridge_sync' ) {
                stagebridge_selector_open( 'full', 'production', '', function( excludedPaths, selectedTables, includeLargeFiles, includeLargeTables ) {
                    var backupEl = document.getElementById( 'stagebridge-sync-pre-backup' );
                    var takeBackup = ! backupEl || backupEl.checked;
                    stagebridge_selector_close();
                    stagebridge_run_sync_safe( excludedPaths, selectedTables, takeBackup, includeLargeFiles, includeLargeTables );
                }, 'sync' );
                var selTitle   = document.querySelector( '.stagebridge-sel-title' );
                var startBtnEl = document.getElementById( 'stagebridge-sel-start' );
                var previewBtnEl = document.getElementById( 'stagebridge-sel-preview' );
                if ( selTitle   ) selTitle.textContent   = 'Select Files & Tables to Sync';
                if ( startBtnEl ) startBtnEl.textContent = 'Start Sync \u2192';
                if ( previewBtnEl ) {
                    previewBtnEl.textContent = 'Preview Sync';
                    previewBtnEl.style.display = '';
                }
                stagebridge_sel.previewOperation = 'sync';
                stagebridge_sel.previewLoadingTitle = 'Preparing Sync Preview';
                return;
            }

            if ( action === 'stagebridge_push_init' ) {
                stagebridge_selector_open( 'full', 'staging', '', function( excludedPaths, selectedTables, includeLargeFiles, includeLargeTables ) {
                    var epInput = document.getElementById( 'stagebridge-push-excluded-paths' );
                    var stInput = document.getElementById( 'stagebridge-push-selected-tables' );
                    var largeInput = document.getElementById( 'stagebridge-push-include-large-files' );
                    var largeTablesInput = document.getElementById( 'stagebridge-push-include-large-tables' );
                    var forceInput = document.getElementById( 'stagebridge-push-force-overwrite' );
                    var liveStoreInput = document.getElementById( 'stagebridge-push-include-live-store-data' );
                    var liveStoreOption = document.getElementById( 'stagebridge-live-store-option' );
                    var backupInput = document.getElementById( 'stagebridge-push-pre-backup' );
                    if ( epInput ) epInput.value = JSON.stringify( excludedPaths );
                    if ( stInput ) stInput.value = selectedTables !== null ? JSON.stringify( selectedTables ) : '';
                    if ( largeInput ) largeInput.value = includeLargeFiles ? '1' : '0';
                    if ( largeTablesInput ) largeTablesInput.value = includeLargeTables ? '1' : '0';
                    if ( forceInput ) forceInput.checked = false;
                    if ( liveStoreInput ) liveStoreInput.checked = false;
                    if ( liveStoreOption ) liveStoreOption.style.display = 'none';
                    stagebridge_update_live_store_consent();
                    if ( backupInput ) backupInput.checked = true;

                    stagebridge_selector_close();

                    var box = document.getElementById( 'stagebridge-push-confirm' );
                    if ( box ) {
                        box.style.display = 'flex';
                        var confirmButton = document.getElementById( 'stagebridge-push-go' );
                        if ( confirmButton ) confirmButton.focus();
                    }
                }, 'push' );
                var selTitle   = document.querySelector( '.stagebridge-sel-title' );
                var startBtnEl = document.getElementById( 'stagebridge-sel-start' );
                var previewBtnEl = document.getElementById( 'stagebridge-sel-preview' );
                if ( selTitle   ) selTitle.textContent   = 'Select Files & Tables to Push';
                if ( startBtnEl ) startBtnEl.textContent = 'Continue Push \u2192';
                if ( previewBtnEl ) {
                    previewBtnEl.textContent = 'Preview Push';
                    previewBtnEl.style.display = '';
                }
                stagebridge_sel.previewOperation = 'push';
                stagebridge_sel.previewLoadingTitle = 'Preparing Push Preview';
                return;
            }

            if ( action === 'stagebridge_backup_create' ) {
                stagebridge_selector_open(
                    btn.getAttribute( 'data-backup_type'   ) || 'full',
                    btn.getAttribute( 'data-backup_source' ) || 'production',
                    btn.getAttribute( 'data-backup_label'  ) || ''
                );
                return;
            }

            if ( action === 'stagebridge_backup_restore' ) {
                stagebridge_restore_confirm_open(
                    btn.getAttribute( 'data-backup_id' ),
                    btn.getAttribute( 'data-backup_source' ) || 'production'
                );
                return;
            }

            if ( action === 'stagebridge_backup_delete' ) {
                if ( ! confirm( 'Delete this backup? This cannot be undone.' ) ) return;
                var bid = btn.getAttribute( 'data-backup_id' );
                var originalText = btn.textContent;
                btn.disabled = true;
                btn.textContent = 'Deleting...';
                stagebridge_modal_show( 'Deleting backup...' );
                stagebridge_modal_set_phase( {
                    current: 1,
                    total: 2,
                    label: 'Deleting backup files',
                    labels: [ 'Deleting backup files', 'Updating backup list' ]
                } );
                stagebridge_modal_set_progress( 15, 'Deleting backup files...' );
                stagebridge_modal_append_log( stagebridge_time(), 'info', 'Deleting backup: ' + bid );
                stagebridge_post( { action: 'stagebridge_backup_delete', nonce: StageBridge.nonce, backup_id: bid } )
                    .then( function( d ) {
                        if ( d.success ) {
                            var row = document.getElementById( 'stagebridge-backup-row-' + bid );
                            if ( row ) row.remove();
                            stagebridge_modal_set_phase( {
                                current: 2,
                                total: 2,
                                label: 'Updating backup list',
                                labels: [ 'Deleting backup files', 'Updating backup list' ]
                            }, true );
                            stagebridge_modal_set_progress( 100, 'Backup deleted.' );
                            stagebridge_modal_append_log( stagebridge_time(), 'info', 'Backup deleted.' );
                            stagebridge_modal_set_state( 'success' );
                            stagebridge_notice( ( d.data && d.data.message ) || 'Backup deleted.', 'success' );
                        } else {
                            btn.disabled = false;
                            btn.textContent = originalText;
                            stagebridge_modal_append_log( stagebridge_time(), 'error', ( d.data && d.data.message ) || 'Could not delete backup.' );
                            stagebridge_modal_set_state( 'error' );
                            stagebridge_notice( ( d.data && d.data.message ) || 'Could not delete backup.', 'error' );
                        }
                    } )
                    .catch( function( err ) {
                        btn.disabled = false;
                        btn.textContent = originalText;
                        stagebridge_modal_append_log( stagebridge_time(), 'error', 'Network error: ' + err.message );
                        stagebridge_modal_set_state( 'error' );
                        stagebridge_notice( 'Network error: ' + err.message, 'error' );
                    } );
                return;
            }

            if ( action === 'stagebridge_delete_staging' ) {
                if ( ! confirm( StageBridge.strings.confirm_delete ) ) return;
                stagebridge_run( 'stagebridge_delete_staging', {}, 'Deleting staging environment...' );
                return;
            }

            if ( action === 'stagebridge_clear_logs' ) {
                if ( ! confirm( 'Clear all log entries?' ) ) return;
                stagebridge_post( { action: 'stagebridge_clear_logs', nonce: StageBridge.nonce } )
                    .then( function( d ) {
                        if ( d.success ) {
                            stagebridge_notice( 'Logs cleared.', 'success' );
                            var tbody = document.querySelector( '.stagebridge-logs-table tbody' );
                            if ( tbody ) tbody.innerHTML = '<tr><td colspan="5" style="color:#64748b;font-style:italic;">No log entries.</td></tr>';
                        }
                    } );
                return;
            }

        } catch( err ) {
            alert( 'StageBridge error: ' + err.message );
        }
    } );

    document.body.addEventListener( 'change', function( e ) {
        if ( e.target && e.target.id === 'stagebridge-select-all-backups' ) {
            document.querySelectorAll( '.stagebridge-backup-check' ).forEach( function( cb ) {
                cb.checked = e.target.checked;
            } );
            stagebridge_update_backup_bulk_state();
            return;
        }

        if ( e.target && e.target.classList && e.target.classList.contains( 'stagebridge-backup-check' ) ) {
            stagebridge_update_backup_bulk_state();
        }
    } );

    /* Settings save */
    var saveBtn = document.getElementById( 'stagebridge-save-settings' );
    if ( saveBtn ) {
        saveBtn.addEventListener( 'click', function() {
            var form   = document.getElementById( 'stagebridge-settings-form' );
            var fd     = new FormData( form );
            var params = { action: 'stagebridge_save_settings', nonce: StageBridge.nonce };
            fd.forEach( function( v, k ) { params[k] = v; } );
            stagebridge_post( params )
                .then( function( d ) {
                    stagebridge_notice( d.success ? 'Settings saved.' : ( ( d.data && d.data.message ) || 'Save failed.' ),
                        d.success ? 'success' : 'error' );
                } )
                .catch( function( err ) { stagebridge_notice( 'Network error: ' + err.message, 'error' ); } );
        } );
    }

    /* Backup quick-create on Backups page */
    var createBackupBtn = document.getElementById( 'stagebridge-create-backup-btn' );
    if ( createBackupBtn ) {
        createBackupBtn.addEventListener( 'click', function() {
            var src   = document.getElementById( 'stagebridge-bk-source' );
            var type  = document.getElementById( 'stagebridge-bk-type' );
            var label = document.getElementById( 'stagebridge-bk-label' );
            stagebridge_selector_open(
                type  ? type.value  : 'full',
                src   ? src.value   : 'production',
                label ? label.value : ''
            );
        } );
    }

    /* Switch to Staging button (dashboard card) */
    var switchBtn = document.getElementById( 'stagebridge-switch-staging-btn' );
    if ( switchBtn ) {
        switchBtn.addEventListener( 'click', function() {
            switchBtn.textContent = 'Generating link...';
            switchBtn.disabled    = true;
            stagebridge_post( { action: 'stagebridge_get_autologin_url', nonce: StageBridge.nonce } )
                .then( function( data ) {
                    if ( data.success && data.data && data.data.url ) {
                        window.location.href = data.data.url;
                    } else {
                        stagebridge_notice( ( data.data && data.data.message ) || 'Could not generate login URL.', 'error' );
                    }
                } )
                .catch( function( err ) {
                    stagebridge_notice( 'Network error: ' + err.message, 'error' );
                } )
                .finally( function() {
                    switchBtn.textContent = '▶ Switch to Staging';
                    switchBtn.disabled    = false;
                } );
        } );
    }
} );

function stagebridge_get_selected_backup_ids() {
    return Array.prototype.slice.call( document.querySelectorAll( '.stagebridge-backup-check:checked' ) )
        .map( function( cb ) { return cb.value; } )
        .filter( Boolean );
}

function stagebridge_update_backup_bulk_state() {
    var selected = stagebridge_get_selected_backup_ids();
    var bulkBtn = document.getElementById( 'stagebridge-bulk-delete-backups' );
    var countEl = document.getElementById( 'stagebridge-bulk-selected-count' );
    var allBox  = document.getElementById( 'stagebridge-select-all-backups' );
    var boxes   = document.querySelectorAll( '.stagebridge-backup-check' );

    if ( bulkBtn ) bulkBtn.disabled = selected.length === 0;
    if ( countEl ) countEl.textContent = selected.length + ' selected';
    if ( allBox ) {
        allBox.checked = boxes.length > 0 && selected.length === boxes.length;
        allBox.indeterminate = selected.length > 0 && selected.length < boxes.length;
    }
}

function stagebridge_delete_selected_backups() {
    var ids = stagebridge_get_selected_backup_ids();
    if ( ! ids.length ) {
        stagebridge_notice( 'Select at least one backup to delete.', 'error' );
        return;
    }
    if ( ! confirm( 'Delete ' + ids.length + ' selected backup(s)? This cannot be undone.' ) ) return;

    var bulkBtn = document.getElementById( 'stagebridge-bulk-delete-backups' );
    if ( bulkBtn ) {
        bulkBtn.disabled = true;
        bulkBtn.textContent = 'Deleting...';
    }
    stagebridge_modal_show( 'Deleting selected backups...' );
    stagebridge_modal_set_phase( {
        current: 1,
        total: 2,
        label: 'Deleting backup files',
        labels: [ 'Deleting backup files', 'Updating backup list' ]
    } );
    stagebridge_modal_set_progress( 10, 'Deleting ' + ids.length + ' backup(s)...' );
    stagebridge_modal_append_log( stagebridge_time(), 'info', 'Deleting ' + ids.length + ' selected backup(s).' );

    stagebridge_post( {
        action: 'stagebridge_backup_delete_bulk',
        nonce: StageBridge.nonce,
        backup_ids: JSON.stringify( ids )
    } )
    .then( function( d ) {
        if ( d.success ) {
            var payload = ( d.data && d.data.data ) ? d.data.data : {};
            ( payload.deleted || [] ).forEach( function( id ) {
                var row = document.getElementById( 'stagebridge-backup-row-' + id );
                if ( row ) row.remove();
            } );
            stagebridge_modal_set_phase( {
                current: 2,
                total: 2,
                label: 'Updating backup list',
                labels: [ 'Deleting backup files', 'Updating backup list' ]
            }, true );
            stagebridge_modal_set_progress( 100, ( payload.deleted || [] ).length + ' backup(s) deleted.' );
            stagebridge_modal_append_log( stagebridge_time(), 'info', ( payload.deleted || [] ).length + ' backup(s) deleted.' );
            if ( payload.failed && payload.failed.length ) {
                stagebridge_modal_append_log( stagebridge_time(), 'warning', payload.failed.length + ' backup(s) could not be deleted.' );
                stagebridge_modal_set_state( 'error' );
            } else {
                stagebridge_modal_set_state( 'success' );
            }
            stagebridge_notice( ( d.data && d.data.message ) || 'Selected backups deleted.', payload.failed && payload.failed.length ? 'error' : 'success' );
        } else {
            stagebridge_modal_append_log( stagebridge_time(), 'error', ( d.data && d.data.message ) || 'Could not delete selected backups.' );
            stagebridge_modal_set_state( 'error' );
            stagebridge_notice( ( d.data && d.data.message ) || 'Could not delete selected backups.', 'error' );
        }
    } )
    .catch( function( err ) {
        stagebridge_modal_append_log( stagebridge_time(), 'error', 'Network error: ' + err.message );
        stagebridge_modal_set_state( 'error' );
        stagebridge_notice( 'Network error: ' + err.message, 'error' );
    } )
    .finally( function() {
        if ( bulkBtn ) {
            bulkBtn.textContent = 'Delete Selected';
        }
        stagebridge_update_backup_bulk_state();
    } );
}

/* ================================================================
   BACKUP SELECTOR
   Opens before every backup. Lets user pick which folders/files
   to include (file tree) and which DB tables to export.
   ================================================================ */

/* Selector state */
var stagebridge_sel = {
    backupType:     'full',
    backupSource:   'production',
    backupLabel:    '',
    /* File tree: key = rel path, value = 'checked'|'unchecked'|'mixed' */
    folderState:    {},
    /* Loaded dirs (prevents double-fetching) */
    loadedDirs:     {},
    /* DB tables: key = table name, value = true/false */
    tableState:     {},
    tablesLoaded:   false,
    tablesLoading:  false,
    treeExpanded:   false,
    previewContinue: null,
    previewTitle:   '',
    previewOperation: '',
    previewLoadingTitle: '',
    fileSelectionContext: '',
    preferenceContext: '',
    includeLargeFiles: false,
    largeFileSummary: null,
    largeTableSummary: null,
    automaticFileExclusions: [],
    rememberedExcludedPaths: [],
    largeFiles: [],
    automaticExcludedTables: [],
    rememberedExcludedTables: [],
    tableExclusionKinds: {},
    exclusionsReturnTab: 'files',
    filesReady: false,
    tablesReady: false,
    loadError: '',
    loadToken: 0,
};

function stagebridge_selector_is_ready() {
    var filesReady = stagebridge_sel.backupType === 'db' || stagebridge_sel.filesReady;
    var tablesReady = stagebridge_sel.backupType === 'files' || stagebridge_sel.tablesReady;
    return filesReady && tablesReady && ! stagebridge_sel.loadError;
}

function stagebridge_selector_update_readiness() {
    var ready = stagebridge_selector_is_ready();
    var startBtn = document.getElementById( 'stagebridge-sel-start' );
    var previewBtn = document.getElementById( 'stagebridge-sel-preview' );
    var exclusionsBtn = document.getElementById( 'stagebridge-sel-view-excluded' );

    [ startBtn, previewBtn ].forEach( function( button ) {
        if ( ! button ) return;
        button.disabled = ! ready;
        button.setAttribute( 'aria-disabled', ready ? 'false' : 'true' );
    } );
    if ( startBtn ) {
        startBtn.classList.toggle( 'stagebridge-button-waiting', ! ready && ! stagebridge_sel.loadError );
    }
    if ( exclusionsBtn ) {
        exclusionsBtn.disabled = ! ready;
        exclusionsBtn.setAttribute( 'aria-disabled', ready ? 'false' : 'true' );
    }
    stagebridge_selector_update_summary();
}

function stagebridge_selector_mark_load_error( message ) {
    stagebridge_sel.loadError = message || 'Could not load operation safety details.';
    stagebridge_selector_update_readiness();
}

/* ---- Open selector ---- */
function stagebridge_selector_open( type, source, label, onStart, context ) {
    var modal = document.getElementById( 'stagebridge-selector-modal' );
    if ( ! modal ) {
        stagebridge_notice( 'The StageBridge safety selector could not be loaded. Refresh the page before starting this operation.', 'error' );
        return;
    }

    stagebridge_sel.backupType   = type;
    stagebridge_sel.backupSource = source;
    stagebridge_sel.backupLabel  = label;
    stagebridge_sel.onStart      = typeof onStart === 'function' ? onStart : null;
    stagebridge_sel.folderState  = {};
    stagebridge_sel.loadedDirs   = {};
    stagebridge_sel.tableState   = {};
    stagebridge_sel.tablesLoaded = false;
    stagebridge_sel.tablesLoading = false;
    stagebridge_sel.treeExpanded = false;
    stagebridge_sel.previewContinue = null;
    stagebridge_sel.previewTitle = '';
    stagebridge_sel.previewOperation = '';
    stagebridge_sel.previewLoadingTitle = '';
    stagebridge_sel.fileSelectionContext = context || ( typeof onStart === 'function' ? '' : 'backup' );
    stagebridge_sel.preferenceContext = context || ( 'backup-' + source );
    stagebridge_sel.includeLargeFiles = false;
    stagebridge_sel.largeFileSummary = null;
    stagebridge_sel.largeTableSummary = null;
    stagebridge_sel.automaticFileExclusions = [];
    stagebridge_sel.rememberedExcludedPaths = [];
    stagebridge_sel.largeFiles = [];
    stagebridge_sel.automaticExcludedTables = [];
    stagebridge_sel.rememberedExcludedTables = [];
    stagebridge_sel.tableExclusionKinds = {};
    stagebridge_sel.exclusionsReturnTab = 'files';
    stagebridge_sel.filesReady = type === 'db';
    stagebridge_sel.tablesReady = type === 'files';
    stagebridge_sel.loadError = '';
    stagebridge_sel.loadToken++;
    var loadToken = stagebridge_sel.loadToken;

    // Reset title and button to backup defaults (clone overrides these after open).
    var selTitle = document.querySelector( '.stagebridge-sel-title' );
    var startBtnEl = document.getElementById( 'stagebridge-sel-start' );
    var treeWrap = document.querySelector( '.stagebridge-sel-tree-wrap' );
    var treeToggle = document.getElementById( 'stagebridge-sel-tree-toggle' );
    var sizeNote = document.getElementById( 'stagebridge-sel-size-note' );
    var previewBtnEl = document.getElementById( 'stagebridge-sel-preview' );
    var primaryOptions = document.getElementById( 'stagebridge-sel-primary-options' );
    var syncBackupOption = document.getElementById( 'stagebridge-sync-pre-backup-option' );
    var syncBackupInput = document.getElementById( 'stagebridge-sync-pre-backup' );
    var largeFilesOption = document.getElementById( 'stagebridge-large-files-option' );
    var largeFilesInput = document.getElementById( 'stagebridge-include-large-files' );
    var largeTablesOption = document.getElementById( 'stagebridge-large-tables-option' );
    var largeTablesInput = document.getElementById( 'stagebridge-include-large-tables' );
    var optionsPanel = document.getElementById( 'stagebridge-sel-options' );
    var advancedOptions = document.getElementById( 'stagebridge-sel-advanced-options' );
    if ( selTitle   ) selTitle.textContent   = 'Configure Backup';
    if ( startBtnEl ) startBtnEl.textContent = 'Start Backup \u2192';
    if ( previewBtnEl ) previewBtnEl.style.display = 'none';
    if ( primaryOptions ) primaryOptions.style.display = context === 'sync' ? '' : 'none';
    if ( syncBackupOption ) syncBackupOption.style.display = context === 'sync' ? '' : 'none';
    if ( syncBackupInput ) syncBackupInput.checked = true;
    if ( largeFilesOption ) largeFilesOption.style.display = 'none';
    if ( largeFilesInput ) largeFilesInput.checked = false;
    if ( largeTablesOption ) largeTablesOption.style.display = 'none';
    if ( largeTablesInput ) largeTablesInput.checked = false;
    if ( optionsPanel ) optionsPanel.style.display = '';
    if ( advancedOptions ) {
        advancedOptions.open = false;
        advancedOptions.style.display = 'none';
    }
    if ( treeWrap ) treeWrap.style.display = 'none';
    if ( treeToggle ) treeToggle.textContent = 'Show File Tree';
    if ( sizeNote ) sizeNote.textContent = type !== 'db' ? 'Calculating file size...' : '';
    stagebridge_selector_exit_preview();
    stagebridge_selector_update_readiness();

    // Show/hide tabs based on backup type.
    var tabFiles = document.querySelector( '.stagebridge-sel-tab[data-tab="files"]' );
    var tabDb    = document.querySelector( '.stagebridge-sel-tab[data-tab="db"]' );
    var panelFiles = document.getElementById( 'stagebridge-sel-files-panel' );
    var panelDb    = document.getElementById( 'stagebridge-sel-db-panel' );

    if ( type === 'db' ) {
        if ( tabFiles ) tabFiles.style.display = 'none';
        if ( tabDb ) tabDb.style.display = '';
        stagebridge_selector_show_tab( 'db' );
    } else if ( type === 'files' ) {
        if ( tabFiles ) tabFiles.style.display = '';
        if ( tabDb ) tabDb.style.display = 'none';
        stagebridge_selector_show_tab( 'files' );
    } else {
        if ( tabFiles ) tabFiles.style.display = '';
        if ( tabDb )    tabDb.style.display    = '';
        stagebridge_selector_show_tab( 'files' );
    }

    stagebridge_selector_update_summary();
    modal.style.display = 'flex';

    // Load root of file tree if files are included.
    if ( type !== 'db' ) {
        stagebridge_sel_load_dir( '', document.getElementById( 'stagebridge-sel-tree' ), true, loadToken );
    }

    // Pre-load DB tables in background.
    if ( type !== 'files' ) {
        stagebridge_sel_load_tables( loadToken );
    }
}

function stagebridge_selector_close() {
    var modal = document.getElementById( 'stagebridge-selector-modal' );
    if ( modal ) modal.style.display = 'none';
}

/* ---- Tab switching ---- */
function stagebridge_selector_show_tab( tab ) {
    var exclusionsPanel = document.getElementById( 'stagebridge-sel-exclusions-panel' );
    if ( exclusionsPanel ) exclusionsPanel.style.display = 'none';
    document.querySelectorAll( '.stagebridge-sel-tab' ).forEach( function( t ) {
        t.classList.toggle( 'active', t.getAttribute( 'data-tab' ) === tab );
    } );
    var fp = document.getElementById( 'stagebridge-sel-files-panel' );
    var dp = document.getElementById( 'stagebridge-sel-db-panel' );
    if ( fp ) fp.style.display = ( tab === 'files' ) ? '' : 'none';
    if ( dp ) dp.style.display = ( tab === 'db'    ) ? '' : 'none';
}

/* ---- File tree loading ---- */
function stagebridge_sel_load_dir( relPath, containerEl, isRoot, loadToken ) {
    loadToken = typeof loadToken === 'number' ? loadToken : stagebridge_sel.loadToken;
    if ( ! containerEl ) {
        if ( isRoot ) stagebridge_selector_mark_load_error( 'The file safety selector could not be prepared. Refresh the page and try again.' );
        return;
    }
    if ( stagebridge_sel.loadedDirs[ relPath || '/' ] ) return;
    stagebridge_sel.loadedDirs[ relPath || '/' ] = true;

    if ( isRoot ) {
        containerEl.innerHTML = '<div class="stagebridge-sel-loading">&#8987; Loading...</div>';
    }

        stagebridge_post( {
            action: 'stagebridge_get_file_tree',
            nonce: StageBridge.nonce,
            path: relPath,
            source: stagebridge_sel.backupSource,
            context: stagebridge_sel.fileSelectionContext,
            preference_context: stagebridge_sel.preferenceContext
        } )
        .then( function( data ) {
            if ( loadToken !== stagebridge_sel.loadToken ) return;
            if ( ! data.success ) throw new Error( 'Tree load failed.' );
            if ( isRoot ) containerEl.innerHTML = '';
            if ( isRoot ) {
                stagebridge_sel.rememberedExcludedPaths = ( data.data.remembered_excluded_paths || [] ).slice();
                stagebridge_sel.rememberedExcludedPaths.forEach( function( path ) {
                    stagebridge_sel.folderState[path] = false;
                } );
                stagebridge_sel.automaticFileExclusions = ( ( data.data.summary || {} ).automatic_exclusions || [] ).slice();
                stagebridge_sel.largeFiles = ( ( data.data.summary || {} ).large_files || [] ).slice();
            }
            stagebridge_sel_render_items( data.data.items, containerEl, relPath );
            if ( isRoot ) {
                stagebridge_sel_update_file_summary( data.data.summary );
                stagebridge_sel.filesReady = true;
                stagebridge_selector_update_readiness();
            }
            stagebridge_selector_update_counts();
        } )
        .catch( function( err ) {
            if ( loadToken !== stagebridge_sel.loadToken ) return;
            containerEl.innerHTML = '<div class="stagebridge-sel-error">Error loading: ' + err.message + '</div>';
            if ( isRoot ) {
                stagebridge_selector_mark_load_error( 'File details could not be loaded. Close this window and try again.' );
            }
        } );
}

function stagebridge_sel_update_file_summary( summary ) {
    var note = document.getElementById( 'stagebridge-sel-size-note' );
    if ( ! note ) return;
    if ( ! summary ) {
        note.textContent = 'File tree is collapsed. Expand it only if you need to exclude specific folders.';
        return;
    }
    var count = Number( summary.file_count || 0 ).toLocaleString();
    var size  = summary.total_size_formatted || '';
    note.textContent = 'Estimated selected source size: ' + size + ' across ' + count + ' files. File tree is collapsed by default.';
    stagebridge_sel.largeFileSummary = summary;

    var option = document.getElementById( 'stagebridge-large-files-option' );
    var label = document.getElementById( 'stagebridge-large-files-label' );
    var largeNote = document.getElementById( 'stagebridge-large-files-note' );
    var operationContext = [ 'backup', 'clone', 'sync', 'push' ].indexOf( stagebridge_sel.fileSelectionContext ) !== -1;
    var largeCount = Number( summary.large_file_count || 0 );
    if ( option ) option.style.display = operationContext && largeCount > 0 ? '' : 'none';
    if ( label && largeCount > 0 ) {
        label.textContent = 'Include ' + largeCount + ' large file(s) (' +
            ( summary.large_file_size_formatted || stagebridge_fmt_size( summary.large_file_size || 0 ) ) +
            ', ' + ( summary.large_file_threshold_formatted || 'the safety limit' ) + ' or larger)';
    }
    if ( largeNote && largeCount > 0 ) {
        var examples = ( summary.large_file_examples || [] ).slice( 0, 3 ).map( function( file ) {
            return file.path;
        } );
        largeNote.textContent = 'Omitted by default to protect the server' +
            ( examples.length ? ': ' + examples.join( ', ' ) + ( largeCount > examples.length ? ', and more.' : '.' ) : '.' );
    }
    stagebridge_selector_update_advanced_options();
}

function stagebridge_selector_update_advanced_options() {
    var details = document.getElementById( 'stagebridge-sel-advanced-options' );
    var summary = document.getElementById( 'stagebridge-sel-advanced-summary' );
    var fileCount = Number( ( stagebridge_sel.largeFileSummary || {} ).large_file_count || 0 );
    var tableCount = Number( ( stagebridge_sel.largeTableSummary || {} ).count || 0 );
    var parts = [];

    if ( fileCount > 0 ) parts.push( fileCount + ' large file' + ( fileCount === 1 ? '' : 's' ) );
    if ( tableCount > 0 ) parts.push( tableCount + ' large table' + ( tableCount === 1 ? '' : 's' ) );
    if ( details ) details.style.display = parts.length ? '' : 'none';
    if ( summary ) summary.textContent = parts.length ? parts.join( ' \u00b7 ' ) + ' omitted' : '';
}

function stagebridge_sel_toggle_tree() {
    var treeWrap = document.querySelector( '.stagebridge-sel-tree-wrap' );
    var btn = document.getElementById( 'stagebridge-sel-tree-toggle' );
    if ( ! treeWrap || ! btn ) return;

    stagebridge_sel.treeExpanded = ! stagebridge_sel.treeExpanded;
    treeWrap.style.display = stagebridge_sel.treeExpanded ? '' : 'none';
    btn.textContent = stagebridge_sel.treeExpanded ? 'Hide File Tree' : 'Show File Tree';
}

function stagebridge_sel_render_items( items, containerEl, parentRel ) {
    items.forEach( function( item ) {
        // default_checked comes from the server: false for non-WP root dirs,
        // backups folder, staging folder, and .zip files anywhere.
        var serverDefault = item.default_checked !== false;
        var isChecked     = stagebridge_sel_is_checked( item.rel, item.type, serverDefault );
        var includeLargeFiles = !! ( document.getElementById( 'stagebridge-include-large-files' ) && document.getElementById( 'stagebridge-include-large-files' ).checked );
        var omittedBySizePolicy = !! item.is_large && ! includeLargeFiles;
        var automaticExcluded = !! item.automatic_excluded;
        var rememberedExcluded = !! item.remembered_excluded;

        // Pre-populate folderState so excluded paths are collected even
        // if the user never touches the checkbox.
        if ( rememberedExcluded && ! omittedBySizePolicy && ! automaticExcluded && ! ( item.rel in stagebridge_sel.folderState ) ) {
            stagebridge_sel.folderState[ item.rel ] = false;
        }

        var row = document.createElement( 'div' );
        row.className = 'stagebridge-sel-row stagebridge-sel-row-' + item.type;
        row.setAttribute( 'data-rel', item.rel );
        row.setAttribute( 'data-type', item.type );

        var cb = document.createElement( 'input' );
        cb.type      = 'checkbox';
        cb.checked   = isChecked && ! omittedBySizePolicy;
        cb.disabled  = omittedBySizePolicy || automaticExcluded;
        cb.className = 'stagebridge-sel-cb';
        cb.setAttribute( 'data-rel', item.rel );
        cb.setAttribute( 'data-type', item.type );
        if ( item.is_large ) cb.setAttribute( 'data-large-file', '1' );
        if ( automaticExcluded ) cb.setAttribute( 'data-automatic-exclusion', '1' );
        if ( automaticExcluded ) cb.title = 'Excluded automatically by a StageBridge safety rule.';

        var icon = document.createElement( 'span' );
        icon.className   = 'stagebridge-sel-icon';
        icon.textContent = item.type === 'dir' ? '📁' : '📄';

        var name = document.createElement( 'span' );
        name.className   = 'stagebridge-sel-name';
        name.textContent = item.name;
        // Grey out items that are unchecked by default so they stand out visually.
        if ( ! isChecked || omittedBySizePolicy ) name.style.opacity = '0.45';

        var meta = document.createElement( 'span' );
        meta.className = 'stagebridge-sel-meta';
        if ( item.type === 'dir' && item.child_count > 0 ) {
            meta.textContent = item.child_count + ' item' + ( item.child_count !== 1 ? 's' : '' );
        } else if ( item.type === 'file' && item.size ) {
            meta.textContent = stagebridge_fmt_size( item.size );
        }
        if ( item.type === 'file' && item.is_large ) {
            meta.textContent += automaticExcluded
                ? ' · Large file'
                : ( includeLargeFiles ? ' · Large file included' : ' · Omitted by size policy' );
            meta.classList.add( 'stagebridge-sel-large-file' );
        }
        if ( automaticExcluded ) {
            meta.textContent += ' · Automatic safety exclusion';
        } else if ( rememberedExcluded ) {
            meta.textContent += ' · Remembered exclusion';
        }

        row.appendChild( cb );
        row.appendChild( icon );
        row.appendChild( name );
        row.appendChild( meta );

        // Expandable dirs.
        var childWrap = null;
        if ( item.type === 'dir' && item.has_children ) {
            var expander = document.createElement( 'span' );
            expander.className   = 'stagebridge-sel-exp';
            expander.textContent = '▶';
            row.insertBefore( expander, cb );

            childWrap = document.createElement( 'div' );
            childWrap.className    = 'stagebridge-sel-children';
            childWrap.style.display = 'none';

            expander.addEventListener( 'click', function( e ) {
                e.stopPropagation();
                var open = childWrap.style.display !== 'none';
                childWrap.style.display = open ? 'none' : '';
                expander.textContent    = open ? '▶' : '▼';
                if ( ! open && ! stagebridge_sel.loadedDirs[ item.rel ] ) {
                    stagebridge_sel_load_dir( item.rel, childWrap, false, stagebridge_sel.loadToken );
                }
            } );
        } else {
            var spacer = document.createElement( 'span' );
            spacer.className = 'stagebridge-sel-exp-spacer';
            row.insertBefore( spacer, cb );
        }

        // Checkbox change — update folderState and propagate to visible children.
        cb.addEventListener( 'change', function() {
            if ( cb.checked ) {
                delete stagebridge_sel.folderState[ item.rel ];
            } else {
                stagebridge_sel.folderState[ item.rel ] = cb.checked;
            }
            // Update visual opacity.
            name.style.opacity = cb.checked ? '1' : '0.45';
            stagebridge_sel_set_state( item.rel, item.type, cb.checked );
            stagebridge_selector_update_counts();
        } );

        containerEl.appendChild( row );
        if ( childWrap ) containerEl.appendChild( childWrap );
    } );
}

function stagebridge_sel_update_large_file_rows() {
    var includeInput = document.getElementById( 'stagebridge-include-large-files' );
    var includeLargeFiles = !! ( includeInput && includeInput.checked );

    document.querySelectorAll( '.stagebridge-sel-cb[data-large-file="1"]' ).forEach( function( cb ) {
        var rel = cb.getAttribute( 'data-rel' ) || '';
        var type = cb.getAttribute( 'data-type' ) || 'file';
        var row = cb.closest( '.stagebridge-sel-row' );
        var name = row ? row.querySelector( '.stagebridge-sel-name' ) : null;
        var meta = row ? row.querySelector( '.stagebridge-sel-meta' ) : null;

        var automaticExcluded = cb.getAttribute( 'data-automatic-exclusion' ) === '1';
        cb.disabled = automaticExcluded || ! includeLargeFiles;
        cb.checked = automaticExcluded
            ? false
            : (
                includeLargeFiles
                    ? stagebridge_sel_is_checked( rel, type, true )
                    : false
            );
        if ( name ) name.style.opacity = cb.checked ? '1' : '0.45';
        if ( meta ) {
            meta.textContent = meta.textContent.replace( / · (Large file included|Omitted by size policy|Large file)/g, '' ) +
                (
                    automaticExcluded
                        ? ' · Large file'
                        : ( includeLargeFiles ? ' · Large file included' : ' · Omitted by size policy' )
                );
        }
    } );
    stagebridge_selector_update_counts();
}

function stagebridge_sel_update_large_table_rows() {
    var includeInput = document.getElementById( 'stagebridge-include-large-tables' );
    var includeLargeTables = !! ( includeInput && includeInput.checked );

    document.querySelectorAll( '.stagebridge-sel-table-cb[data-large-table="1"]' ).forEach( function( cb ) {
        var table = cb.getAttribute( 'data-table' ) || '';
        var baseDefault = cb.getAttribute( 'data-base-default' ) === '1';
        var row = cb.closest( 'tr' );
        var note = row ? row.querySelector( '.stagebridge-sel-table-note' ) : null;

        cb.disabled = ! includeLargeTables;
        cb.checked = includeLargeTables ? baseDefault : false;
        stagebridge_sel.tableState[ table ] = cb.checked;
        if ( note ) {
            note.textContent = includeLargeTables
                ? ( baseDefault ? 'large table included' : 'remembered exclusion' )
                : 'large table omitted';
        }
    } );
    stagebridge_selector_update_counts();
}

function stagebridge_sel_is_checked( rel, type, serverDefault ) {
    // Server has already told us this should be off by default.
    if ( serverDefault === false ) return false;

    // .zip files are always excluded regardless of server flag
    // (catches zips inside subdirs that weren't tagged at root scan time).
    if ( type === 'file' ) {
        var ext = rel.split( '.' ).pop().toLowerCase();
        if ( ext === 'zip' ) return false;
    }

    // If a parent folder has been explicitly unchecked, inherit that.
    var parts = rel.split( '/' );
    for ( var i = 1; i <= parts.length; i++ ) {
        var ancestor = parts.slice( 0, i ).join( '/' );
        if ( stagebridge_sel.folderState[ ancestor ] === false ) return false;
    }
    return true;
}

function stagebridge_sel_set_state( rel, type, checked ) {
    if ( checked ) {
        delete stagebridge_sel.folderState[ rel ];
    } else {
        stagebridge_sel.folderState[ rel ] = false;
    }

    if ( type === 'dir' ) {
        // Propagate to all visible child checkboxes.
        document.querySelectorAll( '.stagebridge-sel-cb[data-rel]' ).forEach( function( childCb ) {
            var childRel = childCb.getAttribute( 'data-rel' );
            if ( childRel.indexOf( rel + '/' ) === 0 ) {
                childCb.checked = checked;
                if ( checked ) {
                    delete stagebridge_sel.folderState[ childRel ];
                } else {
                    stagebridge_sel.folderState[ childRel ] = false;
                }
            }
        } );
    }
}

/* Build the excluded_paths array from unchecked folders */
function stagebridge_sel_get_excluded_paths() {
    var excluded = [];
    Object.keys( stagebridge_sel.folderState ).forEach( function( rel ) {
        if ( stagebridge_sel.folderState[ rel ] === false ) {
            // Only add if no ancestor is already excluded (avoid redundancy).
            var parts    = rel.split( '/' );
            var redundant = false;
            for ( var i = 1; i < parts.length; i++ ) {
                var ancestor = parts.slice( 0, i ).join( '/' );
                if ( stagebridge_sel.folderState[ ancestor ] === false ) { redundant = true; break; }
            }
            if ( ! redundant ) excluded.push( rel );
        }
    } );
    return excluded;
}

/* ---- DB table loading ---- */
function stagebridge_sel_load_tables( loadToken ) {
    loadToken = typeof loadToken === 'number' ? loadToken : stagebridge_sel.loadToken;
    if ( stagebridge_sel.tablesLoaded || stagebridge_sel.tablesLoading ) return;
    var tbody = document.querySelector( '#stagebridge-sel-table-list tbody' );
    if ( ! tbody ) {
        stagebridge_selector_mark_load_error( 'The database safety selector could not be prepared. Refresh the page and try again.' );
        return;
    }
    stagebridge_sel.tablesLoading = true;

    stagebridge_post( {
        action: 'stagebridge_get_db_tables',
        nonce: StageBridge.nonce,
        source: stagebridge_sel.backupSource,
        preference_context: stagebridge_sel.preferenceContext
    } )
        .then( function( data ) {
            if ( loadToken !== stagebridge_sel.loadToken ) return;
            if ( ! data.success ) throw new Error( 'Table load failed.' );
            stagebridge_sel.tablesLoaded = true;
            stagebridge_sel.tablesLoading = false;
            var tables = data.data.tables;
            stagebridge_sel.largeTableSummary = {
                count: Number( data.data.large_table_count || 0 ),
                size: Number( data.data.large_table_size || 0 ),
                threshold: Number( data.data.large_table_threshold || 0 )
            };
            stagebridge_sel.automaticExcludedTables = ( data.data.automatic_excluded_tables || [] ).slice();
            stagebridge_sel.rememberedExcludedTables = ( data.data.remembered_excluded_tables || [] ).slice();
            var largeTablesOption = document.getElementById( 'stagebridge-large-tables-option' );
            var largeTablesLabel = document.getElementById( 'stagebridge-large-tables-label' );
            var largeTablesNote = document.getElementById( 'stagebridge-large-tables-note' );
            if ( largeTablesOption ) {
                largeTablesOption.style.display = stagebridge_sel.largeTableSummary.count > 0 ? '' : 'none';
            }
            if ( largeTablesLabel && stagebridge_sel.largeTableSummary.count > 0 ) {
                largeTablesLabel.textContent = 'Include ' + stagebridge_sel.largeTableSummary.count +
                    ' large table(s) (' + stagebridge_fmt_size( stagebridge_sel.largeTableSummary.size ) +
                    ', ' + stagebridge_fmt_size( stagebridge_sel.largeTableSummary.threshold ) + ' or larger)';
            }
            if ( largeTablesNote && stagebridge_sel.largeTableSummary.count > 0 ) {
                largeTablesNote.textContent = 'Unchecked by default to reduce database load and timeout risk.';
            }
            stagebridge_selector_update_advanced_options();
            tbody.innerHTML = '';

            tables.forEach( function( t ) {
                var selectedByDefault = t.default_selected !== false;
                var baseDefaultSelected = t.base_default_selected !== false;
                var includeLargeTables = !! ( document.getElementById( 'stagebridge-include-large-tables' ) && document.getElementById( 'stagebridge-include-large-tables' ).checked );
                var omittedBySizePolicy = !! t.is_large && ! t.is_essential && ! includeLargeTables;
                if ( omittedBySizePolicy ) selectedByDefault = false;
                stagebridge_sel.tableState[ t.name ] = selectedByDefault;
                stagebridge_sel.tableExclusionKinds[t.name] = {
                    automatic: !! t.automatic_excluded,
                    remembered: !! t.remembered_excluded,
                    large: !! t.is_large && ! t.is_essential
                };

                var tr = document.createElement( 'tr' );
                tr.setAttribute( 'data-table', t.name );
                if ( ! selectedByDefault ) tr.classList.add( 'stagebridge-sel-table-default-excluded' );

                var tdCb   = document.createElement( 'td' );
                var cb     = document.createElement( 'input' );
                cb.type    = 'checkbox';
                cb.checked = selectedByDefault;
                cb.disabled = omittedBySizePolicy;
                cb.className = 'stagebridge-sel-table-cb';
                cb.setAttribute( 'data-table', t.name );
                cb.setAttribute( 'data-base-default', baseDefaultSelected ? '1' : '0' );
                if ( t.is_large && ! t.is_essential ) cb.setAttribute( 'data-large-table', '1' );
                cb.addEventListener( 'change', function() {
                    stagebridge_sel.tableState[ t.name ] = cb.checked;
                    stagebridge_selector_update_counts();
                } );
                tdCb.appendChild( cb );

                var tdName = document.createElement( 'td' );
                tdName.textContent = t.name;
                tdName.style.fontFamily = 'monospace';
                if ( ! selectedByDefault || ( t.is_large && t.is_essential ) ) {
                    var note = document.createElement( 'span' );
                    note.className = 'stagebridge-sel-table-note';
                    note.textContent = t.is_large && t.is_essential
                        ? 'core WordPress table · kept despite size'
                        : (
                            t.is_large
                                ? 'large table omitted'
                                : ( t.remembered_excluded ? 'remembered exclusion' : 'operational log/cache' )
                        );
                    tdName.appendChild( note );
                }

                var tdRows = document.createElement( 'td' );
                tdRows.textContent = t.rows.toLocaleString();
                tdRows.style.textAlign = 'right';

                var tdSize = document.createElement( 'td' );
                tdSize.textContent = stagebridge_fmt_size( t.size );
                tdSize.style.textAlign = 'right';

                tr.appendChild( tdCb );
                tr.appendChild( tdName );
                tr.appendChild( tdRows );
                tr.appendChild( tdSize );
                tbody.appendChild( tr );
            } );

            stagebridge_selector_update_counts();
            stagebridge_sel.tablesReady = true;
            stagebridge_selector_update_readiness();
        } )
        .catch( function( err ) {
            if ( loadToken !== stagebridge_sel.loadToken ) return;
            stagebridge_sel.tablesLoading = false;
            if ( tbody ) tbody.innerHTML = '<tr><td colspan="4" class="stagebridge-sel-error">Error: ' + err.message + '</td></tr>';
            stagebridge_selector_mark_load_error( 'Database table details could not be loaded. Close this window and try again.' );
        } );
}

/* ---- Counts and summary ---- */
function stagebridge_selector_update_counts() {
    // Files count = unchecked files/folders count.
    var excludedCount = Object.values( stagebridge_sel.folderState ).filter( function(v){ return v === false; } ).length;
    var largeOmitted = ! ( document.getElementById( 'stagebridge-include-large-files' ) && document.getElementById( 'stagebridge-include-large-files' ).checked )
        ? Number( ( stagebridge_sel.largeFileSummary || {} ).large_file_count || 0 )
        : 0;
    var filesBadge    = document.getElementById( 'stagebridge-sel-files-badge' );
    if ( filesBadge ) filesBadge.textContent = ( excludedCount + largeOmitted ) > 0 ? ( excludedCount + largeOmitted ) + ' omitted' : '';

    // Tables count.
    var totalTables    = Object.keys( stagebridge_sel.tableState ).length;
    var selectedTables = Object.values( stagebridge_sel.tableState ).filter( Boolean ).length;
    var dbBadge  = document.getElementById( 'stagebridge-sel-db-badge' );
    if ( dbBadge ) dbBadge.textContent = totalTables > 0 ? selectedTables + '/' + totalTables : '';

    stagebridge_selector_update_summary();
}

function stagebridge_selector_update_summary() {
    var el = document.getElementById( 'stagebridge-sel-summary' );
    if ( ! el ) return;
    if ( stagebridge_sel.loadError ) {
        el.textContent = stagebridge_sel.loadError;
        return;
    }
    if ( ! stagebridge_selector_is_ready() ) {
        var waiting = [];
        if ( stagebridge_sel.backupType !== 'db' && ! stagebridge_sel.filesReady ) waiting.push( 'files and size limits' );
        if ( stagebridge_sel.backupType !== 'files' && ! stagebridge_sel.tablesReady ) waiting.push( 'database tables and size limits' );
        el.textContent = 'Loading ' + waiting.join( ' and ' ) + '...';
        return;
    }
    var parts = [];
    var type  = stagebridge_sel.backupType;
    if ( type !== 'db' ) {
        var excl = Object.values( stagebridge_sel.folderState ).filter( function(v){ return v === false; } ).length;
        var largeOmitted = ! ( document.getElementById( 'stagebridge-include-large-files' ) && document.getElementById( 'stagebridge-include-large-files' ).checked )
            ? Number( ( stagebridge_sel.largeFileSummary || {} ).large_file_count || 0 )
            : 0;
        if ( excl > 0 ) parts.push( excl + ' item(s) excluded' );
        if ( largeOmitted > 0 ) parts.push( largeOmitted + ' large file(s) omitted' );
        if ( 0 === excl && 0 === largeOmitted ) parts.push( 'All files' );
    }
    if ( type !== 'files' ) {
        var total = Object.keys( stagebridge_sel.tableState ).length;
        var sel   = Object.values( stagebridge_sel.tableState ).filter( Boolean ).length;
        parts.push( total > 0 ? sel + '/' + total + ' tables' : 'All tables' );
        var omittedLargeTables = ! ( document.getElementById( 'stagebridge-include-large-tables' ) && document.getElementById( 'stagebridge-include-large-tables' ).checked )
            ? Number( ( stagebridge_sel.largeTableSummary || {} ).count || 0 )
            : 0;
        if ( omittedLargeTables > 0 ) parts.push( omittedLargeTables + ' large table(s) omitted' );
    }
    el.textContent = parts.join( ' · ' );
}

/* ---- Select all / none helpers ---- */
function stagebridge_sel_files_select_all( checked ) {
    document.querySelectorAll( '.stagebridge-sel-cb' ).forEach( function( cb ) {
        if ( cb.disabled ) {
            cb.checked = false;
            return;
        }
        cb.checked = checked;
        if ( checked ) delete stagebridge_sel.folderState[ cb.getAttribute( 'data-rel' ) ];
        else stagebridge_sel.folderState[ cb.getAttribute( 'data-rel' ) ] = false;
    } );
    if ( checked ) stagebridge_sel.folderState = {};
    stagebridge_selector_update_counts();
}

function stagebridge_sel_tables_select_all( checked ) {
    document.querySelectorAll( '.stagebridge-sel-table-cb' ).forEach( function( cb ) {
        if ( cb.disabled ) {
            cb.checked = false;
            stagebridge_sel.tableState[ cb.getAttribute( 'data-table' ) ] = false;
            return;
        }
        cb.checked = checked;
        stagebridge_sel.tableState[ cb.getAttribute( 'data-table' ) ] = checked;
    } );
    stagebridge_selector_update_counts();
}

function stagebridge_selector_get_selection() {
    var excludedPaths = ( stagebridge_sel.backupType !== 'db' )
        ? stagebridge_sel_get_excluded_paths()
        : [];

    var selectedTables = null;
    if ( stagebridge_sel.backupType !== 'files' && stagebridge_sel.tablesLoaded ) {
        selectedTables = Object.keys( stagebridge_sel.tableState ).filter( function( k ) {
            return stagebridge_sel.tableState[k];
        } );
    }

    return {
        excludedPaths:  excludedPaths,
        selectedTables: selectedTables,
        includeLargeFiles: !! ( document.getElementById( 'stagebridge-include-large-files' ) && document.getElementById( 'stagebridge-include-large-files' ).checked ),
        includeLargeTables: !! ( document.getElementById( 'stagebridge-include-large-tables' ) && document.getElementById( 'stagebridge-include-large-tables' ).checked ),
    };
}

function stagebridge_selector_save_preferences( selection, reset ) {
    return stagebridge_post( {
        action: 'stagebridge_save_selection_preferences',
        nonce: StageBridge.nonce,
        preference_context: stagebridge_sel.preferenceContext,
        source: stagebridge_sel.backupSource,
        excluded_paths: JSON.stringify( reset ? [] : ( selection.excludedPaths || [] ) ),
        selected_tables: reset || selection.selectedTables === null ? '' : JSON.stringify( selection.selectedTables ),
        include_large_tables: ! reset && selection.includeLargeTables ? 1 : 0,
        reset: reset ? 1 : 0
    }, { retries: 1, silent: true } );
}

function stagebridge_selector_reload_choices() {
    stagebridge_sel.folderState = {};
    stagebridge_sel.loadedDirs = {};
    stagebridge_sel.tableState = {};
    stagebridge_sel.tablesLoaded = false;
    stagebridge_sel.tablesLoading = false;
    stagebridge_sel.largeFileSummary = null;
    stagebridge_sel.largeTableSummary = null;
    stagebridge_sel.automaticFileExclusions = [];
    stagebridge_sel.rememberedExcludedPaths = [];
    stagebridge_sel.largeFiles = [];
    stagebridge_sel.automaticExcludedTables = [];
    stagebridge_sel.rememberedExcludedTables = [];
    stagebridge_sel.tableExclusionKinds = {};
    stagebridge_sel.filesReady = stagebridge_sel.backupType === 'db';
    stagebridge_sel.tablesReady = stagebridge_sel.backupType === 'files';
    stagebridge_sel.loadError = '';
    stagebridge_sel.loadToken++;
    var loadToken = stagebridge_sel.loadToken;
    var advancedOptions = document.getElementById( 'stagebridge-sel-advanced-options' );
    if ( advancedOptions ) {
        advancedOptions.open = false;
        advancedOptions.style.display = 'none';
    }
    stagebridge_selector_update_readiness();

    var tree = document.getElementById( 'stagebridge-sel-tree' );
    var tbody = document.querySelector( '#stagebridge-sel-table-list tbody' );
    if ( tree && stagebridge_sel.backupType !== 'db' ) {
        stagebridge_sel_load_dir( '', tree, true, loadToken );
    }
    if ( tbody ) {
        tbody.innerHTML = '<tr><td colspan="4" class="stagebridge-sel-loading">&#8987; Loading tables...</td></tr>';
    }
    if ( stagebridge_sel.backupType !== 'files' ) {
        stagebridge_sel_load_tables( loadToken );
    }
}

/* ---- Format bytes ---- */
function stagebridge_fmt_size( bytes ) {
    if ( ! bytes ) return '';
    var units = [ 'B', 'KB', 'MB', 'GB' ];
    var i = 0;
    while ( bytes >= 1024 && i < units.length - 1 ) { bytes /= 1024; i++; }
    return Math.round( bytes * 10 ) / 10 + ' ' + units[i];
}

function stagebridge_selector_append_exclusion_group( container, title, items ) {
    if ( ! container || ! items.length ) return;

    var heading = document.createElement( 'h5' );
    heading.textContent = title;
    container.appendChild( heading );

    var list = document.createElement( 'ul' );
    items.forEach( function( item ) {
        var row = document.createElement( 'li' );
        row.textContent = typeof item === 'string' ? item : ( item.label || '' );
        if ( typeof item === 'object' && item.note ) {
            var note = document.createElement( 'small' );
            note.textContent = item.note;
            row.appendChild( note );
        }
        list.appendChild( row );
    } );
    container.appendChild( list );
}

function stagebridge_selector_show_exclusions() {
    if ( ! stagebridge_selector_is_ready() ) return;

    var activeTab = document.querySelector( '.stagebridge-sel-tab.active' );
    stagebridge_sel.exclusionsReturnTab = activeTab ? activeTab.getAttribute( 'data-tab' ) : 'files';

    var tabs = document.getElementById( 'stagebridge-sel-tabs' );
    var filesPanel = document.getElementById( 'stagebridge-sel-files-panel' );
    var dbPanel = document.getElementById( 'stagebridge-sel-db-panel' );
    var previewPanel = document.getElementById( 'stagebridge-sel-preview-panel' );
    var panel = document.getElementById( 'stagebridge-sel-exclusions-panel' );
    var optionsPanel = document.getElementById( 'stagebridge-sel-options' );
    var filesContainer = document.getElementById( 'stagebridge-sel-excluded-files' );
    var tablesContainer = document.getElementById( 'stagebridge-sel-excluded-tables' );

    if ( ! panel || ! filesContainer || ! tablesContainer ) return;
    if ( tabs ) tabs.style.display = 'none';
    if ( filesPanel ) filesPanel.style.display = 'none';
    if ( dbPanel ) dbPanel.style.display = 'none';
    if ( previewPanel ) previewPanel.style.display = 'none';
    if ( optionsPanel ) optionsPanel.style.display = 'none';

    filesContainer.textContent = '';
    tablesContainer.textContent = '';

    var userPaths = stagebridge_sel_get_excluded_paths();
    var automaticRules = Array.from( new Set( stagebridge_sel.automaticFileExclusions || [] ) ).sort();
    var includeLargeFiles = !! ( document.getElementById( 'stagebridge-include-large-files' ) && document.getElementById( 'stagebridge-include-large-files' ).checked );
    var largeFiles = includeLargeFiles
        ? []
        : ( stagebridge_sel.largeFiles || [] ).map( function( file ) {
            return {
                label: file.path,
                note: stagebridge_fmt_size( file.size || 0 ) + ' · exceeds the configured file limit'
            };
        } );

    stagebridge_selector_append_exclusion_group( filesContainer, 'Your remembered choices', userPaths.sort() );
    stagebridge_selector_append_exclusion_group( filesContainer, 'Automatic and configured rules', automaticRules );
    stagebridge_selector_append_exclusion_group( filesContainer, 'Large files omitted for this operation', largeFiles );
    if ( ! filesContainer.children.length ) {
        filesContainer.textContent = 'No files or folders are excluded.';
    }

    var tableGroups = {
        remembered: [],
        automatic: [],
        large: [],
        current: []
    };
    Object.keys( stagebridge_sel.tableState ).sort().forEach( function( table ) {
        if ( stagebridge_sel.tableState[table] ) return;
        var kind = stagebridge_sel.tableExclusionKinds[table] || {};
        if ( kind.remembered ) {
            tableGroups.remembered.push( table );
        } else if ( kind.large ) {
            tableGroups.large.push( table );
        } else if ( kind.automatic ) {
            tableGroups.automatic.push( table );
        } else {
            tableGroups.current.push( table );
        }
    } );

    stagebridge_selector_append_exclusion_group( tablesContainer, 'Your remembered choices', tableGroups.remembered );
    stagebridge_selector_append_exclusion_group( tablesContainer, 'Automatic operational tables', tableGroups.automatic );
    stagebridge_selector_append_exclusion_group( tablesContainer, 'Large tables omitted for this operation', tableGroups.large );
    stagebridge_selector_append_exclusion_group( tablesContainer, 'Unchecked for this operation', tableGroups.current );
    if ( ! tablesContainer.children.length ) {
        tablesContainer.textContent = 'No database tables are excluded.';
    }

    panel.style.display = 'flex';
}

function stagebridge_selector_hide_exclusions() {
    var tabs = document.getElementById( 'stagebridge-sel-tabs' );
    var panel = document.getElementById( 'stagebridge-sel-exclusions-panel' );
    var optionsPanel = document.getElementById( 'stagebridge-sel-options' );
    if ( panel ) panel.style.display = 'none';
    if ( tabs ) tabs.style.display = '';
    if ( optionsPanel ) optionsPanel.style.display = '';
    stagebridge_selector_show_tab( stagebridge_sel.exclusionsReturnTab || 'files' );
}

/* ---- Wire up selector buttons after DOM ready ---- */
document.addEventListener( 'DOMContentLoaded', function() {

    /* Tab clicks */
    document.querySelectorAll( '.stagebridge-sel-tab' ).forEach( function( tab ) {
        tab.addEventListener( 'click', function() {
            var t = tab.getAttribute( 'data-tab' );
            stagebridge_selector_show_tab( t );
            if ( t === 'db' && ! stagebridge_sel.tablesLoaded ) stagebridge_sel_load_tables();
        } );
    } );

    /* Close / cancel */
    var closeX  = document.getElementById( 'stagebridge-sel-close-x' );
    var cancelBtn = document.getElementById( 'stagebridge-sel-cancel' );
    if ( closeX   ) closeX.addEventListener(   'click', stagebridge_selector_close );
    if ( cancelBtn ) cancelBtn.addEventListener( 'click', stagebridge_selector_close );
    var viewExcluded = document.getElementById( 'stagebridge-sel-view-excluded' );
    var exclusionsBack = document.getElementById( 'stagebridge-sel-exclusions-back' );
    if ( viewExcluded ) viewExcluded.addEventListener( 'click', stagebridge_selector_show_exclusions );
    if ( exclusionsBack ) exclusionsBack.addEventListener( 'click', stagebridge_selector_hide_exclusions );

    var previewBack = document.getElementById( 'stagebridge-sel-preview-back' );
    var previewBtn = document.getElementById( 'stagebridge-sel-preview' );
    var previewContinue = document.getElementById( 'stagebridge-sel-preview-continue' );
    if ( previewBack ) {
        previewBack.addEventListener( 'click', function() {
            stagebridge_selector_exit_preview();
        } );
    }
    if ( previewBtn ) {
        previewBtn.addEventListener( 'click', function() {
            if ( ! stagebridge_selector_is_ready() ) {
                stagebridge_notice( stagebridge_sel.loadError || 'Wait for file and database safety details to finish loading.', 'warning' );
                return;
            }
            if ( ! stagebridge_sel.previewOperation ) return;
            var selection = stagebridge_selector_get_selection();
            stagebridge_selector_show_preview_loading( stagebridge_sel.previewLoadingTitle || 'Preparing Preview' );
            stagebridge_preview_operation(
                stagebridge_sel.previewOperation,
                selection.excludedPaths,
                selection.selectedTables,
                selection.includeLargeFiles,
                selection.includeLargeTables
            )
                .then( function( preview ) {
                    stagebridge_selector_show_preview( preview, function() {
                        if ( stagebridge_sel.onStart ) {
                            stagebridge_selector_save_preferences( selection, false )
                                .catch( function() {} )
                                .finally( function() {
                                    stagebridge_sel.onStart(
                                        selection.excludedPaths,
                                        selection.selectedTables,
                                        selection.includeLargeFiles,
                                        selection.includeLargeTables
                                    );
                                } );
                        }
                    } );
                } )
                .catch( function( err ) {
                    stagebridge_selector_exit_preview();
                    stagebridge_notice( err.message, 'error' );
                } );
        } );
    }
    if ( previewContinue ) {
        previewContinue.addEventListener( 'click', function() {
            var fn = stagebridge_sel.previewContinue;
            if ( typeof fn !== 'function' ) return;
            previewContinue.disabled = true;
            fn();
            setTimeout( function() {
                previewContinue.disabled = false;
            }, 1200 );
        } );
    }

    /* Select all / none — files */
    var fa = document.getElementById( 'stagebridge-sel-files-all' );
    var fn = document.getElementById( 'stagebridge-sel-files-none' );
    var ft = document.getElementById( 'stagebridge-sel-tree-toggle' );
    var includeLargeFiles = document.getElementById( 'stagebridge-include-large-files' );
    var includeLargeTables = document.getElementById( 'stagebridge-include-large-tables' );
    if ( fa ) fa.addEventListener( 'click', function() { stagebridge_sel_files_select_all( true ); } );
    if ( fn ) fn.addEventListener( 'click', function() { stagebridge_sel_files_select_all( false ); } );
    if ( ft ) ft.addEventListener( 'click', stagebridge_sel_toggle_tree );
    if ( includeLargeFiles ) {
        includeLargeFiles.addEventListener( 'change', function() {
            if (
                includeLargeFiles.checked &&
                ! window.confirm( 'Large files can exhaust PHP memory, disk I/O, or request time limits. Include them in this transfer anyway?' )
            ) {
                includeLargeFiles.checked = false;
            }
            stagebridge_sel_update_large_file_rows();
        } );
    }
    if ( includeLargeTables ) {
        includeLargeTables.addEventListener( 'change', function() {
            if (
                includeLargeTables.checked &&
                ! window.confirm( 'Large database tables can substantially increase database load, backup size, and request time. Include them in this operation anyway?' )
            ) {
                includeLargeTables.checked = false;
            }
            stagebridge_sel_update_large_table_rows();
        } );
    }

    /* Select all / none — tables */
    var da = document.getElementById( 'stagebridge-sel-db-all' );
    var dn = document.getElementById( 'stagebridge-sel-db-none' );
    var resetPreferences = document.getElementById( 'stagebridge-sel-reset-preferences' );
    if ( da ) da.addEventListener( 'click', function() { stagebridge_sel_tables_select_all( true ); } );
    if ( dn ) dn.addEventListener( 'click', function() { stagebridge_sel_tables_select_all( false ); } );
    if ( resetPreferences ) {
        resetPreferences.addEventListener( 'click', function() {
            if ( ! window.confirm( 'Reset remembered file and table choices for every StageBridge operation?' ) ) return;
            resetPreferences.disabled = true;
            stagebridge_selector_save_preferences( stagebridge_selector_get_selection(), true )
                .then( function() {
                    stagebridge_selector_reload_choices();
                    stagebridge_notice( 'Universal remembered choices reset.', 'success' );
                } )
                .catch( function( err ) {
                    stagebridge_notice( 'Could not reset choices: ' + err.message, 'error' );
                } )
                .finally( function() {
                    resetPreferences.disabled = false;
                } );
        } );
    }

    /* Start backup button */
    var startBtn = document.getElementById( 'stagebridge-sel-start' );
    if ( startBtn ) {
        startBtn.addEventListener( 'click', function() {
            if ( ! stagebridge_selector_is_ready() ) {
                stagebridge_notice( stagebridge_sel.loadError || 'Wait for file and database safety details to finish loading.', 'warning' );
                return;
            }
            var selection = stagebridge_selector_get_selection();
            startBtn.disabled = true;
            startBtn.classList.add( 'stagebridge-button-waiting' );
            stagebridge_selector_save_preferences( selection, false )
                .catch( function() {} )
                .finally( function() {
                    startBtn.disabled = false;
                    startBtn.classList.remove( 'stagebridge-button-waiting' );
                    // If a custom onStart callback was supplied (e.g. for cloning),
                    // call that instead of the default backup runner.
                    if ( stagebridge_sel.onStart ) {
                        stagebridge_sel.onStart(
                            selection.excludedPaths,
                            selection.selectedTables,
                            selection.includeLargeFiles,
                            selection.includeLargeTables
                        );
                    } else {
                        stagebridge_selector_close();
                        stagebridge_run_backup(
                            stagebridge_sel.backupType,
                            stagebridge_sel.backupSource,
                            stagebridge_sel.backupLabel,
                            selection.excludedPaths,
                            selection.selectedTables,
                            selection.includeLargeFiles,
                            selection.includeLargeTables
                        );
                    }
                } );
        } );
    }

    [ 'stagebridge-staging-url-mode', 'stagebridge_staging_url_mode' ].forEach( function( id ) {
        var el = document.getElementById( id );
        if ( el ) {
            el.addEventListener( 'change', stagebridge_toggle_staging_url_mode );
        }
    } );
    stagebridge_toggle_staging_url_mode();

} );
