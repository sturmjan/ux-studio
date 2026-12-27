/* The "Icon" block and the "icon inside text" toolbar button. */
( function ( wp ) {
	'use strict';
	var h = wp.element.createElement;
	var t = ( window.uxStudioIconPicker || {} ).i18n || {};
	var controls = wp.components;

	function Preview( props ) {
		var state = wp.element.useState( null );
		wp.element.useEffect( function () {
			var alive = true;
			state[ 1 ]( null );
			if ( props.name ) {
				wp.apiFetch( { path: '/uxstudio/v1/icons/render?ref=' + encodeURIComponent( props.name ) } ).then( function ( response ) {
					if ( alive ) {
						state[ 1 ]( response.data.svg );
					}
				} ).catch( function () {
					if ( alive ) {
						state[ 1 ]( '' );
					}
				} );
			}
			return function () {
				alive = false;
			};
		}, [ props.name ] );
		// The markup comes from the server sanitizer; only the displayed size changes here.
		var size = /^\d{1,4}$/.test( props.size ) ? props.size : '48';
		if ( '' === state[ 0 ] ) {
			return h( 'div', {}, h( 'p', {}, t.gone ), props.fallback );
		}
		var svg = ( state[ 0 ] || '' ).replace( 'width="24" height="24"', 'width="' + size + '" height="' + size + '"' );
		return h( 'span', { style: { color: props.color || undefined }, dangerouslySetInnerHTML: { __html: svg } } );
	}

	wp.blocks.registerBlockType( 'uxstudio/icon', {
		apiVersion: 3,
		title: t.icon,
		icon: 'star-filled',
		category: 'design',
		attributes: {
			name: { type: 'string', default: '' },
			size: { type: 'string', default: '48' },
			color: { type: 'string', default: '' },
			label: { type: 'string', default: '' },
			align: { type: 'string', default: '' },
		},
		supports: { html: false, align: false },
		edit: function ( props ) {
			var a = props.attributes;
			var set = function ( key ) {
				return function ( value ) {
					var next = {};
					next[ key ] = value;
					props.setAttributes( next );
				};
			};
			var choose = h(
				controls.Button,
				{
					variant: 'secondary',
					onClick: function () {
						window.uxsIconPicker.open( function ( ref ) {
							props.setAttributes( { name: ref } );
						} );
					},
				},
				t.choose
			);
			return h(
				'div',
				wp.blockEditor.useBlockProps( { style: { textAlign: a.align || undefined } } ),
				h(
					wp.blockEditor.InspectorControls,
					{},
					h(
						controls.PanelBody,
						{ title: t.icon },
						choose,
						h( controls.TextControl, { label: t.size, type: 'number', value: a.size, onChange: set( 'size' ) } ),
						h( controls.TextControl, { label: t.color, value: a.color, onChange: set( 'color' ) } ),
						h( controls.TextControl, { label: t.label, value: a.label, onChange: set( 'label' ) } ),
						h( controls.SelectControl, {
							label: t.align,
							value: a.align,
							options: [ '', 'left', 'center', 'right' ].map( function ( v ) {
								return { value: v, label: v || '-' };
							} ),
							onChange: set( 'align' ),
						} )
					)
				),
				a.name ? h( Preview, { name: a.name, size: a.size, color: a.color, fallback: choose } ) : choose
			);
		},
		save: function () {
			return null;
		},
	} );

	wp.richText.registerFormatType( 'uxstudio/inline-icon', {
		title: t.choose,
		tagName: 'span',
		className: 'uxs-inline-icon',
		edit: function ( props ) {
			return h( wp.blockEditor.RichTextToolbarButton, {
				icon: 'star-filled',
				title: t.choose,
				onClick: function () {
					var value = props.value;
					window.uxsIconPicker.open( function ( ref ) {
						props.onChange( wp.richText.insert( value, '[uxs_icon name="' + ref + '"]' ) );
					} );
				},
			} );
		},
	} );
} )( window.wp );
