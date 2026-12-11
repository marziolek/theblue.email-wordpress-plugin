/* theblue.email form block: the editor side.
 *
 * Plain wp.element.createElement, no build step. The editor shows a preview
 * of the form's shape, not the live form: the live form is loaded by
 * tbe-embed.js on the published page, from theblue.email.
 */
( function ( wp ) {
	'use strict';

	var el                = wp.element.createElement;
	var useState          = wp.element.useState;
	var useEffect         = wp.element.useEffect;
	var __                = wp.i18n.__;
	var sprintf           = wp.i18n.sprintf;
	var apiFetch          = wp.apiFetch;
	var useBlockProps     = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody         = wp.components.PanelBody;
	var SelectControl     = wp.components.SelectControl;
	var Button            = wp.components.Button;
	var Notice            = wp.components.Notice;
	var Placeholder       = wp.components.Placeholder;
	var Spinner           = wp.components.Spinner;

	// A signup form drawn the way theblue.email draws one: an outlined field
	// and a pill button. The same glyph is the plugin's directory icon.
	var ICON = {
		foreground: '#0f1f96',
		src: el( 'svg', { xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24', width: 24, height: 24, 'aria-hidden': true, focusable: false },
			el( 'rect', { x: 3.75, y: 5.75, width: 16.5, height: 5.5, rx: 1.5, fill: 'none', stroke: 'currentColor', strokeWidth: 1.5 } ),
			el( 'path', { d: 'M6.5 7.25v2.5', stroke: 'currentColor', strokeWidth: 1.5, strokeLinecap: 'round' } ),
			el( 'rect', { x: 3.5, y: 13.5, width: 11.5, height: 5, rx: 2.5, fill: 'currentColor' } )
		)
	};

	function useForms() {
		var state = useState( { loading: true, data: null } );
		var value = state[ 0 ];
		var set   = state[ 1 ];

		function load( refresh ) {
			set( { loading: true, data: value.data } );
			apiFetch( { path: '/tbef/v1/forms' + ( refresh ? '?refresh=1' : '' ) } )
				.then( function ( data ) { set( { loading: false, data: data } ); } )
				.catch( function () { set( { loading: false, data: { connected: false, forms: [], error: __( 'Could not load your forms.', 'theblue-email-forms' ) } } ); } );
		}

		useEffect( function () { load( false ); }, [] );

		return { loading: value.loading, data: value.data, reload: function () { load( true ); }, set: set };
	}

	function Preview( props ) {
		var form = props.form;
		var bars = [];
		for ( var i = 0; i < ( form.fields || 1 ); i++ ) {
			bars.push( el( 'span', { key: i, className: 'tbef-block-preview__bar' } ) );
		}

		var live = 'active' === form.status;

		return el( 'div', { className: 'tbef-block-preview' + ( live ? '' : ' tbef-block-preview--draft' ) },
			el( 'p', { className: 'tbef-block-preview__title' }, form.name ),
			bars,
			el( 'span', { className: 'tbef-block-preview__bar tbef-block-preview__bar--button' } ),
			el( 'div', { className: 'tbef-block-preview__foot' },
				el( 'span', { className: 'tbef-block-preview__brand', role: 'img', 'aria-label': 'theblue.email' } ),
				el( 'p', { className: 'tbef-block-preview__note' },
					live
						? __( 'Your theblue.email form appears here on the published page.', 'theblue-email-forms' )
						: __( 'This form is a draft in theblue.email and is not shown on the page.', 'theblue-email-forms' )
				)
			)
		);
	}

	function Edit( props ) {
		var key        = props.attributes.key;
		var blockProps = useBlockProps();
		var forms      = useForms();
		var allowState = useState( '' );
		var allowMsg   = allowState[ 0 ];
		var setAllow   = allowState[ 1 ];

		var data = forms.data;

		if ( forms.loading && ! data ) {
			return el( 'div', blockProps, el( Placeholder, { icon: ICON.src, label: __( 'theblue.email form', 'theblue-email-forms' ) }, el( Spinner ) ) );
		}

		if ( ! data || ! data.connected ) {
			return el( 'div', blockProps,
				el( Placeholder, { icon: ICON.src, label: __( 'theblue.email form', 'theblue-email-forms' ), instructions: __( 'Connect this site to your theblue.email account to choose a form.', 'theblue-email-forms' ) },
					data && data.can_manage ? el( Button, { variant: 'primary', href: data.settings_url }, __( 'Connect', 'theblue-email-forms' ) ) : null
				)
			);
		}

		var list    = data.forms || [];
		var current = null;
		list.forEach( function ( f ) { if ( f.public_key === key ) { current = f; } } );

		var options = [ { label: __( 'Choose a form', 'theblue-email-forms' ), value: '' } ].concat( list.map( function ( f ) {
			/* translators: %s: form name. */
			return { label: 'active' === f.status ? f.name : sprintf( __( '%s (draft)', 'theblue-email-forms' ), f.name ), value: f.public_key };
		} ) );

		function allow() {
			setAllow( '' );
			apiFetch( { path: '/tbef/v1/forms/' + key + '/allow', method: 'POST' } )
				.then( function ( res ) { setAllow( res.message || '' ); forms.reload(); } )
				.catch( function ( err ) { setAllow( ( err && err.message ) || __( 'Could not allow this site.', 'theblue-email-forms' ) ); } );
		}

		var select = el( SelectControl, {
			label: __( 'Form', 'theblue-email-forms' ),
			value: key,
			options: options,
			onChange: function ( value ) { props.setAttributes( { key: value } ); },
			__nextHasNoMarginBottom: true
		} );

		var warning = null;
		if ( current && ! current.allows_site ) {
			warning = el( Notice, { status: 'warning', isDismissible: false },
				/* translators: %s: this site's hostname. */
				sprintf( __( 'This form is not allowed on %s yet, so visitors would see a short message instead of it.', 'theblue-email-forms' ), data.site_host ),
				data.can_manage ? el( 'p', null, el( Button, { variant: 'secondary', onClick: allow }, __( 'Allow this site', 'theblue-email-forms' ) ) ) : null
			);
		}

		var inspector = el( InspectorControls, null,
			el( PanelBody, { title: __( 'theblue.email form', 'theblue-email-forms' ), initialOpen: true },
				select,
				/* translators: %s: name of the theblue.email list. */
				current ? el( 'p', null, sprintf( __( 'List: %s', 'theblue-email-forms' ), current.list || '-' ) ) : null,
				warning,
				allowMsg ? el( 'p', null, allowMsg ) : null,
				data.error ? el( Notice, { status: 'error', isDismissible: false }, data.error ) : null,
				el( Button, { variant: 'link', onClick: forms.reload }, __( 'Refresh forms', 'theblue-email-forms' ) )
			)
		);

		if ( ! current ) {
			return el( 'div', blockProps, inspector,
				el( Placeholder, {
					icon: ICON.src,
					label: __( 'theblue.email form', 'theblue-email-forms' ),
					instructions: list.length ? __( 'Choose which form to show.', 'theblue-email-forms' ) : __( 'There are no forms in your theblue.email account yet. Create one under Forms in theblue.email.', 'theblue-email-forms' )
				}, list.length ? select : null )
			);
		}

		return el( 'div', blockProps, inspector, warning, el( Preview, { form: current } ) );
	}

	wp.blocks.registerBlockType( 'theblue-email/form', {
		icon: ICON,
		edit: Edit,
		save: function () { return null; }
	} );
} )( window.wp );
