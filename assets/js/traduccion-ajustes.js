/**
 * APG Multisite Suite: settings of machine translation.
 *
 * Choosing a provider that is not set up yet, by default or for a language, opens its settings in
 * Providers, takes the page up to them and puts the cursor in its first field, so nobody chooses a
 * provider without seeing that its key is missing. Choosing another one closes the settings opened
 * this way before; those the user opened by hand stay as they are.
 *
 * @package APG_Multisite_Suite
 */
( function ( $ ) {
	'use strict';

	$( function () {
		// SelectWoo fires change on the native select too.
		$( document ).on( 'change', '.apg-multisite-mt-choose', function () {
			var id = String( $( this ).val() || '' );
			// By its ID, not a selector: the slug of a provider added by a filter may have any character.
			var $details = id ? $( document.getElementById( 'apg-multisite-mt-provider-' + id ) ) : $();

			$( '.apg-multisite-mt-provider[data-opened-by-choice]' ).not( $details ).each( function () {
				$( this ).prop( 'open', false ).removeAttr( 'data-opened-by-choice' );
			} );

			if ( ! $details.length || 'no' !== $details.attr( 'data-configured' ) ) {
				return;
			}
			if ( ! $details.prop( 'open' ) ) {
				$details.prop( 'open', true ).attr( 'data-opened-by-choice', '1' );
			}
			if ( $details[ 0 ].scrollIntoView ) {
				$details[ 0 ].scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
			$details.find( 'input:not([type=checkbox]):not([disabled]), select, textarea' ).first().trigger( 'focus' );
		} );
	} );
}( jQuery ) );
