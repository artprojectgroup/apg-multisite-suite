/**
 * APG Multisite Suite: screen of the packages.
 *
 * - Shows the field of the chosen source of a package (upload, file of the server, link).
 * - Uploads a package in pieces as soon as it is chosen, one piece per request, so the upload
 *   limits of the server do not apply; when it ends, its token goes to the hidden field that the
 *   "Prepare the package" button sends.
 * - Shows the address of a new site only when the site of the package goes to a new site.
 *
 * Every text reaches the DOM through .text().
 *
 * @package APG_Multisite_Suite
 */
( function ( $, l10n ) {
	'use strict';

	if ( ! l10n ) {
		return;
	}

	function token() {
		var chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
		var values = new Uint32Array( 24 );
		var result = '';

		window.crypto.getRandomValues( values );
		for ( var i = 0; i < values.length; i++ ) {
			result += chars.charAt( values[ i ] % chars.length );
		}

		return result;
	}

	function showSource() {
		var chosen = $( 'input[name="apg_multisite_paquete_origen"]:checked' ).val();

		$( '.apg-multisite-paquete-campo' ).each( function () {
			$( this ).prop( 'hidden', $( this ).data( 'origen' ) !== chosen );
		} );
	}

	function showPath( select ) {
		$( select ).closest( 'td' ).find( '.apg-multisite-paquete-ruta' ).prop( 'hidden', 'new' !== $( select ).val() );
	}

	// Several files of the same backup (UpdraftPlus: the database and the uploads), one after the
	// other; the hidden field gets their tokens, separated by commas, when all of them are up.
	function upload( files, index, tokens ) {
		var $status = $( '#apg_multisite_paquete_estado' );
		var $hidden = $( '#apg_multisite_paquete_subida' );
		var file = files[ index ];
		var name = token();
		var size = l10n.piece;

		if ( 0 === index ) {
			$hidden.val( '' );
		}

		function send( offset ) {
			if ( offset >= file.size ) {
				tokens.push( name );
				if ( index + 1 < files.length ) {
					upload( files, index + 1, tokens );
					return;
				}
				$hidden.val( tokens.join( ',' ) );
				$status.text( l10n.uploaded );
				return;
			}

			var data = new window.FormData();
			data.append( 'action', l10n.action );
			data.append( 'nonce', l10n.nonce );
			data.append( 'token', name );
			data.append( 'offset', String( offset ) );
			data.append( 'piece', file.slice( offset, offset + size ), 'piece' );

			$status.text( l10n.progress.replace( '%s', ( files.length > 1 ? ( index + 1 ) + '/' + files.length + ' · ' : '' ) + Math.floor( offset * 100 / file.size ) + '%' ) );

			$.ajax( {
				type: 'POST',
				url: l10n.ajaxUrl,
				data: data,
				processData: false,
				contentType: false,
				dataType: 'json'
			} ).done( function ( response ) {
				if ( ! response || ! response.success ) {
					$status.text( l10n.failed + ' ' + ( ( response && response.data && response.data.message ) || '' ) );
					return;
				}
				send( parseInt( response.data.size, 10 ) || 0 );
			} ).fail( function ( xhr ) {
				var message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
				$status.text( l10n.failed + ' ' + ( message || xhr.statusText || '' ) );
			} );
		}

		send( 0 );
	}

	$( function () {
		$( document ).on( 'change', 'input[name="apg_multisite_paquete_origen"]', showSource );
		$( document ).on( 'change', '#apg_multisite_paquete_fichero', function () {
			if ( this.files && this.files.length ) {
				upload( this.files, 0, [] );
			}
		} );
		$( document ).on( 'change', '.apg-multisite-paquete-modo', function () {
			showPath( this );
		} );
		$( '.apg-multisite-paquete-modo' ).each( function () {
			showPath( this );
		} );
		// A whole network: add its sites (the table of where each one goes) or replace this one.
		$( document ).on( 'change', '.apg-multisite-paquete-alcance', function () {
			var replace = 'network' === $( this ).val();
			var $box = $( this ).closest( '.apg-multisite-paquete-listo' );
			$box.find( '.apg-multisite-paquete-sitios' ).prop( 'hidden', replace );
			$box.find( '.apg-multisite-paquete-red' ).prop( 'hidden', ! replace );
		} );
		showSource();
	} );
}( jQuery, window.apg_multisite_paquetes ) );
