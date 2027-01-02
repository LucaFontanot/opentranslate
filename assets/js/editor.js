/**
 * Language tabs in the block editor.
 *
 * Each tab opens the native editor in that language. Content is never swapped inside a running
 * editor: undo history, autosaves and blocks always belong to one language.
 */
( function ( wp, cfg ) {
	'use strict';

	const { createElement: h, Fragment, useState, createRoot } = wp.element;
	const { Button, Modal, ToggleControl } = wp.components;
	const { __, sprintf } = wp.i18n;
	const { select, dispatch, subscribe, useSelect } = wp.data;
	const translating = cfg.lang !== cfg.default;
	const current = () => cfg.tabs.find( ( tab ) => tab.code === cfg.lang ) || {};
	const backup = 'wp-autosave-block-editor-post-' + cfg.id;
	let firstStatus = cfg.canPublish ? 'publish' : 'draft';

	if ( translating ) {
		const own = new RegExp( '(/wp/v2/[^?]+/' + cfg.id + '(/|\\?|$)|/batch/v1)' );
		wp.apiFetch.use( ( options, next ) => {
			const target = decodeURIComponent( options.path || options.url || '' );
			if ( ! own.test( target ) ) {
				return next( options );
			}
			return next( {
				...options,
				headers: {
					...options.headers,
					'X-Liberonda-Translate': cfg.lang + ':' + cfg.id + ':' + ( firstStatus === 'draft' ? 'draft' : '' ) + ':' + cfg.source,
				},
			} );
		} );
		// The editor rewrites the address without the language. Reloading would open the original.
		const replace = window.history.replaceState;
		window.history.replaceState = function ( state, title, url ) {
			if ( url ) {
				const full = new URL( url, window.location.href );
				if ( /\/post\.php$/.test( full.pathname ) && full.searchParams.get( 'post' ) === String( cfg.id ) ) {
					full.searchParams.set( 'liberonda_translate_lang', cfg.lang );
					url = full.href;
				}
			}
			return replace.call( this, state, title, url );
		};
		// The browser backup of the original must not be offered for a translation.
		try {
			const saved = window.sessionStorage.getItem( backup );
			if ( saved ) {
				window.sessionStorage.removeItem( backup );
				window.addEventListener( 'pagehide', () => window.sessionStorage.setItem( backup, saved ) );
			}
		} catch ( e ) {
			// Storage can be blocked. Then there is no backup either.
		}
	}

	/* Text typed earlier and never saved. */

	if ( translating && cfg.unsaved ) {
		const stop = subscribe( () => {
			if ( ! select( 'core/editor' ).getCurrentPostId() ) {
				return;
			}
			stop();
			dispatch( 'core/notices' ).createWarningNotice( __( 'You left this translation with changes that were not saved.', 'liberonda-translate' ), {
				id: 'lbt-unsaved',
				actions: [
					{
						label: __( 'Bring them back', 'liberonda-translate' ),
						onClick: () => {
							// It was typed against the original of that moment.
							cfg.source = cfg.unsaved.source || cfg.source;
							dispatch( 'core/editor' ).editPost( { title: cfg.unsaved.title, excerpt: cfg.unsaved.excerpt } );
							dispatch( 'core/editor' ).resetEditorBlocks( wp.blocks.parse( cfg.unsaved.content ) );
							dispatch( 'core/notices' ).removeNotice( 'lbt-unsaved' );
						},
					},
				],
			} );
		} );
	}

	/* Shared state. */

	const listeners = new Set();
	const changed = () => listeners.forEach( ( fn ) => fn( {} ) );
	function useTabs() {
		const [ , update ] = useState();
		wp.element.useEffect( () => {
			listeners.add( update );
			return () => listeners.delete( update );
		}, [] );
		return cfg.tabs;
	}
	const reload = () =>
		wp.apiFetch( { path: '/liberonda-translate/v1/post/' + cfg.id } ).then( ( tabs ) => {
			cfg.tabs = tabs;
			changed();
		} );

	const isSaving = () => {
		const editPost = select( 'core/edit-post' );
		return select( 'core/editor' ).isSavingPost() || !! ( editPost && editPost.isSavingMetaBoxes && editPost.isSavingMetaBoxes() );
	};
	let wasSaving = false;
	subscribe( () => {
		const saving = select( 'core/editor' ).isSavingPost() && ! select( 'core/editor' ).isAutosavingPost();
		if ( wasSaving && ! saving && select( 'core/editor' ).didPostSaveRequestSucceed() ) {
			reload().catch( () => {} );
		}
		wasSaving = saving;
	} );

	async function saveAndGo( url ) {
		await dispatch( 'core/editor' ).savePost();
		await new Promise( ( resolve ) => {
			const wait = () => ( isSaving() ? setTimeout( wait, 100 ) : resolve() );
			setTimeout( wait, 50 );
		} );
		if ( select( 'core/editor' ).didPostSaveRequestFail() ) {
			return false;
		}
		window.location.href = url;
		return true;
	}

	/* Tabs. */

	function Tabs() {
		const tabs = useTabs();
		const [ target, setTarget ] = useState( null );
		const [ busy, setBusy ] = useState( false );
		const isNew = useSelect( ( s ) => s( 'core/editor' ).isEditedPostNew(), [] );
		const go = ( event, tab ) => {
			if ( event.metaKey || event.ctrlKey || event.shiftKey ) {
				return;
			}
			if ( isNew || select( 'core/editor' ).isEditedPostDirty() ) {
				event.preventDefault();
				setTarget( tab );
			}
		};
		return h(
			Fragment,
			null,
			h(
				'nav',
				{ className: 'lbt-tabs', 'aria-label': __( 'Language', 'liberonda-translate' ) },
				tabs.map( ( tab ) =>
					h(
						'a',
						{
							key: tab.code,
							href: tab.editor,
							className: 'lbt-tab' + ( tab.code === cfg.lang ? ' is-active' : '' ),
							'aria-current': tab.code === cfg.lang ? 'page' : undefined,
							onClick: ( event ) => ( tab.code === cfg.lang ? event.preventDefault() : go( event, tab ) ),
						},
						tab.flag && h( 'img', { src: tab.flag, alt: '' } ),
						h( 'span', null, tab.name ),
						h( 'small', { className: 'is-' + tab.state }, tab.label )
					)
				)
			),
			target &&
				h(
					Modal,
					{
						/* translators: %s: language name. */
						title: sprintf( __( 'Save before switching to %s?', 'liberonda-translate' ), target.name ),
						onRequestClose: () => setTarget( null ),
						size: 'small',
					},
					h( 'p', null, __( 'This page has changes that are not saved yet.', 'liberonda-translate' ) ),
					h(
						'div',
						{ className: 'lbt-actions' },
						h(
							Button,
							{
								variant: 'primary',
								isBusy: busy,
								disabled: busy,
								onClick: async () => {
									setBusy( true );
									if ( ! ( await saveAndGo( target.editor ) ) ) {
										setBusy( false );
										setTarget( null );
									}
								},
							},
							__( 'Save and switch', 'liberonda-translate' )
						),
						h( Button, { variant: 'tertiary', onClick: () => setTarget( null ) }, __( 'Stay here', 'liberonda-translate' ) )
					)
				)
		);
	}

	const holder = document.createElement( 'div' );
	holder.className = 'lbt-tabs-holder';
	createRoot( holder ).render( h( Tabs ) );
	let queued = false;
	const place = () => {
		queued = false;
		const header = document.querySelector( '.interface-interface-skeleton__header' );
		if ( header && holder.parentNode !== header ) {
			header.appendChild( holder );
		}
	};
	new window.MutationObserver( () => {
		if ( ! queued && ! holder.isConnected ) {
			queued = true;
			window.requestAnimationFrame( place );
		}
	} ).observe( document.body, { childList: true, subtree: true } );
	place();

	/* Sidebar panel. */

	function Panel() {
		const tabs = useTabs();
		const [ error, setError ] = useState( '' );
		const [ draft, setDraft ] = useState( firstStatus === 'draft' );
		const Slot = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
		if ( ! Slot ) {
			return null;
		}
		const fail = ( e ) => setError( e.message || __( 'Something went wrong. Please try again.', 'liberonda-translate' ) );
		const tab = current();
		const base = '/liberonda-translate/v1/post/' + cfg.id + '/' + cfg.lang;
		const isLive = tab.exists ? tab.status === 'publish' : ! draft;
		const setLive = ( value ) => {
			setError( '' );
			if ( ! tab.exists ) {
				firstStatus = value ? 'publish' : 'draft';
				setDraft( ! value );
				return;
			}
			wp.apiFetch( { path: base + '/status', method: 'POST', data: { status: value ? 'publish' : 'draft' } } ).then( reload ).catch( fail );
		};
		const remove = () => {
			/* translators: %s: language name. */
			if ( window.confirm( sprintf( __( 'Delete the %s translation of this page, including its history? The original stays.', 'liberonda-translate' ), tab.name ) ) ) {
				wp.apiFetch( { path: base, method: 'DELETE' } )
					.then( () => {
						window.location.href = cfg.tabs[ 0 ].editor;
					} )
					.catch( fail );
			}
		};
		return h(
			Slot,
			{ name: 'liberonda-translate', title: translating ? tab.name : __( 'Languages', 'liberonda-translate' ), className: 'lbt-panel' },
			error && h( 'p', { className: 'lbt-error', role: 'alert' }, error ),
			translating
				? h(
						Fragment,
						null,
						h( 'p', null, __( 'The title, text, excerpt and address belong to this language. Everything else is shared by all languages.', 'liberonda-translate' ) ),
						h( ToggleControl, {
							__nextHasNoMarginBottom: true,
							label: __( 'Visible to visitors', 'liberonda-translate' ),
							help: isLive ? undefined : __( 'Visitors see the original until you turn this on.', 'liberonda-translate' ),
							checked: isLive,
							disabled: ! cfg.canPublish,
							onChange: setLive,
						} ),
						tab.free &&
							tab.state === 'pending' &&
							h(
								'p',
								{ className: 'lbt-error' },
								__( 'The original changed after this translation was written.', 'liberonda-translate' ),
								' ',
								h( Button, { variant: 'link', onClick: () => wp.apiFetch( { path: base, method: 'POST', data: { reviewed: true } } ).then( ( view ) => ( cfg.source = view.hash ) ).then( reload ).catch( fail ) }, __( 'Mark as up to date', 'liberonda-translate' ) )
							),
						h( 'p', null, h( 'a', { href: tab.segments }, __( 'Translate sentence by sentence', 'liberonda-translate' ) ) ),
						tab.exists && h( Button, { variant: 'link', isDestructive: true, onClick: remove }, __( 'Delete this translation', 'liberonda-translate' ) )
				  )
				: h(
						'ul',
						{ className: 'lbt-list' },
						tabs
							.filter( ( item ) => item.code !== cfg.default )
							.map( ( item ) =>
								h(
									'li',
									{ key: item.code },
									h( 'span', null, item.name, ' ', h( 'small', { className: 'is-' + item.state }, item.label ) ),
									h( 'a', { href: item.segments, target: '_blank', rel: 'noreferrer' }, __( 'Sentences', 'liberonda-translate' ) )
								)
							)
				  )
		);
	}
	wp.plugins.registerPlugin( 'liberonda-translate', { render: Panel, icon: 'translation' } );
} )( window.wp, window.liberondaTranslateEditor );
