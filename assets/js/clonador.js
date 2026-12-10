/**
 * APG Multisite Suite: the Clone a site form.
 *
 * Shows the fields of the chosen target (new site or existing site) and loads the tables and the
 * content types of the source site into their selectors, every one chosen. Every string reaches
 * the DOM through .text() or .val().
 *
 * @package APG_Multisite_Suite
 */
( function ( $, l10n ) {
	'use strict';

	if ( ! l10n ) {
		return;
	}

	// Takes SelectWoo off a selector whose options are about to be rebuilt.
	function unenhance( $select ) {
		if ( $select.hasClass( 'select2-hidden-accessible' ) ) {
			( $select.selectWoo || $select.select2 ).call( $select, 'destroy' );
		}
	}

	// Rebuilds a SelectWoo selector with new options and a new placeholder.
	function fill( $select, items, placeholder ) {
		unenhance( $select );
		$select.empty();
		$.each( items, function ( i, item ) {
			$select.append( $( '<option></option>' ).val( item.value ).text( item.label ).prop( 'selected', true ) );
		} );
		$select.attr( 'data-placeholder', placeholder ).data( 'placeholder', placeholder );
		window.apgMultisiteSelectores( $select );
	}

	// Saved settings waiting for the tables and types of their source site.
	var waiting = null;

	function loadSource() {
		var site = $( '#apg_multisite_clone_source' ).val();
		var $tables = $( '#apg_multisite_clone_tables' );
		var $types = $( '#apg_multisite_clone_types' );

		if ( ! /^\d+$/.test( site ) ) {
			return;
		}

		fill( $tables, [], l10n.loading );
		fill( $types, [], l10n.loading );
		$( '#apg_multisite_clone_tables_set' ).val( 'loading' );

		$.getJSON( l10n.ajaxUrl, { action: l10n.action, nonce: l10n.nonce, site: site } ).done( function ( response ) {
			// The answer of a source chosen before arrives late: the lists belong to another site.
			if ( ! response || ! response.success || site !== $( '#apg_multisite_clone_source' ).val() ) {
				return;
			}
			fill( $tables, $.map( response.data.tables, function ( table ) {
				return { value: table, label: table };
			} ), l10n.choose );
			$( '#apg_multisite_clone_tables_set' ).val( '1' );
			fill( $types, $.map( response.data.types, function ( type ) {
				return { value: type.type, label: type.label + ' — ' + type.count };
			} ), l10n.choose );
			if ( waiting ) {
				choose( $tables, waiting.tables );
				choose( $types, waiting.types );
				waiting = null;
			}
		} );
	}

	// Leaves chosen, in a list already loaded, only the values given (those that exist).
	// A list missing from the saved settings leaves the form as it is; an empty one empties it.
	function choose( $select, values ) {
		if ( ! $.isArray( values ) ) {
			return;
		}
		$select.find( 'option' ).each( function () {
			this.selected = -1 !== $.inArray( this.value, values );
		} );
		$select.trigger( 'change' );
	}

	// The current values of the form, as saved settings keep them.
	function current() {
		var fields = {};
		$.each( [ 'source', 'mode', 'address', 'target', 'locale', 'content', 'from', 'to', 'pairs' ], function ( i, key ) {
			fields[ key ] = $( '#apg_multisite_clone_' + key ).val() || '';
		} );
		fields.types = $( '#apg_multisite_clone_types' ).val() || [];
		fields.tables = $( '#apg_multisite_clone_tables' ).val() || [];
		$.each( [ 'users', 'relationships', 'link', 'staging' ], function ( i, key ) {
			fields[ key ] = $( '#apg_multisite_clone_' + key ).is( ':checked' ) ? 'yes' : '';
		} );
		fields.files = $( '#apg_multisite_clone_files' ).val() || '';
		return fields;
	}

	// Fills the form with saved settings. The lists of the source site load afterwards.
	function apply( fields ) {
		$.each( [ 'mode', 'address', 'target', 'locale', 'content', 'from', 'to' ], function ( i, key ) {
			$( '#apg_multisite_clone_' + key ).val( fields[ key ] || '' ).trigger( 'change' );
		} );
		window.apgMultisiteLoadPairs( 'apg_multisite_clone_pairs', fields.pairs || '' );
		$.each( [ 'users', 'relationships', 'link', 'staging' ], function ( i, key ) {
			$( '#apg_multisite_clone_' + key ).prop( 'checked', 'yes' === fields[ key ] );
		} );
		// Saved before there was a choice: 'yes' was a copy of the files.
		var files = 'yes' === fields.files ? 'copy' : fields.files;
		if ( files && $( '#apg_multisite_clone_files option[value="' + files + '"]' ).length ) {
			$( '#apg_multisite_clone_files' ).val( files ).trigger( 'change' );
		}
		waiting = { tables: fields.tables || [], types: fields.types || [] };
		var $source = $( '#apg_multisite_clone_source' );
		if ( fields.source && $source.val() !== fields.source ) {
			$source.val( fields.source ).trigger( 'change' );
		} else {
			loadSource();
		}
		toggle();
	}

	// Rebuilds the list of saved settings.
	function refresh( presets, selected ) {
		var $select = $( '#apg_multisite_clone_preset' );
		l10n.presets = presets;
		unenhance( $select );
		$select.empty().append( $( '<option></option>' ).val( '' ) );
		$.each( presets, function ( name ) {
			$select.append( $( '<option></option>' ).val( name ).text( name ).prop( 'selected', name === selected ) );
		} );
		window.apgMultisiteSelectores( $select );
	}

	// An error of the saved settings, as a native inline notice under their buttons.
	function presetError( message ) {
		var $status = $( '.apg-multisite-preset-status' );
		$( '.apg-multisite-preset-error' ).remove();
		if ( message ) {
			$status.text( '' ).after(
				$( '<div class="notice notice-error inline apg-multisite-preset-error" role="alert"></div>' ).append( $( '<p></p>' ).text( message ) )
			);
		}
	}

	function savePreset( name, remove ) {
		var data = { action: l10n.presetAction, nonce: l10n.presetNonce, name: name };
		if ( remove ) {
			data['delete'] = 'yes';
		} else {
			data.fields = current();
		}
		$.post( l10n.ajaxUrl, data, null, 'json' ).always( function ( response ) {
			if ( response && response.success ) {
				presetError( '' );
				refresh( response.data.presets, remove ? '' : name );
				$( '.apg-multisite-preset-status' ).text( remove ? '' : l10n.presetSaved );
			} else {
				presetError( ( response && response.data && response.data.message ) || ( response && response.responseJSON && response.responseJSON.data && response.responseJSON.data.message ) || l10n.error );
			}
		} );
	}

	function toggle() {
		var over = 'over' === $( '#apg_multisite_clone_mode' ).val();

		var content = $( '#apg_multisite_clone_content' ).val();
		var ownDomain = 'domain' === $( '#apg_multisite_clone_address' ).val();

		$( '.apg-multisite-clone-new' ).toggle( ! over );
		$( '.apg-multisite-clone-address-network' ).toggle( ! over && ! ownDomain );
		$( '.apg-multisite-clone-address-domain' ).toggle( ! over && ownDomain );
		$( '.apg-multisite-clone-over' ).toggle( over );
		$( '.apg-multisite-clone-types' ).toggle( 'types' === content );
		// Without content there are no posts to filter by date.
		$( '.apg-multisite-clone-dates' ).toggle( 'none' !== content );
	}

	$( function () {
		$( '#apg_multisite_clone_source' ).on( 'change', loadSource );
		// The source comes chosen (the main site): its content types and tables load right away.
		loadSource();
		$( '#apg_multisite_clone_mode, #apg_multisite_clone_content, #apg_multisite_clone_address' ).on( 'change', toggle );
		toggle();

		$( '#apg_multisite_clone_preset_load' ).on( 'click', function () {
			var name = $( '#apg_multisite_clone_preset' ).val();
			if ( name && l10n.presets && l10n.presets[ name ] ) {
				apply( l10n.presets[ name ] );
				$( '#apg_multisite_clone_preset_name' ).val( name );
			}
		} );
		$( '#apg_multisite_clone_preset_delete' ).on( 'click', function () {
			var name = $( '#apg_multisite_clone_preset' ).val();
			if ( name && window.confirm( l10n.presetDelete ) ) {
				savePreset( name, true );
			}
		} );
		$( '#apg_multisite_clone_preset_save' ).on( 'click', function () {
			var name = $.trim( $( '#apg_multisite_clone_preset_name' ).val() );
			if ( ! name ) {
				presetError( l10n.presetName );
				$( '#apg_multisite_clone_preset_name' ).trigger( 'focus' );
				return;
			}
			savePreset( name, false );
		} );
	} );
}( jQuery, window.apg_multisite_clonador ) );
