/**
 * APG Multisite Suite: Language switcher block. Rendered on the server; no build step needed.
 *
 * @package APG_Multisite_Suite
 */
( function ( blocks, element, components, blockEditor, ServerSideRender, l10n ) {
	'use strict';

	if ( ! l10n ) {
		return;
	}

	var el = element.createElement;

	blocks.registerBlockType( l10n.name, {
		apiVersion: 3,
		title: l10n.title,
		description: l10n.description,
		icon: 'translation',
		category: 'widgets',
		keywords: [ 'language', 'translation', 'idioma', 'wpml' ],
		supports: {
			html: false,
			align: [ 'left', 'center', 'right' ]
		},
		attributes: {
			style: { type: 'string', default: 'list' },
			flags: { type: 'boolean', default: true },
			names: { type: 'string', default: 'native' }
		},
		edit: function ( props ) {
			var attributes = props.attributes;

			return el(
				'div',
				blockEditor.useBlockProps(),
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: l10n.settings },
						el( components.SelectControl, {
							label: l10n.style,
							value: attributes.style,
							options: l10n.styles,
							onChange: function ( value ) {
								props.setAttributes( { style: value } );
							}
						} ),
						el( components.ToggleControl, {
							label: l10n.flags,
							checked: attributes.flags,
							onChange: function ( value ) {
								props.setAttributes( { flags: value } );
							}
						} ),
						el( components.SelectControl, {
							label: l10n.names,
							value: attributes.names,
							options: l10n.nameChoices,
							onChange: function ( value ) {
								props.setAttributes( { names: value } );
							}
						} )
					)
				),
				el( ServerSideRender, { block: l10n.name, attributes: attributes } )
			);
		},
		save: function () {
			return null;
		}
	} );
}( window.wp.blocks, window.wp.element, window.wp.components, window.wp.blockEditor, window.wp.serverSideRender, window.apg_multisite_bloque ) );
