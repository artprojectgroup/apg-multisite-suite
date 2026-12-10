/**
 * APG Multisite Suite: browser language redirect.
 *
 * On the first visit to the home page, sends the visitor to the site in the language of their
 * browser. Runs in the browser, so cached pages work, and never for bots. A cookie remembers the
 * language: the one detected, or the one the visitor chooses in the switcher.
 *
 * @package APG_Multisite_Suite
 */
( function ( data ) {
	'use strict';

	if ( ! data || ! data.languages ) {
		return;
	}

	function readCookie() {
		var match = document.cookie.match( new RegExp( '(?:^|; )' + data.cookie + '=([^;]*)' ) );
		return match ? decodeURIComponent( match[ 1 ] ) : '';
	}

	function writeCookie( code ) {
		document.cookie = data.cookie + '=' + encodeURIComponent( code ) + '; path=' + ( data.path || '/' ) + '; max-age=31536000; SameSite=Lax';
	}

	// The visitor's choice in the switcher wins over the browser language.
	document.addEventListener( 'click', function ( event ) {
		var link = event.target && event.target.closest ? event.target.closest( '[data-apg-multisite-lang]' ) : null;
		if ( link ) {
			writeCookie( link.getAttribute( 'data-apg-multisite-lang' ) );
		}
	} );

	if ( ! data.redirect || readCookie() ) {
		return;
	}

	if ( navigator.webdriver || /bot|crawl|spider|slurp|lighthouse|facebookexternalhit|preview/i.test( navigator.userAgent ) ) {
		return;
	}

	var wanted = navigator.languages && navigator.languages.length ? navigator.languages : [ navigator.language || '' ];
	var best = null;

	// Exact match first (pt-BR), then the language alone (pt).
	for ( var i = 0; i < wanted.length && ! best; i++ ) {
		var code = String( wanted[ i ] ).split( ';' )[ 0 ].trim().toLowerCase();
		for ( var j = 0; j < data.languages.length; j++ ) {
			if ( data.languages[ j ].code.toLowerCase() === code ) {
				best = data.languages[ j ];
				break;
			}
		}
		if ( ! best ) {
			var lang = code.split( '-' )[ 0 ];
			for ( var k = 0; k < data.languages.length; k++ ) {
				if ( data.languages[ k ].code.toLowerCase().split( '-' )[ 0 ] === lang ) {
					best = data.languages[ k ];
					break;
				}
			}
		}
	}

	if ( ! best || best.code === data.current ) {
		writeCookie( data.current );
		return;
	}

	writeCookie( best.code );
	window.location.replace( best.url );
}( window.apg_multisite_redireccion ) );
