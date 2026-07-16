/**
 * WP OpenTranslate — Language Switcher Block
 *
 * Gutenberg block registration (editor-side).
 */
(function (wp) {
	var registerBlockType = wp.blocks.registerBlockType;
	var createElement = wp.element.createElement;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var ToggleControl = wp.components.ToggleControl;

	registerBlockType('wpot/language-switcher', {
		apiVersion: 3,
		title: 'Language Switcher',
		description: 'Display a language switcher for WP OpenTranslate.',
		icon: 'translation',
		category: 'widgets',
		keywords: ['language', 'switcher', 'translate', 'multilingual'],
		attributes: {
			display: { type: 'string', default: 'list' },
			showFlags: { type: 'boolean', default: false },
			showNames: { type: 'boolean', default: true },
		},

		edit: function (props) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;

			return createElement(
				'div',
				{ className: 'wpot-block-preview' },
				createElement(
					InspectorControls,
					null,
					createElement(
						PanelBody,
						{ title: 'Switcher Settings', initialOpen: true },
						createElement(SelectControl, {
							label: 'Display style',
							value: attributes.display,
							options: [
								{ label: 'List', value: 'list' },
								{ label: 'Dropdown', value: 'dropdown' },
							],
							onChange: function (value) {
								setAttributes({ display: value });
							},
						}),
						createElement(ToggleControl, {
							label: 'Show flags',
							checked: attributes.showFlags,
							onChange: function (value) {
								setAttributes({ showFlags: value });
							},
						}),
						createElement(ToggleControl, {
							label: 'Show names',
							checked: attributes.showNames,
							onChange: function (value) {
								setAttributes({ showNames: value });
							},
						})
					)
				),
				createElement(
					'div',
					{
						style: {
							background: '#f8f9fa',
							padding: '16px',
							borderRadius: '4px',
							border: '1px dashed #ccc',
							textAlign: 'center',
						},
					},
					createElement('span', { className: 'dashicons dashicons-translation', style: { fontSize: '24px', width: '24px', height: '24px' } }),
					createElement('p', { style: { marginTop: '8px', color: '#666' } }, 'Language Switcher — OpenTranslate')
				)
			);
		},

		save: function () {
			return null; // Dynamic block, rendered server-side.
		},
	});
})(window.wp);
