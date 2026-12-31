/**
 * StageBridge browser coordinator.
 *
 * Drives jobs one request at a time through the stagebridge/v1 REST routes.
 * Every request carries the StageBridge nonce. Nothing runs between
 * requests, so closing the page pauses a job and opening StageBridge again
 * resumes it. Text is translated through WordPress and is inserted as
 * text, never as HTML. Nothing asks through a browser dialog: a destructive
 * action shows its confirmation on the page, next to its button.
 *
 * @package StageBridge
 */

( function () {
	'use strict';

	function pluralText( kind, count ) {
		var template;
		if ( 'minutes' === kind ) {
			/* translators: %s: number of minutes. */
			template = window.wp.i18n._n( 'About %s minute left', 'About %s minutes left', count, 'stagebridge' );
		} else if ( 'undoRemoves' === kind ) {
			/* translators: %s: number of items. */
			template = window.wp.i18n._n( 'It removes %s item the pull or push added.', 'It removes %s items the pull or push added.', count, 'stagebridge' );
		} else if ( 'undoOverwrites' === kind ) {
			/* translators: %s: number of items. */
			template = window.wp.i18n._n( 'It overwrites %s item with its earlier version.', 'It overwrites %s items with their earlier versions.', count, 'stagebridge' );
		} else if ( 'excessPoints' === kind ) {
			/* translators: %s: number of full backups. */
			template = window.wp.i18n._n( 'Settings saved. %s older backup is over the new limit: the next clean-up removes it, or press Clean up now.', 'Settings saved. %s older backups are over the new limit: the next clean-up removes them, or press Clean up now.', count, 'stagebridge' );
		} else if ( 'cleanedPoints' === kind ) {
			/* translators: %s: number of full backups. */
			template = window.wp.i18n._n( 'Clean up finished: %s older backup removed.', 'Clean up finished: %s older backups removed.', count, 'stagebridge' );
		} else if ( 'pull' === kind ) {
			/* translators: %s: number of changes. */
			template = window.wp.i18n._n( 'Pull %s change into live', 'Pull %s changes into live', count, 'stagebridge' );
		} else if ( 'removing' === kind ) {
			/* translators: %s: number of items removed. */
			template = window.wp.i18n._n( 'removing %s item', 'removing %s items', count, 'stagebridge' );
		} else if ( 'packageFiles' === kind ) {
			/* translators: %s: number of files. */
			template = window.wp.i18n._n( 'Show %s file', 'Show %s files', count, 'stagebridge' );
		} else if ( 'removeConfirm' === kind ) {
			/* translators: %s: number of items removed. */
			template = window.wp.i18n._n( 'This pull removes %s item from live. A safety copy is saved first, so you can undo it. Pull now?', 'This pull removes %s items from live. A safety copy is saved first, so you can undo it. Pull now?', count, 'stagebridge' );
		} else {
			/* translators: %s: number of changes. */
			template = window.wp.i18n._n( 'Push %s change to staging', 'Push %s changes to staging', count, 'stagebridge' );
		}
		// A translation may number the placeholder: %1$s.
		return template.replace( /%(?:1\$)?s/, function () {
			return count.toLocaleString();
		} );
	}

	/**
	 * The pull or push button's words, with how many of the changes remove an item.
	 *
	 * @param {string} direction 'pull' or 'push'.
	 * @param {number} changes Ticked changes.
	 * @param {number} removals Ticked changes that remove an item.
	 * @return {string} Text.
	 */
	function approveText( direction, changes, removals ) {
		var text = pluralText( direction, changes );
		if ( 'pull' !== direction || removals < 1 ) {
			return text;
		}
		/* translators: 1: what the button pulls or pushes, such as "Pull 3 changes into live", 2: how many items it removes, such as "removing 1 item". */
		return window.wp.i18n._x( '%1$s, %2$s', 'pull or push button with removals', 'stagebridge' ).replace( '%1$s', function () {
			return text;
		} ).replace( '%2$s', function () {
			return pluralText( 'removing', removals );
		} );
	}

	var config = window.stagebridgeAdmin;
	if ( ! config ) {
		return;
	}
	var strings = config.strings;

	var checkOpen = false;

	var IN_USE = '.sb-drawer-on, .sb-confirm, .stagebridge details[open], .stagebridge [aria-expanded="true"], #wpadminbar .hover, #adminmenu .opensub';
	var FIELD = 'input, select, textarea, [contenteditable]:not([contenteditable="false"])';
	var fieldsChanged = false;
	var recheckTimer = null;

	// A field the person changed since the page loaded is work in progress, even when it has lost focus.
	[ 'input', 'change' ].forEach( function ( type ) {
		document.addEventListener( type, function ( event ) {
			var target = event.target;
			// A tick in the review drawer is saved to the server as it changes: it is not unsaved work.
			if ( target && target.matches && target.matches( FIELD ) && target.closest && target.closest( '.stagebridge' ) && ! target.closest( '#sb-drawer' ) ) {
				fieldsChanged = true;
			}
		} );
	} );

	/**
	 * Whether the person is in the middle of something this page must not navigate away from.
	 *
	 * An open dialog, drawer, menu or details, a focused or changed field, or a job they started that is running.
	 */
	function inUse() {
		if ( document.querySelector( IN_USE ) || fieldsChanged || Object.keys( running ).length > 0 ) {
			return true;
		}
		if ( document.querySelector( '#stagebridge-progress:not([hidden])' ) ) {
			return true;
		}
		var focused = document.activeElement;
		return !! ( focused && focused.matches && focused.matches( FIELD ) && focused.closest && focused.closest( '.stagebridge' ) );
	}

	/**
	 * What the notice says about where the new changes are: a check of live against staging for
	 * pushing (direction "pull") found them on live, the other one found them on staging.
	 *
	 * @param {string} [direction] Direction of the check.
	 * @return {string} Notice text.
	 */
	function newChangesText( direction ) {
		// job.direction: "push" copies staging to live (a Pull in the screens), "pull" copies live to staging (a Push).
		return 'pull' === direction && strings.newOnLive ? strings.newOnLive : strings.newChanges;
	}

	/**
	 * Say that the finished check found something, with the way to see it.
	 *
	 * The finished check is still open on staging's side, so a click would meet the in-progress
	 * refusal, and this page still shows the plan from before it. The check buttons stay busy until
	 * the page is shown again.
	 */
	function newChangesNotice( direction ) {
		checkOpen = true;
		if ( ! recheckTimer ) {
			// Whatever was in use may be over in a moment (a menu, a closed drawer): then the page loads by itself.
			recheckTimer = window.setInterval( function () {
				if ( ! inUse() ) {
					window.clearInterval( recheckTimer );
					leaving = true;
					holdPreviews();
					window.location.replace( homeAddress() );
				}
			}, 3000 );
		}
		notice( newChangesText( direction ), 'info' );
		var area = document.getElementById( 'stagebridge-notice' );
		if ( area ) {
			// Announced to screen readers when it appears.
			area.setAttribute( 'role', 'status' );
			var show = document.createElement( 'button' );
			show.type = 'button';
			show.className = 'sb-btn-link sb-small';
			show.textContent = strings.showThem;
			show.addEventListener( 'click', function () {
				holdPreviews();
				window.location.replace( homeAddress() );
			} );
			area.appendChild( show );
		}
	}

	/**
	 * Home's address without the finish card or a review to open: a fresh load shows what is true now.
	 * The list of what a finished pull or push did stays, so a quiet check never takes it from the person reading it.
	 */
	function homeAddress() {
		var address = new window.URL( window.location.href );
		var done = address.searchParams.get( 'done' );
		if ( done ) {
			address.searchParams.set( 'result', done );
		}
		address.searchParams.delete( 'done' );
		address.searchParams.delete( 'review' );
		// With a fragment, the same address only scrolls and never loads again.
		address.hash = '';
		return address.toString();
	}

	/**
	 * Say that the Home page about to load is a quiet refresh and should not draw the previews again.
	 */
	function holdPreviews() {
		try {
			if ( window.sessionStorage ) {
				window.sessionStorage.setItem( 'stagebridge-previews-held', '1' );
			}
		} catch ( e ) {
			// Without storage the previews are simply drawn again.
		}
	}

	/**
	 * A quiet check has ended. Home is loaded again, so every control is bound afresh and the new page is
	 * announced: it shows both sites matching or the changes ready to pull, as a reload would. Only when
	 * the person is in the middle of something, the notice says so and nothing moves.
	 */
	function quietRefresh( direction ) {
		if ( inUse() ) {
			newChangesNotice( direction );
			return;
		}
		leaving = true;
		holdPreviews();
		window.location.replace( homeAddress() );
	}

	// A completion message survives the navigation which removes its old controls.
	if ( window.sessionStorage ) {
		var cssNote = window.sessionStorage.getItem( 'stagebridge-css-note' );
		if ( cssNote ) {
			window.sessionStorage.removeItem( 'stagebridge-css-note' );
			notice( cssNote, 'warning' );
		}
		var undoError = window.sessionStorage.getItem( 'stagebridge-undo-error' );
		if ( undoError ) {
			window.sessionStorage.removeItem( 'stagebridge-undo-error' );
			notice( undoError, 'error' );
		}
		// What a finished restore put back, said by the server in the restore's report.
		var completedText = window.sessionStorage.getItem( 'stagebridge-completed-text' );
		if ( completedText ) {
			window.sessionStorage.removeItem( 'stagebridge-completed-text' );
			notice( completedText, 'success' );
		}
		var completedNotice = window.sessionStorage.getItem( 'stagebridge-completed-notice' );
		if ( completedNotice && strings[ completedNotice ] ) {
			window.sessionStorage.removeItem( 'stagebridge-completed-notice' );
			notice( strings[ completedNotice ], 'success' );
			var completedArea = document.getElementById( 'stagebridge-notice' );
			if ( completedArea ) {
				completedArea.tabIndex = -1;
				completedArea.focus();
			}
		}
		// A finished job that left the person something to do, such as a staging removal (removalFinished).
		var completedWarning = window.sessionStorage.getItem( 'stagebridge-completed-warning' );
		if ( completedWarning ) {
			window.sessionStorage.removeItem( 'stagebridge-completed-warning' );
			notice( completedWarning, 'warning' );
			var warningArea = document.getElementById( 'stagebridge-notice' );
			if ( warningArea ) {
				warningArea.tabIndex = -1;
				warningArea.focus();
			}
		}
	}


	// Multiple text/number fields can suppress the browser's implicit submit.
	document.addEventListener( 'keydown', function ( event ) {
		var field = event.target;
		if ( 'Enter' !== event.key || event.isComposing || event.ctrlKey || event.altKey || event.metaKey || event.shiftKey || ! field.matches( 'input' ) || ! /^(text|number|email|password|search|tel|url)$/.test( field.type ) ) {
			return;
		}
		if ( field.form && field.form.closest( '.stagebridge' ) ) {
			event.preventDefault();
			field.form.requestSubmit();
		}
	} );

	// Delegate so future forms cannot navigate either. The first primary button
	// is the Enter action, except undo; staging/settings use buttons outside the form.
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form.closest( '.stagebridge' ) ) {
			return;
		}
		event.preventDefault();
		if ( 'stagebridge-checkpoint-form' === form.id ) {
			return;
		}
		var external = {
			'stagebridge-staging-form': 'stagebridge-create',
			'stagebridge-settings-form': 'stagebridge-save-settings',
			'stagebridge-retention-form': 'stagebridge-save-settings'
		};
		var button;
		if ( form.classList && form.classList.contains( 'sb-reconnect' ) ) {
			// Each staging site has its own Reconnect form: Enter checks that one.
			button = form.querySelector( '[data-stagebridge-reconnect-check]' );
		} else {
			button = external[ form.id ] ? document.getElementById( external[ form.id ] ) : form.querySelector( '.sb-btn-primary' );
		}
		if ( ! button || button.matches( ':disabled' ) || ! button.getClientRects().length ) {
			return;
		}
		var visibility = window.getComputedStyle( button ).visibility;
		if ( 'hidden' !== visibility && 'collapse' !== visibility ) {
			button.click();
		}
	} );

	/**
	 * A random lowercase version 4 UUID.
	 *
	 * @return {string} UUID.
	 */
	function uuid() {
		var bytes = new Uint8Array( 16 );
		window.crypto.getRandomValues( bytes );
		bytes[ 6 ] = ( bytes[ 6 ] & 0x0f ) | 0x40;
		bytes[ 8 ] = ( bytes[ 8 ] & 0x3f ) | 0x80;
		var hex = Array.prototype.map.call( bytes, function ( b ) {
			return ( b + 0x100 ).toString( 16 ).slice( 1 );
		} ).join( '' );
		return hex.slice( 0, 8 ) + '-' + hex.slice( 8, 12 ) + '-' + hex.slice( 12, 16 ) + '-' + hex.slice( 16, 20 ) + '-' + hex.slice( 20 );
	}

	// This page's coordinator token. A reopened page gets a new one.
	var owner = uuid();

	// Six waits, 101 seconds total. Only idempotent requests use this budget.
	var hostRetrySeconds = [ 3, 6, 12, 20, 30, 30 ];

	function hostError( status, invalidBody, message, data ) {
		var error = new Error( message || strings.error );
		error.status = status;
		error.data = data || null;
		error.transient = invalidBody || [ 0, 408, 425, 429, 500, 502, 503, 504 ].indexOf( status ) !== -1;
		return error;
	}

	function retryLine( message ) {
		var area = document.getElementById( 'stagebridge-progress' );
		if ( area ) {
			area.querySelector( '.sb-progress-detail' ).textContent = message;
		}
	}

	function retryHost( request, showProgress ) {
		var attempt = 0;
		function nextAttempt() {
			return request().then( function ( result ) {
				if ( showProgress ) {
					retryLine( '' );
				}
				return result;
			}, function ( error ) {
				if ( ! error.transient ) {
					if ( showProgress ) {
						retryLine( '' );
					}
					throw error;
				}
				if ( attempt === hostRetrySeconds.length ) {
					if ( showProgress ) {
						retryLine( '' );
					}
					error.message = strings.hostTimeout;
					throw error;
				}
				if ( showProgress ) {
					retryLine( strings.serverBusy );
				}
				return wait( hostRetrySeconds[ attempt++ ] ).then( nextAttempt );
			} );
		}
		return nextAttempt();
	}

	/**
	 * Call a route.
	 *
	 * @param {string} method HTTP method.
	 * @param {string} path   Route below the namespace.
	 * @param {Object} body   Parameters.
	 * @return {Promise<Object>} Response data, rejected with a message on errors.
	 */
	function call( method, path, body ) {
		if ( 'GET' === method ) {
			return retryHost( function () { return request( method, path, body ); }, false );
		}
		return request( method, path, body );
	}

	/**
	 * One REST request.
	 *
	 * @param {string} method    HTTP method.
	 * @param {string} path      Route below the namespace.
	 * @param {Object} body      JSON body, if any.
	 * @param {number} [timeout] Seconds after which the browser gives up, when set.
	 * @return {Promise<Object>} Response data.
	 */
	function request( method, path, body, timeout ) {
		var headers = { 'X-WP-Nonce': config.restNonce };
		headers[ config.nonceHeader ] = config.nonce;
		var options = { method: method, credentials: 'same-origin', headers: headers };
		if ( body ) {
			headers[ 'Content-Type' ] = 'application/json';
			options.body = JSON.stringify( body );
		}
		var timer = null;
		if ( timeout && window.AbortController ) {
			var controller = new window.AbortController();
			options.signal = controller.signal;
			timer = window.setTimeout( function () { controller.abort(); }, timeout * 1000 );
		}
		var done = function () {
			if ( timer ) {
				window.clearTimeout( timer );
			}
		};
		return window.fetch( config.root + path, options ).then(
			function ( response ) {
				done();
				return response.json().then( function ( data ) {
					if ( ! response.ok ) {
						throw hostError( response.status, false, data && data.message ? data.message : strings.error, data && data.data ? data.data : null );
					}
					return data;
				}, function () {
					throw hostError( response.status, true );
				} );
			},
			function ( error ) {
				done();
				if ( error && 'AbortError' === error.name ) {
					throw hostError( 0, false, strings.choiceTimeout );
				}
				throw hostError( 0, false );
			}
		);
	}

	/**
	 * Bring the notice area into view: Clean up and Save are at the foot of a long screen and the notice is at its top.
	 */
	function showNotice() {
		var area = document.getElementById( 'stagebridge-notice' );
		if ( area && area.firstChild ) {
			reveal( area );
		}
	}

	function notice( message, type, extra ) {
		var area = document.getElementById( 'stagebridge-notice' );
		if ( ! area ) {
			return;
		}
		area.textContent = '';
		// Errors interrupt assistive technology, everything else waits for a pause.
		area.setAttribute( 'aria-live', 'error' === type ? 'assertive' : 'polite' );
		if ( ! message ) {
			return;
		}
		var box = document.createElement( 'div' );
		box.className = 'notice inline notice-' + ( type || 'info' );
		var p = document.createElement( 'p' );
		p.textContent = message;
		box.appendChild( p );
		if ( extra ) {
			extra( box );
		}
		area.appendChild( box );
		if ( 'error' === type ) {
			// A refusal near the foot of a long screen, such as Undo while a check runs, must not be out of sight.
			reveal( area );
		}
	}

	function fail( error ) {
		setBusy( false );
		notice( error.message, 'error' );
	}

	function progress( job ) {
		var area = document.getElementById( 'stagebridge-progress' );
		if ( ! area ) {
			return;
		}
		area.hidden = false;
		if ( area.parentNode && area.parentNode.classList ) {
			area.parentNode.classList.add( 'sb-working' );
		}
		if ( job.direction && area.classList.contains( 'sb-progress-bridge' ) ) {
			// A pull fills toward live on the left, a push to staging toward the right.
			area.dataset.flow = 'push' === job.direction ? 'left' : 'right';
		}

		var report = job.progress || {};
		var percent = 'number' === typeof report.percent ? report.percent : ( 'number' === typeof job.percent ? job.percent : null );
		var stopped = 'failed' === job.status || 'cancelled' === job.status;
		var finished = !! job.done && ! stopped;
		meter( area ).to( finished ? 100 : percent, finished );

		var phase = ( strings.phases && strings.phases[ job.phase ] ) || job.phase || '';
		var stepText = stopped ? strings.stopped : ( finished ? strings.done : ( report.now || phase ) );
		// Another request holding the job is still working on it: its real step and percent stay on show,
		// with the wait named under them, instead of a message that hides the progress.
		var detail = finished ? '' : ( job.busy ? ( report.waiting || strings.waiting ) : ( report.detail || '' ) );
		area.querySelector( '.sb-progress-step' ).textContent = stepText;
		area.querySelector( '.sb-progress-detail' ).textContent = detail;

		steps( area, report.steps || [] );
		cancelButton( area, job, stopped || finished );

		// The progress element and the text say the number the line shows, so they never disagree.
		var bar = area.querySelector( 'progress' );
		var text = area.querySelector( '.stagebridge-progress-text' );
		var announce = area.querySelector( '.stagebridge-progress-announce' );
		area.dataset.step = stepText;
		area.sbSay = function ( number ) {
			var said = null === number ? area.dataset.step : strings.percentDone.replace( '%s', String( number ) ).replace( '%%', '%' ) + ', ' + area.dataset.step;
			if ( null === number ) {
				bar.removeAttribute( 'value' );
				bar.removeAttribute( 'aria-valuetext' );
			} else {
				bar.value = number;
				bar.setAttribute( 'aria-valuetext', said );
			}
			// The quiet text follows every number the line shows.
			if ( text.textContent !== said ) {
				text.textContent = said;
			}
			// Screen readers hear it only when the step changes, at each tenth and at the end, with the same number.
			var bucket = ( null === number ? 'x' : Math.floor( number / 10 ) ) + '|' + area.dataset.step;
			if ( announce && area.dataset.said !== bucket ) {
				area.dataset.said = bucket;
				announce.textContent = said;
			}
		};
		area.sbSay( null === percent && ! finished ? null : meter( area ).number() );
	}

	/**
	 * A backup that is being made can be cancelled from its progress line, while it runs. So can a check
	 * or an undo that is still comparing, before its review.
	 *
	 * @param {HTMLElement} area  Progress area.
	 * @param {Object}      job   Progress from the server.
	 * @param {boolean}     ended Whether the job has ended.
	 */
	function cancelButton( area, job, ended ) {
		var button = area.querySelector( '.sb-progress-cancel' );
		var planning = 'sync' === job.kind && 'planning' === job.status && job.id && ! ended;
		var undoPlanning = 'rollback' === job.kind && 'planning' === job.status && job.id && ! ended;
		var wanted = planning || undoPlanning || ( 'restore_point' === job.kind && job.id && ! ended && ! ( job.scope && job.scope.parent ) && 'cleanup_failed' !== job.phase );
		if ( ! wanted ) {
			if ( button && button.parentNode && button.parentNode.parentNode ) {
				button.parentNode.parentNode.removeChild( button.parentNode );
			}
			return;
		}
		if ( button ) {
			return;
		}
		// The screen may list the same job with its own Cancel button: one is enough.
		if ( document.querySelector( '.stagebridge [data-stagebridge-cancel-point="' + job.id + '"]:not([hidden]), .stagebridge [data-stagebridge-cancel="' + job.id + '"]:not([hidden]), .stagebridge [data-stagebridge-rollback-cancel="' + job.id + '"]:not([hidden])' ) ) {
			return;
		}
		button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'sb-btn sb-btn-danger-quiet sb-progress-cancel';
		if ( planning ) {
			// A check that is still looking can always be discarded, even while a step fails.
			button.setAttribute( 'data-stagebridge-cancel', String( job.id ) );
			button.textContent = strings.discardCheck;
		} else if ( undoPlanning ) {
			// A large undo compares for many requests before its review: it can be cancelled as its review can.
			button.setAttribute( 'data-stagebridge-rollback-cancel', String( job.id ) );
			button.textContent = strings.cancelUndo;
		} else {
			button.setAttribute( 'data-stagebridge-cancel-point', String( job.id ) );
			button.setAttribute( 'data-name', job.scope && job.scope.label ? '"' + String( job.scope.label ) + '"' : strings.thisBackup );
			button.textContent = strings.cancelPoint;
		}
		var wrap = document.createElement( 'div' );
		wrap.className = 'sb-actions';
		wrap.appendChild( button );
		area.appendChild( wrap );
	}

	/**
	 * Hide what an undo was going to do while it runs: the progress says how far it is, and the list
	 * of items and its buttons would only sit beneath it.
	 */
	function hideUndoPreview() {
		Array.prototype.forEach.call( document.querySelectorAll( '.sb-undo-preview' ), function ( part ) {
			part.hidden = true;
		} );
	}

	/**
	 * The step list of a running job, folded until someone opens it.
	 *
	 * @param {HTMLElement} area  Progress area.
	 * @param {Array}       items Steps from the server.
	 */
	function steps( area, items ) {
		var list = document.getElementById( 'stagebridge-progress-steps' );
		var toggle = area.querySelector( '.sb-progress-toggle' );
		if ( ! list || ! toggle ) {
			return;
		}
		toggle.hidden = items.length < 2;
		while ( list.firstChild ) {
			list.removeChild( list.firstChild );
		}
		items.forEach( function ( step ) {
			var li = document.createElement( 'li' );
			li.className = 'sb-step-' + step.state;
			var mark = document.createElement( 'span' );
			mark.className = 'sb-step-mark';
			mark.setAttribute( 'aria-hidden', 'true' );
			var label = document.createElement( 'span' );
			label.className = 'sb-step-label';
			label.textContent = step.label;
			var state = document.createElement( 'span' );
			state.className = 'screen-reader-text';
			state.textContent = ' (' + ( strings.stepStates[ step.state ] || step.state ) + ')';
			label.appendChild( state );
			var detail = document.createElement( 'span' );
			detail.className = 'sb-step-detail sb-small';
			detail.textContent = step.detail || '';
			li.appendChild( mark );
			li.appendChild( label );
			li.appendChild( detail );
			list.appendChild( li );
		} );
		if ( ! toggle.dataset.ready ) {
			toggle.dataset.ready = '1';
			toggle.addEventListener( 'click', function () {
				var open = list.hidden;
				list.hidden = ! open;
				toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				toggle.textContent = open ? strings.hideSteps : strings.showSteps;
			} );
		}
	}

	/**
	 * The drawn progress line of an area, moving smoothly between server updates.
	 *
	 * The server says how far the job really is every few seconds. In between,
	 * the line glides toward that value and then creeps on slowly, never more
	 * than a few points past it, so it never looks frozen and never runs
	 * ahead of the work. It never goes back, and shows 100 only when the job
	 * has finished. With reduced motion it moves straight to each value.
	 *
	 * @param {HTMLElement} area Progress area.
	 * @return {Object} Meter with to( percent, finished ).
	 */
	function meter( area ) {
		if ( area.sbMeter ) {
			return area.sbMeter;
		}
		var still = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		var fill = area.querySelector( '.sb-progress-fill' );
		var runner = area.querySelector( '.sb-progress-runner' );
		var number = area.querySelector( '.sb-progress-percent' );
		var eta = area.querySelector( '.sb-progress-eta' );
		var bridge = area.classList.contains( 'sb-progress-bridge' );
		var state = {
			shown: 0,
			target: null,
			done: false,
			since: 0,
			samples: [],
			etaAt: 0
		};

		function draw() {
			var p = Math.max( 0, Math.min( 100, state.shown ) );
			fill.style.width = bridge ? ( p * 1.56 ) + 'px' : p + '%';
			if ( bridge ) {
				// The dot leads the line: 10px in from the edge it starts at.
				var x = 'left' === area.dataset.flow ? 166 - p * 1.56 : 10 + p * 1.56;
				runner.style.left = x + 'px';
			}
			// A finished job reads 100% at once, whatever the line is still gliding through.
			number.textContent = state.done ? '100%' : ( null === state.target ? '' : Math.floor( p ) + '%' );
			// The text and the progress element say exactly this number (see say() in progress()).
			if ( area.sbSay ) {
				area.sbSay( shownNumber() );
			}
		}

		function shownNumber() {
			if ( state.done ) {
				return 100;
			}
			return null === state.target ? null : Math.floor( Math.max( 0, Math.min( 100, state.shown ) ) );
		}

		function timeLeft( now ) {
			if ( state.done || null === state.target ) {
				eta.textContent = '';
				return;
			}
			var first = state.samples[ 0 ];
			var last = state.samples[ state.samples.length - 1 ];
			if ( ! first || last.t - first.t < 10000 || last.p - first.p < 2 || now - state.etaAt < 5000 ) {
				return;
			}
			state.etaAt = now;
			var seconds = ( 100 - last.p ) / ( ( last.p - first.p ) / ( ( last.t - first.t ) / 1000 ) );
			var minutes = Math.round( seconds / 60 );
			eta.textContent = seconds < 50 ? strings.lessThanMinute : pluralText( 'minutes', Math.max( 1, minutes ) );
		}

		function frame( now ) {
			var last = state.frameAt || now;
			var dt = Math.min( 0.25, ( now - last ) / 1000 );
			state.frameAt = now;
			if ( null !== state.target ) {
				var goal = state.target;
				if ( ! state.done && ! still ) {
					// Creep on slowly past the last real value, at most one point, so a later page never shows less.
					goal = Math.min( 99, state.target + Math.min( 1, ( now - state.since ) / 1000 * 0.25 ) );
				}
				var next = still ? goal : state.shown + ( goal - state.shown ) * Math.min( 1, dt * ( state.done ? 8 : 3 ) );
				state.shown = Math.max( state.shown, next );
			}
			draw();
			timeLeft( now );
			if ( ! state.done || state.shown < 99.5 ) {
				window.requestAnimationFrame( frame );
			} else {
				state.shown = 100;
				draw();
			}
		}

		area.sbMeter = {
			number: shownNumber,
			to: function ( percent, finished ) {
				var now = window.performance ? window.performance.now() : Date.now();
				area.classList.toggle( 'sb-progress-unknown', null === percent && ! finished );
				if ( null !== percent && percent !== state.target ) {
					state.since = now;
					state.samples.push( { t: now, p: percent } );
					if ( state.samples.length > 12 ) {
						state.samples.shift();
					}
				}
				if ( null !== percent && null === state.target ) {
					// The first value is the server's word, shown at once: a reopened page picks up where the job is
					// instead of filling up from nothing.
					state.shown = Math.max( state.shown, percent );
					state.target = percent;
					draw();
				}
				state.target = null === percent ? null : Math.max( state.target || 0, percent );
				if ( finished ) {
					state.done = true;
					area.classList.add( 'sb-progress-done' );
					// Drawn now, not at the next animation frame: a tab that is not in front draws none, and 97% stood next to "Finished."
					draw();
				}
			}
		};
		window.requestAnimationFrame( frame );
		return area.sbMeter;
	}

	function wait( seconds ) {
		return new Promise( function ( resolve ) {
			window.setTimeout( resolve, seconds * 1000 );
		} );
	}

	function setBusy( busy ) {
		document.body.classList.toggle( 'sb-busy', busy );
		// Showing the steps of the running job stays possible while it runs.
		// Cancelling a backup that is being made stays possible while it runs.
		Array.prototype.forEach.call( document.querySelectorAll( '.stagebridge button:not(.sb-progress-toggle):not([data-stagebridge-cancel-point]):not(.sb-progress-cancel)' ), function ( button ) {
			button.disabled = busy;
		} );
	}

	/**
	 * Scroll an area into view when it is off screen, below the admin bar.
	 *
	 * @param {HTMLElement} area Area to show.
	 */
	function reveal( area ) {
		var adminBar = document.getElementById( 'wpadminbar' );
		var top = adminBar ? Math.max( 0, adminBar.getBoundingClientRect().bottom ) : 0;
		var rect = area.getBoundingClientRect();
		if ( rect.top < top || rect.bottom > window.innerHeight || rect.left < 0 || rect.right > window.innerWidth ) {
			area.style.scrollMarginTop = ( top + 8 ) + 'px';
			var reduced = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
			area.scrollIntoView( { block: 'nearest', behavior: reduced ? 'instant' : 'smooth' } );
		}
	}

	// Show feedback before the request that creates or approves a job.
	function starting() {
		var active = document.activeElement;
		var wasEnabled = active && ! active.disabled;
		setBusy( true );
		progress( { progress: { now: strings.starting } } );
		var area = document.getElementById( 'stagebridge-progress' );
		if ( area ) {
			if ( wasEnabled && active.disabled ) {
				area.setAttribute( 'tabindex', '-1' );
				area.focus( { preventScroll: true } );
			}
			reveal( area );
		}
		var keep = document.querySelector( '#stagebridge-progress .sb-progress-keep' );
		if ( keep ) {
			keep.textContent = strings.working;
		}
	}

	function hideStarting() {
		var area = document.getElementById( 'stagebridge-progress' );
		if ( area ) {
			area.hidden = true;
			if ( area.parentNode && area.parentNode.classList ) {
				area.parentNode.classList.remove( 'sb-working' );
			}
		}
		setBusy( false );
	}

	function startJob( path, body, opts ) {
		opts = opts || {};
		if ( ! opts.quiet ) {
			starting();
		}
		return call( 'POST', path, body ).then( function ( job ) {
			return run( job.id, opts, job );
		}, function ( error ) {
			if ( ! opts.quiet ) {
				hideStarting();
			}
			if ( error ) {
				// Refused before a job was made, so a check may look for the one in its way (joinOpenCheck()).
				error.notStarted = true;
			}
			throw error;
		} );
	}

	/**
	 * Drive a job until it ends or needs a person.
	 *
	 * A quiet run is the check Home prepares by itself: it leaves the screen
	 * usable and says nothing until it is ready. Only a check someone asked
	 * for opens its review when it is ready.
	 *
	 * @param {number} jobId Job ID.
	 * @param {Object} opts  quiet and openReview.
	 * @param {Object} initial Progress returned by the create request.
	 * @return {Promise<Object>} Last progress.
	 */
	// Jobs this page is driving now, so a second click never starts a second loop.
	var running = {};

	// Jobs this page drives that a person allowed to run in the background, from their last progress.
	var granted = {};
	var handoverHooked = false;

	/**
	 * The line under the progress. A job allowed to run in the background goes on when the tab closes; any
	 * other job pauses until StageBridge is opened again.
	 *
	 * @param {number}      jobId Job ID.
	 * @param {Object|null} job   Progress, if any.
	 * @return {string} The line.
	 */
	function keepText( jobId, job ) {
		var allowed = !! ( job && job.background && 'allowed' === job.background.state );
		granted[ jobId ] = allowed;
		if ( allowed && ! handoverHooked ) {
			handoverHooked = true;
			window.addEventListener( 'pagehide', handOver );
		}
		return allowed && strings.workingBackground ? strings.workingBackground : strings.working;
	}

	/**
	 * As the tab closes, hand each job it drives with a background grant back to the server, so the background
	 * goes on at once instead of after this tab's lease runs out. A beacon cannot set headers, so both nonces
	 * go in its body.
	 */
	function handOver() {
		if ( ! window.navigator || ! window.navigator.sendBeacon || ! window.FormData ) {
			return;
		}
		Object.keys( granted ).forEach( function ( jobId ) {
			if ( ! granted[ jobId ] || ! running[ jobId ] ) {
				return;
			}
			var form = new window.FormData();
			form.append( 'owner', owner );
			form.append( '_wpnonce', config.restNonce );
			form.append( config.nonceField, config.nonce );
			window.navigator.sendBeacon( config.root + 'jobs/' + jobId + '/handover', form );
		} );
	}

	function run( jobId, opts, initial ) {
		opts = opts || {};
		running[ jobId ] = true;
		if ( ! opts.quiet ) {
			starting();
			if ( initial ) {
				progress( initial );
			}
			// The progress area says it quietly under the line. Without one, a notice does.
			var keep = document.querySelector( '#stagebridge-progress .sb-progress-keep' );
			if ( keep ) {
				keep.textContent = keepText( jobId, initial );
			} else {
				notice( keepText( jobId, initial ), 'info' );
			}
		}

		function next() {
			if ( opts.hold && opts.hold() ) {
				// A background loop pauses when its tab is hidden or it was stopped; it starts again when the tab is shown.
				return Promise.resolve( { held: true } );
			}
			var body = { owner: owner };
			if ( opts.planningOnly ) {
				// The server steps the job only while it is still planning: a job somebody approved is never moved by this loop.
				body.planning_only = true;
			}
			return retryHost( function () {
				return call( 'POST', 'jobs/' + jobId + '/step', body );
			}, ! opts.quiet ).then( function ( job ) {
				// A quiet check says nothing until it is ready: the card may still hold the push or
				// pull that just finished, and the check's own steps are not that job's.
				if ( ! opts.quiet ) {
					progress( job );
					// The grant can start, stop or pause while the job runs.
					var line = document.querySelector( '#stagebridge-progress .sb-progress-keep' );
					var said = keepText( jobId, job );
					if ( line && line.textContent !== said ) {
						line.textContent = said;
					}
				}
				if ( job.done || job.waiting_for_person || ( opts.planningOnly && 'planning' !== job.status ) ) {
					return job;
				}
				return ( job.busy ? wait( job.retry_after > 0 ? job.retry_after : config.retrySeconds ) : Promise.resolve() ).then( next );
			} );
		}

		return next().then(
			function ( job ) {
				delete running[ jobId ];
				if ( job && job.held ) {
					return job;
				}
				if ( ! opts.quiet ) {
					// A quiet loop never turned the screen busy, so it never turns it back.
					setBusy( false );
				}
				if ( opts.planningOnly && ! job.waiting_for_person && 'failed' !== job.status && 'cancelled' !== job.status ) {
					// Done planning, or approved or changed elsewhere: Home loads again and shows the job as it is.
					quietRefresh( job.direction );
					return job;
				}
				if ( opts.then && 'completed' === job.status && ! job.waiting_for_person ) {
					// Another open job of this screen follows at once: one reload at the end, not one per job.
					return opts.then( job );
				}
				finish( job, opts );
				return job;
			},
			function ( error ) {
				delete running[ jobId ];
				if ( ! opts.quiet ) {
					fail( error );
				}
				throw error;
			}
		);
	}

	/**
	 * What a finished staging removal says on the next page: that staging is gone, then what the removal
	 * left for the person to do elsewhere (the job's warnings), as a warning when there is something.
	 *
	 * @param {Object} job Last progress of a completed removal.
	 * @return {{text: string, type: string}} Message and notice type.
	 */
	function removalFinished( job ) {
		var notes = job.metrics && Array.isArray( job.metrics.warnings ) ? job.metrics.warnings.map( String ).filter( Boolean ) : [];
		return {
			text: [ strings.stagingRemoved ].concat( notes ).join( ' ' ),
			type: notes.length ? 'warning' : 'success'
		};
	}

	/**
	 * What a finished backup, restore or new staging site says on the next page: that it is done, then what it
	 * left out or left as it was (the job's warnings), which must not go away with the page.
	 *
	 * @param {Object} job Last progress of the job.
	 * @return {{text: string, type: string}} Message and notice type. An empty text when there is nothing to keep.
	 */
	function databaseFinished( job ) {
		var metrics = job.metrics || {};
		var notes = Array.isArray( metrics.warnings ) ? metrics.warnings.map( String ).filter( Boolean ) : [];
		var done = 'full_restore' === job.kind ? String( ( metrics.report || {} ).message || strings.restoreFinished ) : '';
		if ( '' === done && notes.length ) {
			done = strings.done;
		}
		return {
			text: [ done ].concat( notes ).filter( Boolean ).join( ' ' ),
			type: notes.length ? 'warning' : 'success'
		};
	}

	/**
	 * Take away what a screen offers for an open job, once the job has failed: the page stays, and there is nothing
	 * left to resume.
	 *
	 * @param {number} jobId Job ID.
	 */
	function leaveOpen( jobId ) {
		[ 'data-stagebridge-open-job', 'data-stagebridge-resume' ].forEach( function ( name ) {
			Array.prototype.forEach.call( document.querySelectorAll( '.stagebridge [' + name + '="' + jobId + '"]' ), function ( part ) {
				part.hidden = true;
			} );
		} );
		var ended = document.querySelector( '.stagebridge [data-stagebridge-ended-job="' + jobId + '"]' );
		if ( ended ) {
			ended.hidden = false;
		}
	}

	/**
	 * Ask whether to restore a backup that may lack rows. Nothing was changed yet, and stopping needs no request.
	 *
	 * @param {Object} job The restore that stopped to ask.
	 */
	function askMissingRows( job ) {
		var asked = job.metrics.missing_rows;
		notice( job.error, 'warning', function ( box ) {
			var means = document.createElement( 'p' );
			means.textContent = strings.restoreAnywayMeans;
			box.appendChild( means );
			var row = document.createElement( 'div' );
			row.className = 'sb-actions';
			[ [ strings.stopRestore, 'sb-btn-primary' ], [ strings.restoreAnyway, 'sb-btn-danger-quiet' ] ].forEach( function ( choice, index ) {
				var button = document.createElement( 'button' );
				button.type = 'button';
				button.className = 'sb-btn ' + choice[ 1 ];
				button.textContent = choice[ 0 ];
				button.addEventListener( 'click', function () {
					notice( '' );
					if ( index ) {
						startJob( 'recovery/restore-points/' + asked.restore_point + '/restore', { parts: asked.parts, operation_id: uuid(), accept_missing_rows: true } ).catch( fail );
					}
				} );
				row.appendChild( button );
			} );
			box.appendChild( row );
		} );
		reveal( document.getElementById( 'stagebridge-notice' ) );
	}

	/**
	 * Where to go when a job ends or needs a person.
	 *
	 * @param {Object} job  Last progress.
	 * @param {Object} opts openReview when someone asked for this check.
	 */
	function finish( job, opts ) {
		if ( opts && opts.quiet && ( job.waiting_for_person || 'completed' === job.status ) ) {
			quietRefresh( job.direction );
			return;
		}
		if ( 'staging_remove' === job.kind && 'completed' === job.status && window.sessionStorage ) {
			var removal = removalFinished( job );
			if ( 'warning' === removal.type ) {
				window.sessionStorage.setItem( 'stagebridge-completed-warning', removal.text );
			} else {
				window.sessionStorage.setItem( 'stagebridge-completed-notice', 'stagingRemoved' );
			}
		}
		// A removal that was paused too long was ended by the server: the next page says why staging is still there.
		if ( 'staging_remove' === job.kind && 'cancelled' === job.status && job.error && window.sessionStorage ) {
			window.sessionStorage.setItem( 'stagebridge-completed-warning', String( job.error ) );
		}
		// A new staging site says after the page changes which private files of live were left out.
		if ( 'staging_provision' === job.kind && 'completed' === job.status && window.sessionStorage ) {
			var provisionNotes = job.metrics && Array.isArray( job.metrics.warnings ) ? job.metrics.warnings.map( String ).filter( Boolean ) : [];
			if ( provisionNotes.length ) {
				window.sessionStorage.setItem( 'stagebridge-completed-warning', provisionNotes.join( ' ' ) );
			}
		}
		// A finished restore says so after the page reloads, with what it put back (the progress line goes with the reload).
		// So do a finished backup and a new staging site when something was left out.
		if ( -1 !== [ 'full_restore', 'restore_point', 'staging_provision' ].indexOf( job.kind ) && ( 'completed' === job.status || 'partial' === job.status ) && window.sessionStorage ) {
			var ended = databaseFinished( job );
			if ( ended.text ) {
				window.sessionStorage.setItem( 'warning' === ended.type ? 'stagebridge-completed-warning' : 'stagebridge-completed-text', ended.text );
			}
		}

		if ( job.waiting_for_person ) {
			if ( 'rollback' === job.kind ) {
				window.location.href = config.historyUrl + '&rollback=' + job.id;
			} else {
				window.location.href = opts && opts.openReview ? config.homeUrl + '&review=' + job.id : config.homeUrl;
			}
			return;
		}
		if ( 'failed' === job.status ) {
			leaveOpen( job.id );
			if ( job.metrics && job.metrics.missing_rows ) {
				askMissingRows( job );
				return;
			}
			// A detail the message already says is not printed twice.
			var showDetail = job.error_detail && -1 === String( job.error ).indexOf( job.error_detail );
			notice( ( 'full_restore' === job.kind ? strings.restoreFailed : strings.failed ) + ' ' + job.error + ( showDetail ? ' ' + strings.details + ' ' + job.error_detail : '' ), 'error', function ( box ) {
				if ( 'full_restore' === job.kind ) {
					// The safety restore point was made before anything changed: point the person to it.
					var back = document.createElement( 'p' );
					var link = document.createElement( 'a' );
					link.href = config.historyUrl + '&tab=backups';
					link.textContent = strings.backupsLink;
					back.appendChild( link );
					box.appendChild( back );
				}
				if ( job.can_delete_files ) {
					// Its database is gone: a step of its own, which asks once more.
					var row = document.createElement( 'div' );
					var remove = document.createElement( 'button' );
					row.className = 'sb-actions';
					remove.type = 'button';
					remove.className = 'sb-btn sb-btn-danger-quiet';
					remove.dataset.stagebridgeDeleteFiles = String( job.id );
					remove.dataset.return = removeReturn;
					remove.textContent = strings.deleteFiles;
					row.appendChild( remove );
					box.appendChild( row );
				}
				if ( job.error_technical ) {
					// Sent to administrators only, shown as text and collapsed.
					var more = document.createElement( 'details' );
					var title = document.createElement( 'summary' );
					var code = document.createElement( 'code' );
					title.textContent = strings.technical;
					code.textContent = job.error_technical;
					more.appendChild( title );
					more.appendChild( code );
					box.appendChild( more );
				}
			} );
			return;
		}
		if ( 'cancelled' === job.status ) {
			notice( 'staging_remove' === job.kind && job.error ? String( job.error ) : strings.cancelled, 'info' );
		} else if ( 'partial' === job.status ) {
			// Only conflicts left for a person to decide are not a failure.
			var ended = job.metrics && job.metrics.items ? job.metrics.items : {};
			var undecided = parseInt( ended.conflict || 0, 10 ) > 0 && 0 === parseInt( ended.failed || 0, 10 );
			notice( undecided ? strings.partialConflicts : strings.partial, undecided ? 'info' : 'warning' );
		} else if ( ! document.querySelector( '#stagebridge-progress:not([hidden])' ) ) {
			// A visible progress line already shows the tick, so no banner repeats it.
			notice( strings.done, 'success' );
		}
		// One notice holds every warning, so a later one never hides an earlier one.
		var warnings = job.metrics && Array.isArray( job.metrics.warnings ) ? job.metrics.warnings.map( String ) : [];
		if ( job.metrics && job.metrics.elementor_css_note ) {
			warnings.push( String( job.metrics.elementor_css_note ) );
		}
		if ( warnings.length ) {
			notice( warnings.join( ' ' ), 'warning' );
		}
		if ( job.metrics && job.metrics.elementor_css_note ) {
			if ( window.sessionStorage ) {
				window.sessionStorage.setItem( 'stagebridge-css-note', job.metrics.elementor_css_note );
			}
		}
		if ( opts && opts.stay ) {
			// Only cached pages of an earlier job were cleared: the person stays on the screen they opened.
			window.location.reload();
			return;
		}
		var target = null;
		if ( ( 'sync' === job.kind || 'package_install' === job.kind ) && 'cancelled' !== job.status ) {
			target = config.homeUrl + '&done=' + job.id;
		} else if ( 'rollback' === job.kind ) {
			// The undo's own page says what was put back and why anything was left.
			target = config.historyUrl + '&rollback=' + job.id;
		} else if ( 0 === job.kind.indexOf( 'staging_' ) ) {
			// A removal started from another screen (data-return) goes back there.
			target = 'staging_remove' === job.kind && removeReturn ? removeReturn : config.homeUrl;
			if ( 'staging_provision' === job.kind && 'completed' === job.status && job.pair_id ) {
				// A new staging site opens on Home, also when live has others.
				target = config.homeUrl + '&pair=' + encodeURIComponent( String( job.pair_id ) );
			}
		}
		// The next page shows how a push or pull ended, so it opens at once; otherwise the notice shows briefly.
		window.setTimeout( function () {
			if ( target ) {
				window.location.href = target;
			} else {
				window.location.reload();
			}
		}, ( 'sync' === job.kind || 'package_install' === job.kind ) && target ? 0 : 300 );
	}

	/**
	 * A message with its numbered placeholders filled in one pass, so a value is never read as a pattern or a placeholder.
	 *
	 * @param {string}   text   Message with %s or %1$s, %2$s.
	 * @param {string[]} values Values, in order.
	 * @return {string} Message.
	 */
	function fill( text, values ) {
		var next = 0;
		return String( text ).replace( /%(?:(\d+)\$)?s/g, function ( match, number ) {
			var index = number ? parseInt( number, 10 ) - 1 : next++;
			return index < values.length ? String( values[ index ] ) : match;
		} );
	}

	/**
	 * The parts of a backup in a sentence: "Themes only", "Database, plugins and uploads".
	 *
	 * @param {string[]} parts Parts, in the order the backup lists them.
	 * @return {string} Phrase.
	 */
	function partsPhrase( parts ) {
		var names = strings.parts;
		var known = parts.filter( function ( part ) {
			return Object.prototype.hasOwnProperty.call( names.first, part );
		} );
		if ( 1 === known.length ) {
			return fill( names.only, [ names.first[ known[ 0 ] ] ] );
		}
		var text = known.length ? names.first[ known[ 0 ] ] : '';
		for ( var i = 1; i < known.length; i++ ) {
			text = fill( i === known.length - 1 ? names.last : names.next, [ text, names.later[ known[ i ] ] ] );
		}
		return text;
	}

	/**
	 * The question before a restore: which backup, which parts, and that the whole database is replaced when it is chosen.
	 *
	 * @param {string}   name  Name or date of the backup.
	 * @param {string[]} parts Chosen parts.
	 * @return {string} Question.
	 */
	function restoreQuestion( name, parts ) {
		var text = fill( strings.confirmRestore, [ name, partsPhrase( parts ) ] );
		if ( -1 !== parts.indexOf( 'database' ) ) {
			text += ' ' + strings.restoreDatabase;
		}
		return text + ' ' + strings.restoreSafety;
	}

	function formValues( form ) {
		var values = {};
		if ( ! form ) {
			return values;
		}
		Array.prototype.forEach.call( form.elements, function ( field ) {
			if ( ! field.name || field.disabled ) {
				return;
			}
			if ( ( 'radio' === field.type || 'checkbox' === field.type ) && ! field.checked ) {
				return;
			}
			// Fields can carry a name password managers do not match to logins, and send their value under data-rest-key.
			var name = field.getAttribute( 'data-rest-key' ) || field.name;
			if ( '[]' === name.slice( -2 ) ) {
				var key = name.slice( 0, -2 );
				values[ key ] = values[ key ] || [];
				values[ key ].push( field.value );
				return;
			}
			values[ name ] = field.value;
		} );
		return values;
	}

	/**
	 * Ask on the page before a destructive action, next to its button.
	 *
	 * The panel says what will happen, offers a clearly labelled button and
	 * Cancel, and takes keyboard focus. Cancel or Escape puts focus back.
	 *
	 * @param {HTMLElement} button  Button that asked.
	 * @param {string}      message What will happen.
	 * @param {string}      label   Label of the confirming button.
	 * @param {boolean}     danger  Whether the action removes something.
	 * @param {Function}    action  Runs when confirmed.
	 * @param {string}      [cancelLabel] Label of the other button, Cancel when empty.
	 * @param {Function}    [onCancel]    Runs when the other button is pressed.
	 */
	function confirmOnPage( button, message, label, danger, action, cancelLabel, onCancel ) {
		var old = document.querySelector( '.sb-confirm' );
		if ( old ) {
			old.parentNode.removeChild( old );
		}
		var panel = document.createElement( 'div' );
		panel.className = 'sb-confirm' + ( danger ? ' sb-confirm-danger' : '' );
		panel.setAttribute( 'role', 'group' );
		var text = document.createElement( 'p' );
		text.id = 'sb-confirm-' + uuid();
		text.tabIndex = -1;
		text.textContent = message;
		panel.setAttribute( 'aria-labelledby', text.id );
		var actions = document.createElement( 'div' );
		actions.className = 'sb-actions';
		var cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className = 'sb-btn sb-btn-secondary';
		cancel.textContent = cancelLabel || strings.cancel;
		var yes = document.createElement( 'button' );
		yes.type = 'button';
		yes.className = 'sb-btn ' + ( danger ? 'sb-btn-danger' : 'sb-btn-primary' );
		yes.textContent = label;
		actions.appendChild( cancel );
		actions.appendChild( yes );
		panel.appendChild( text );
		panel.appendChild( actions );

		var anchor = button.closest( '.sb-actions, .sb-row, .sb-event-row' ) || button;
		anchor.parentNode.insertBefore( panel, anchor.nextSibling );
		text.focus();

		function close() {
			if ( panel.parentNode ) {
				panel.parentNode.removeChild( panel );
			}
			button.focus();
		}
		cancel.addEventListener( 'click', function () {
			close();
			if ( onCancel ) {
				onCancel();
			}
		} );
		panel.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				close();
			}
		} );
		yes.addEventListener( 'click', function () {
			if ( panel.parentNode ) {
				panel.parentNode.removeChild( panel );
			}
			action();
		} );
	}

	/**
	 * Download a restore point through a form POST, so the browser saves the stream.
	 * The nonces travel in the request body, never in a URL.
	 *
	 * @param {string} pointId Restore point ID.
	 */
	function download( pointId, button ) {
		var panel = button.closest( '.sb-point-actions' );
		if ( panel ) {
			var preparing = panel.querySelector( '.sb-download-status' );
			if ( ! preparing ) {
				preparing = document.createElement( 'p' );
				preparing.className = 'sb-download-status sb-small';
				preparing.setAttribute( 'role', 'status' );
				panel.appendChild( preparing );
			}
			preparing.textContent = strings.preparingDownload;
		} else {
			notice( strings.preparingDownload, 'info' );
		}
		var form = document.createElement( 'form' );
		form.method = 'post';
		form.action = config.root + 'recovery/restore-points/' + pointId + '/download';
		form.hidden = true;
		[ [ '_wpnonce', config.restNonce ], [ config.nonceField, config.nonce ] ].forEach( function ( pair ) {
			var input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = pair[ 0 ];
			input.value = pair[ 1 ];
			form.appendChild( input );
		} );
		document.body.appendChild( form );
		form.submit();
		document.body.removeChild( form );
	}

	/**
	 * Sign in to staging: ask live for a one time token, then post it to staging.
	 *
	 * The tab opens during the click so popup blockers allow it. The token
	 * travels in a POST body, never in a URL.
	 *
	 * @param {number} pairId Pair ID.
	 */
	function openStaging( pairId ) {
		var tab = window.open( '', '_blank' );
		if ( tab ) {
			tab.opener = null;
			// The blank tab says what it waits for: staging's first page load can take several seconds.
			try {
				tab.document.title = strings.openingTab;
				tab.document.body.setAttribute( 'style', 'font: 16px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; margin: 4em auto; max-width: 36em; padding: 0 1em; color: #1e1e1e;' );
				tab.document.body.textContent = strings.openingTab;
			} catch ( e ) {
				// A tab that cannot be written to stays blank, as before.
			}
		}
		call( 'POST', 'staging/' + pairId + '/open' ).then( function ( result ) {
			var target = tab && ! tab.closed ? tab : window;
			var doc = target.document;
			var form = doc.createElement( 'form' );
			form.method = 'post';
			form.action = result.url;
			var field = doc.createElement( 'input' );
			field.type = 'hidden';
			field.name = result.field;
			field.value = result.token;
			form.appendChild( field );
			doc.body.appendChild( form );
			form.submit();
			if ( target !== window ) {
				notice( strings.opening, 'info' );
			}
		}, function ( error ) {
			notice( error.message, 'error' );
			if ( tab && ! tab.closed ) {
				// The new tab says why staging did not open, rather than closing at once.
				showInTab( tab, error.message );
			}
		} );
	}

	/**
	 * What removing staging loses: the count from the pull Home prepared, when there is one.
	 *
	 * @param {DOMStringMap} data The remove button's data.
	 * @return {string} A sentence to add, starting with a space.
	 */
	function removeWarning( data ) {
		var count = parseInt( data.unpulled, 10 ) || 0;
		if ( count <= 0 ) {
			// Not known, or none counted: files put on staging over FTP or by a script are never in the count.
			return ' ' + strings.unpulledUnknown;
		}
		return ' ' + ( 1 === count ? strings.unpulledOne : strings.unpulledMany.replace( '%s', count.toLocaleString() ) );
	}

	/**
	 * Write a short message into the blank tab opened for staging.
	 *
	 * @param {Window} tab     Tab opened by this page.
	 * @param {string} message What happened.
	 */
	function showInTab( tab, message ) {
		try {
			var doc = tab.document;
			doc.title = strings.notOpened;
			var main = doc.createElement( 'main' );
			main.setAttribute( 'style', 'font: 16px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; max-width: 36em; margin: 4em auto; padding: 0 1em; color: #1e1e1e;' );
			var heading = doc.createElement( 'h1' );
			heading.setAttribute( 'style', 'font-size: 1.4em;' );
			heading.textContent = strings.notOpened;
			var text = doc.createElement( 'p' );
			text.textContent = message;
			var close = doc.createElement( 'p' );
			close.textContent = strings.closeTab;
			main.appendChild( heading );
			main.appendChild( text );
			main.appendChild( close );
			doc.body.appendChild( main );
		} catch ( e ) {
			tab.close();
		}
	}

	/**
	 * Plan an undo, then run it at once when it was confirmed and needs no choice, or open its review.
	 *
	 * @param {number}   deploymentId Deployment job ID.
	 * @param {string[]} uuids        Resources.
	 * @param {boolean}  confirmed    Whether the person already confirmed this undo.
	 */
	function startRollback( deploymentId, uuids, confirmed ) {
		if ( ! uuids.length ) {
			notice( strings.chooseItems, 'error' );
			return;
		}
		var body = {
			deployment_id: deploymentId,
			uuids: uuids,
			operation_id: uuid()
		};
		var planning = false;
		call( 'POST', 'recovery/rollbacks', body ).then( function ( job ) {
			if ( 'planning' !== job.status ) {
				return job;
			}
			// A large undo compares its items over several requests. Once it is ready, the same request again
			// (the same operation ID) answers with the planned undo and whether it may skip its review.
			planning = true;
			starting();
			return planRollback( job ).then( function () {
				return call( 'POST', 'recovery/rollbacks', body );
			} );
		} ).then( function ( job ) {
			if ( planning ) {
				setBusy( false );
			}
			// Already confirmed, and nothing changed since or is blocked: no review page asks again.
			if ( confirmed && job.waiting_for_person && true === job.auto_runnable ) {
				startJob( 'recovery/rollbacks/' + job.id + '/approve' ).catch( fail );
				return;
			}
			finish( job );
		}, function ( error ) {
			if ( planning ) {
				hideStarting();
			}
			notice( error.message, 'error' );
		} );
	}

	/**
	 * Step an undo while it compares its items, until it is ready for review or ended.
	 *
	 * @param {Object} job Progress of the undo.
	 * @return {Promise<Object>} Last progress.
	 */
	function planRollback( job ) {
		if ( 'planning' !== job.status || job.done ) {
			return Promise.resolve( job );
		}
		return retryHost( function () {
			return call( 'POST', 'jobs/' + job.id + '/step', { owner: owner } );
		}, true ).then( function ( next ) {
			progress( next );
			return ( next.busy ? wait( next.retry_after > 0 ? next.retry_after : config.retrySeconds ) : Promise.resolve() ).then( function () {
				return planRollback( next );
			} );
		} );
	}

	/**
	 * The items ticked in the Undo panel. A plugin or theme row stands for every file it lists,
	 * so ticking it ticks them all, and Undo always puts the whole package back.
	 *
	 * @param {HTMLFormElement} form The checkpoint form.
	 * @return {string[]} Resource IDs.
	 */
	function checkedUuids( form ) {
		var uuids = [];
		Array.prototype.forEach.call( form.querySelectorAll( 'input[type="checkbox"]:checked' ), function ( box ) {
			if ( box.disabled ) {
				return;
			}
			if ( box.getAttribute( 'data-uuids' ) ) {
				uuids = uuids.concat( box.getAttribute( 'data-uuids' ).split( ' ' ).filter( Boolean ) );
			} else if ( box.name === 'uuids[]' ) {
				uuids.push( box.value );
			}
		} );
		return uuids;
	}

	/**
	 * The question before undoing ticked items: how many, how many are removed and how many overwritten.
	 *
	 * @param {HTMLFormElement} form  The checkpoint form.
	 * @param {number}          count Ticked items.
	 * @return {string} Question.
	 */
	function undoQuestion( form, count ) {
		var removes = form.querySelectorAll( 'input[data-undo="remove"]:checked:not(:disabled)' ).length;
		var overwrites = form.querySelectorAll( 'input[data-undo="restore"]:checked:not(:disabled)' ).length;
		var text = ( 1 === count ? strings.confirmUndoOne : strings.confirmUndoMany ).replace( '%s', count.toLocaleString() );
		if ( removes > 0 ) {
			text += ' ' + pluralText( 'undoRemoves', removes );
		}
		if ( overwrites > 0 ) {
			text += ' ' + pluralText( 'undoOverwrites', overwrites );
		}
		return text;
	}

	// Home: staging setup options.
	var stagingForm = document.getElementById( 'stagebridge-staging-form' );
	var createOperation = uuid();
	if ( stagingForm ) {
		var toggle = function () {
			var values = formValues( stagingForm );
			var separate = 'separate' === values.database;
			// Read the box itself: formValues() skips it while its row is hidden.
			var liveSecret = stagingForm.querySelector( '[data-rest-key="db_use_live_password"]' );
			var show = {
				slug: 'subdomain' !== values.topology,
				url: 'subdomain' === values.topology,
				path: 'subdomain' === values.topology,
				db_note: separate,
				db_host: separate,
				db_name: separate,
				db_user: separate,
				db_use_live_password: separate,
				db_password: separate && ! ( liveSecret && liveSecret.checked ),
				email_redirect: 'redirect' === values.email
			};
			Object.keys( show ).forEach( function ( name ) {
				var row = stagingForm.querySelector( '.stagebridge-field-' + name );
				if ( row ) {
					row.hidden = ! show[ name ];
					// A hidden field is never sent and never offered to autofill.
					Array.prototype.forEach.call( row.querySelectorAll( 'input' ), function ( input ) {
						input.disabled = ! show[ name ];
					} );
				}
			} );
		};
		stagingForm.addEventListener( 'change', toggle );
		toggle();
	}

	/**
	 * What is missing from the staging form before anything can run.
	 *
	 * @param {Object} values Form values.
	 * @return {string} The message, empty when the form is complete.
	 */
	function stagingFormError( values ) {
		if ( 'subdomain' === values.topology && ! String( values.path || '' ).trim() ) {
			return strings.folderNeeded;
		}
		return '';
	}

	/**
	 * Create staging: check the server, then make it when every check passed.
	 *
	 * @param {HTMLElement} button The Create staging button.
	 */
	function createStaging( button ) {
		var report = document.getElementById( 'stagebridge-preflight' );
		var preflightPassed = false;
		var values = formValues( stagingForm );
		if ( ! values.topology ) {
			values.topology = 'subfolder';
			values.slug = values.slug || 'staging';
		}
		report.textContent = '';
		var missing = stagingFormError( values );
		if ( missing ) {
			// Nothing runs: the message stands where the person is looking, next to the form's button.
			var problem = document.createElement( 'p' );
			problem.className = 'stagebridge-form-error';
			problem.textContent = missing;
			report.appendChild( problem );
			// One alert only: the notice area announces it, so the inline copy next to the form stays quiet.
			notice( missing, 'error' );
			return;
		}
		starting();
		notice( strings.checking, 'info' );
		call( 'POST', 'staging/preflight', values ).then( function ( result ) {
			if ( result.database ) {
				// Say what was chosen where the result appears, not only in the folded options.
				var chosen = document.createElement( 'p' );
				chosen.className = 'stagebridge-database-chosen';
				chosen.textContent = result.database.note;
				report.appendChild( chosen );
				var choice = document.getElementById( 'stagebridge-database-choice' );
				if ( choice ) {
					choice.textContent = result.database.note;
				}
			}
			if ( ! result.passed ) {
				var list = document.createElement( 'ul' );
				list.className = 'sb-checks';
				result.checks.forEach( function ( check ) {
					if ( 'pass' === check.status ) {
						return;
					}
					var item = document.createElement( 'li' );
					item.className = 'stagebridge-check-' + check.status;
					// The status is a word, never only a color.
					var strong = document.createElement( 'strong' );
					strong.textContent = ( strings.checks[ check.status ] || check.status ) + ' ';
					item.appendChild( strong );
					item.appendChild( document.createTextNode( check.message ) );
					list.appendChild( item );
				} );
				report.appendChild( list );
				hideStarting();
				notice( strings.preflightFail, 'error' );
				return null;
			}
			preflightPassed = true;
			// The server check is over: the progress line says what happens next.
			notice( '' );
			values.operation_id = createOperation;
			if ( 'auto' === values.database && result.database && result.database.prefix && ! values.prefix ) {
				// Create uses the table prefix the check showed. The server checks it again and refuses it if it is taken now.
				values.prefix = result.database.prefix;
			}
			return startJob( 'staging', values );
		} ).catch( function ( error ) {
			if ( ! preflightPassed ) {
				hideStarting();
			}
			fail( error );
		} );
	}

	// Home: the review panel.
	var drawer = document.getElementById( 'sb-drawer' );
	var drawerOpener = null;
	var afterDrawerClose = null;
	var afterDrawerOpen = null;

	function openDrawer( opener ) {
		if ( ! drawer ) {
			// Home was drawn in place after a check ended: the review panel is only on a loaded page.
			if ( opener && opener.dataset && opener.dataset.stagebridgeReviewOpen ) {
				window.location.href = config.homeUrl + '&review=' + parseInt( opener.dataset.stagebridgeReviewOpen, 10 );
			}
			return;
		}
		drawerOpener = opener || document.querySelector( '[data-stagebridge-review-open]' );
		drawer.hidden = false;
		document.body.classList.add( 'sb-drawer-on' );
		if ( drawerOpener ) {
			drawerOpener.setAttribute( 'aria-expanded', 'true' );
		}
		// Focus starts on Close, as in the WordPress media and block editor dialogs.
		drawer.querySelector( '.sb-close' ).focus();
		if ( afterDrawerOpen ) {
			afterDrawerOpen();
		}
	}

	function closeDrawer() {
		if ( ! drawer || drawer.hidden ) {
			return;
		}
		drawer.hidden = true;
		document.body.classList.remove( 'sb-drawer-on' );
		if ( drawerOpener ) {
			drawerOpener.setAttribute( 'aria-expanded', 'false' );
			drawerOpener.focus();
		}
		if ( afterDrawerClose ) {
			afterDrawerClose();
		}
	}

	if ( drawer ) {
		drawer.querySelector( '.sb-drawer-backdrop' ).addEventListener( 'click', closeDrawer );
		drawer.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				closeDrawer();
				return;
			}
			if ( 'Tab' !== event.key ) {
				return;
			}
			// Keep focus inside the panel while it is open.
			var focusable = drawer.querySelectorAll( 'button:not([disabled]), input:not([disabled]), summary, a[href]' );
			if ( ! focusable.length ) {
				return;
			}
			var first = focusable[ 0 ];
			var last = focusable[ focusable.length - 1 ];
			if ( event.shiftKey && ( document.activeElement === first || document.activeElement === drawer.querySelector( '.sb-drawer-panel' ) ) ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && document.activeElement === last ) {
				event.preventDefault();
				first.focus();
			}
		} );

		// Every choice made in the review is saved one at a time, in the order it was made, so quick
		// clicks never overlap. While one is saving the pull button waits. A choice that could not be
		// saved is shown and keeps the button off until the review is reloaded, because what runs
		// must be what the screen shows. The button sends the selection version the last save returned.
		var approveButton = drawer.querySelector( '[data-stagebridge-approve]' );
		var choiceQueue = Promise.resolve();
		var choicesSaving = 0;
		var choiceFailed = false;
		// Set when the review is about to reload: nothing may be approved from the screen that is going away.
		var reviewReloading = false;
		// Ticks sent but not answered yet, as a change in the button's count: the button shows the latest
		// choice at once, and the server's count, always the answer to the newest tick, replaces it.
		var pendingChanges = 0;
		var pendingLeft = 0;
		var pendingRemovals = 0;
		var choiceSeq = 0;
		var countedSeq = 0;

		function refreshApprove() {
			if ( ! approveButton ) {
				return;
			}
			var ticked = Math.max( 0, ( parseInt( approveButton.dataset.count, 10 ) || 0 ) + pendingChanges );
			var choices = ( parseInt( approveButton.dataset.choices, 10 ) || 0 ) + Math.max( 0, ( parseInt( approveButton.dataset.left, 10 ) || 0 ) + pendingLeft );
			var removals = Math.max( 0, ( parseInt( approveButton.dataset.removals, 10 ) || 0 ) + pendingRemovals );
			approveButton.textContent = 0 === ticked && choices > 0 ? strings.saveChoices : approveText( approveButton.dataset.direction, ticked, removals );
			approveButton.disabled = choicesSaving > 0 || choiceFailed || reviewReloading || ( ticked < 1 && choices < 1 );
			var line = document.getElementById( 'sb-drawer-saving' );
			if ( line ) {
				line.hidden = choicesSaving < 1 || choiceFailed;
			}
		}

		/**
		 * Take the counts the server worked out for the button, as saved: its count and wording
		 * follow the ticks and the choices left for later, never clicks counted here.
		 *
		 * @param {Object} result Response of a saved choice.
		 * @param {number} seq Order the choice was made in.
		 * @return {boolean} Whether the response carried counts.
		 */
		function takeCounts( result, seq ) {
			var counts = result && result.counts;
			if ( ! approveButton || ! counts ) {
				return false;
			}
			if ( seq && seq < countedSeq ) {
				// The answer to an older tick never replaces the count of a newer one.
				return true;
			}
			countedSeq = Math.max( countedSeq, seq || 0 );
			approveButton.dataset.count = String( counts.changes );
			approveButton.dataset.choices = String( counts.choices );
			approveButton.dataset.left = String( counts.left );
			approveButton.dataset.removals = String( counts.removals || 0 );
			approveButton.dataset.counted = '1';
			return true;
		}

		/**
		 * Show the rows the server says another row moved: an owner's overlay removals, a plugin's switch.
		 *
		 * @param {Object} result Response of a saved choice.
		 */
		function takeRows( result ) {
			var rows = result && result.rows;
			var waiting = ( result && result.waiting ) || {};
			Object.keys( waiting ).forEach( function ( uuid ) {
				// A setting whose page is left out, or comes along again (SettingTargets).
				var note = document.getElementById( 'sb-target-' + uuid );
				if ( note ) {
					note.hidden = ! waiting[ uuid ];
				}
			} );
			if ( ! rows ) {
				return;
			}
			Object.keys( rows ).forEach( function ( uuid ) {
				var box = document.getElementById( 'sb-include-' + uuid );
				if ( ! box ) {
					return;
				}
				if ( box.dataset.saving ) {
					// The person clicked this box again, or its own tick is still waiting: that one is saved next and
					// settles it. How the row is saved until then is kept for that (settleBox()).
					box.dataset.saved = JSON.stringify( rows[ uuid ] );
					return;
				}
				box.checked = ! rows[ uuid ].deferred;
				box.disabled = !! rows[ uuid ].held;
				var item = box.closest ? box.closest( '.sb-item' ) : null;
				if ( item ) {
					item.classList.toggle( 'sb-item-later', !! rows[ uuid ].deferred );
				}
			} );
		}

		function choiceError( message ) {
			choiceFailed = true;
			var area = document.getElementById( 'sb-drawer-error' );
			if ( area ) {
				area.textContent = '';
				var text = document.createElement( 'span' );
				text.textContent = ( message ? message + ' ' : '' ) + strings.choiceFailed + ' ';
				area.appendChild( text );
				var reload = document.createElement( 'button' );
				reload.type = 'button';
				reload.className = 'sb-btn-link sb-small';
				reload.textContent = strings.reloadReview;
				reload.addEventListener( 'click', function () { window.location.reload(); } );
				area.appendChild( reload );
				area.hidden = false;
			}
			notice( ( message ? message + ' ' : '' ) + strings.choiceFailed, 'error' );
			refreshApprove();
		}

		// Ticks that wait for the save in progress go together in the next request, in the order they were made.
		var waitingTicks = null;
		// Most ticks one request takes: DeploymentService::TICKS_AT_ONCE.
		var TICKS_AT_ONCE = 20;

		/**
		 * Save a tick. The first one is sent at once. Ticks made while it is being saved wait and are sent
		 * together. The pull button stays off until every one of them is answered.
		 *
		 * @param {string} jobId Job ID.
		 * @param {Object} what What is ticked: uuid, package with its part, or folder, and defer.
		 * @param {Object} pending Change in the button's counts.
		 * @return {Promise} The answer for this tick.
		 */
		function saveTick( jobId, what, pending ) {
			var tick = { what: what, pending: pending, seq: ++choiceSeq };
			choicesSaving++;
			pendingChanges += pending.changes;
			pendingLeft += pending.left;
			pendingRemovals += pending.removals;
			refreshApprove();
			var answer = new Promise( function ( resolve, reject ) {
				tick.resolve = resolve;
				tick.reject = reject;
			} );
			if ( waitingTicks && waitingTicks.length < TICKS_AT_ONCE ) {
				waitingTicks.push( tick );
				return answer;
			}
			var ticks = [ tick ];
			waitingTicks = ticks;
			choiceQueue = choiceQueue.then( function () {
				if ( waitingTicks === ticks ) {
					waitingTicks = null;
				}
				return sendTicks( jobId, ticks );
			} );
			return answer;
		}

		/** A tick was answered: it no longer waits, and the server's counts hold it. */
		function tickAnswered( tick ) {
			choicesSaving--;
			pendingChanges -= tick.pending.changes;
			pendingLeft -= tick.pending.left;
			pendingRemovals -= tick.pending.removals;
		}

		/**
		 * Send ticks in one request, then those the server did not get to in another.
		 *
		 * @param {string} jobId Job ID.
		 * @param {Array} ticks Ticks in the order they were made.
		 * @return {Promise} Settled when every tick is answered. It never fails.
		 */
		function sendTicks( jobId, ticks ) {
			function failed( error ) {
				ticks.forEach( tickAnswered );
				var data = error && error.data;
				if ( data && true === data.unchanged && 'number' === typeof data.selection && approveButton ) {
					// Refused before anything changed: the screen still shows what is saved, so the
					// review stays usable with the version the server now holds.
					approveButton.dataset.selection = String( data.selection );
					notice( error.message, 'error' );
					refreshApprove();
				} else {
					choiceError( error && error.message );
				}
				ticks.forEach( function ( tick ) { tick.reject( error ); } );
			}
			if ( choiceFailed ) {
				// The screen no longer shows what is saved, so nothing more is sent until it is reloaded.
				failed( new Error( '' ) );
				return Promise.resolve();
			}
			// The version this page shows, read when the ticks are sent: the server refuses them all
			// if another tab changed the check since (DeploymentService::change_selection()).
			var expected = parseInt( approveButton.dataset.selection, 10 ) || 0;
			var seconds = config.choiceSeconds || 45;
			var sent = 1 === ticks.length
				? request( 'POST', 'deployments/' + jobId + '/defer', Object.assign( {}, ticks[ 0 ].what, { expected: expected } ), seconds )
				: request( 'POST', 'deployments/' + jobId + '/ticks', { expected: expected, ticks: ticks.map( function ( tick ) { return tick.what; } ) }, seconds );
			return sent.then( function ( result ) {
				var answers = 1 === ticks.length ? [ { saved: true, conflicts: result && result.conflicts } ] : ( result && result.results ) || [];
				if ( ! answers.length ) {
					failed( new Error( '' ) );
					return undefined;
				}
				var answered = ticks.slice( 0, answers.length );
				var rest = ticks.slice( answers.length );
				answered.forEach( tickAnswered );
				if ( approveButton && 'number' === typeof ( result && result.selection ) ) {
					approveButton.dataset.selection = String( result.selection );
				}
				takeCounts( result, answered[ answered.length - 1 ].seq );
				takeRows( result );
				refreshApprove();
				answered.forEach( function ( tick, index ) {
					var one = answers[ index ];
					if ( one.saved ) {
						tick.resolve( { conflicts: one.conflicts, counts: result && result.counts, row: one.row } );
						return;
					}
					if ( one.unchanged ) {
						notice( one.message, 'error' );
					} else {
						choiceError( one.message );
					}
					var refused = new Error( one.message );
					refused.row = one.row;
					tick.reject( refused );
				} );
				return rest.length ? sendTicks( jobId, rest ) : undefined;
			}, failed );
		}

		function saveChoice( path, body, pending ) {
			// A tick made after this choice is never sent before it.
			waitingTicks = null;
			var seq = ++choiceSeq;
			var changes = pending ? pending.changes : 0;
			var left = pending ? pending.left : 0;
			var removals = pending && pending.removals ? pending.removals : 0;
			choicesSaving++;
			pendingChanges += changes;
			pendingLeft += left;
			pendingRemovals += removals;
			refreshApprove();
			var saved = choiceQueue.then( function () {
				if ( choiceFailed ) {
					// The screen no longer shows what is saved, so nothing more is sent until it is reloaded.
					throw new Error( '' );
				}
				// The version this page shows, read when the choice is sent: the server refuses the
				// choice if another tab changed the check since (DeploymentService::change_selection()).
				body.expected = parseInt( approveButton.dataset.selection, 10 ) || 0;
				return request( 'POST', path, body, config.choiceSeconds || 45 );
			} );
			choiceQueue = saved.then( function () {}, function () {} );
			return saved.then( function ( result ) {
				choicesSaving--;
				pendingChanges -= changes;
				pendingLeft -= left;
				pendingRemovals -= removals;
				if ( approveButton && result && 'number' === typeof result.selection ) {
					approveButton.dataset.selection = String( result.selection );
				}
				takeCounts( result, seq );
				takeRows( result );
				refreshApprove();
				return result;
			}, function ( error ) {
				choicesSaving--;
				pendingChanges -= changes;
				pendingLeft -= left;
				pendingRemovals -= removals;
				var data = error && error.data;
				if ( data && true === data.unchanged && 'number' === typeof data.selection && approveButton ) {
					// Refused before anything changed: the screen still shows what is saved, so the
					// review stays usable with the version the server now holds.
					approveButton.dataset.selection = String( data.selection );
					notice( error.message, 'error' );
					refreshApprove();
					throw error;
				}
				choiceError( error && error.message );
				throw error;
			} );
		}

		drawer.addEventListener( 'change', function ( event ) {
			var input = event.target;
			if ( ! input.classList || ! input.classList.contains( 'sb-product-field' ) ) {
				return;
			}
			var fields = input.closest( '.sb-product-fields' );
			var selected = Array.prototype.map.call( fields.querySelectorAll( 'input:checked' ), function ( box ) { return box.value; } );
			Array.prototype.forEach.call( fields.querySelectorAll( 'input' ), function ( box ) { box.disabled = true; } );
			saveChoice( 'deployments/' + fields.dataset.job + '/defer', { uuid: fields.dataset.uuid, defer: false, fields: selected } ).then( function () {
				Array.prototype.forEach.call( fields.querySelectorAll( 'input' ), function ( box ) { box.disabled = false; } );
			}, function () {} );
		} );

		/**
		 * Show a box as its row is saved, once its own tick is answered. Another tick may have moved the row
		 * while this one waited, so what was clicked is not always what is saved.
		 *
		 * @param {HTMLElement} box The box.
		 * @param {HTMLElement} row Its row.
		 * @param {Object|null} answer How the server says the row ended, when it does.
		 * @param {boolean} otherwise Whether it is ticked when nothing says so.
		 */
		function settleBox( box, row, answer, otherwise ) {
			var saved = answer || ( box.dataset.saved ? JSON.parse( box.dataset.saved ) : null );
			delete box.dataset.saved;
			box.checked = saved ? ! saved.deferred : otherwise;
			if ( saved ) {
				box.disabled = !! saved.held;
			}
			row.classList.toggle( 'sb-item-later', ! box.checked );
		}

		// Unticking a change leaves it for later. It is saved at once and the button counts what goes.
		// The box stays clickable while its tick is saving: a click made meanwhile waits, the row
		// shows it is saving, and once the first save is done the box's latest state is saved too.
		// So a click is never lost, and what is saved always ends as the box shows.
		function saveInclude( box ) {
			var row = box.closest( '.sb-item' );
			var include = box.checked;
			box.dataset.saving = '1';
			row.classList.add( 'sb-item-saving' );
			row.setAttribute( 'aria-busy', 'true' );
			// A plugin or theme is left out or included with all its files.
			var what = box.dataset.package ? { package: box.dataset.package, defer: ! include } : { uuid: box.dataset.uuid, defer: ! include };
			if ( box.dataset.folder ) {
				what = { folder: box.dataset.folder, defer: ! include };
			}
			if ( box.dataset.package && box.dataset.part ) {
				what.part = box.dataset.part;
			}
			function done() {
				delete box.dataset.saving;
				row.classList.remove( 'sb-item-saving' );
				row.removeAttribute( 'aria-busy' );
			}
			// The button counts this tick at once; the server's count replaces it when this tick is saved.
			// A box to bring an item back was never a change left for later, and a removal is counted apart too.
			// An overlay removal listed with its page, post or product is counted on that row only.
			var pending = box.dataset.withOwner ? { changes: 0, left: 0, removals: 0 } : { changes: include ? 1 : -1, left: box.dataset.bringBack ? 0 : ( include ? -1 : 1 ), removals: box.dataset.removal ? ( include ? 1 : -1 ) : 0 };
			saveTick( box.dataset.job, what, pending ).then( function ( result ) {
				if ( result && result.conflicts > 0 ) {
					// Files changed on both sites are now asked about. The button is locked first, so the review that is going away cannot be approved.
					// Ticks made meanwhile are saved before the page goes.
					reviewReloading = true;
					refreshApprove();
					choiceQueue.then( function () { window.location.reload(); } );
					return;
				}
				done();
				if ( ! result || ! result.counts ) {
					// The server could not say which rows moved, so what it said before this tick is out of date.
					delete box.dataset.saved;
					var count = ( parseInt( approveButton.dataset.count, 10 ) || 0 ) + pending.changes;
					approveButton.dataset.count = String( Math.max( 0, count ) );
					approveButton.dataset.left = String( Math.max( 0, ( parseInt( approveButton.dataset.left, 10 ) || 0 ) + pending.left ) );
					approveButton.dataset.removals = String( Math.max( 0, ( parseInt( approveButton.dataset.removals, 10 ) || 0 ) + pending.removals ) );
				}
				if ( box.checked !== include ) {
					// The person clicked again while this was saving: save that click now.
					saveInclude( box );
					return;
				}
				settleBox( box, row, result && result.row, include );
				refreshApprove();
			}, function ( error ) {
				// The box shows what is saved: as it was before the click, or as another tick left it.
				done();
				settleBox( box, row, error && error.row, ! include );
			} );
		}

		drawer.addEventListener( 'change', function ( event ) {
			var box = event.target;
			if ( ! box.classList || ! box.classList.contains( 'sb-include' ) ) {
				return;
			}
			if ( box.dataset.saving ) {
				// Saved when the save in progress is done.
				return;
			}
			saveInclude( box );
		} );

		// A choice for an item changed on both sites is saved as soon as it is made.
		drawer.addEventListener( 'change', function ( event ) {
			var input = event.target;
			if ( 'radio' !== input.type ) {
				return;
			}
			var box = input.closest( '.sb-conflict' );
			if ( ! box ) {
				return;
			}
			var whole = box.querySelector( '.sb-whole-group' );
			var state = box.querySelector( '.sb-conflict-state' );
			state.textContent = strings.saving;
			saveChoice( 'deployments/' + box.dataset.job + '/resolve', {
				uuid: box.dataset.uuid,
				resolution: input.value,
				whole_group: !! ( whole && ( 'hidden' === whole.type || whole.checked ) )
			} ).then( function ( result ) {
				state.textContent = strings.decided;
				// Taking the source version is a change and counts on the button; other choices do not.
				var takes = 'keep_source' === input.value || 'confirm_deletion' === input.value;
				if ( result && result.counts ) {
					box.dataset.takes = takes ? '1' : '0';
					refreshApprove();
				} else if ( approveButton && takes !== ( '1' === box.dataset.takes ) ) {
					var step = takes ? 1 : -1;
					approveButton.dataset.count = String( Math.max( 0, ( parseInt( approveButton.dataset.count, 10 ) || 0 ) + step ) );
					approveButton.dataset.choices = String( Math.max( 0, ( parseInt( approveButton.dataset.choices, 10 ) || 0 ) - step ) );
					box.dataset.takes = takes ? '1' : '0';
					refreshApprove();
				}
			}, function ( error ) {
				input.checked = false;
				state.textContent = error.message;
			} );
		} );

		// One answer for every choice a full restore caused: saved like a single choice, then shown.
		drawer.addEventListener( 'click', function ( event ) {
			var all = event.target.closest ? event.target.closest( '[data-stagebridge-restore-all]' ) : null;
			if ( ! all ) {
				return;
			}
			all.disabled = true;
			saveChoice( 'deployments/' + all.dataset.job + '/resolve', {
				uuid: all.dataset.uuid,
				resolution: all.dataset.stagebridgeRestoreAll,
				restored: true
			} ).then( function () {
				window.location.href = config.homeUrl + '&review=' + all.dataset.job;
			}, function ( error ) {
				all.disabled = false;
				notice( error.message, 'error' );
			} );
		} );

		// Both versions of an item load only when someone asks to see them.
		Array.prototype.forEach.call( drawer.querySelectorAll( '.sb-versions' ), function ( details ) {
			details.addEventListener( 'toggle', function () {
				if ( ! details.open || details.dataset.loaded ) {
					return;
				}
				details.dataset.loaded = '1';
				var body = details.querySelector( '.sb-versions-body' );
				body.textContent = strings.loading;
				call( 'GET', 'deployments/' + details.dataset.job + '/conflicts/' + details.dataset.uuid ).then( function ( detail ) {
					body.textContent = '';
					var table = document.createElement( 'table' );
					table.className = 'sb-versions-table';
					var head = table.createTHead().insertRow();
					[ strings.field, details.dataset.source, details.dataset.destination ].forEach( function ( title ) {
						var th = document.createElement( 'th' );
						th.scope = 'col';
						th.textContent = title;
						head.appendChild( th );
					} );
					var fields = detail.fields.slice();
					[ detail.source, detail.destination ].forEach( function ( side ) {
						Object.keys( side || {} ).forEach( function ( key ) {
							if ( fields.indexOf( key ) < 0 ) {
								fields.push( key );
							}
						} );
					} );
					if ( ! fields.length ) {
						fields.push( '' );
					}
					var tbody = table.createTBody();
					fields.forEach( function ( field ) {
						var row = tbody.insertRow();
						var th = document.createElement( 'th' );
						th.scope = 'row';
						// The field's name for people; its key only when the server has none.
						th.textContent = ( detail.labels && detail.labels[ field ] ) || field;
						row.appendChild( th );
						[ detail.source, detail.destination ].forEach( function ( side ) {
							var cell = row.insertCell();
							if ( null === side ) {
								cell.textContent = strings.deleted;
								return;
							}
							var pre = document.createElement( 'pre' );
							// A value can scroll, so it takes keyboard focus.
							pre.tabIndex = 0;
							pre.className = 'stagebridge-value';
							pre.textContent = undefined === side[ field ] ? '' : side[ field ];
							// The stored value stays one hover away when the readable one differs from it.
							var raw = side === detail.source ? detail.source_raw : detail.destination_raw;
							if ( raw && undefined !== raw[ field ] && raw[ field ] !== pre.textContent ) {
								pre.title = raw[ field ];
							}
							cell.appendChild( pre );
						} );
					} );
					body.appendChild( table );
				}, function ( error ) {
					details.dataset.loaded = '';
					body.textContent = error.message;
				} );
			} );
		} );

		if ( drawer.classList.contains( 'sb-open-on-load' ) ) {
			openDrawer( null );
		}
	}

	/**
	 * Folders that only staging closes to visitors, of the ticked rows and of files past the end of a cut list.
	 *
	 * @param {HTMLElement} button The button that starts the pull.
	 * @return {string[]} Folder names, each once.
	 */
	function closedFolders( button ) {
		var names = String( button.dataset.closed || '' ).split( ', ' );
		Array.prototype.forEach.call( document.querySelectorAll( '.sb-include[data-closed]' ), function ( box ) {
			if ( box.checked ) {
				names = names.concat( String( box.dataset.closed ).split( ', ' ) );
			}
		} );
		return names.filter( function ( name, index ) {
			return '' !== name && index === names.indexOf( name );
		} );
	}

	/**
	 * Approve a reviewed pull or push and show it running on the home screen.
	 *
	 * @param {number} jobId Job ID.
	 */
	function approve( jobId, clicked, confirmed ) {
		var button = clicked || document.querySelector( '[data-stagebridge-approve="' + jobId + '"]' );
		// A button that shows as off never starts a pull, also when another copy of it is on.
		if ( ! button || button.disabled || 'true' === button.getAttribute( 'aria-disabled' ) || Array.prototype.some.call( document.querySelectorAll( '[data-stagebridge-approve="' + jobId + '"]' ), function ( other ) { return other.disabled; } ) ) {
			return;
		}
		// A pull that removes something from live asks once more, with the count (Daniel, 2026-12-06).
		// Only a pull into live removes from live: a push to staging is a copy of live and asks nothing.
		var removals = 'pull' === button.dataset.direction ? parseInt( button.dataset.removals, 10 ) || 0 : 0;
		var closed = 'pull' === button.dataset.direction ? closedFolders( button ) : [];
		if ( ( removals > 0 || closed.length > 0 ) && ! confirmed ) {
			// Files of a folder only staging closes to visitors could be opened on live: said in the same question.
			var question = closed.length ? fill( strings.closedConfirm, [ closed.join( ', ' ) ] ) + ' ' : '';
			question += removals > 0 ? pluralText( 'removeConfirm', removals ) : strings.pullNow;
			confirmOnPage( button, question, removals > 0 ? strings.pullAndRemove : strings.pullAnyway, true, function () {
				approve( jobId, button, true );
			} );
			return;
		}
		var body = button && '' !== ( button.dataset.selection || '' ) ? { selection: parseInt( button.dataset.selection, 10 ) } : undefined;
		closeDrawer();
		var opener = document.querySelector( '[data-stagebridge-review-open]' );
		if ( opener ) {
			// The review is over: its button goes, the progress takes its place.
			opener.hidden = true;
		}
		startJob( 'deployments/' + jobId + '/approve', body ).catch( function ( error ) {
			if ( opener ) {
				opener.hidden = false;
			}
			fail( error );
			if ( error && error.data && true === error.data.check_again ) {
				offerCheckAgain( opener );
			}
		} );
	}

	/**
	 * The review was refused because it is out of date: Check again shows at once, with no reload, and its
	 * Pull button is switched off, since approving it again would only be refused again.
	 *
	 * @param {HTMLElement|null} opener The review's Pull button.
	 */
	function offerCheckAgain( opener ) {
		var line = document.getElementById( 'sb-stale' );
		// Where the line holds only words, Check again is the button beside it, and the notice says why.
		if ( line && Array.prototype.some.call( line.childNodes, function ( node ) {
			return 3 !== node.nodeType;
		} ) ) {
			// The page notice says why: the line keeps only its Check again button.
			Array.prototype.forEach.call( line.childNodes, function ( node ) {
				if ( 3 === node.nodeType ) {
					node.textContent = '';
				}
			} );
			line.hidden = false;
			// Only where Check again is offered: elsewhere the button stays, and the notice says what to do.
			if ( opener ) {
				opener.disabled = true;
			}
		}
	}

	// Coming from the staging dashboard: the button to press is the one that pulls from staging.
	if ( -1 !== window.location.search.indexOf( 'from=staging' ) ) {
		var pull = document.querySelector( '[data-stagebridge-check][data-direction="push"]' );
		if ( pull ) {
			pull.focus();
		}
	}

	// Settings.
	var appearanceForm = document.getElementById( 'stagebridge-appearance-form' );
	if ( appearanceForm ) {
		appearanceForm.addEventListener( 'change', function ( event ) {
			var choice = event.target;
			if ( 'color_scheme' !== choice.name || ! choice.checked ) {
				return;
			}
			var choices = appearanceForm.querySelectorAll( 'input' );
			Array.prototype.forEach.call( choices, function ( radio ) { radio.disabled = true; } );
			return call( 'POST', 'settings', { color_scheme: choice.value } ).then( function () {
				var root = document.querySelector( '.stagebridge' );
				[ 'light', 'dark', 'system' ].forEach( function ( scheme ) {
					if ( root ) { root.classList.remove( 'sb-scheme-' + scheme ); }
					document.body.classList.remove( 'stagebridge-scheme-' + scheme );
				} );
				if ( root ) { root.classList.add( 'sb-scheme-' + choice.value ); }
				document.body.classList.add( 'stagebridge-scheme-' + choice.value );
				notice( strings.saved, 'success' );
			}, function ( error ) {
				notice( error.message, 'error' );
			} ).then( function () {
				Array.prototype.forEach.call( choices, function ( radio ) { radio.disabled = false; } );
			} );
		} );
	}
	var saveSettings = document.getElementById( 'stagebridge-save-settings' );
	if ( saveSettings ) {
		saveSettings.addEventListener( 'click', function () {
			var scope = formValues( document.getElementById( 'stagebridge-settings-form' ) ).scope || [];
			if ( ! scope.length ) {
				notice( strings.chooseParts, 'error' );
				return;
			}
			var keep = formValues( document.getElementById( 'stagebridge-retention-form' ) );
			Object.keys( keep ).forEach( function ( key ) {
				keep[ key ] = parseInt( keep[ key ], 10 ) || 0;
			} );
			var background = document.getElementById( 'stagebridge-background-check' );
			var settings = { scope: scope };
			if ( background ) {
				settings.background_check = background.checked;
			}
			call( 'POST', 'settings', settings ).then( function () {
				return call( 'POST', 'recovery/settings', keep );
			} ).then( function ( saved ) {
				// Lowering "Full backups to keep" says how many go, and when.
				var over = saved && saved.excess ? parseInt( saved.excess, 10 ) || 0 : 0;
				notice( over > 0 ? pluralText( 'excessPoints', over ) : strings.saved, 'success' );
				showNotice();
			}, function ( error ) {
				notice( error.message, 'error' );
			} );
		} );
	}

	/**
	 * Where a person follows or cancels the job something waits for.
	 *
	 * @param {Object} job Job ID and kind.
	 * @return {string} Address, or empty.
	 */
	function blockingUrl( job ) {
		if ( 'restore_point' === job.kind || 'full_restore' === job.kind ) {
			return config.historyUrl + '&tab=backups';
		}
		if ( 'rollback' === job.kind ) {
			return config.historyUrl + '&rollback=' + job.job_id;
		}
		return config.homeUrl;
	}

	/**
	 * Where a removal started with data-return goes when it ends, or empty for Home.
	 *
	 * @type {string}
	 */
	var removeReturn = '';

	/**
	 * An address on this site, or empty for anything else.
	 *
	 * @param {string} address Address.
	 * @return {string} The address, or empty.
	 */
	function sameSite( address ) {
		if ( ! address ) {
			return '';
		}
		try {
			var url = new URL( address, window.location.href );
			return url.origin === window.location.origin && ( 'https:' === url.protocol || 'http:' === url.protocol ) ? url.href : '';
		} catch ( e ) {
			return '';
		}
	}

	Array.prototype.forEach.call( document.querySelectorAll( '.stagebridge-cache-testing' ), function ( toggle ) {
		toggle.addEventListener( 'change', function () {
			var wanted = toggle.checked;
			toggle.disabled = true;
			call( 'POST', 'staging/' + toggle.getAttribute( 'data-pair' ) + '/cache-testing', { enabled: wanted } ).then( function () {
				notice( ( wanted ? strings.cacheTestingOn : strings.cacheTestingOff ).replace( '%s', toggle.getAttribute( 'data-name' ) ), 'success' );
			}, function ( error ) {
				toggle.checked = ! wanted;
				notice( error.message, 'error' );
			} ).then( function () {
				toggle.disabled = false;
			} );
		} );
	} );

	var runTasks = document.getElementById( 'stagebridge-run-tasks' );
	if ( runTasks ) {
		runTasks.addEventListener( 'click', function () {
			runTasks.disabled = true;
			notice( strings.tasksRunning, 'info' );
			call( 'POST', 'scheduled-tasks/run' ).then( function ( result ) {
				if ( result.busy ) {
					notice( strings.tasksBusy, 'warning' );
					runTasks.disabled = false;
					return;
				}
				var text = [ strings.tasksRan.replace( '%s', result.ran ) ];
				if ( result.failed.length ) {
					text.push( strings.tasksFailed.replace( '%s', result.failed.join( ', ' ) ) );
				}
				if ( result.left > 0 ) {
					text.push( strings.tasksLeft.replace( '%s', result.left ) );
				}
				notice( text.join( ' ' ), result.failed.length ? 'warning' : 'success' );
				runTasks.disabled = 0 === result.left;
			}, function ( error ) {
				notice( error.message, 'error' );
				runTasks.disabled = false;
			} );
		} );
	}

	var cleanUpNow = document.getElementById( 'stagebridge-clean-up' );
	if ( cleanUpNow ) {
		// A large backlog of old checks goes in several requests.
		var cleanUpRequest = function () {
			return call( 'POST', 'recovery/clean-up' ).then( function ( result ) {
				return result.database && result.database.more ? cleanUpRequest() : result;
			} );
		};
		cleanUpNow.addEventListener( 'click', function () {
			cleanUpNow.disabled = true;
			notice( strings.cleaningUp, 'info' );
			cleanUpRequest().then( function ( result ) {
				if ( result.skipped && result.blocking && result.blocking.name ) {
					notice( strings.cleanUpBlocked.replace( '%s', result.blocking.name ), 'warning' );
					var box = document.querySelector( '#stagebridge-notice .notice p' );
					var href = blockingUrl( result.blocking );
					if ( box && href ) {
						var link = document.createElement( 'a' );
						link.href = href;
						link.textContent = strings.openIt;
						box.appendChild( document.createTextNode( ' ' ) );
						box.appendChild( link );
					}
					return;
				}
				if ( result.shared ) {
					notice( result.shared, 'warning' );
					return;
				}
				var removed = parseInt( result.restore_points, 10 ) || 0;
				var space = result.database && ( result.database.items > 0 || result.database.freed > 0 ) ? strings.cleanedSpace.replace( '%s', result.database.used ) : '';
				var done = removed > 0 ? pluralText( 'cleanedPoints', removed ) : ( space ? '' : strings.cleanedUp );
				notice( result.skipped ? strings.cleanUpSkipped : [ done, space ].filter( Boolean ).join( ' ' ), result.skipped ? 'warning' : 'success' );
				showNotice();
			}, function ( error ) {
				notice( error.message, 'error' );
			} ).then( function () {
				cleanUpNow.disabled = false;
			} );
		} );
	}

	// The one time checkpoint (undo) storage reset.
	var resetRetry = document.getElementById( 'stagebridge-checkpoint-reset-retry' );
	if ( resetRetry ) {
		resetRetry.addEventListener( 'click', function () {
			call( 'POST', 'recovery/checkpoint-reset/retry' ).then( function ( result ) {
				return run( result.job_id );
			} ).then( function () {
				window.location.reload();
			}, function ( error ) {
				notice( error.message, 'error' );
			} );
		} );
	}
	var resetDismiss = document.getElementById( 'stagebridge-checkpoint-reset-dismiss' );
	if ( resetDismiss ) {
		resetDismiss.addEventListener( 'click', function () {
			call( 'POST', 'recovery/checkpoint-reset/dismiss', { job_id: parseInt( resetDismiss.dataset.job, 10 ), hash: resetDismiss.dataset.hash } ).then( function () {
				window.location.reload();
			}, function ( error ) {
				notice( error.message, 'error' );
			} );
		} );
	}

	// An answer for an undo row ("Undo anyway", "Keep as it is") is saved at once. Answers go one at a time, so a
	// second click is never lost to the reload the first one causes. After the first failure no further answer is
	// sent. When the queue is drained: if any answer was saved the page reloads (carrying the error across the
	// reload), otherwise every row that did not save can be answered again.
	var undoAnswers = Promise.resolve();
	var undoPending = 0;
	var undoSaved = 0;
	var undoFailure = null;

	function resolveUndo( button ) {
		var data = button.dataset;
		var buttons = button.parentNode && button.parentNode.querySelectorAll ? button.parentNode.querySelectorAll( 'button' ) : [ button ];
		Array.prototype.forEach.call( buttons, function ( other ) { other.disabled = true; } );
		undoPending++;
		undoAnswers = undoAnswers.then( function () {
			if ( undoFailure ) {
				return false;
			}
			return call( 'POST', 'recovery/rollbacks/' + data.job + '/resolve', {
				uuid: data.uuid,
				resolution: data.stagebridgeRollbackResolve
			} ).then( function () {
				undoSaved++;
				return true;
			}, function ( error ) {
				undoFailure = error;
				notice( error.message, 'error' );
				return false;
			} );
		} ).then( function ( saved ) {
			if ( ! saved ) {
				Array.prototype.forEach.call( buttons, function ( other ) { other.disabled = false; } );
			}
			undoPending--;
			if ( 0 < undoPending ) {
				return;
			}
			var failure = undoFailure;
			var any = undoSaved > 0;
			undoFailure = null;
			undoSaved = 0;
			if ( any ) {
				if ( failure ) {
					try {
						window.sessionStorage.setItem( 'stagebridge-undo-error', failure.message || '' );
					} catch ( e ) {
						// Without storage the page still reloads: what was saved must show.
					}
				}
				window.location.reload();
			}
		} );
	}

	// History.
	var rollbackSelected = document.getElementById( 'stagebridge-rollback-selected' );
	if ( rollbackSelected ) {
		rollbackSelected.addEventListener( 'click', function () {
			var form = document.getElementById( 'stagebridge-checkpoint-form' );
			var rows = form.querySelectorAll( 'input[type="checkbox"][data-undo]:checked:not(:disabled)' );
			var uuids = checkedUuids( form );
			if ( ! uuids.length ) {
				notice( strings.chooseItems, 'error' );
				return;
			}
			if ( form.querySelectorAll( 'input[data-undo-again]:checked:not(:disabled)' ).length > 0 ) {
				// Something has to be made again: the review opens first, says what that can lack, and asks.
				startRollback( parseInt( form.dataset.deployment, 10 ), uuids, false );
				return;
			}
			// Asks once, saying how many items are removed and how many overwritten. A plugin or theme is one item
			// however many files it has. Then the server decides whether it runs at once or opens the undo review.
			confirmOnPage( rollbackSelected, undoQuestion( form, rows.length ), strings.undoCount.replace( '%d', String( rows.length ) ), true, function () {
				startRollback( parseInt( form.dataset.deployment, 10 ), uuids, true );
			} );
		} );
	}

	/**
	 * The Undo panel of a large pull or push opens with its first page of items. The other pages are read
	 * here, one at a time, and added to the same form, so everything can be ticked as before. Undo waits
	 * until every page is there.
	 *
	 * @param {HTMLFormElement} form The checkpoint form.
	 */
	function loadCheckpointPages( form ) {
		var fieldset = form.querySelector( 'fieldset' );
		var more = document.getElementById( 'stagebridge-checkpoint-more' );
		var button = document.getElementById( 'stagebridge-rollback-selected' );
		var root = config.root.indexOf( '?' ) === -1 ? '?' : '&';
		if ( ! fieldset ) {
			return;
		}
		if ( button ) {
			button.disabled = true;
		}
		function page( after ) {
			return call( 'GET', 'recovery/checkpoints/' + form.dataset.deployment + root + 'rows=1&after=' + encodeURIComponent( after ) ).then( function ( answer ) {
				var holder = document.createElement( 'div' );
				holder.innerHTML = String( answer.rows || '' );
				Array.prototype.slice.call( holder.children ).forEach( function ( row ) {
					addCheckpointRow( fieldset, row, more );
				} );
				if ( answer.next ) {
					return page( String( answer.next ) );
				}
				if ( more && more.parentNode ) {
					more.parentNode.removeChild( more );
				}
				if ( button ) {
					button.disabled = false;
				}
			} );
		}
		page( form.dataset.next ).catch( function ( error ) {
			if ( more ) {
				more.textContent = strings.checkpointMoreFailed;
			}
			notice( error.message, 'error' );
		} );
	}

	/**
	 * Add one row read for the Undo panel. The files of one plugin or theme may come in two pages: they stay one
	 * row, which puts back every file of it or none, and a file that cannot come back stops the whole row.
	 *
	 * @param {HTMLElement}      fieldset The list of the panel.
	 * @param {HTMLElement}      row      Row, or the list of files of the row before it.
	 * @param {HTMLElement|null} more     The line that says more items are being read.
	 */
	function addCheckpointRow( fieldset, row, more ) {
		var box = row.querySelector( 'input[data-package]' );
		var before = more && more.parentNode === fieldset ? more : null;
		if ( row.classList.contains( 'sb-package-files' ) && fieldset.dataset.mergedFiles ) {
			// The files of a row merged into an earlier one go to that row's list.
			var owner = fieldset.querySelector( 'input[data-package="' + window.CSS.escape( fieldset.dataset.mergedFiles ) + '"]' ).closest( '.sb-package-row' );
			var list = owner.nextElementSibling;
			delete fieldset.dataset.mergedFiles;
			if ( list && list.classList.contains( 'sb-package-files' ) ) {
				Array.prototype.slice.call( row.querySelectorAll( 'li' ) ).forEach( function ( item ) {
					list.querySelector( 'ul' ).appendChild( item );
				} );
				list.querySelector( '.sb-files-count' ).textContent = pluralText( 'packageFiles', list.querySelectorAll( 'li' ).length );
			} else {
				owner.parentNode.insertBefore( row, owner.nextSibling );
			}
			return;
		}
		delete fieldset.dataset.mergedFiles;
		if ( box ) {
			var earlier = fieldset.querySelector( 'input[data-package="' + window.CSS.escape( box.getAttribute( 'data-package' ) ) + '"]' );
			if ( earlier ) {
				// Only a file that cannot come back stops the row (data-blocked). A page whose files are all
				// back already adds nothing, and leaves the files of the other pages to choose.
				if ( box.hasAttribute( 'data-blocked' ) || earlier.hasAttribute( 'data-blocked' ) ) {
					earlier.disabled = true;
					earlier.checked = false;
					earlier.setAttribute( 'data-uuids', '' );
					if ( box.hasAttribute( 'data-blocked' ) && ! earlier.hasAttribute( 'data-blocked' ) ) {
						earlier.setAttribute( 'data-blocked', '1' );
						// It says why the files cannot come back.
						var label = earlier.closest( '.sb-package-row' ).querySelector( 'label' );
						label.parentNode.replaceChild( row.querySelector( 'label' ), label );
					}
				} else {
					var uuids = ( earlier.getAttribute( 'data-uuids' ) + ' ' + box.getAttribute( 'data-uuids' ) ).trim();
					if ( '' !== uuids && earlier.disabled ) {
						// Every file of the earlier page was back already: this page's files can still be put back.
						earlier.disabled = false;
						earlier.checked = true;
					}
					earlier.setAttribute( 'data-uuids', uuids );
				}
				fieldset.dataset.mergedFiles = box.getAttribute( 'data-package' );
				return;
			}
		}
		fieldset.insertBefore( row, before );
	}

	var checkpointForm = document.getElementById( 'stagebridge-checkpoint-form' );
	if ( checkpointForm && checkpointForm.dataset.next ) {
		loadCheckpointPages( checkpointForm );
	}

	var makePoint = document.getElementById( 'stagebridge-make-point' );
	if ( makePoint ) {
		var pointOperation = uuid();
		makePoint.addEventListener( 'click', function () {
			var values = formValues( document.getElementById( 'stagebridge-restore-point-form' ) );
			values.parts = values.parts || [];
			if ( ! values.parts.length ) {
				notice( strings.chooseParts, 'error' );
				return;
			}
			values.operation_id = pointOperation;
			startJob( 'recovery/restore-points', values ).catch( fail );
		} );
	}

	/**
	 * Reconnect staging after a server move: find the staging site, read its settings, prove it is this
	 * pair's and show what would change. Only then can it be saved.
	 *
	 * Values wp-config.php does not give as plain text are asked for here. A password goes into a password
	 * field that is never filled in by the page, is sent only to the Reconnect routes and is never shown.
	 */
	function reconnectElement( tag, text, className ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	// Every staging site has its own Reconnect form. Each function works inside the one it is given.
	function reconnectBody( form ) {
		var body = {};
		var path = form.querySelector( '.sb-reconnect-path' );
		var chosen = path ? String( path.value ).trim() : '';
		// The saved folder is used by the server unless the person typed another one.
		if ( chosen && chosen !== ( path.getAttribute( 'data-default' ) || '' ) ) {
			body.path = chosen;
		}
		var fields = form.querySelector( '.sb-reconnect-fields' );
		Array.prototype.forEach.call( fields ? fields.querySelectorAll( 'input' ) : [], function ( input ) {
			// A password may be empty on purpose, so an empty password field is sent. Other fields need a value.
			if ( '' !== input.value || 'db_password' === input.name ) {
				body[ input.name ] = input.value;
			}
		} );
		return body;
	}

	function reconnectSay( form, message, failed ) {
		var area = form.querySelector( '.sb-reconnect-result' );
		if ( ! area ) {
			return;
		}
		area.textContent = '';
		if ( message ) {
			area.appendChild( reconnectElement( 'p', message, failed ? 'sb-reconnect-error' : '' ) );
		}
		return area;
	}

	function reconnectReady( form, on ) {
		var save = form.querySelector( '[data-stagebridge-reconnect-save]' );
		if ( save ) {
			save.hidden = ! on;
		}
	}

	function reconnectShow( form, result ) {
		var path = form.querySelector( '.sb-reconnect-path' );
		var fields = form.querySelector( '.sb-reconnect-fields' );
		reconnectReady( form, false );
		if ( 'folder' === result.step ) {
			var area = reconnectSay( form, strings.reconnectFolderMissing );
			if ( result.suggested && path && String( path.value ).trim() === ( path.getAttribute( 'data-default' ) || '' ) ) {
				path.value = result.suggested;
			}
			if ( result.suggested ) {
				area.appendChild( reconnectElement( 'p', strings.reconnectSuggested, 'sb-muted sb-small' ) );
			}
			if ( path ) {
				path.focus();
			}
			return;
		}
		if ( 'values' === result.step ) {
			reconnectSay( form, result.unreadable ? strings.reconnectUnreadable : strings.reconnectValues );
			var first = null;
			( result.fields || [] ).forEach( function ( name ) {
				if ( fields.querySelector( '[name="' + name + '"]' ) ) {
					return;
				}
				var wrap = reconnectElement( 'div', '', 'sb-field' );
				var id = 'stagebridge-reconnect-' + name.replace( /_/g, '-' ) + '-' + form.dataset.pair;
				var label = reconnectElement( 'label', ( strings.reconnectFields || {} )[ name ] || name, 'sb-field-label' );
				label.setAttribute( 'for', id );
				var input = reconnectElement( 'input', '', 'sb-input' );
				input.id = id;
				input.name = name;
				input.type = 'db_password' === name ? 'password' : 'text';
				input.autocomplete = 'db_password' === name ? 'new-password' : 'off';
				wrap.appendChild( label );
				wrap.appendChild( input );
				fields.appendChild( wrap );
				first = first || input;
			} );
			if ( first ) {
				first.focus();
			}
			return;
		}
		// Ready: the staging site is proven. Show what changes, old against new. The password is never shown.
		var out = reconnectSay( form, strings.reconnectReady );
		var table = reconnectElement( 'table', '', 'sb-reconnect-table' );
		var head = reconnectElement( 'tr' );
		[ strings.reconnectDetail, strings.reconnectSaved, strings.reconnectNew ].forEach( function ( text ) {
			var th = reconnectElement( 'th', text );
			th.setAttribute( 'scope', 'col' );
			head.appendChild( th );
		} );
		table.appendChild( head );
		( result.changes || [] ).forEach( function ( change ) {
			var row = reconnectElement( 'tr', '', change.changed ? 'sb-reconnect-changed' : '' );
			var name = reconnectElement( 'th', change.label );
			name.setAttribute( 'scope', 'row' );
			row.appendChild( name );
			row.appendChild( reconnectElement( 'td', change.old ) );
			row.appendChild( reconnectElement( 'td', change.changed ? change.new : strings.reconnectUnchanged ) );
			table.appendChild( row );
		} );
		out.appendChild( table );
		out.appendChild( reconnectElement( 'p', 'changed' === result.password ? strings.reconnectPasswordChanged : strings.reconnectPasswordUnchanged ) );
		if ( result.will_drop > 0 ) {
			out.appendChild( reconnectElement( 'p', strings.reconnectDrops, 'sb-muted sb-small' ) );
		}
		if ( result.will_end > 0 ) {
			out.appendChild( reconnectElement( 'p', strings.reconnectEnds, 'sb-muted sb-small' ) );
		}
		reconnectReady( form, true );
	}

	function reconnect( button, save ) {
		var form = button.closest( 'form.sb-reconnect' );
		if ( ! form ) {
			return;
		}
		var pair = parseInt( button.dataset.stagebridgeReconnectCheck || button.dataset.stagebridgeReconnectSave, 10 );
		var body = reconnectBody( form );
		if ( save && form.dataset.ask ) {
			// The person just answered that this site made the staging site and moved.
			body.same_site = true;
		}
		button.disabled = true;
		reconnectSay( form, save ? strings.reconnecting : strings.reconnectChecking );
		call( 'POST', 'staging/' + pair + '/reconnect' + ( save ? '' : '/check' ), body ).then( function ( result ) {
			if ( save ) {
				window.location.href = config.settingsUrl + ( config.settingsUrl.indexOf( '?' ) === -1 ? '?' : '&' ) + 'reconnected=1' + ( ( result.notes || [] ).indexOf( 'link_not_written' ) === -1 ? '' : '&link=missing' );
				return;
			}
			button.disabled = false;
			if ( result.ask ) {
				form.dataset.ask = '1';
			} else {
				delete form.dataset.ask;
			}
			reconnectShow( form, result );
		}, function ( error ) {
			button.disabled = false;
			reconnectSay( form, error.message, true );
			reconnectReady( form, false );
		} );
	}

	// Typing anything after a check means the check no longer covers what would be saved.
	document.addEventListener( 'input', function ( event ) {
		var changed = event.target && event.target.closest ? event.target.closest( 'form.sb-reconnect' ) : null;
		if ( changed ) {
			reconnectReady( changed, false );
		}
	} );

	// Buttons on every screen.
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( 'button' ) : null;
		if ( ! button || ! button.closest( '.stagebridge' ) ) {
			return;
		}
		var data = button.dataset;

		if ( data.stagebridgeIgnoreSelf ) {
			// Hide what this plugin or theme changed by itself, until either version changes.
			button.disabled = true;
			call( 'POST', 'staging/' + data.pair + '/ignored-self-changes', { job_id: parseInt( data.job, 10 ), expected: parseInt( ( document.querySelector( '[data-stagebridge-approve]' ) || { dataset: {} } ).dataset.selection, 10 ) || 0, package: data.stagebridgeIgnoreSelf } ).then( function () {
				window.location.href = config.homeUrl + '&review=' + data.job;
			}, function ( error ) {
				button.disabled = false;
				notice( error.message, 'error' );
			} );
		} else if ( data.stagebridgeStopIgnoring ) {
			button.disabled = true;
			call( 'POST', 'staging/' + data.pair + '/ignored-self-changes/remove', { package: data.stagebridgeStopIgnoring, direction: data.direction } ).then( function () {
				window.location.reload();
			}, function ( error ) {
				button.disabled = false;
				notice( error.message, 'error' );
			} );
		} else if ( data.stagebridgeReconnectOpen ) {
			// The form this button controls: the one of its own staging site.
			var reconnectForm = document.getElementById( button.getAttribute( 'aria-controls' ) || '' );
			if ( reconnectForm ) {
				reconnectForm.hidden = ! reconnectForm.hidden;
				button.setAttribute( 'aria-expanded', reconnectForm.hidden ? 'false' : 'true' );
				if ( ! reconnectForm.hidden ) {
					var reconnectPath = reconnectForm.querySelector( '.sb-reconnect-path' );
					if ( reconnectPath ) {
						reconnectPath.focus();
					}
				}
			}
		} else if ( data.stagebridgeReconnectCheck ) {
			reconnect( button, false );
		} else if ( data.stagebridgeReconnectSave ) {
			var asks = button.closest( 'form.sb-reconnect' );
			if ( asks && asks.dataset.ask ) {
				confirmOnPage( button, strings.confirmOwn.replace( '%s', function () { return asks.dataset.name || ''; } ), strings.own, true, function () {
					reconnect( button, true );
				} );
			} else {
				reconnect( button, true );
			}
		} else if ( data.stagebridgeResume ) {
			run( parseInt( data.stagebridgeResume, 10 ) ).catch( function () {} );
		} else if ( data.stagebridgeCreate ) {
			createStaging( button );
		} else if ( data.stagebridgeCheck && data.confirmReplace ) {
			// A review of the other direction is open, maybe in another tab with choices made: it is only dropped on purpose.
			confirmOnPage( button, data.confirmReplace, strings.discardAndCheck, true, function () {
				startCheck( button, false );
			}, strings.backToReview, function () {
				var opener = document.querySelector( '[data-stagebridge-review-open]' );
				if ( opener ) {
					openDrawer( opener );
				}
			} );
		} else if ( data.stagebridgeCheck ) {
			startCheck( button, false );
		} else if ( data.stagebridgeReviewOpen ) {
			openDrawer( button );
		} else if ( data.stagebridgeReviewClose ) {
			closeDrawer();
		} else if ( data.stagebridgeApprove ) {
			approve( parseInt( data.stagebridgeApprove, 10 ), button );
		} else if ( data.stagebridgeCancel ) {
			call( 'POST', 'deployments/' + data.stagebridgeCancel + '/cancel' ).then( function () {
				window.location.href = config.homeUrl;
			}, function ( error ) {
				notice( error.message, 'error' );
			} );
		} else if ( data.stagebridgeOpen ) {
			openStaging( parseInt( data.stagebridgeOpen, 10 ) );
		} else if ( data.stagebridgeRemove ) {
			confirmOnPage( button, strings.confirmRemove.replace( '%s', data.name || '' ) + removeWarning( data ), strings.remove, true, function () {
				removeReturn = sameSite( data.return || '' );
				startJob( 'staging/' + data.stagebridgeRemove + '/remove', { operation_id: uuid() } ).catch( fail );
			} );
		} else if ( data.stagebridgeDeleteFiles ) {
			confirmOnPage( button, strings.confirmDeleteFiles, strings.deleteFiles, true, function () {
				removeReturn = sameSite( data.return || '' );
				startJob( 'staging/jobs/' + data.stagebridgeDeleteFiles + '/delete-files', { operation_id: uuid() } ).catch( fail );
			} );
		} else if ( data.stagebridgeCleanUp ) {
			confirmOnPage( button, strings.confirmCleanUp, strings.cleanUp, true, function () {
				startJob( 'staging/jobs/' + data.stagebridgeCleanUp + '/clean-up', { operation_id: uuid() } ).catch( fail );
			} );
		} else if ( data.stagebridgeForget || data.stagebridgeOwn ) {
			// A staging site that another site seems to have made: let go of it here, or say that this site moved.
			var forget = !! data.stagebridgeForget;
			confirmOnPage( button, ( forget ? strings.confirmForget : strings.confirmOwn ).replace( '%s', function () { return data.name || ''; } ), forget ? strings.forget : strings.own, true, function () {
				call( 'POST', 'staging/' + ( forget ? data.stagebridgeForget + '/forget' : data.stagebridgeOwn + '/own' ) ).then( function () {
					window.location.reload();
				}, function ( error ) {
					notice( error.message, 'error' );
				} );
			} );
		} else if ( data.stagebridgeRollbackStart ) {
			if ( data.undoAgain ) {
				// Made again: its review asks.
				startRollback( parseInt( data.stagebridgeRollbackStart, 10 ), [ data.uuids ], false );
				return;
			}
			// Bring back asks once, then runs unless something needs a choice.
			confirmOnPage( button, strings.confirmUndoOne.replace( '%s', ( 1 ).toLocaleString() ), strings.undoCount.replace( '%d', '1' ), false, function () {
				startRollback( parseInt( data.stagebridgeRollbackStart, 10 ), [ data.uuids ], true );
			} );
		} else if ( data.stagebridgeRollbackApprove ) {
			var count = parseInt( data.count, 10 ) || 0;
			confirmOnPage( button, ( 1 === count ? strings.confirmUndoOne : strings.confirmUndoMany ).replace( '%s', count.toLocaleString() ), strings.undoCount.replace( '%d', String( count ) ), false, function () {
				hideUndoPreview();
				startJob( 'recovery/rollbacks/' + data.stagebridgeRollbackApprove + '/approve' ).catch( fail );
			} );
		} else if ( data.stagebridgeRestoreResetRepaired ) {
			confirmOnPage( button, strings.confirmResetRepaired, strings.resetRepaired, true, function () {
				call( 'POST', 'recovery/restore-reset/repaired', { job_id: parseInt( data.stagebridgeRestoreResetRepaired, 10 ) } ).then( function () {
					window.location.reload();
				}, function ( error ) {
					notice( error.message, 'error' );
				} );
			} );
		} else if ( data.stagebridgeRestoreResetRetry ) {
			call( 'POST', 'recovery/restore-reset/retry' ).then( function () {
				window.location.reload();
			}, function ( error ) {
				notice( error.message, 'error' );
			} );
		} else if ( data.stagebridgeRollbackCancel ) {
			call( 'POST', 'recovery/rollbacks/' + data.stagebridgeRollbackCancel + '/cancel' ).then( function () {
				window.location.href = config.historyUrl;
			}, function ( error ) {
				notice( error.message, 'error' );
			} );
		} else if ( data.stagebridgeRollbackResolve ) {
			resolveUndo( button );
		} else if ( data.stagebridgeRestore ) {
			var parts = [];
			Array.prototype.forEach.call( document.querySelectorAll( '.stagebridge-restore-parts[data-point="' + data.stagebridgeRestore + '"] input:checked' ), function ( input ) {
				parts.push( input.value );
			} );
			if ( ! parts.length ) {
				notice( strings.chooseParts, 'error' );
				return;
			}
			confirmOnPage( button, restoreQuestion( data.name || '', parts ), strings.restore, true, function () {
				startJob( 'recovery/restore-points/' + data.stagebridgeRestore + '/restore', { parts: parts, operation_id: uuid() } ).catch( fail );
			} );
		} else if ( data.stagebridgeDownload ) {
			download( data.stagebridgeDownload, button );
		} else if ( data.stagebridgeCancelPoint ) {
			var pointJob = parseInt( data.stagebridgeCancelPoint, 10 );
			// Two clearly different answers: the tester pressed the wrong one of two "Stop the backup" buttons.
			confirmOnPage( button, strings.confirmStopPoint.replace( '%s', data.name || '' ), strings.stopBackup, true, function () {
				call( 'POST', 'recovery/restore-point-jobs/' + pointJob + '/cancel' ).then( function () {
					button.hidden = true;
					retryLine( strings.cancellingPoint );
					if ( ! running[ pointJob ] ) {
						// Nothing on this page drives it: the steps that remove its partial files run now.
						run( pointJob ).catch( function () {} );
					}
				}, function ( error ) {
					notice( error.message, 'error' );
				} );
			}, strings.keepRunning );
		} else if ( data.stagebridgeDeletePoint ) {
			confirmOnPage( button, data.question || strings.confirmDelete.replace( '%s', data.name || '' ), strings.delete, true, function () {
				call( 'POST', 'recovery/restore-points/' + data.stagebridgeDeletePoint + '/delete' ).then( function () {
					if ( window.sessionStorage ) { window.sessionStorage.setItem( 'stagebridge-completed-notice', 'backupDeleted' ); }
					window.location.reload();
				}, function ( error ) {
					notice( error.message, 'error' );
				} );
			} );
		}
	} );

	// Site previews wait until the screen has loaded and the check Home prepares has settled.
	// A whole homepage in a frame held the page's load event for seconds, and a check that
	// finds changes reloads Home, which would draw both homepages a second time.
	var quietChecks = 0;
	var pageLoaded = 'complete' === document.readyState;
	var leaving = false;
	var previewsLoaded = false;

	// A quiet refresh of Home (a check ended, or staging moved) loads the page again: the previews are not drawn a second
	// time, because each draw is a page view of both homepages, with the admin's cookies, which skip page caches.
	// The person can still click a card to see its homepage. A refresh asked for by hand, or a first visit, draws them.
	var previewsHeld = false;
	try {
		if ( window.sessionStorage && window.sessionStorage.getItem( 'stagebridge-previews-held' ) ) {
			window.sessionStorage.removeItem( 'stagebridge-previews-held' );
			previewsHeld = true;
		}
	} catch ( e ) {
		previewsHeld = false;
	}

	function showPreview( frame ) {
		if ( frame.dataset.src && ! frame.getAttribute( 'src' ) ) {
			frame.src = frame.dataset.src;
		}
	}

	// Each preview is drawn only when its card is on screen (or clicked), so a card below the fold or in a hidden tab costs nothing.
	function loadPreviews() {
		if ( previewsLoaded || leaving || ! pageLoaded || quietChecks > 0 ) {
			return;
		}
		previewsLoaded = true;
		var observer = ! previewsHeld && window.IntersectionObserver ? new window.IntersectionObserver( function ( entries ) {
			entries.forEach( function ( entry ) {
				if ( entry.isIntersecting ) {
					observer.unobserve( entry.target );
					showPreview( entry.target.querySelector( '.sb-shot-frame[data-src]' ) || entry.target );
				}
			} );
		} ) : null;
		Array.prototype.forEach.call( document.querySelectorAll( '.stagebridge .sb-shot-frame[data-src]' ), function ( frame ) {
			if ( previewsHeld ) {
				frame.parentNode.addEventListener( 'click', function () { showPreview( frame ); } );
			} else if ( observer ) {
				observer.observe( frame.parentNode );
			} else {
				showPreview( frame );
			}
		} );
	}

	document.addEventListener( 'readystatechange', function () {
		if ( 'complete' === document.readyState ) {
			pageLoaded = true;
			window.setTimeout( loadPreviews, 0 );
		}
	} );

	// Site previews: the homepage is drawn at desktop width, then scaled to fit its card.
	Array.prototype.forEach.call( document.querySelectorAll( '.stagebridge .sb-shot-frame' ), function ( frame ) {
		var view = frame.parentNode;
		function fit() {
			if ( view.clientWidth > 0 ) {
				frame.style.transform = 'scale(' + ( view.clientWidth / 1280 ) + ')';
			}
		}
		fit();
		if ( window.ResizeObserver ) {
			new window.ResizeObserver( fit ).observe( view );
		}
		frame.addEventListener( 'load', function () {
			// An empty frame loads about:blank first. Only the homepage shows.
			if ( frame.getAttribute( 'src' ) ) {
				frame.classList.add( 'sb-loaded' );
			}
		} );
	} );

	/**
	 * Show that a check button is looking for changes, or put it back as it was.
	 *
	 * The disabled button keeps its size and gets a small spinner, and says it is busy to screen readers.
	 *
	 * @param {HTMLElement} button The check button.
	 * @param {boolean}     on     Whether it is looking now.
	 */
	function looking( button, on ) {
		if ( on ) {
			// A button the server rendered already busy keeps the real label it stored.
			if ( ! button.dataset.quietLabel ) {
				button.dataset.quietLabel = button.textContent;
			}
			button.textContent = strings.looking;
			button.setAttribute( 'aria-busy', 'true' );
		} else {
			button.textContent = button.dataset.quietLabel || button.textContent;
			button.removeAttribute( 'aria-busy' );
		}
		button.disabled = on;
		button.classList.toggle( 'sb-btn-busy', on );
	}

	/**
	 * Show the check the server began in the background, when a quiet start meets it.
	 *
	 * Home is loaded afresh, as after any quiet check: a review made there is shown at once, one still planning shows its progress
	 * and this page continues the same job.
	 *
	 * @param {number} pairId Pair ID.
	 * @return {Promise<boolean>} Whether a check was adopted.
	 */
	function adoptOpenCheck( pairId ) {
		return call( 'GET', 'deployments/open/' + pairId ).then( function ( answer ) {
			var open = answer && answer.open;
			if ( ! open ) {
				return false;
			}
			// Home simply loads the background result: a review is shown, a planning check is continued.
			if ( inUse() ) {
				newChangesNotice( open.direction );
				return true;
			}
			leaving = true;
			holdPreviews();
			window.location.replace( homeAddress() );
			return true;
		}, function () {
			return false;
		} );
	}

	/**
	 * What a clicked check does when the server already has a check of this pair open that this page did not know,
	 * because the background check began it after the page was loaded.
	 *
	 * One still looking in the same direction is the check the person asked for: this page follows it with the one
	 * job runner and opens its review. One already waiting for review in the same direction is replaced, which keeps
	 * the choices made in it. A check of the other direction is left alone, and the server's own sentence is shown.
	 *
	 * @param {Object} body Request of the refused check.
	 * @return {Promise<boolean>} Whether the check was followed or started.
	 */
	function joinOpenCheck( body ) {
		return call( 'GET', 'deployments/open/' + body.pair_id ).then( function ( answer ) {
			return answer && answer.open;
		}, function () {
			return null;
		} ).then( function ( open ) {
			if ( ! open || open.direction !== body.direction || open.id === body.replaces || running[ open.id ] ) {
				// A check this page already drives is never driven twice.
				return false;
			}
			if ( 'planning' === open.status ) {
				return run( open.id, { openReview: true, planningOnly: true } ).then( function () { return true; } );
			}
			body.replaces = open.id;
			body.operation_id = uuid();
			return startJob( 'deployments', body, { openReview: true } ).then( function () { return true; } );
		} );
	}

	/**
	 * Look for changes in one direction.
	 *
	 * A check Home prepares by itself runs quietly and leaves the review closed.
	 * A check someone clicked opens the review when it is ready. An open check
	 * of the other direction, or an old one, is replaced: the server cancels it
	 * and keeps the conflict choices that still apply.
	 *
	 * @param {HTMLElement} button The check button.
	 * @param {boolean}     quiet  Whether Home started it by itself.
	 */
	function startCheck( button, quiet ) {
		var data = button.dataset;
		if ( quiet ) {
			looking( button, true );
			++quietChecks;
		} else {
			setBusy( true );
		}
		// The check it replaces is cancelled by the same request, which keeps its conflict choices.
		var body = {
			pair_id: parseInt( data.stagebridgeCheck, 10 ),
			direction: data.direction,
			scope: config.scope,
			operation_id: uuid(),
			replaces: data.replace ? parseInt( data.replace, 10 ) : 0
		};
		startJob( 'deployments', body, { quiet: quiet, openReview: ! quiet } ).catch( function ( error ) {
			if ( quiet ) {
				// The server may have started the check in the background just now: that one is shown instead of an error.
				return ( error && 409 === error.status ? adoptOpenCheck( parseInt( data.stagebridgeCheck, 10 ) ) : Promise.resolve( false ) ).then( function ( adopted ) {
					if ( adopted ) {
						return;
					}
					// A prepared check that could not run leaves the button as it was, so a click can try again.
					looking( button, false );
					// When Home could not refresh a check by itself, it says staging changed and offers the button.
					var stale = button.closest( '.sb-stale' );
					if ( stale ) {
						stale.hidden = false;
					}
				} );
			}
			if ( error && error.notStarted && 409 === error.status ) {
				return joinOpenCheck( body ).then( function ( joined ) {
					if ( ! joined ) {
						fail( error );
					}
				}, fail );
			}
			fail( error );
		} ).then( function () {
			if ( quiet ) {
				--quietChecks;
				// However the check ended, a button that is still busy and stays on this page goes back to its real label.
				if ( button.classList.contains( 'sb-btn-busy' ) && ! leaving && ! checkOpen ) {
					looking( button, false );
				}
				loadPreviews();
			}
		} );
	}

	// Reopening a screen resumes the job that was running when it was closed.
	var auto = document.querySelector( '.stagebridge [data-stagebridge-auto]' );
	var prepare = document.querySelector( '.stagebridge [data-stagebridge-check][data-prepare]' );
	if ( auto && auto.dataset.stagebridgeResume ) {
		// Every open job of the screen runs in turn, and the page reloads once when the last one ends.
		var queue = Array.prototype.map.call( document.querySelectorAll( '.stagebridge [data-stagebridge-auto][data-stagebridge-resume]' ), function ( button ) {
			return { id: parseInt( button.dataset.stagebridgeResume, 10 ), stay: 'stagebridgeClearing' in button.dataset };
		} );
		var runQueue = function ( index ) {
			var opts = { stay: queue[ index ].stay };
			if ( index + 1 < queue.length ) {
				opts.then = function () {
					return runQueue( index + 1 );
				};
			}
			return run( queue[ index ].id, opts );
		};
		runQueue( 0 ).catch( function () {} );
	} else {
		chooseHomeCheck( document.querySelector( '.stagebridge [data-stagebridge-background]' ), prepare, document.querySelector( '.stagebridge [data-stagebridge-check][data-watch]' ) );
	}

	/**
	 * What Home does to look for changes when it opens.
	 *
	 * With the background check running (the server marks Home) the browser starts no check: it only
	 * watches. Otherwise Home prepares the pull while it is on screen, so the review is ready when the
	 * button is pressed, and keeps it current.
	 *
	 * @param {HTMLElement|null} background The background marker.
	 * @param {HTMLElement|null} prepare    The check button to start by itself.
	 * @param {HTMLElement|null} watch      The check button carrying data-watch.
	 */
	function chooseHomeCheck( background, prepare, watch ) {
		if ( background ) {
			watchBackground( background );
		} else if ( prepare ) {
			startCheck( prepare, true );
		} else {
			watchStaging( watch );
		}
	}

	/**
	 * Home while the server checks in the background: no check is started in the browser, unless the server cannot
	 * do it (see fallback()). A check cron began and left unfinished is continued here at once (drive()) with the one
	 * job runner, so it never waits for the next five minute run.
	 *
	 * Every 30 seconds, only while the tab is visible, it asks staging when it last changed. When the
	 * value moved (and for a page that opened with staging already moved) it asks the server to run
	 * the check now, and reads the answer: scheduled and busy are waited for, queued is asked again later,
	 * unavailable and three minutes without progress fall back to the browser check, ended stops. The
	 * open checks are watched every few seconds, and when the check of this pair changes Home loads
	 * again through quietRefresh(), which holds back while the person is in the middle of something.
	 *
	 * @param {HTMLElement} marker The background marker with data-pair, data-signal, data-state and data-job.
	 */
	function watchBackground( marker ) {
		var pair = parseInt( marker.dataset.pair, 10 );
		var since = marker.dataset.signal || null;
		var shown = marker.dataset.job || '0';
		var state = marker.dataset.state;
		var reviewId = parseInt( shown, 10 ) || 0;
		var asked = null;
		var asking = false;
		var polling = false;
		var polls = 0;
		var calm = 0;
		var wait = 0;
		var pollTimer = null;
		var askTimer = null;
		var giveUp = null;
		var stopped = false;
		var refreshed = false;
		var driving = false;

		// A check cron began and left unfinished is continued here at once, with the one job runner, so Home does not
		// wait for the next five minute run. Its lease keeps this loop and a cron step from working on the job together.
		function drive() {
			if ( driving || stopped || document.hidden || 'planning' !== state || ! reviewId || running[ reviewId ] ) {
				return;
			}
			driving = true;
			run( reviewId, {
				quiet: true,
				planningOnly: true,
				hold: function () { return stopped || document.hidden; }
			} ).then( function ( job ) {
				driving = false;
				if ( job && ( 'failed' === job.status || 'cancelled' === job.status ) ) {
					// Ended without a check: it is not started again, and not announced again, whenever the tab is shown.
					state = '';
				}
			}, function () {
				driving = false;
			} );
		}

		function stopPolling() {
			if ( pollTimer ) {
				window.clearInterval( pollTimer );
				pollTimer = null;
			}
		}

		// The server cannot run the check, or has not shown progress: Home checks here, as it does when the background check is off.
		function fallback() {
			if ( stopped ) {
				return;
			}
			stopped = true;
			stopPolling();
			if ( askTimer ) {
				window.clearInterval( askTimer );
				askTimer = null;
			}
			notice( strings.backgroundFallback, 'info' );
			var button = document.querySelector( '.stagebridge [data-stagebridge-check][data-direction="push"]' );
			if ( button ) {
				startCheck( button, true );
			}
		}

		function clearGiveUp() {
			if ( giveUp && window.clearTimeout ) {
				window.clearTimeout( giveUp );
				giveUp = null;
			}
		}

		function poll() {
			if ( document.hidden || polling ) {
				return;
			}
			polling = true;
			// One cheap read of this pair's open check: its ID and status, nothing built, nothing written.
			call( 'GET', 'deployments/open/' + pair ).then( function ( answer ) {
				polling = false;
				var open = answer && answer.open;
				if ( ( open ? open.id + ':' + open.status : '0' ) !== shown ) {
					// Progress: the check started, so the limit no longer applies even if Home waits for the person to finish.
					calm = 0;
					wait = 0;
					clearGiveUp();
					quietRefresh();
				} else {
					// Nothing moved: ask less often, after 10 seconds, then 20, then every 60 (the timer ticks every 10).
					wait = [ 0, 1, 5 ][ Math.min( ++calm, 2 ) ];
				}
			}, function () {
				polling = false;
			} );
		}

		function watch() {
			if ( pollTimer || stopped ) {
				return;
			}
			polls = 0;
			calm = 0;
			wait = 0;
			pollTimer = window.setInterval( function () {
				// Twenty minutes of looking is enough: the next visit to Home starts afresh.
				if ( ++polls > 120 ) {
					stopPolling();
					return;
				}
				if ( wait > 0 ) {
					// Quiet ticks between questions while nothing changes.
					--wait;
					return;
				}
				poll();
			}, ( config.backgroundSeconds || 10 ) * 1000 );
		}

		// Asks the server to run now and reads what it answers. $body adds the review to replace.
		function request( value, body ) {
			if ( stopped || asked === value ) {
				return;
			}
			asked = value;
			// Something is about to happen: look at the open checks at the quick pace again.
			calm = 0;
			wait = 0;
			if ( ! giveUp ) {
				// A check that was asked for must show up as a new job within three minutes.
				giveUp = window.setTimeout( fallback, 180000 );
			}
			call( 'POST', 'staging/' + pair + '/check-now', body ).then( function ( answer ) {
				var result = answer && answer.state;
				if ( 'unavailable' === result ) {
					fallback();
				} else if ( 'ended' === result ) {
					stopped = true;
					stopPolling();
				} else if ( 'cooling' === result || 'reviewed' === result ) {
					// The server replaces nothing now: the review stays as it is, with its notice. No browser check takes over.
					clearGiveUp();
					if ( 'cooling' === result ) {
						retryAfter( answer.retry );
					}
				} else if ( 'queued' === result ) {
					// An event is already waiting: ask again once it has had time to run.
					window.setTimeout( function () {
						asked = null;
						request( value, body );
					}, 20000 );
					watch();
				} else {
					// scheduled, busy and the rest: the open checks are watched, a busy page keeps its normal busy state.
					if ( 'busy' === result ) {
						clearGiveUp();
					}
					watch();
				}
			}, function () {
				asked = null;
			} );
		}

		// A review staging moved past is replaced by the server, not by this page: asked only when the
		// person is not in the middle of something, so the page that reloads never cuts them off.
		// The review on screen is out of date: say so and offer Check again, and leave its Pull button usable,
		// because applying checks every item again and anything that changed is left for the person to decide.
		function staleLine() {
			var root = document.querySelector( '.stagebridge' );
			var line = document.getElementById( 'sb-stale' );
			if ( line ) {
				line.hidden = false;
				line.setAttribute( 'data-stagebridge-background-moved', '' );
				return;
			}
			if ( ! root || root.querySelector( '[data-stagebridge-background-moved]' ) ) {
				return;
			}
			line = document.createElement( 'p' );
			line.className = 'sb-muted sb-small sb-center';
			line.setAttribute( 'role', 'status' );
			line.setAttribute( 'data-stagebridge-background-moved', '' );
			line.textContent = strings.backgroundMoved;
			var marker = root.querySelector( '[data-stagebridge-background]' );
			( marker ? marker.parentNode : root ).appendChild( line );
		}

		// The pause after a replacement ends in this many seconds: ask once more then, if the page is still open.
		function retryAfter( seconds ) {
			var wait = parseInt( seconds, 10 );
			if ( ! wait || wait < 1 || stopped ) {
				return;
			}
			window.setTimeout( function () {
				if ( stopped ) {
					return;
				}
				// The next question (every 30 seconds) asks too when the person was busy now.
				state = 'stale';
				refreshed = false;
				asked = null;
				refreshReview();
			}, ( wait + 1 ) * 1000 );
		}

		function refreshReview() {
			if ( refreshed || 'stale' !== state || ! reviewId || inUse() ) {
				return;
			}
			refreshed = true;
			request( 'review' + reviewId, { refresh_review: true, job_id: reviewId } );
		}

		function ask() {
			refreshReview();
			if ( asking || document.hidden || stopped ) {
				return;
			}
			asking = true;
			call( 'GET', 'staging/' + pair + '/changes' ).then( function ( result ) {
				asking = false;
				var value = String( result.changed );
				if ( null === since ) {
					since = value;
				} else if ( value !== since ) {
					since = value;
					if ( 'review' === state ) {
						state = 'stale';
						staleLine();
						refreshReview();
					} else if ( 'held' === state ) {
						// Replaced a moment ago: the notice is on the page, and no other replacement is asked for.
						staleLine();
					} else {
						request( value, {} );
					}
				}
			}, function () {
				asking = false;
			} );
		}

		function startAsking() {
			if ( ! askTimer && ! stopped ) {
				askTimer = window.setInterval( ask, ( config.watchSeconds || 30 ) * 1000 );
			}
		}

		if ( 'moved' === state ) {
			request( since, {} );
		} else if ( 'planning' === state ) {
			watch();
			drive();
		} else {
			if ( 'held' === state ) {
				retryAfter( marker.dataset.retry );
			}
			refreshReview();
		}
		startAsking();
		// A hidden tab asks nothing and keeps no timer; a visible one asks at once and resumes.
		document.addEventListener( 'visibilitychange', function () {
			if ( document.hidden ) {
				if ( askTimer ) {
					window.clearInterval( askTimer );
					askTimer = null;
				}
			} else {
				startAsking();
				ask();
				drive();
			}
		} );
	}
	/**
	 * Keep the prepared pull current while Home is on screen.
	 *
	 * Asks staging when it last changed, only while the tab is visible. When it
	 * moved since the check began, Home checks again by itself and the new
	 * check keeps the choices made in this one. An open review is never
	 * replaced: it says staging changed, and Home checks again when it closes.
	 *
	 * @param {HTMLElement|null} button The check button carrying data-watch.
	 */
	function watchStaging( button ) {
		if ( ! button ) {
			return;
		}
		var since = button.dataset.signal || null;
		var asking = false;
		var moved = false;
		var timer = null;

		function refresh() {
			if ( drawer && ! drawer.hidden ) {
				var line = document.getElementById( 'sb-drawer-stale' );
				if ( line ) {
					line.hidden = false;
				}
				return;
			}
			window.clearInterval( timer );
			afterDrawerClose = null;
			startCheck( button, true );
		}

		function ask() {
			if ( asking || moved || document.hidden ) {
				return;
			}
			asking = true;
			call( 'GET', 'staging/' + button.dataset.stagebridgeCheck + '/changes' ).then( function ( result ) {
				asking = false;
				var value = String( result.changed );
				if ( null === since ) {
					since = value;
				} else if ( value !== since ) {
					moved = true;
					refresh();
				}
			}, function () {
				asking = false;
			} );
		}

		afterDrawerClose = function () {
			if ( moved ) {
				refresh();
			}
		};
		// Opening the review is a person asking for it: staging is asked once more, so an edit made
		// since the last question is noticed before anything is approved.
		afterDrawerOpen = function () {
			if ( moved ) {
				refresh();
			} else {
				ask();
			}
		};
		timer = window.setInterval( ask, ( config.watchSeconds || 30 ) * 1000 );
		document.addEventListener( 'visibilitychange', ask );
	}
}() );
