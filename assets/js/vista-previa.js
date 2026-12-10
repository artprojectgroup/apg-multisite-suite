/**
 * APG Multisite Suite: live preview of the language switcher.
 *
 * Every change of the switcher settings asks the server for the switcher as it would look, with
 * the same code that prints it on the website. The markup comes escaped by wp_kses() on the
 * server.
 *
 * @package APG_Multisite_Suite
 */
( function ( $, l10n ) {
	'use strict';

	if ( ! l10n ) {
		return;
	}

	var request = null;
	var timer = null;

	function field( key ) {
		return $( document.getElementById( l10n.fields[ key ] ) );
	}

	function names() {
		var list = [];
		$( '.apg-multisite-switcher-name:checked' ).each( function () {
			list.push( this.id.replace( /^.*_switcher_name_/, '' ) );
		} );
		return list.length ? list.join( ',' ) : 'none';
	}

	function colors() {
		var list = {};
		$( '.apg-multisite-color' ).each( function () {
			list[ $( this ).data( 'key' ) ] = $( this ).val();
		} );
		return list;
	}

	// The colours come as a stylesheet made on the server, written as text, never as markup.
	function paint( css ) {
		var node = document.getElementById( 'apg_multisite_selector-inline-css' );
		if ( ! node ) {
			node = document.createElement( 'style' );
			node.id = 'apg_multisite_selector-inline-css';
			document.head.appendChild( node );
		}
		node.textContent = css || '';
	}

	function refresh() {
		if ( request ) {
			request.abort();
		}

		request = $.post( l10n.ajaxUrl, {
			action: l10n.action,
			nonce: l10n.nonce,
			style: field( 'style' ).val(),
			other: field( 'other' ).val(),
			footer: field( 'footer' ).val(),
			flags: field( 'flags' ).is( ':checked' ) ? 'yes' : 'no',
			names: names(),
			current: field( 'current' ).is( ':checked' ) ? 'yes' : 'no',
			missing: field( 'missing' ).val(),
			colors: colors()
		} ).done( function ( response ) {
			if ( response && response.success ) {
				$( '#apg-multisite-switcher-preview' ).html( response.data.html );
				paint( response.data.css );
			}
		} );
	}

	// The colour picker fires while dragging: one request when it stops.
	function later() {
		window.clearTimeout( timer );
		timer = window.setTimeout( refresh, 250 );
	}

	$( function () {
		$.each( [ 'style', 'other', 'footer', 'flags', 'current', 'missing' ], function ( index, key ) {
			field( key ).on( 'change', refresh );
		} );
		$( '.apg-multisite-switcher-name' ).on( 'change', refresh );

		$( '.apg-multisite-color' ).wpColorPicker( {
			change: later,
			clear: later
		} ).on( 'change input', later );
	} );
}( jQuery, window.apg_multisite_vista_previa ) );
