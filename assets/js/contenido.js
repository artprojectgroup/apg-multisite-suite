/**
 * APG Multisite Suite: the Translations box of the editor.
 *
 * The server answers every action with the new content of the box, built with escaped markup
 * (APG_Multisite_Content_Admin::render_meta_box_content()); messages go through .text().
 * The links that ask before going on (unlink a term) are handled by assets/js/proceso.js.
 *
 * @package APG_Multisite_Suite
 */
( function ( $, l10n ) {
	'use strict';

	if ( ! l10n ) {
		return;
	}

	function isDirty() {
		var editor = window.wp && window.wp.data && window.wp.data.select( 'core/editor' );

		if ( editor && 'function' === typeof editor.isEditedPostDirty ) {
			return editor.isEditedPostDirty();
		}

		return window.tinymce && window.tinymce.activeEditor ? window.tinymce.activeEditor.isDirty() : false;
	}

	// A native inline notice, written as text.
	function notice( message, isError ) {
		return $( '<div class="notice inline apg-multisite-message"></div>' )
			.addClass( isError ? 'notice-error' : 'notice-success' )
			.attr( 'role', isError ? 'alert' : 'status' )
			.append( $( '<p></p>' ).text( message ) );
	}

	function showMessage( $box, message, isError, editUrl ) {
		var $notice = notice( message, isError );

		if ( editUrl ) {
			$notice.find( 'p' ).append( ' ' ).append( $( '<a target="_blank" rel="noopener"></a>' ).attr( 'href', editUrl ).attr( 'aria-label', l10n.edit || '' ).text( '↗' ) );
		}

		$box.find( '.apg-multisite-message' ).remove();
		$box.prepend( $notice );
	}

	$( function () {
		var $box = $( '.apg-multisite-box' );

		// Term editor: link with the term chosen in the searchable selector of its row.
		$( '.apg-multisite-term-link' ).on( 'click', function () {
			var target = $( this ).siblings( 'select' ).val();
			$( this ).parent().find( '.apg-multisite-message' ).remove();
			if ( ! target ) {
				$( this ).parent().append( notice( l10n.chooseTerm, true ) );
				return;
			}
			window.location.href = $( this ).data( 'url' ) + '&target=' + encodeURIComponent( target );
		} );

		if ( ! $box.length ) {
			return;
		}

		/*
		 * While a machine translation is waiting, the box asks every 15 seconds how it goes and
		 * shows the translation as soon as it is ready. It stops when nothing is waiting, and
		 * never refreshes while a button of the box is working.
		 */
		var watching = null;
		function watchQueue() {
			if ( watching || ! $box.find( '.apg-multisite-mt-pending' ).length ) {
				return;
			}
			watching = window.setTimeout( function () {
				watching = null;
				if ( $box.find( '.apg-multisite-op:disabled' ).length ) {
					watchQueue();
					return;
				}
				$.post( l10n.ajaxUrl, {
					action: l10n.action,
					nonce: $box.data( 'nonce' ),
					post_id: $box.data( 'post' ),
					op: 'refresh'
				} ).done( function ( response ) {
					if ( response && response.success ) {
						$box.html( response.data.html );
						window.apgMultisiteSelectores( $box.find( 'select' ) );
						watchQueue();
					}
				} );
			}, 15000 );
		}
		watchQueue();

		$box.on( 'click', '.apg-multisite-op', function () {
			var $button = $( this );
			var op = $button.data( 'op' );
			var $row = $button.closest( '.apg-multisite-translation, .apg-multisite-outdated' );
			var data = {
				action: l10n.action,
				nonce: $box.data( 'nonce' ),
				post_id: $box.data( 'post' ),
				op: op,
				site: $row.length ? $row.data( 'site' ) : 0
			};
			// The actions that work on the saved content: ask first when the editor has changes.
			var fromSaved = [ 'duplicate', 'duplicate_all', 'mt_translate', 'mt_translate_all', 'mt_update' ];

			if ( 'link' === op ) {
				data.target = $row.find( 'select.apg-multisite-target' ).val();
				if ( ! data.target ) {
					showMessage( $box, l10n.choose, true );
					return;
				}
			}

			if ( 'unlink' === op && ! window.confirm( l10n.confirmUnlink ) ) {
				return;
			}


			if ( 'mt_update' === op && ! window.confirm( l10n.confirmMachine ) ) {
				return;
			}

			if ( -1 !== fromSaved.indexOf( op ) && isDirty() && ! window.confirm( l10n.unsaved ) ) {
				return;
			}

			var label = $button.text();

			$box.find( '.apg-multisite-op' ).prop( 'disabled', true );
			$button.text( l10n.working );

			// After an error the button gets its own label back.
			function restore() {
				$box.find( '.apg-multisite-op' ).prop( 'disabled', false );
				$button.text( label );
			}

			$.post( l10n.ajaxUrl, data ).done( function ( response ) {
				if ( response && response.success ) {
					$box.html( response.data.html );
					watchQueue();
					// The new HTML brings its site selector back as a plain select.
					window.apgMultisiteSelectores( $box.find( 'select' ) );
					showMessage( $box, response.data.message, false, response.data.editUrl );
					// The focused button was replaced with the box: focus its message instead.
					$box.find( '.apg-multisite-message' ).attr( 'tabindex', '-1' ).trigger( 'focus' );
				} else {
					restore();
					showMessage( $box, ( response && response.data && response.data.message ) || l10n.error, true );
				}
			} ).fail( function ( jqXHR ) {
				var data = jqXHR.responseJSON && jqXHR.responseJSON.data;
				restore();
				showMessage( $box, ( data && data.message ) || l10n.error, true );
			} );
		} );
	} );
}( jQuery, window.apg_multisite_contenido ) );
