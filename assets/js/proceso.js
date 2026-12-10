/**
 * APG Multisite Suite: settings page behaviour and the progress dialog of the batch tools.
 *
 * A tool is a button with the class apg-multisite-proceso and these data attributes:
 * action (AJAX action), nonce, title (dialog heading), fields (IDs of the form fields sent with
 * every request) and confirm (question asked before starting). The server answers every batch
 * with { total, remaining, message, state, step }; the dialog asks for the next batch until
 * nothing remains, passing back the opaque state it received.
 *
 * A finished process may answer with data.link too: the dialog then stays open with the link in
 * a read-only field and a Copy button, instead of reloading the page.
 *
 * Also here, for every screen of the plugin:
 * - Copy buttons: <button type="button" class="button apg-multisite-copy" data-target="ID">,
 *   where ID is a field (its value is copied) or any other element (its text is copied).
 * - Links and buttons with the class apg-multisite-confirm ask data-confirm before going on.
 *
 * Every string reaches the DOM through .text(), never through .html().
 *
 * @package APG_Multisite_Suite
 */
( function ( $, l10n ) {
	'use strict';

	if ( ! l10n ) {
		return;
	}

	var job = null;
	var $overlay = null;
	var $modal = null;
	var $opener = null;

	// The decision of a dialog (start a clone) is a primary button; the ways out (pause,
	// terminate, cancel, close) are native buttons too.
	function button( id, label, primary ) {
		return $( '<button type="button"></button>' )
			.attr( 'id', id )
			.addClass( primary ? 'button button-primary' : 'button' )
			.text( label );
	}

	// A native inline notice, written as text: errors stay next to what caused them instead of in
	// a window of the browser.
	function inlineNotice( message, type ) {
		return $( '<div class="notice inline"></div>' )
			.addClass( 'notice-' + ( type || 'error' ) )
			.attr( 'role', 'error' === ( type || 'error' ) ? 'alert' : 'status' )
			.append( $( '<p></p>' ).text( message ) );
	}

	// Shows an error after an element (a button), replacing the one shown there before.
	function noticeAfter( $element, message ) {
		var $notice = inlineNotice( message, 'error' ).addClass( 'apg-multisite-inline-notice' );
		$element.closest( 'p, td, div' ).find( '.apg-multisite-inline-notice' ).remove();
		$element.closest( 'p, td, div' ).append( $notice );
		return $notice;
	}

	// The field with a link and its Copy button.
	var copyCount = 0;
	function linkField( link ) {
		var id = 'apg-multisite-link-' + ( ++copyCount );
		return $( '<p class="apg-multisite-copy-field"></p>' )
			.append( $( '<label class="screen-reader-text"></label>' ).attr( 'for', id ).text( l10n.link_label ) )
			.append( $( '<input type="text" class="large-text code" readonly>' ).attr( 'id', id ).val( link ) )
			.append( ' ' )
			.append( $( '<button type="button" class="button apg-multisite-copy"></button>' ).attr( 'data-target', id ).text( l10n.copy ) );
	}

	// Copies the value of a field, or the text of any other element.
	function copy( $button ) {
		var target = document.getElementById( String( $button.data( 'target' ) || '' ) );
		if ( ! target ) {
			return;
		}
		var isField = $( target ).is( 'input, textarea' );
		var text = isField ? target.value : $( target ).text();

		function done( ok ) {
			var label = $button.data( 'label' ) || $button.text();
			$button.data( 'label', label );
			if ( ok ) {
				$button.text( l10n.copied );
				window.setTimeout( function () {
					$button.text( label );
				}, 2000 );
			}
			if ( window.wp && window.wp.a11y ) {
				window.wp.a11y.speak( ok ? l10n.copied : l10n.copy_failed );
			}
			if ( ! ok ) {
				noticeAfter( $button, l10n.copy_failed );
			}
		}

		// Without the clipboard API (an address without HTTPS): the text is selected and copied
		// the old way, and stays selected to copy it by hand if even that fails.
		function fallback() {
			var ok = false;
			if ( isField ) {
				target.focus();
				target.select();
			} else if ( window.getSelection && document.createRange ) {
				var range = document.createRange();
				range.selectNodeContents( target );
				window.getSelection().removeAllRanges();
				window.getSelection().addRange( range );
			}
			try {
				ok = document.execCommand( 'copy' );
			} catch ( e ) {
				ok = false;
			}
			done( ok );
		}

		if ( window.navigator.clipboard && window.isSecureContext ) {
			window.navigator.clipboard.writeText( text ).then( function () {
				done( true );
			}, fallback );
		} else {
			fallback();
		}
	}

	// Message of a finished process, kept for the page that loads next.
	var NOTICE_KEY = 'apg_multisite_aviso';

	function keepNotice( message, isError ) {
		try {
			window.sessionStorage.setItem( NOTICE_KEY, JSON.stringify( { message: String( message ), error: !! isError } ) );
			return true;
		} catch ( e ) {
			return false;
		}
	}

	// The message of the process before the reload, as a native notice of WordPress under the
	// title of the page. Written as text, never as markup.
	function showKeptNotice() {
		var kept = null;
		try {
			kept = JSON.parse( window.sessionStorage.getItem( NOTICE_KEY ) || 'null' );
			window.sessionStorage.removeItem( NOTICE_KEY );
		} catch ( e ) {
			kept = null;
		}
		if ( ! kept || ! kept.message ) {
			return;
		}

		var $notice = $( '<div class="notice is-dismissible"></div>' )
			.addClass( kept.error ? 'notice-error' : 'notice-success' )
			.attr( 'role', kept.error ? 'alert' : 'status' )
			.append( $( '<p></p>' ).text( kept.message ) );
		var $wrap = $( '#wpbody-content .wrap' ).first();
		var $anchor = $wrap.find( '.wp-header-end' ).first();

		if ( ! $anchor.length ) {
			$anchor = $wrap.children( 'h1' ).first();
		}
		if ( $anchor.length ) {
			$anchor.after( $notice );
		} else {
			$wrap.prepend( $notice );
		}
		// common.js adds the dismiss button to notices added after the page loaded.
		$( document ).trigger( 'wp-updates-notice-added' );
	}

	function closeDialog() {
		if ( job ) {
			job.terminated = true;
		}
		if ( $overlay ) {
			$overlay.remove();
		}
		$overlay = null;
		$modal = null;
		$( '#wpwrap' ).removeAttr( 'inert' ).removeClass( 'apg-multisite-blur' );
		$( document ).off( 'focusin.apgMultisite' );
		// Focus goes back to the button that opened the dialog.
		if ( $opener ) {
			$opener.trigger( 'focus' );
		}
	}

	function openDialog( title ) {
		$overlay = $( '<div class="apg-multisite-overlay"></div>' );
		$modal = $( '<div class="apg-multisite-modal" role="dialog" aria-modal="true" aria-labelledby="apg-multisite-modal-title" tabindex="-1"></div>' );

		// The look of the progress dialogs of WPOptimizing: a thin bar, the percentage under it
		// in the colour of the scheme, what is being done and the counts in grey, and the ways
		// out as buttons.
		var $progressbar = $( '<div class="apg-multisite-progress-bar"></div>' )
			.append(
				$( '<div class="apg-multisite-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-labelledby="apg-multisite-modal-title"></div>' )
					.append( '<div class="apg-multisite-progress-indicator"></div>' )
			);

		$modal
			.append( $( '<h2 id="apg-multisite-modal-title"></h2>' ).text( title ) )
			.append( $progressbar )
			.append( $( '<p class="apg-multisite-detail apg-multisite-percent-label" aria-live="polite"></p>' ).text( '0%' ) )
			.append( $( '<p class="apg-multisite-detail apg-multisite-step"></p>' ) )
			.append( $( '<p class="apg-multisite-detail apg-multisite-counts"></p>' ).text( l10n.total_label + ' ' + l10n.calculating ) )
			.append( $( '<p class="apg-multisite-actions"></p>' ).append( button( 'apg-multisite-pause', l10n.pause ) ).append( button( 'apg-multisite-end', l10n.terminate ) ) );

		$overlay.append( $modal );
		$( 'body' ).append( $overlay );
		// The page behind the dialog cannot be reached with the keyboard, a click or a screen
		// reader while it is open (the dialog lives outside #wpwrap).
		$( '#wpwrap' ).addClass( 'apg-multisite-blur' ).attr( 'inert', '' );
		$( document ).on( 'focusin.apgMultisite', function ( event ) {
			if ( $modal && ! $.contains( $modal.get( 0 ), event.target ) && $modal.get( 0 ) !== event.target ) {
				$modal.find( 'button:visible' ).first().trigger( 'focus' );
			}
		} );
		$overlay.fadeIn( 'fast' );
		// The dialog itself takes the focus, so no link opens highlighted; Tab reaches them.
		$modal.fadeIn( 'fast', function () {
			$modal.trigger( 'focus' );
		} );

		// The keyboard stays inside the dialog while it is open.
		$modal.on( 'keydown', function ( event ) {
			// Escape closes a finished dialog; while a job runs it goes to Terminate, which asks first.
			if ( 'Escape' === event.key ) {
				event.preventDefault();
				if ( $modal.find( '#apg-multisite-close' ).length ) {
					$modal.find( '#apg-multisite-close' ).trigger( 'click' );
				} else if ( $modal.find( '#apg-multisite-plan-cancel' ).length ) {
					closeDialog();
				} else {
					$modal.find( '#apg-multisite-end' ).trigger( 'focus' );
				}
				return;
			}
			if ( 'Tab' !== event.key ) {
				return;
			}
			var $buttons = $modal.find( 'button:visible, input:visible' );
			if ( ! $buttons.length ) {
				event.preventDefault();
				return;
			}
			var first = $buttons.get( 0 );
			var last = $buttons.get( $buttons.length - 1 );
			if ( event.shiftKey && document.activeElement === first ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && document.activeElement === last ) {
				event.preventDefault();
				first.focus();
			}
		} );
	}

	// Reloads the page without the arguments that start a process by itself: otherwise it would
	// start again on every reload.
	function reload() {
		var url = window.location.href;
		if ( /[?&]apg_auto=/.test( url ) && window.URL ) {
			var clean = new window.URL( url );
			clean.searchParams.delete( 'apg_auto' );
			clean.searchParams.delete( '_wpnonce' );
			window.location.href = clean.toString();
			return;
		}
		window.location.reload();
	}

	function showFeedback( message, isError, redirect, link ) {
		if ( ! $modal ) {
			return;
		}

		job.terminated = true;
		$modal.addClass( 'apg-multisite-done' );
		$modal.find( '.apg-multisite-actions' ).remove();

		// Done with a link to hand over (a download link): the dialog stays open with the link
		// and its Copy button; the page reloads when it is closed.
		if ( ! isError && link ) {
			$modal.append( inlineNotice( message, 'success' ) ).append( linkField( link ) ).append( $( '<p class="apg-multisite-actions"></p>' ).append( button( 'apg-multisite-close', l10n.close ) ) );
			$modal.find( '.apg-multisite-copy' ).trigger( 'focus' );
			return;
		}

		// Done: the page reloads to show what changed, with the message as a notice on top; or,
		// when the process says so, the next screen opens (a website that became a network).
		if ( ! isError && keepNotice( message, false ) ) {
			$modal.find( '.apg-multisite-step' ).text( message );
			window.setTimeout( function () {
				if ( redirect ) {
					window.location.href = redirect;
				} else {
					reload();
				}
			}, 600 );
			return;
		}

		// An error stays in the dialog until it is read.
		$modal.append( inlineNotice( message, isError ? 'error' : 'success' ) ).append( $( '<p class="apg-multisite-actions"></p>' ).append( button( 'apg-multisite-close', l10n.close ) ) );
		$modal.find( '#apg-multisite-close' ).trigger( 'focus' );
	}

	/**
	 * Before a job that changes a lot (a clone), the server tells what it is going to do and
	 * whether there is room for it; the job only starts when the user says so. The plan comes
	 * escaped from the server.
	 */
	function showPlan( action ) {
		var current = job;
		var $progress = $modal.find( '.apg-multisite-detail, .apg-multisite-progress-bar, .apg-multisite-actions' ).hide();
		var $plan = $( '<div class="apg-multisite-plan-box" aria-live="polite"></div>' ).append( $( '<p class="apg-multisite-plan-text"></p>' ).text( l10n.checking ) );
		// Cancel is there from the start: the plan can take a while, or never come.
		var $buttons = $( '<p class="apg-multisite-plan-actions"></p>' ).append( button( 'apg-multisite-plan-cancel', l10n.cancel ) );

		$modal.find( 'h2' ).after( $plan.append( $buttons ) );
		$.ajax( { type: 'POST', url: l10n.ajaxUrl, dataType: 'json', timeout: 60000, data: $.extend( {}, job.fields, { action: action, nonce: job.nonce } ) } ).done( function ( response ) {
			if ( current !== job || ! $modal ) {
				return;
			}
			if ( ! response || ! response.success ) {
				$plan.remove();
				showFeedback( ( response && response.data && response.data.message ) || l10n.error, true );
				return;
			}
			$plan.find( '.apg-multisite-plan-text' ).replaceWith( $( '<div></div>' ).html( response.data.html ) );
			var $start = button( 'apg-multisite-start', l10n.start, true ).prop( 'disabled', ! response.data.ok );
			$buttons.prepend( ' ' ).prepend( $start );
			( response.data.ok ? $start : $buttons.find( '#apg-multisite-plan-cancel' ) ).trigger( 'focus' );
			$start.on( 'click', function () {
				$plan.remove();
				$progress.show();
				$modal.find( '#apg-multisite-pause' ).trigger( 'focus' );
				request();
			} );
		} ).fail( function ( xhr ) {
			if ( current !== job ) {
				return;
			}
			$plan.remove();
			showFeedback( ( xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) || l10n.error, true );
		} );
	}

	/**
	 * Stops a job on the server, which undoes what it did when it can (an overwritten site).
	 */
	function cancelJob() {
		var current = job;
		job.terminated = true;
		$modal.find( '#apg-multisite-pause, #apg-multisite-resume, #apg-multisite-end' ).prop( 'disabled', true );

		$.post( l10n.ajaxUrl, { action: job.cancel, nonce: job.nonce, state: job.state, apg_multisite_op: job.fields.apg_multisite_op || '' }, null, 'json' ).always( function ( response ) {
			if ( current !== job ) {
				return;
			}
			var ok = response && response.success;
			var data = response && response.data ? response.data : ( response && response.responseJSON ? response.responseJSON.data : null );
			if ( ! ok ) {
				// Not stopped on the server: the job goes on, and so does the window, with its controls.
				job.terminated = false;
				$modal.find( '#apg-multisite-pause, #apg-multisite-resume, #apg-multisite-end' ).prop( 'disabled', false );
				$modal.find( '.apg-multisite-dialog-error' ).remove();
				$modal.find( '.apg-multisite-actions' ).before( inlineNotice( ( data && data.message ) || l10n.error, 'error' ).addClass( 'apg-multisite-dialog-error' ) );
				if ( ! job.paused ) {
					request();
				}
				return;
			}
			job.terminated = false;
			showFeedback( data.message || l10n.error, false );
		} );
	}

	function updateProgress( data ) {
		var total = parseInt( data.total, 10 ) || 0;
		var remaining = parseInt( data.remaining, 10 ) || 0;
		var percent = ( 0 === total || 0 === remaining ) ? 100 : Math.max( 0, ( total - remaining ) / total * 100 );

		$modal.find( '.apg-multisite-percent-label' ).text( Math.round( percent ) + '%' );
		$modal.find( '.apg-multisite-progress-indicator' ).css( 'width', Math.max( 1, percent ) + '%' );
		$modal.find( '.apg-multisite-progress-track' ).attr( 'aria-valuenow', Math.round( percent ) );
		$modal.find( '.apg-multisite-counts' ).text( l10n.total_label + ' ' + total.toLocaleString() + ' · ' + l10n.remaining_label + ' ' + remaining.toLocaleString() );
		$modal.find( '.apg-multisite-step' ).text( data.step || '' );

		return remaining;
	}

	function collectFields( ids ) {
		var data = {};
		var missing = false;

		$.each( ids, function ( i, id ) {
			var $field = $( document.getElementById( id ) );

			if ( ! $field.length ) {
				return;
			}

			if ( $field.is( ':checkbox, :radio' ) ) {
				data[ id ] = $field.is( ':checked' ) ? 'yes' : '';
			} else if ( $field.is( 'input, select, textarea' ) ) {
				data[ id ] = $field.val();
				if ( $field.prop( 'required' ) && '' === $.trim( data[ id ] ) ) {
					missing = true;
				}
			} else {
				// A container: the values of its checked boxes, as a list.
				data[ id ] = $field.find( 'input:checked' ).map( function () {
					return this.value;
				} ).get();
			}
		} );

		return missing ? null : data;
	}

	function request() {
		// One request at a time, and only for the job that is open: pausing and resuming while a
		// batch is on its way must not send a second one.
		if ( ! job || job.paused || job.terminated || job.inflight ) {
			return;
		}

		var current = job;
		current.inflight = true;

		var data = $.extend( {}, job.fields, {
			action: job.action,
			nonce: job.nonce,
			batch_size: job.batchSize,
			state: job.state
		} );

		$.ajax( {
			type: 'POST',
			url: l10n.ajaxUrl,
			dataType: 'json',
			data: data
		} ).always( function () {
			current.inflight = false;
		} ).done( function ( response ) {
			if ( current !== job || job.terminated ) {
				return;
			}

			if ( ! response || ! response.success ) {
				showFeedback( ( response && response.data && response.data.message ) || l10n.error, true );
				return;
			}

			var state = response.data.state || '';

			// Another request (WP-Cron, or a retry) is working on the job: ask again in a moment.
			// Checked first, as a busy answer carries no progress.
			if ( response.data.busy ) {
				job.state = state || job.state;
				window.setTimeout( function () {
					if ( current === job && ! job.terminated ) {
						request();
					}
				}, 2000 );
				return;
			}

			var remaining = updateProgress( response.data );

			if ( 0 === remaining ) {
				window.setTimeout( function () {
					// The dialog may have been closed, and another job started, in the meantime.
					if ( current === job && ! job.terminated ) {
						showFeedback( response.data.message || l10n.finished, !! response.data.failed, response.data.redirect || '', response.data.link || '' );
					}
				}, 600 );
				return;
			}

			// A batch that changes nothing will never finish: stop instead of looping.
			if ( null !== job.lastRemaining && remaining >= job.lastRemaining && state === job.state ) {
				showFeedback( l10n.stalled, true );
				return;
			}

			job.lastRemaining = remaining;
			job.state = state;
			request();
		} ).fail( function ( jqXHR ) {
			if ( current !== job || job.terminated ) {
				return;
			}

			var data = jqXHR.responseJSON && jqXHR.responseJSON.data;

			// Validation and permission errors will not change on retry.
			if ( data && data.code ) {
				showFeedback( data.message || l10n.error, true );
				return;
			}

			// Probably a timeout: retry with smaller batches.
			job.batchSize -= 2;
			if ( job.batchSize > 0 ) {
				request();
			} else {
				showFeedback( l10n.error, true );
			}
		} );
	}

	function setPaused( paused ) {
		// A job that runs on the server is paused there too, or WP-Cron would go on with it: the
		// window only shows it paused once the server says so.
		if ( job.pause ) {
			var asked = job;
			$.post( l10n.ajaxUrl, { action: job.pause, nonce: job.nonce, state: job.state, apg_multisite_op: job.fields.apg_multisite_op || '', do: paused ? 'pause' : 'resume' }, null, 'json' ).always( function ( response ) {
				if ( job !== asked || asked.terminated ) {
					return;
				}
				$modal.find( '.apg-multisite-dialog-error' ).remove();
				if ( response && response.success ) {
					showPaused( paused );
				} else {
					var data = response && response.data ? response.data : ( response && response.responseJSON ? response.responseJSON.data : null );
					$modal.find( '.apg-multisite-actions' ).before( inlineNotice( ( data && data.message ) || l10n.error, 'error' ).addClass( 'apg-multisite-dialog-error' ) );
				}
			} );
			return;
		}

		showPaused( paused );
	}

	function showPaused( paused ) {
		job.paused = paused;

		if ( paused ) {
			$( '#apg-multisite-pause' ).replaceWith( button( 'apg-multisite-resume', l10n.resume ) );
			$( '#apg-multisite-resume' ).trigger( 'focus' );
		} else {
			$( '#apg-multisite-resume' ).replaceWith( button( 'apg-multisite-pause', l10n.pause ) );
			$( '#apg-multisite-pause' ).trigger( 'focus' );
			request();
		}
	}

	$( function () {
		showKeptNotice();

		$( '.apg-multisite-proceso' ).on( 'click', function () {
			var $button = $( this );
			var ids = String( $button.data( 'fields' ) || '' ).split( ',' ).filter( Boolean );
			var fields = collectFields( ids );
			var confirmText = $button.data( 'confirm' );

			if ( null === fields ) {
				noticeAfter( $button, l10n.missing );
				return;
			}
			$button.closest( 'p, td, div' ).find( '.apg-multisite-inline-notice' ).remove();

			if ( confirmText && ! $button.data( 'started' ) && ! window.confirm( confirmText ) ) {
				return;
			}
			$button.data( 'started', false );

			$opener = $button;
			job = {
				inflight: false,
				action: $button.data( 'action' ),
				nonce: $button.data( 'nonce' ),
				fields: fields,
				batchSize: 10,
				paused: false,
				terminated: false,
				lastRemaining: null,
				state: '',
				cancel: $button.data( 'cancel' ) || '',
				pause: $button.data( 'pause' ) || ''
			};

			// Every process gets a name before the first request, so a retried first request, a
			// pause or a cancel before any answer all find the same job on the server.
			job.fields.apg_multisite_op = 'op' + Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 12 );

			openDialog( $button.data( 'title' ) );
			if ( $button.data( 'preflight' ) ) {
				showPlan( $button.data( 'preflight' ) );
			} else {
				request();
			}
		} );

		// A process the user already confirmed on the previous screen starts by itself.
		$( '.apg-multisite-proceso[data-auto="1"]' ).first().each( function () {
			$( this ).data( 'started', true ).trigger( 'click' );
		} );

		$( document )
			.on( 'click', '#apg-multisite-pause', function () {
				setPaused( true );
			} )
			.on( 'click', '#apg-multisite-resume', function () {
				setPaused( false );
			} )
			.on( 'click', '#apg-multisite-end', function () {
				if ( job && job.cancel ) {
					if ( window.confirm( l10n.confirm_cancel ) ) {
						cancelJob();
					}
				} else if ( window.confirm( l10n.confirm_end ) ) {
					closeDialog();
				}
			} )
			.on( 'click', '#apg-multisite-plan-cancel', closeDialog )
			.on( 'click', '#apg-multisite-close', function () {
				closeDialog();
				reload();
			} );

		// Links and buttons that ask before going on: the one handler of the plugin, also for the
		// ones added after the page loaded.
		$( document ).on( 'click', '.apg-multisite-confirm', function ( event ) {
			var question = $( this ).data( 'confirm' );
			var $bulk = $( this ).closest( '.bulkactions' ).find( 'select' );
			// Apply of the bulk actions without an action chosen does nothing: nothing to ask.
			if ( $bulk.length && '-1' === $bulk.val() ) {
				return;
			}
			if ( question && ! window.confirm( question ) ) {
				event.preventDefault();
				event.stopImmediatePropagation();
			}
		} );

		// Copy buttons.
		$( document ).on( 'click', '.apg-multisite-copy', function () {
			copy( $( this ) );
		} );

		// Modules of the General tab. Unavailable modules (WooCommerce off) stay as they are.
		$( '.apg-multisite-modules-all, .apg-multisite-modules-none' ).on( 'click', function () {
			$( '.apg-multisite-modules input:checkbox:not(:disabled)' ).prop( 'checked', $( this ).hasClass( 'apg-multisite-modules-all' ) );
		} );

		// Site relationships: every pair appears in the row of each site, so both copies move together.
		$( '.apg-multisite-relationships' ).on( 'change', 'input:checkbox', function () {
			$( '.apg-multisite-relationships input:checkbox' ).filter( '[data-pair="' + $( this ).data( 'pair' ) + '"]' ).prop( 'checked', this.checked );
		} );
		$( '.apg-multisite-matrix-all' ).on( 'click', function () {
			$( '.apg-multisite-relationships input:checkbox' ).prop( 'checked', true );
		} );
		$( '.apg-multisite-matrix-none' ).on( 'click', function () {
			$( '.apg-multisite-relationships input:checkbox' ).prop( 'checked', false );
		} );

		// Lists of replacements: rows of "search" and "replace with", sent as a JSON list in
		// their hidden field (see APG_Multisite_Settings::render_pairs_field()).
		function syncPairs( $box ) {
			var pairs = [];
			$box.find( '.apg-multisite-pair' ).each( function () {
				var search = $( this ).find( '.apg-multisite-pair__search' ).val();
				if ( '' !== search ) {
					pairs.push( [ search, $( this ).find( '.apg-multisite-pair__replace' ).val() ] );
				}
			} );
			$( '#' + $box.data( 'field' ) ).val( pairs.length ? JSON.stringify( pairs ) : '' );
		}

		function addPair( $box, search, replace ) {
			var $row = $box.find( '.apg-multisite-pair' ).first().clone();
			$row.find( 'input' ).val( '' );
			$row.find( '.apg-multisite-pair__search' ).val( search || '' );
			$row.find( '.apg-multisite-pair__replace' ).val( replace || '' );
			$box.find( '.apg-multisite-pairs__rows tbody' ).append( $row );
			return $row;
		}

		// Fills a list from a saved value: a JSON list, or "search => replacement" lines.
		window.apgMultisiteLoadPairs = function ( field, value ) {
			var $box  = $( '.apg-multisite-pairs[data-field="' + field + '"]' );
			var pairs = [];
			try {
				pairs = JSON.parse( value || '[]' );
			} catch ( e ) {
				$.each( String( value ).split( /\r?\n/ ), function ( i, line ) {
					var at = line.indexOf( '=>' );
					if ( -1 !== at ) {
						pairs.push( [ $.trim( line.slice( 0, at ) ), $.trim( line.slice( at + 2 ) ) ] );
					}
				} );
			}
			$box.find( '.apg-multisite-pair' ).slice( 1 ).remove();
			$box.find( '.apg-multisite-pair input' ).val( '' );
			$.each( $.isArray( pairs ) ? pairs : [], function ( i, pair ) {
				var $row = 0 === i ? $box.find( '.apg-multisite-pair' ).first() : addPair( $box );
				$row.find( '.apg-multisite-pair__search' ).val( pair[ 0 ] );
				$row.find( '.apg-multisite-pair__replace' ).val( pair[ 1 ] );
			} );
			syncPairs( $box );
		};

		$( '.apg-multisite-pairs' ).on( 'input', 'input', function () {
			syncPairs( $( this ).closest( '.apg-multisite-pairs' ) );
		} ).on( 'click', '.apg-multisite-pair__add', function () {
			var $box = $( this ).closest( '.apg-multisite-pairs' );
			addPair( $box ).find( '.apg-multisite-pair__search' ).trigger( 'focus' );
		} ).on( 'click', '.apg-multisite-pair__remove', function () {
			var $box = $( this ).closest( '.apg-multisite-pairs' );
			var $row = $( this ).closest( '.apg-multisite-pair' );
			if ( $box.find( '.apg-multisite-pair' ).length > 1 ) {
				$row.remove();
			} else {
				$row.find( 'input' ).val( '' );
			}
			syncPairs( $box );
			$box.find( '.apg-multisite-pair__search' ).last().trigger( 'focus' );
		} );

		// The tabs, the section links and the subsection links are lines that scroll sideways:
		// the current one is always in sight. The line only moves when the current one is out of
		// sight, and just enough to show it whole: the first ones are not cut for nothing.
		$.each( [ [ '.apg-multisite-tabs', '.nav-tab-active' ], [ '.apg-multisite-sections', 'a.current' ] ], function ( i, pair ) {
			$( pair[ 0 ] ).each( function () {
				var $line   = $( this );
				var $active = $line.find( pair[ 1 ] ).first();
				if ( ! $active.length || this.scrollWidth <= this.clientWidth ) {
					return;
				}
				var start = $active.offset().left - $line.offset().left + $line.scrollLeft();
				var end   = start + $active.outerWidth();
				if ( end > $line.scrollLeft() + this.clientWidth ) {
					$line.scrollLeft( end - this.clientWidth + 24 );
				} else if ( start < $line.scrollLeft() ) {
					$line.scrollLeft( Math.max( 0, start - 24 ) );
				}
			} );
		} );
	} );
}( jQuery, window.apg_multisite_proceso ) );
