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

	wp.blocks.registerBlockType( 'liberonda-translate/switcher', {
		edit( { attributes, setAttributes } ) {
			return h(
				Fragment,
				null,
				h(
					InspectorControls,
					null,
					h(
						PanelBody,
						{ title: __( 'Appearance', 'liberonda-translate' ) },
						h( SelectControl, {
							__nextHasNoMarginBottom: true,
							__next40pxDefaultSize: true,
							label: __( 'Layout', 'liberonda-translate' ),
							value: attributes.style_type,
							options: [
								{ value: 'list', label: __( 'List', 'liberonda-translate' ) },
								{ value: 'dropdown', label: __( 'Dropdown', 'liberonda-translate' ) },
							],
							onChange: ( value ) => setAttributes( { style_type: value } ),
						} ),
						h( SelectControl, {
							__nextHasNoMarginBottom: true,
							__next40pxDefaultSize: true,
							label: __( 'Names', 'liberonda-translate' ),
							value: attributes.names,
							options: [
								{ value: 'full', label: __( 'Full name', 'liberonda-translate' ) },
								{ value: 'code', label: __( 'Code', 'liberonda-translate' ) },
								{ value: 'none', label: __( 'Flag only', 'liberonda-translate' ) },
							],
							onChange: ( value ) => setAttributes( { names: value, flags: value === 'none' ? true : attributes.flags } ),
						} ),
						h( ToggleControl, {
							__nextHasNoMarginBottom: true,
							label: __( 'Show flags', 'liberonda-translate' ),
							checked: attributes.flags,
							onChange: ( value ) => setAttributes( { flags: value } ),
						} )
					)
				),
				h(
					'div',
					useBlockProps(),
					h( Disabled, null, h( Preview, {
						block: 'liberonda-translate/switcher',
						attributes,
						skipBlockSupportAttributes: true,
						EmptyResponsePlaceholder: () => h( 'p', null, __( 'Add a second language to show the switcher.', 'liberonda-translate' ) ),
					} ) )
				)
			);
		},
		save: () => null,
	} );
} )( window.wp );
