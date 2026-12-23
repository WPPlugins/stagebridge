/**
 * On staging, says in the editor when live has a newer version of the page.
 */
( function () {
	'use strict';

	var config = window.stagebridgeLiveVersion;
	if ( ! config || ! window.fetch ) {
		return;
	}

	/**
	 * The block editor's own notice list, or null in the classic editor.
	 */
	function notices() {
		if ( ! document.body.classList.contains( 'block-editor-page' ) || ! window.wp || ! window.wp.data ) {
			return null;
		}
		return window.wp.data.dispatch( 'core/notices' ) || null;
	}

	function show( text, home ) {
		var list = notices();
		if ( list ) {
			list.createWarningNotice( text, {
				id: 'stagebridge-live-version',
				isDismissible: true,
				actions: home ? [ { label: config.open, url: home } ] : []
			} );
			return;
		}
		var after = document.querySelector( '.wp-header-end' );
		if ( ! after ) {
			return;
		}
		var box = document.createElement( 'div' );
		var line = document.createElement( 'p' );
		box.className = 'notice notice-warning';
		box.setAttribute( 'role', 'status' );
		line.textContent = text;
		if ( home ) {
			var link = document.createElement( 'a' );
			link.href = home;
			link.textContent = config.open;
			line.appendChild( document.createTextNode( ' ' ) );
			line.appendChild( link );
		}
		box.appendChild( line );
		after.parentNode.insertBefore( box, after.nextSibling );
	}

	var headers = { 'X-WP-Nonce': config.restNonce };
	headers[ config.header ] = config.nonce;
	window.fetch( config.url, { credentials: 'same-origin', headers: headers } ).then( function ( response ) {
		return response.ok ? response.json() : null;
	} ).then( function ( data ) {
		if ( data && data.text ) {
			// Only a web address becomes a link.
			show( data.text, /^https?:\/\//i.test( data.home || '' ) ? data.home : '' );
		}
	} ).catch( function () {
		// Live did not answer: the review still finds a page changed on both sites.
	} );
}() );
