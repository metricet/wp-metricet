/**
 * The Metricet dashboard in a frame. Only in copies from Metricet's own site;
 * the wordpress.org build leaves this file out.
 *
 * Height protocol: back to 700px on every page load inside the iframe, then
 * trust metricet:height. Messages are accepted from the Metricet origin only.
 */
( function () {
	'use strict';

	var cfg = window.MetricetAdmin;

	function initFrame( frame ) {
		// WP-100: the outline stays until the dashboard inside says it is drawn
		// (its first metricet:height); a slow or silent page still shows after 8s.
		var stage = frame.closest( '[data-metricet-stage]' );
		var ready = function () {
			if ( stage ) {
				stage.classList.remove( 'is-loading' );
			}
		};
		setTimeout( ready, 8000 );
		frame.addEventListener( 'load', function () {
			frame.style.height = '700px';
		} );
		window.addEventListener( 'message', function ( e ) {
			if ( e.origin !== cfg.apiOrigin || e.source !== frame.contentWindow || ! e.data || typeof e.data !== 'object' ) {
				return;
			}
			if ( e.data.type === 'metricet:height' && isFinite( e.data.height ) ) {
				frame.style.height = Math.max( 300, Math.min( 20000, Number( e.data.height ) ) ) + 'px';
				ready();
			} else if ( e.data.type === 'metricet:session-expired' ) {
				fetch( cfg.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: new URLSearchParams( { action: 'metricet_embed_token', nonce: cfg.nonce, page: frame.getAttribute( 'data-page' ) || 'dashboard' } )
				} ).then( function ( r ) {
					return r.json();
				} ).then( function ( res ) {
					if ( res.success && res.data && cfg.isApiUrl( res.data.url ) ) {
						frame.src = res.data.url;
					}
				} ).catch( function () {} ); // The frame itself already says the session ended.
			}
		} );
	}

	if ( cfg ) {
		document.querySelectorAll( '[data-metricet-frame]' ).forEach( initFrame );
	}
}() );
