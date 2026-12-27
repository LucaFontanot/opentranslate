/**
 * Language switcher block.
 */
( function ( wp ) {
	'use strict';
	const { createElement: h, Fragment } = wp.element;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { PanelBody, SelectControl, ToggleControl, Disabled } = wp.components;
	const { __ } = wp.i18n;
	const Preview = wp.serverSideRender.ServerSideRender || wp.serverSideRender;

	wp.blocks.registerBlockType( 'opentranslate/switcher', {
		edit( { attributes, setAttributes } ) {
			return h(
				Fragment,
				null,
				h(
					InspectorControls,
					null,
					h(
						PanelBody,
						{ title: __( 'Appearance', 'opentranslate' ) },
						h( SelectControl, {
							__nextHasNoMarginBottom: true,
							__next40pxDefaultSize: true,
							label: __( 'Layout', 'opentranslate' ),
							value: attributes.style_type,
							options: [
								{ value: 'list', label: __( 'List', 'opentranslate' ) },
								{ value: 'dropdown', label: __( 'Dropdown', 'opentranslate' ) },
							],
							onChange: ( value ) => setAttributes( { style_type: value } ),
						} ),
						h( SelectControl, {
							__nextHasNoMarginBottom: true,
							__next40pxDefaultSize: true,
							label: __( 'Names', 'opentranslate' ),
							value: attributes.names,
							options: [
								{ value: 'full', label: __( 'Full name', 'opentranslate' ) },
								{ value: 'code', label: __( 'Code', 'opentranslate' ) },
								{ value: 'none', label: __( 'Flag only', 'opentranslate' ) },
							],
							onChange: ( value ) => setAttributes( { names: value, flags: value === 'none' ? true : attributes.flags } ),
						} ),
						h( ToggleControl, {
							__nextHasNoMarginBottom: true,
							label: __( 'Show flags', 'opentranslate' ),
							checked: attributes.flags,
							onChange: ( value ) => setAttributes( { flags: value } ),
						} )
					)
				),
				h(
					'div',
					useBlockProps(),
					h( Disabled, null, h( Preview, {
						block: 'opentranslate/switcher',
						attributes,
						skipBlockSupportAttributes: true,
						EmptyResponsePlaceholder: () => h( 'p', null, __( 'Add a second language to show the switcher.', 'opentranslate' ) ),
					} ) )
				)
			);
		},
		save: () => null,
	} );
} )( window.wp );
