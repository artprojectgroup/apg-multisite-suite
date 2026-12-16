/**
 * APG Multisite Suite: searchable selectors.
 *
 * Every select with the class apg-multisite-select becomes a SelectWoo (or Select2) control:
 * - an option with a data-image attribute shows that image next to its text; a select with
 *   data-flag-base (the address of the folder of the flags) shows the flag of each option,
 *   built from its data-flag or its value: one address for the whole list instead of one per
 *   option, which made the Languages section weigh megabytes on large networks;
 * - data-placeholder sets the text shown while nothing is chosen. It is only passed when there
 *   is one: with an empty placeholder Select2 takes the option with an empty value ("Default",
 *   "Site language"…) for the placeholder and shows the field blank;
 * - data-ajax-action and data-nonce make it search on the server (admin-ajax.php), sending as
 *   "site" data-site or the value of the field named in data-site-field, and the values of
 *   data-params (JSON);
 * - data-tags lets the user type a value that is not in the list.
 *
 * If neither library loaded, the native select keeps working. Every string reaches the DOM
 * through .text() or attributes, never through .html().
 *
 * @package APG_Multisite_Suite
 */
( function ( $, l10n ) {
	'use strict';

	l10n = l10n || {};

	// The image of an option: its own data-image, or the flag named by data-flag or its value in
	// the folder of data-flag-base of its select.
	function imageOf( option ) {
		var $option = $( option );
		var image = $option.data( 'image' );
		var base = $option.closest( 'select' ).data( 'flag-base' );
		var flag;

		if ( image || ! base ) {
			return image || '';
		}
		flag = String( $option.data( 'flag' ) || $option.val() || '' );
		return /^[a-z]{2}(-[a-z]{2,3})?$/.test( flag ) ? String( base ) + flag + '.svg' : '';
	}

	function withImage( item ) {
		var image = item.element ? imageOf( item.element ) : '';

		if ( ! image ) {
			return item.text;
		}

		return $( '<span class="apg-multisite-flag-option"></span>' )
			.append( $( '<img alt="" />' ).attr( 'src', image ) )
			.append( $( '<span></span>' ).text( item.text ) );
	}

	function options( $field ) {
		var multiple = !! $field.prop( 'multiple' );
		var placeholder = $field.data( 'placeholder' );
		var settings = {
			// A short field (the filters of a list) says its width; the rest take the whole line.
			width: $field.data( 'width' ) ? String( $field.data( 'width' ) ) : '100%',
			closeOnSelect: ! multiple,
			// Short fields (the flags) open a list as wide as its options.
			dropdownAutoWidth: !! $field.data( 'auto-width' ),
			templateResult: withImage,
			// SelectWoo writes the chosen value as text: an image there would read [object Object].
			templateSelection: function ( item ) {
				return item.text;
			},
			// Every message of the library in the language of the user, not only the usual two.
			language: {
				errorLoading: function () {
					return l10n.errorLoading || '';
				},
				inputTooLong: function ( args ) {
					return ( l10n.inputTooLong || '' ).replace( '%d', args.input.length - args.maximum );
				},
				inputTooShort: function ( args ) {
					return ( l10n.inputTooShort || '' ).replace( '%d', args.minimum - args.input.length );
				},
				loadingMore: function () {
					return l10n.loadingMore || '';
				},
				maximumSelected: function ( args ) {
					return ( l10n.maximum || '' ).replace( '%d', args.maximum );
				},
				noResults: function () {
					return l10n.noResults || '';
				},
				searching: function () {
					return l10n.searching || '';
				},
				removeAllItems: function () {
					return l10n.removeAll || '';
				},
				removeItem: function () {
					return l10n.removeItem || '';
				},
				search: function () {
					return l10n.search || '';
				}
			}
		};

		if ( placeholder ) {
			settings.placeholder = String( placeholder );
		}

		if ( $field.data( 'tags' ) ) {
			settings.tags = true;
			// A typed name becomes a choice of its own only as a prefix (name*): exact names are
			// found by the search, and offering the half-typed text first only got in the way.
			// data-tags="any" also takes exact names (custom fields that only exist on another site).
			var anyName = 'any' === $field.data( 'tags' );
			settings.createTag = function ( params ) {
				var term = $.trim( params.term );
				return ( anyName ? /^[A-Za-z0-9_\-.]+\*?$/ : /^[A-Za-z0-9_\-.]+\*$/ ).test( term ) ? { id: term, text: term } : null;
			};
		}

		if ( $field.data( 'ajax-action' ) && l10n.ajaxUrl ) {
			settings.minimumInputLength = 0;
			settings.ajax = {
				url: l10n.ajaxUrl,
				dataType: 'json',
				delay: 250,
				cache: false,
				data: function ( params ) {
					var siteField = $field.data( 'site-field' );
					// data-site gives the site itself; data-params, more values for the server.
					return $.extend( {}, $field.data( 'params' ) || {}, {
						action: $field.data( 'ajax-action' ),
						nonce: $field.data( 'nonce' ),
						term: params.term || '',
						site: $field.data( 'site' ) || ( siteField ? $( document.getElementById( siteField ) ).val() : '' )
					} );
				},
				processResults: function ( data ) {
					return { results: ( data && data.results ) ? data.results : [] };
				}
			};
		}

		return settings;
	}


	function enhance( $fields ) {
		var init = $.fn.selectWoo || $.fn.select2;

		if ( 'function' !== typeof init ) {
			return;
		}

		$fields.each( function () {
			var $field = $( this );

			if ( $field.hasClass( 'select2-hidden-accessible' ) ) {
				return;
			}

			init.call( $field, options( $field ) );

			// A multiple field grows as values are chosen with the list open: the list follows it
			// down instead of staying over the new lines.
			if ( $field.prop( 'multiple' ) ) {
				$field.on( 'select2:select select2:unselect', function () {
					// After the chosen values are drawn.
					window.setTimeout( function () {
						var instance = $field.data( 'select2' );
						var dropdown = instance && instance.dropdown;
						if ( dropdown && 'function' === typeof dropdown._positionDropdown ) {
							dropdown._positionDropdown();
							dropdown._resizeDropdown();
						}
					}, 0 );
				} );
			}
		} );
	}

	// Other scripts call it after building a selector (the tables of the site cloner).
	window.apgMultisiteSelectores = function ( $fields ) {
		enhance( $fields.filter( 'select.apg-multisite-select' ) );
	};

	$( function () {
		enhance( $( 'select.apg-multisite-select' ) );

		// The flag preview in front of a flag selector follows the chosen flag.
		$( document ).on( 'change', 'select.apg-multisite-flag-select', function () {
			var image = imageOf( $( this ).find( 'option:selected' ) );
			$( this ).closest( '.apg-multisite-flag-field' ).find( '.apg-multisite-flag-preview' ).attr( 'src', image ).toggle( !! image );
		} );
	} );
}( jQuery, window.apg_multisite_selectores ) );
