/**
 * Admin screens: bulk translation, sentence by sentence view, site texts, languages, settings.
 */
( function ( wp, cfg ) {
	'use strict';

	const root = document.getElementById( 'opentranslate-app' );
	if ( ! root || ! cfg ) {
		return;
	}
	const { createElement: h, Fragment, useState, useEffect, useRef, useCallback, createRoot } = wp.element;
	const { Button, SelectControl, TextControl, TextareaControl, ToggleControl, CheckboxControl, SearchControl, Notice, Spinner, RadioControl } = wp.components;
	const { __, _n, sprintf } = wp.i18n;
	const flat = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

	const api = ( path, data, method ) =>
		wp.apiFetch( { path: '/opentranslate/v1' + path, method: method || ( data ? 'POST' : 'GET' ), data } );
	const message = ( error ) => ( error && error.message ) || __( 'Something went wrong. Please try again.', 'opentranslate' );
	const secondary = cfg.languages.filter( ( l ) => l.code !== cfg.default );
	const byCode = ( code ) => cfg.languages.find( ( l ) => l.code === code ) || {};
	// Content of other plugins can be written in any language, and is translated into all the others.
	const from = cfg.object && cfg.object.external ? cfg.object.from : cfg.default;
	const targets = cfg.languages.filter( ( l ) => l.code !== from );
	const tag = ( language ) => ( language.locale || '' ).replace( '_', '-' ) || undefined;

	function useNotice() {
		const [ notice, setNotice ] = useState( null );
		const view =
			notice &&
			h( Notice, { status: notice.status, onRemove: () => setNotice( null ), className: 'ot-notice' }, notice.text );
		return [ view, ( text, status = 'success' ) => setNotice( text ? { text, status } : null ) ];
	}

	/** Warns before leaving with unsaved work. */
	function useLeaveWarning( dirty ) {
		useEffect( () => {
			if ( ! dirty ) {
				return undefined;
			}
			const stop = ( event ) => {
				event.preventDefault();
				event.returnValue = '';
			};
			window.addEventListener( 'beforeunload', stop );
			return () => window.removeEventListener( 'beforeunload', stop );
		}, [ dirty ] );
	}

	/** A value of an object by a key that others chose: "toString" is a key like any other. */
	const pick = ( object, key ) => ( object && Object.prototype.hasOwnProperty.call( object, key ) ? object[ key ] : undefined );

	/** Changes typed while a request was running: everything that is not what was sent. */
	const keepNewer = ( edits, sent ) => Object.fromEntries( Object.entries( edits ).filter( ( [ key, value ] ) => value !== pick( sent, key ) ) );

	/** What was sent without the sentences that were refused: those stay on screen as unsaved. */
	const accepted = ( sent, refused ) => Object.fromEntries( Object.entries( sent ).filter( ( [ key ] ) => pick( refused, key ) === undefined ) );

	/** What to say when the plugin that owns the content refused some sentences. */
	const refusedText = ( count, saved ) =>
		[
			/* translators: %d: number of sentences. */
			sprintf( _n( '%d sentence was not saved. The reason is next to it.', '%d sentences were not saved. The reason is next to each of them.', count, 'opentranslate' ), count ),
			saved ? __( 'The others are saved.', 'opentranslate' ) : '',
		].join( ' ' ).trim();

	/** Translations whose sentence is no longer in the original. They are shown, never dropped. */
	function Lost( { list, onClose } ) {
		return (
			list.length > 0 &&
			h(
				Notice,
				{ status: 'warning', onRemove: onClose, className: 'ot-notice' },
				h( 'p', null, __( 'The original changed while you were working. These sentences are no longer in it, so their translation was not used. Copy what you still need:', 'opentranslate' ) ),
				h( 'ul', null, list.map( ( item, index ) => h( 'li', { key: index }, item.source, ' — ', h( 'strong', null, item.target ) ) ) )
			)
		);
	}

	/** Registered shortcodes with their attributes. The name ends where it ends for WordPress. */
	const shortcodes = cfg.codes && cfg.codes.length ? new RegExp( '\\[/?(?:' + cfg.codes.map( ( name ) => name.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) ).join( '|' ) + ')(?![\\w-])[^\\]]*\\]', 'g' ) : /(?!)/g;

	/** Tags, placeholders and shortcodes that a translation has to keep. */
	function signature( text ) {
		const codes = text.match( shortcodes ) || [];
		text = text.replace( shortcodes, ' ' );
		// A link such as [our terms](/terms) is no shortcode: its words are translated, its address is not.
		const links = [];
		text = text.replace( /\[([^[\]]+)\]\(([^()\s]+)\)/g, ( all, words, address ) => links.push( '](' + address + ')' ) && words );
		return links.concat( text.match( /<\/?[a-z][a-z0-9]*|%(?:\d+\$)?[sdf]|\[\/?[a-z][a-z0-9_-]*|\{\{?[a-z0-9_]+(?::[a-z0-9_.-]+)?\}?\}/gi ) || [] )
			.map( ( s ) => ( s[ 0 ] === '{' ? s : s.toLowerCase() ) )
			.concat( codes )
			.sort()
			.join( ' ' );
	}

	/* Overview: bulk translation. */

	function Bulk() {
		const [ lang, setLang ] = useState( secondary[ 0 ].code );
		const [ run, setRun ] = useState( null );
		const [ notice, setNotice ] = useNotice();
		const stop = useRef( false );
		// The languages of the table: it also shows the default one when something is written in another.
		const columns = cfg.languages.filter( ( l ) => document.querySelector( '.ot-table th[data-lang="' + l.code + '"]' ) );
		const chipOf = ( row ) => row.querySelector( '.ot-chip[data-lang="' + lang + '"]' );
		useEffect( () => {
			const all = document.getElementById( 'ot-all' );
			const toggle = () => document.querySelectorAll( '.ot-pick' ).forEach( ( box ) => ( box.checked = all.checked ) );
			all.addEventListener( 'change', toggle );
			return () => all.removeEventListener( 'change', toggle );
		}, [] );
		const start = async () => {
			const rows = [ ...document.querySelectorAll( '.ot-pick:checked' ) ].map( ( box ) => box.closest( 'tr' ) ).filter( chipOf );
			if ( ! rows.length ) {
				setNotice( __( 'Select at least one item.', 'opentranslate' ), 'warning' );
				return;
			}
			setNotice( '' );
			stop.current = false;
			let done = 0;
			let seen = 0;
			let warning = '';
			for ( const row of rows ) {
				if ( stop.current ) {
					break;
				}
				setRun( { done: seen, total: rows.length } );
				const path = '/' + row.dataset.type + '/' + row.dataset.id;
				try {
					const result = await api( path + '/' + lang + '/machine', { save: true } );
					warning = result.warning || warning;
					const tab = ( await api( path ) ).find( ( t ) => t.code === lang );
					const chip = chipOf( row );
					chip.className = 'ot-chip is-' + tab.state;
					chip.textContent = tab.label;
					seen++;
					// Neither what waits as a suggestion nor what was refused is translated.
					if ( result.held === undefined && ! ( result.saved === 0 && Object.keys( result.refused ).length ) ) {
						done++;
					}
				} catch ( error ) {
					setNotice( message( error ), 'error' );
					break;
				}
			}
			setRun( null );
			if ( seen === rows.length ) {
				/* translators: %d: number of items. */
				const text = done ? sprintf( _n( '%d item translated.', '%d items translated.', done, 'opentranslate' ), done ) : '';
				setNotice( [ text, warning ].filter( Boolean ).join( ' ' ) || __( 'Nothing left to translate.', 'opentranslate' ), warning ? 'warning' : done ? 'success' : 'info' );
			}
		};
		return h(
			Fragment,
			null,
			notice,
			h(
				'div',
				{ className: 'ot-actions' },
				h( SelectControl, {
					...flat,
					label: __( 'Language', 'opentranslate' ),
					hideLabelFromVision: true,
					value: lang,
					disabled: !! run,
					options: columns.map( ( l ) => ( { value: l.code, label: l.name } ) ),
					onChange: setLang,
				} ),
				h( Button, { variant: 'secondary', disabled: !! run, onClick: start }, __( 'Translate selected automatically', 'opentranslate' ) ),
				run && h( Spinner ),
				/* translators: 1: items done, 2: total. */
				run && h( 'span', { role: 'status' }, sprintf( __( '%1$d of %2$d', 'opentranslate' ), run.done, run.total ) ),
				run && h( Button, { variant: 'link', onClick: () => ( stop.current = true ) }, __( 'Stop', 'opentranslate' ) )
			)
		);
	}

	/* Sentence by sentence. */

	const fieldName = ( key, type ) => {
		if ( key === 'title' ) {
			return type === 'term' ? __( 'Name', 'opentranslate' ) : __( 'Title', 'opentranslate' );
		}
		if ( key === 'excerpt' ) {
			return __( 'Excerpt', 'opentranslate' );
		}
		return key.indexOf( 'meta:' ) === 0 ? key.slice( 5 ).replace( /[_-]+/g, ' ' ).trim() : '';
	};

	function Row( { row, value, refused, dir, lang, type, onChange, onNext } ) {
		const text = value.target;
		const broken = text !== '' && signature( text ) !== signature( row.source );
		const state = refused || broken || value.stale ? 'is-warning' : text === '' ? '' : value.machine ? 'is-machine' : 'is-done';
		const label = row.label === undefined ? fieldName( row.key, type ) : row.label;
		return h(
			'div',
			{ className: 'ot-row ' + state },
			label && h( 'div', { className: 'ot-row-label' }, label ),
			h( 'div', { className: 'ot-source', lang: tag( byCode( from ) ) }, row.source ),
			h( 'textarea', {
				className: 'ot-target',
				rows: Math.min( 8, Math.ceil( row.source.length / 70 ) ),
				value: text,
				dir,
				lang,
				'aria-label': sprintf(
					/* translators: %s: original text. */
					__( 'Translation of: %s', 'opentranslate' ),
					row.source.slice( 0, 120 )
				),
				onChange: ( event ) => onChange( row.key, event.target.value, false ),
				onKeyDown: ( event ) => {
					if ( event.key === 'Enter' && ( event.ctrlKey || event.metaKey ) ) {
						event.preventDefault();
						onNext( event.target );
					}
				},
			} ),
			h(
				'div',
				{ className: 'ot-row-tools' },
				refused && h( 'span', { className: 'ot-error', role: 'alert' }, __( 'Not saved.', 'opentranslate' ) + ' ' + refused ),
				broken && h( 'span', { className: 'ot-error' }, __( 'Tags or placeholders differ from the original.', 'opentranslate' ) ),
				value.stale && h( 'span', { className: 'ot-error' }, __( 'The original changed after this was translated.', 'opentranslate' ) ),
				value.stale && h( Button, { variant: 'link', onClick: () => onChange( row.key, text, false ) }, __( 'Still correct', 'opentranslate' ) ),
				! broken && ! value.stale && value.machine && text !== '' && h( 'span', null, __( 'Automatic, not reviewed', 'opentranslate' ) ),
				! broken && ! value.stale && value.machine && text !== '' && h( Button, { variant: 'link', onClick: () => onChange( row.key, text, false ) }, __( 'Confirm', 'opentranslate' ) ),
				text === '' &&
					row.suggestion &&
					h(
						Button,
						{ variant: 'link', onClick: () => onChange( row.key, row.suggestion, row.from_machine ) },
						/* translators: %s: suggested translation. */
						sprintf( __( 'Use “%s”', 'opentranslate' ), row.suggestion.slice( 0, 90 ) )
					),
				text === '' && h( Button, { variant: 'link', onClick: () => onChange( row.key, row.source, false ) }, __( 'Copy original', 'opentranslate' ) )
			)
		);
	}

	/** Reads the state of every language again after a change. */
	const refreshTabs = ( after ) =>
		api( '/' + cfg.object.type + '/' + cfg.object.id )
			.then( ( tabs ) => {
				cfg.object.tabs = tabs;
				after( {} );
			} )
			.catch( () => {} );

	/** Title, links and language tabs of an object. */
	function Header() {
		const object = cfg.object;
		const tab = ( key, href, active, content ) =>
			h( 'a', { key, href, className: 'ot-tab' + ( active ? ' is-active' : '' ), 'aria-current': active ? 'page' : undefined }, content );
		return h(
			Fragment,
			null,
			h(
				'div',
				{ className: 'ot-head' },
				h( 'div', null, h( 'a', { href: object.listUrl || cfg.urls.overview }, __( 'All content', 'opentranslate' ) ), h( 'h1', null, object.title || __( '(no title)', 'opentranslate' ) ) ),
				h(
					'div',
					{ className: 'ot-actions' },
					object.originalUrl && h( 'a', { href: object.originalUrl }, __( 'Edit original', 'opentranslate' ) ),
					object.editUrl && h( 'a', { href: object.editUrl }, __( 'Edit as a page', 'opentranslate' ) ),
					object.viewUrl && object.lang !== 'all' && h( 'a', { href: object.viewUrl, target: '_blank', rel: 'noreferrer' }, __( 'View', 'opentranslate' ) )
				)
			),
			h(
				'nav',
				{ className: 'ot-tabs is-classic', 'aria-label': __( 'Language', 'opentranslate' ) },
				object.tabs
					.filter( ( item ) => item.segments )
					.map( ( item ) =>
						tab( item.code, item.segments, item.code === object.lang, [
							item.flag && h( 'img', { key: 'flag', src: item.flag, alt: '' } ),
							h( 'span', { key: 'name' }, item.name ),
							item.code !== object.lang && h( 'small', { key: 'state', className: 'is-' + item.state }, item.label ),
						] )
					),
				object.allUrl && tab( 'all', object.allUrl, object.lang === 'all', h( 'span', null, __( 'All languages', 'opentranslate' ) ) )
			)
		);
	}

	/** Every sentence with its translation in all languages. */
	function TranslateAll() {
		const object = cfg.object;
		const base = '/' + object.type + '/' + object.id + '/';
		const [ views, setViews ] = useState( null );
		const [ edits, setEdits ] = useState( {} );
		const [ busy, setBusy ] = useState( true );
		const [ , redraw ] = useState();
		const [ lost, setLost ] = useState( [] );
		const [ refused, setRefused ] = useState( {} );
		const [ notice, setNotice ] = useNotice();
		const dirty = Object.keys( edits ).length > 0;
		useLeaveWarning( dirty );
		useEffect( () => {
			Promise.all( targets.map( ( l ) => api( base + l.code ) ) )
				.then( ( list ) => setViews( Object.fromEntries( list.map( ( view ) => [ view.lang, view ] ) ) ) )
				.catch( ( error ) => setNotice( message( error ), 'error' ) )
				.finally( () => setBusy( false ) );
		}, [] );
		const save = async () => {
			setBusy( true );
			setNotice( '' );
			let bad = 0;
			let good = 0;
			let gone = 0;
			// Languages are saved one by one: what fails stays on screen, unsaved.
			for ( const code of Object.keys( edits ) ) {
				try {
					const sent = edits[ code ];
					const source = Object.fromEntries( views[ code ].rows.map( ( row ) => [ row.key, row.source ] ) );
					const rows = Object.keys( sent ).map( ( key ) => ( { key, target: sent[ key ], source: source[ key ] } ) );
					const view = await api( base + code, { rows } );
					if ( view.rejected.length ) {
						setLost( ( old ) => [ ...old, ...view.rejected.map( ( key ) => ( { source: source[ key ], target: sent[ key ] } ) ) ] );
					}
					setViews( ( old ) => ( { ...old, [ code ]: view } ) );
					setRefused( ( old ) => ( { ...old, [ code ]: view.refused || {} } ) );
					bad += Object.keys( view.refused || {} ).length;
					good += view.saved === undefined ? 1 : view.saved;
					gone += view.rejected.length;
					setEdits( ( old ) => {
						const { [ code ]: mine = {}, ...rest } = old;
						const newer = keepNewer( mine, accepted( sent, view.refused ) );
						return Object.keys( newer ).length ? { ...rest, [ code ]: newer } : rest;
					} );
				} catch ( error ) {
					setNotice( byCode( code ).name + ': ' + message( error ), 'error' );
					setBusy( false );
					return;
				}
			}
			if ( bad ) {
				setNotice( refusedText( bad, good ), 'error' );
			} else if ( good || ! gone ) {
				setNotice( __( 'Saved.', 'opentranslate' ) );
			}
			setBusy( false );
			refreshTabs( redraw );
		};
		if ( ! views ) {
			return h( Fragment, null, h( Header ), notice, busy && h( Spinner ) );
		}
		const rows = new Map();
		targets.forEach( ( l ) => views[ l.code ].rows.forEach( ( row ) => {
			const item = rows.get( row.key ) || { key: row.key, label: row.label === undefined ? fieldName( row.key, object.type ) : row.label, source: row.source, cells: {} };
			item.cells[ l.code ] = row;
			rows.set( row.key, item );
		} ) );
		const free = targets.filter( ( l ) => views[ l.code ].mode === 'free' ).map( ( l ) => l.name );
		return h(
			Fragment,
			null,
			h( Header ),
			notice,
			h( Lost, { list: lost, onClose: () => setLost( [] ) } ),
			free.length > 0 &&
				h(
					Notice,
					{ status: 'info', isDismissible: false, className: 'ot-notice' },
					/* translators: %s: language names. */
					sprintf( __( 'These translations have their own layout and are edited as a page: %s', 'opentranslate' ), free.join( ', ' ) )
				),
			h(
				'div',
				{ className: 'ot-bar' },
				! object.external && h( 'span', null, __( 'New translations start as drafts. Show them to visitors from the tab of each language.', 'opentranslate' ) ),
				h( 'div', { className: 'is-right' }, h( Button, { variant: 'primary', isBusy: busy, disabled: busy || ! dirty, onClick: save }, __( 'Save', 'opentranslate' ) ) )
			),
			[ ...rows.values() ].map( ( item ) =>
				h(
					'div',
					{ key: item.key, className: 'ot-row' },
					item.label && h( 'div', { className: 'ot-row-label' }, item.label ),
					h( 'div', { className: 'ot-source' }, item.source ),
					h(
						'div',
						{ className: 'ot-cells' },
						targets
							.filter( ( l ) => item.cells[ l.code ] )
							.map( ( l ) => {
								const own = pick( edits[ l.code ], item.key );
								const text = own === undefined ? item.cells[ l.code ].target : own;
								const id = 'ot-' + l.code + '-' + item.key;
								const reason = pick( refused[ l.code ], item.key );
								return h(
									'div',
									{ key: l.code, className: 'ot-cell' },
									h( 'label', { htmlFor: id }, l.name ),
									h( 'textarea', {
										id,
										rows: 1,
										value: text,
										placeholder: item.cells[ l.code ].suggestion,
										dir: l.rtl ? 'rtl' : 'ltr',
										lang: l.locale.replace( '_', '-' ),
										onChange: ( event ) => {
											const value = event.target.value;
											setEdits( ( old ) => ( { ...old, [ l.code ]: { ...old[ l.code ], [ item.key ]: value } } ) );
											setRefused( ( old ) => ( { ...old, [ l.code ]: { ...old[ l.code ], [ item.key ]: '' } } ) );
										},
									} ),
									reason && h( 'small', { className: 'ot-error', role: 'alert' }, __( 'Not saved.', 'opentranslate' ) + ' ' + reason ),
									own === undefined && item.cells[ l.code ].stale && h( 'small', { className: 'ot-error' }, __( 'The original changed after this was translated.', 'opentranslate' ) ),
									text !== '' && signature( text ) !== signature( item.source ) && h( 'small', { className: 'ot-error' }, __( 'Tags or placeholders differ from the original.', 'opentranslate' ) )
								);
							} )
					)
				)
			)
		);
	}

	function Translate() {
		const object = cfg.object;
		const language = byCode( object.lang );
		const path = '/' + object.type + '/' + object.id + '/' + object.lang;
		const [ view, setView ] = useState( null );
		const [ edits, setEdits ] = useState( {} );
		const [ slug, setSlug ] = useState( null );
		const [ busy, setBusy ] = useState( '' );
		const [ onlyTodo, setOnlyTodo ] = useState( false );
		const [ shown, setShown ] = useState( null );
		const [ history, setHistory ] = useState( null );
		const [ lost, setLost ] = useState( [] );
		const [ refused, setRefused ] = useState( {} );
		const [ notice, setNotice ] = useNotice();
		const dirty = Object.keys( edits ).length > 0 || slug !== null;
		useLeaveWarning( dirty );

		// What was typed after a request left stays on screen as unsaved.
		const open = ( data, sent = edits, sentSlug = slug ) => {
			setView( data );
			setEdits( ( old ) => keepNewer( old, accepted( sent, data.refused ) ) );
			setRefused( data.refused || {} );
			setSlug( ( old ) => ( old === sentSlug ? null : old ) );
			setHistory( null );
			if ( data.rejected && data.rejected.length ) {
				const source = Object.fromEntries( view.rows.map( ( row ) => [ row.key, row.source ] ) );
				setLost( ( old ) => [ ...old, ...data.rejected.map( ( key ) => ( { source: source[ key ], target: sent[ key ].target } ) ) ] );
			}
		};
		const act = ( name, promise, text ) => {
			setBusy( name );
			setNotice( '' );
			return promise
				.then( ( data ) => {
					if ( data && data.refused && Object.keys( data.refused ).length ) {
						setNotice( refusedText( Object.keys( data.refused ).length, data.saved ), 'error' );
					} else if ( text && ! ( data && data.saved === 0 && data.rejected.length ) ) {
						setNotice( text );
					}
					return data;
				} )
				.catch( ( error ) => setNotice( message( error ), 'error' ) )
				.finally( () => setBusy( '' ) );
		};
		useEffect( () => {
			act( 'load', api( path ).then( ( data ) => open( data ) ) );
		}, [] );

		const valueOf = useCallback( ( row ) => pick( edits, row.key ) || { target: row.target, machine: row.machine, stale: row.stale }, [ edits ] );
		const change = ( key, target, machine ) => {
			setEdits( ( old ) => ( { ...old, [ key ]: { target, machine } } ) );
			setRefused( ( old ) => ( { ...old, [ key ]: '' } ) );
		};
		const payload = ( extra ) => ( {
			rows: Object.keys( edits ).map( ( key ) => ( { key, source: ( view.rows.find( ( row ) => row.key === key ) || {} ).source, ...edits[ key ] } ) ),
			...( slug !== null ? { slug } : {} ),
			...extra,
		} );
		const save = ( extra, text ) => act( 'save', api( path, payload( extra ) ).then( ( data ) => {
			open( data );
			return data;
		} ), text || __( 'Saved.', 'opentranslate' ) );
		const latest = useRef();
		latest.current = () => dirty && ! busy && save();
		useEffect( () => {
			const keys = ( event ) => {
				if ( ( event.ctrlKey || event.metaKey ) && event.key.toLowerCase() === 's' ) {
					event.preventDefault();
					latest.current();
				}
			};
			window.addEventListener( 'keydown', keys );
			return () => window.removeEventListener( 'keydown', keys );
		}, [] );

		if ( ! view ) {
			return h( Fragment, null, notice, busy && h( Spinner ) );
		}
		const machine = () =>
			act(
				'machine',
				api( path + '/machine', { save: false } ).then( ( data ) => {
					const found = {};
					view.rows.forEach( ( row ) => {
						if ( valueOf( row ).target === '' && pick( data.translations, row.key ) ) {
							found[ row.key ] = { target: data.translations[ row.key ], machine: true };
						}
					} );
					// Never over something typed while waiting.
					setEdits( ( old ) => ( { ...old, ...Object.fromEntries( Object.entries( found ).filter( ( [ key ] ) => ! pick( old, key ) || old[ key ].target === '' ) ) } ) );
					const count = Object.keys( found ).length;
					setNotice(
						count
							? /* translators: %d: number of sentences. */
							  sprintf( _n( '%d sentence filled in. Review it, then save.', '%d sentences filled in. Review them, then save.', count, 'opentranslate' ), count )
							: __( 'Nothing left to translate.', 'opentranslate' ),
						'info'
					);
					if ( data.warning ) {
						setNotice( data.warning, 'warning' );
					}
				} )
			);
		const next = ( from ) => {
			const all = [ ...document.querySelectorAll( '.ot-target' ) ];
			const rest = all.slice( all.indexOf( from ) + 1 );
			const field = rest.find( ( item ) => item.value === '' ) || rest[ 0 ];
			if ( field ) {
				field.focus();
			}
		};
		const free = view.mode === 'free';
		const isLeft = ( row ) => valueOf( row ).target === '' || valueOf( row ).stale;
		const left = view.rows.filter( isLeft ).length;
		// Rows stay on screen while they are being filled in.
		const rows = shown ? view.rows.filter( ( row ) => shown.has( row.key ) ) : view.rows;
		const live = view.exists && view.status === 'publish';

		return h(
			Fragment,
			null,
			h( Header ),
			notice,
			h( Lost, { list: lost, onClose: () => setLost( [] ) } ),
			h(
				'div',
				{ className: 'ot-bar' },
				h(
					'strong',
					{ role: 'status' },
					left
						? /* translators: %d: number of sentences. */
						  sprintf( _n( '%d left', '%d left', left, 'opentranslate' ), left )
						: __( 'Everything translated', 'opentranslate' )
				),
				h( CheckboxControl, {
					__nextHasNoMarginBottom: true,
					label: __( 'Only what is left', 'opentranslate' ),
					checked: onlyTodo,
					onChange: ( value ) => {
						setOnlyTodo( value );
						setShown( value ? new Set( view.rows.filter( isLeft ).map( ( row ) => row.key ) ) : null );
					},
				} ),
				cfg.machine && left > 0 && h( Button, { variant: 'secondary', isBusy: busy === 'machine', disabled: !! busy, onClick: machine }, __( 'Translate the rest automatically', 'opentranslate' ) ),
				h(
					'div',
					{ className: 'is-right' },
					object.canPublish &&
						h( ToggleControl, {
							__nextHasNoMarginBottom: true,
							label: __( 'Visible to visitors', 'opentranslate' ),
							checked: live,
							disabled: !! busy,
							onChange: ( value ) =>
								save(
									{ status: value ? 'publish' : 'draft' },
									value ? __( 'Saved. Visitors can see this translation.', 'opentranslate' ) : __( 'Saved. Visitors see the original.', 'opentranslate' )
								),
						} ),
					h( Button, { variant: 'primary', isBusy: busy === 'save', disabled: !! busy || ! dirty, onClick: () => save() }, __( 'Save', 'opentranslate' ) )
				)
			),
			! object.live && h( Notice, { status: 'info', isDismissible: false, className: 'ot-notice' }, __( 'The original is not published yet, so visitors cannot see any translation.', 'opentranslate' ) ),
			free &&
				h(
					Notice,
					{
						status: view.outdated ? 'warning' : 'info',
						isDismissible: false,
						className: 'ot-notice',
						actions: [
							...( object.editUrl ? [ { label: __( 'Edit as a page', 'opentranslate' ), url: object.editUrl } ] : [] ),
							...( view.outdated ? [ { label: __( 'Mark as up to date', 'opentranslate' ), onClick: () => save( { reviewed: true } ) } ] : [] ),
							{
								label: __( 'Follow the original again', 'opentranslate' ),
								onClick: () => {
									if ( window.confirm( __( 'The layout of the original will replace the layout of this translation. Known sentences are reused, and the current text stays in the history. Continue?', 'opentranslate' ) ) ) {
										save( { relink: true } );
									}
								},
							},
						],
					},
					view.outdated
						? __( 'The original changed after this translation was written. This translation has its own layout, so its text is edited as a page.', 'opentranslate' )
						: __( 'This translation has its own layout, so its text is edited as a page.', 'opentranslate' )
				),
			view.slug.source !== '' &&
				h(
					'div',
					{ className: 'ot-row ot-slug' },
					h( 'div', { className: 'ot-row-label' }, h( 'label', { htmlFor: 'ot-slug' }, __( 'Address (slug)', 'opentranslate' ) ) ),
					h( 'div', { className: 'ot-source' }, view.slug.source ),
					h( 'input', { id: 'ot-slug', type: 'text', value: slug === null ? view.slug.target : slug, placeholder: view.slug.source, onChange: ( event ) => setSlug( event.target.value ) } )
				),
			rows.map( ( row ) =>
				h( Row, { key: row.key, row, value: valueOf( row ), refused: pick( refused, row.key ), type: object.type, dir: language.rtl ? 'rtl' : 'ltr', lang: language.locale.replace( '_', '-' ), onChange: change, onNext: next } )
			),
			h( 'p', { className: 'description' }, __( 'Keep tags such as <strong> and placeholders such as %s. Ctrl+Enter goes to the next empty sentence, Ctrl+S saves.', 'opentranslate' ) ),
			view.exists &&
				! object.external &&
				h(
					'div',
					{ className: 'ot-actions' },
					h(
						Button,
						{ variant: 'link', onClick: () => ( history ? setHistory( null ) : act( 'history', api( path + '/history' ).then( setHistory ) ) ) },
						__( 'History', 'opentranslate' )
					),
					h(
						Button,
						{
							variant: 'link',
							isDestructive: true,
							disabled: !! busy,
							onClick: () => {
								if ( window.confirm( __( 'Delete this translation, including its history? The original stays.', 'opentranslate' ) ) ) {
									act( 'delete', api( path, undefined, 'DELETE' ).then( () => api( path ) ).then( ( data ) => open( data ) ), __( 'Deleted.', 'opentranslate' ) );
								}
							},
						},
						__( 'Delete this translation', 'opentranslate' )
					)
				),
			history &&
				h(
					'div',
					{ className: 'ot-box' },
					! history.length && h( 'p', null, __( 'No earlier versions yet.', 'opentranslate' ) ),
					history.map( ( item ) =>
						h(
							'p',
							{ key: item.id },
							h( 'strong', null, item.date ),
							' ',
							item.author,
							h( 'br' ),
							item.title,
							' ',
							item.preview,
							h( 'br' ),
							h( Button, { variant: 'secondary', size: 'small', disabled: !! busy || dirty, onClick: () => act( 'restore', api( path + '/restore', { version: item.id } ).then( ( data ) => open( data ) ), __( 'Restored.', 'opentranslate' ) ) }, __( 'Restore', 'opentranslate' ) )
						)
					)
				)
		);
	}

	/* Site texts. */

	const domainName = ( domain ) =>
		( {
			menu: __( 'Menus', 'opentranslate' ),
			option: __( 'Site title and tagline', 'opentranslate' ),
			blocks: __( 'Block templates', 'opentranslate' ),
			widget: __( 'Widgets', 'opentranslate' ),
			shop: __( 'Shop', 'opentranslate' ),
		}[ domain ] || domain );

	/** Fields with text that is not saved yet. */
	const typing = new Set();

	/** One translation, saved when the field loses focus. */
	function StringCell( { item, lang, named, onSaved } ) {
		const stored = item.translations[ lang ] || '';
		const [ text, setText ] = useState( stored );
		const [ state, setState ] = useState( '' );
		const base = useRef( stored );
		useEffect( () => {
			// Text typed after the last save stays.
			const before = base.current;
			base.current = stored;
			setText( ( now ) => ( now === before ? stored : now ) );
		}, [ stored ] );
		useLeaveWarning( text !== stored );
		useEffect( () => {
			const key = item.id + '-' + lang;
			if ( text !== stored ) {
				typing.add( key );
			}
			return () => typing.delete( key );
		}, [ text, stored ] );
		const language = byCode( lang );
		const save = () => {
			if ( text === stored ) {
				return;
			}
			setState( 'saving' );
			api( '/strings', { lang, items: [ { id: item.id, translation: text } ] } )
				.then( ( data ) => {
					setState( data.saved.length ? 'saved' : 'refused' );
					if ( data.saved.length ) {
						onSaved( item.id, lang, text );
					}
				} )
				.catch( () => setState( 'error' ) );
		};
		const note = {
			saving: __( 'Saving…', 'opentranslate' ),
			saved: __( 'Saved', 'opentranslate' ),
			refused: __( 'Not saved: keep the same tags and placeholders as the original.', 'opentranslate' ),
			error: __( 'Not saved. Please try again.', 'opentranslate' ),
		}[ state ];
		const id = 'ot-' + item.id + '-' + lang;
		return h(
			'div',
			{ className: named ? 'ot-cell' : '' },
			named && h( 'label', { htmlFor: id }, language.name ),
			h( 'textarea', {
				id,
				rows: Math.min( 6, Math.ceil( item.original.length / 70 ) ),
				value: text,
				dir: language.rtl ? 'rtl' : 'ltr',
				lang: language.locale.replace( '_', '-' ),
				/* translators: %s: original text. */
				'aria-label': named ? undefined : sprintf( __( 'Translation of: %s', 'opentranslate' ), item.original.slice( 0, 120 ) ),
				onChange: ( event ) => setText( event.target.value ),
				onBlur: save,
			} ),
			h( 'small', { role: 'status', className: state === 'refused' || state === 'error' ? 'ot-error' : '' }, note )
		);
	}

	function StringRow( { item, langs, onSaved } ) {
		const done = langs.every( ( lang ) => item.translations[ lang ] );
		return h(
			'div',
			{ className: 'ot-row ' + ( done ? 'is-done' : '' ) },
			h( 'div', { className: 'ot-row-label' }, domainName( item.domain ), item.context && ' · ' + item.context ),
			h( 'div', { className: 'ot-source' }, item.original ),
			h(
				'div',
				{ className: 'ot-cells' },
				langs.map( ( lang ) => h( StringCell, { key: lang, item, lang, named: langs.length > 1, onSaved } ) )
			)
		);
	}

	function Strings() {
		const [ query, setQuery ] = useState( { lang: secondary[ 0 ] ? secondary[ 0 ].code : '', search: '', domain: '', missing: false, page: 1 } );
		const [ data, setData ] = useState( null );
		const [ busy, setBusy ] = useState( '' );
		const [ notice, setNotice ] = useNotice();
		const ask = useRef( 0 );
		const latest = useRef();
		latest.current = data;
		const load = useCallback( () => {
			const turn = ++ask.current;
			const params = new URLSearchParams( { ...query, missing: query.missing ? '1' : '' } );
			api( '/strings?' + params )
				.then( ( result ) => turn === ask.current && setData( result ) )
				.catch( ( error ) => setNotice( message( error ), 'error' ) );
		}, [ query ] );
		useEffect( () => {
			const timer = setTimeout( load, 250 );
			return () => clearTimeout( timer );
		}, [ load ] );
		if ( ! query.lang ) {
			return h( 'p', null, h( 'a', { href: cfg.urls.languages }, __( 'Add a language first.', 'opentranslate' ) ) );
		}
		const set = ( part ) => setQuery( ( old ) => ( { ...old, page: 1, ...part } ) );
		const langs = query.lang === 'all' ? secondary.map( ( l ) => l.code ) : [ query.lang ];
		const saved = ( id, lang, text ) =>
			setData( ( old ) => ( { ...old, items: old.items.map( ( i ) => ( i.id === id ? { ...i, translations: { ...i.translations, [ lang ]: text } } : i ) ) } ) );
		const isEmpty = ( item ) => ! item.translations[ query.lang ];
		const scan = async () => {
			let added = 0;
			for ( const key of Object.keys( cfg.sources ) ) {
				setBusy( cfg.sources[ key ] );
				try {
					added += ( await api( '/strings/scan', { source: key } ) ).added;
				} catch ( error ) {
					setNotice( message( error ), 'error' );
				}
			}
			setBusy( '' );
			/* translators: %d: number of texts. */
			setNotice( sprintf( _n( '%d new text found.', '%d new texts found.', added, 'opentranslate' ), added ) );
			load();
		};
		const machine = () => {
			const todo = data.items.filter( isEmpty );
			let warning = '';
			// Never over something typed while waiting.
			const free = ( id ) => ! typing.has( id + '-' + query.lang ) && latest.current.items.some( ( i ) => String( i.id ) === id && isEmpty( i ) );
			setBusy( __( 'Translating…', 'opentranslate' ) );
			api( '/strings/machine', { lang: query.lang, texts: Object.fromEntries( todo.map( ( i ) => [ i.id, i.original ] ) ) } )
				.then( ( result ) => {
					warning = result.warning;
					return api( '/strings', { lang: query.lang, items: Object.keys( result.translations ).filter( free ).map( ( id ) => ( { id, translation: result.translations[ id ] } ) ) } );
				} )
				.then( () => {
					load();
					if ( warning ) {
						setNotice( warning, 'warning' );
					}
				} )
				.catch( ( error ) => setNotice( message( error ), 'error' ) )
				.finally( () => setBusy( '' ) );
		};
		return h(
			Fragment,
			null,
			h( 'p', null, __( 'Menus, widgets, templates, themes and plugins. Texts that WordPress already translates do not need anything here. Texts that a plugin prints with JavaScript cannot be translated here.', 'opentranslate' ) ),
			notice,
			h(
				'div',
				{ className: 'ot-bar' },
				h( SelectControl, { ...flat, label: __( 'Language', 'opentranslate' ), hideLabelFromVision: true, value: query.lang, options: [ ...secondary.map( ( l ) => ( { value: l.code, label: l.name } ) ), ...( secondary.length > 1 ? [ { value: 'all', label: __( 'All languages', 'opentranslate' ) } ] : [] ) ], onChange: ( lang ) => set( { lang } ) } ),
				h( SelectControl, {
					...flat,
					label: __( 'Source', 'opentranslate' ),
					hideLabelFromVision: true,
					value: query.domain,
					options: [ { value: '', label: __( 'All sources', 'opentranslate' ) }, ...( data ? data.domains : [] ).map( ( d ) => ( { value: d, label: domainName( d ) } ) ) ],
					onChange: ( domain ) => set( { domain } ),
				} ),
				h( SearchControl, { ...flat, label: __( 'Search', 'opentranslate' ), value: query.search, onChange: ( search ) => set( { search } ) } ),
				h( CheckboxControl, { __nextHasNoMarginBottom: true, label: __( 'Only what is left', 'opentranslate' ), checked: query.missing, onChange: ( missing ) => set( { missing } ) } ),
				h(
					'div',
					{ className: 'is-right' },
					busy && h( Spinner ),
					busy && h( 'span', { role: 'status' }, busy ),
					cfg.machine && query.lang !== 'all' && data && data.items.some( isEmpty ) && h( Button, { variant: 'secondary', disabled: !! busy, onClick: machine }, __( 'Translate this page automatically', 'opentranslate' ) ),
					cfg.sources && h( Button, { variant: 'secondary', disabled: !! busy, onClick: scan }, __( 'Look for new texts', 'opentranslate' ) )
				)
			),
			! data && h( Spinner ),
			data && ! data.items.length && h( 'div', { className: 'ot-empty' }, h( 'p', null, cfg.sources ? __( 'No texts here. Use “Look for new texts” to read your theme, plugins, menus and widgets.', 'opentranslate' ) : __( 'No texts here.', 'opentranslate' ) ) ),
			data && data.items.map( ( item ) => h( StringRow, { key: query.lang + item.id, item, langs, onSaved: saved } ) ),
			data &&
				data.pages > 1 &&
				h(
					'div',
					{ className: 'ot-actions' },
					h( Button, { variant: 'secondary', disabled: query.page < 2, onClick: () => set( { page: query.page - 1 } ) }, __( 'Previous', 'opentranslate' ) ),
					/* translators: 1: current page, 2: number of pages. */
					sprintf( __( 'Page %1$d of %2$d', 'opentranslate' ), query.page, data.pages ),
					h( Button, { variant: 'secondary', disabled: query.page >= data.pages, onClick: () => set( { page: query.page + 1 } ) }, __( 'Next', 'opentranslate' ) )
				)
		);
	}

	/* Languages. */

	function LanguagesScreen() {
		const [ list, setList ] = useState( cfg.languages );
		const [ saved, setSaved ] = useState( cfg.languages );
		const [ pick, setPick ] = useState( '' );
		const [ busy, setBusy ] = useState( false );
		const [ notice, setNotice ] = useNotice();
		const dirty = JSON.stringify( list ) !== JSON.stringify( saved );
		useLeaveWarning( dirty );
		const update = ( index, part ) => setList( list.map( ( l, i ) => ( i === index ? { ...l, ...part } : l ) ) );
		const move = ( index, by ) => {
			const copy = [ ...list ];
			copy.splice( index + by, 0, copy.splice( index, 1 )[ 0 ] );
			setList( copy );
		};
		const add = ( locale ) => {
			setPick( '' );
			if ( locale === 'custom' ) {
				setList( [ ...list, { code: '', locale: '', name: '', flag: '', rtl: false, live: false, domain: '', custom: true } ] );
				return;
			}
			const preset = cfg.presets.find( ( p ) => p.locale === locale );
			if ( preset ) {
				setList( [ ...list, { ...preset, live: true } ] );
			}
		};
		const save = () => {
			setBusy( true );
			api( '/languages', { languages: list } )
				.then( ( data ) => {
					setList( data.languages );
					setSaved( data.languages );
					setNotice( [ __( 'Saved.', 'opentranslate' ), ...data.notes ].join( ' ' ), data.notes.length ? 'warning' : 'success' );
				} )
				.catch( ( error ) => setNotice( message( error ), 'error' ) )
				.finally( () => setBusy( false ) );
		};
		const used = list.map( ( l ) => l.locale );
		return h(
			Fragment,
			null,
			! cfg.permalinks && h( Notice, { status: 'warning', isDismissible: false, className: 'ot-notice' }, __( 'Addresses such as /it/ need pretty permalinks. Choose any structure other than “Plain” in Settings > Permalinks.', 'opentranslate' ) ),
			h( 'p', null, __( 'The first language is the one your pages are written in. Every other language gets its own addresses.', 'opentranslate' ) ),
			notice,
			h(
				'table',
				{ className: 'widefat striped ot-langs' },
				h(
					'thead',
					null,
					h(
						'tr',
						null,
						h( 'th', { scope: 'col' }, __( 'Language', 'opentranslate' ) ),
						h( 'th', { scope: 'col' }, __( 'Code in the address', 'opentranslate' ) ),
						h( 'th', { scope: 'col' }, __( 'WordPress locale', 'opentranslate' ) ),
						cfg.domainMode && h( 'th', { scope: 'col' }, __( 'Domain', 'opentranslate' ) ),
						h( 'th', { scope: 'col' }, __( 'Visible to visitors', 'opentranslate' ) ),
						h( 'th', { scope: 'col' }, h( 'span', { className: 'screen-reader-text' }, __( 'Actions', 'opentranslate' ) ) )
					)
				),
				h(
					'tbody',
					null,
					list.map( ( l, i ) => {
						const isSaved = saved.some( ( s ) => s.code === l.code );
						/* translators: %s: language name. */
						const named = ( text ) => text + ' (' + ( l.name || i + 1 ) + ')';
						return h(
							'tr',
							{ key: i },
							h(
								'td',
								null,
								h(
									'div',
									{ className: 'ot-actions', style: { flexWrap: 'nowrap' } },
									l.flag && h( 'img', { className: 'ot-flag', src: cfg.flags + l.flag + '.svg', alt: '' } ),
									h( 'input', { type: 'text', value: l.name, 'aria-label': named( __( 'Name', 'opentranslate' ) ), onChange: ( e ) => update( i, { name: e.target.value } ) } )
								)
							),
							// Stored translations refer to the code, so it is fixed once saved.
							h( 'td', null, isSaved && ! l.custom ? h( 'code', null, l.code ) : h( 'input', { type: 'text', value: l.code, 'aria-label': named( __( 'Code', 'opentranslate' ) ), onChange: ( e ) => update( i, { code: e.target.value.toLowerCase().replace( /[^a-z0-9-]/g, '' ) } ) } ) ),
							h( 'td', null, h( 'input', { type: 'text', value: l.locale, 'aria-label': named( __( 'Locale', 'opentranslate' ) ), onChange: ( e ) => update( i, { locale: e.target.value } ) } ) ),
							cfg.domainMode && h( 'td', null, h( 'input', { type: 'text', value: l.domain, placeholder: 'example.' + ( l.code || 'com' ), 'aria-label': named( __( 'Domain', 'opentranslate' ) ), onChange: ( e ) => update( i, { domain: e.target.value } ) } ) ),
							h( 'td', null, i === 0 ? __( 'Original language', 'opentranslate' ) : h( 'input', { type: 'checkbox', checked: l.live, 'aria-label': named( __( 'Visible to visitors', 'opentranslate' ) ), onChange: ( e ) => update( i, { live: e.target.checked } ) } ) ),
							h(
								'td',
								null,
								h(
									'div',
									{ className: 'ot-actions' },
									h( Button, { size: 'small', icon: 'arrow-up-alt2', label: named( __( 'Move up', 'opentranslate' ) ), disabled: i === 0, onClick: () => move( i, -1 ) } ),
									h( Button, { size: 'small', icon: 'arrow-down-alt2', label: named( __( 'Move down', 'opentranslate' ) ), disabled: i === list.length - 1, onClick: () => move( i, 1 ) } ),
									h( Button, { size: 'small', icon: 'trash', isDestructive: true, label: named( __( 'Remove', 'opentranslate' ) ), disabled: list.length < 2, onClick: () => setList( list.filter( ( x, n ) => n !== i ) ) } )
								)
							)
						);
					} )
				)
			),
			h(
				'div',
				{ className: 'ot-actions', style: { marginTop: 16 } },
				h( SelectControl, {
					...flat,
					label: __( 'Add a language', 'opentranslate' ),
					hideLabelFromVision: true,
					value: pick,
					options: [
						{ value: '', label: __( 'Add a language…', 'opentranslate' ) },
						...cfg.presets.filter( ( p ) => ! used.includes( p.locale ) ).map( ( p ) => ( { value: p.locale, label: p.name + ' (' + p.locale + ')' } ) ),
						{ value: 'custom', label: __( 'Another language', 'opentranslate' ) },
					],
					onChange: add,
				} ),
				h( Button, { variant: 'primary', isBusy: busy, disabled: busy || ! dirty, onClick: save }, __( 'Save languages', 'opentranslate' ) )
			),
			h( 'p', { className: 'description' }, __( 'Removing a language hides it. Its translations stay in the database and come back if you add the same code again.', 'opentranslate' ) ),
			saved.length > 1 &&
				h(
					'div',
					{ className: 'ot-box' },
					h( 'h2', null, __( 'Next steps', 'opentranslate' ) ),
					h(
						'ol',
						null,
						h( 'li', null, h( 'a', { href: cfg.urls.overview }, __( 'Translate your content', 'opentranslate' ) ) ),
						h( 'li', null, h( 'a', { href: cfg.urls.strings }, __( 'Translate menus, widgets and theme texts', 'opentranslate' ) ) ),
						h( 'li', null, h( 'a', { href: cfg.menusUrl }, __( 'Show the language switcher', 'opentranslate' ) ), ': ', __( 'add the “Language switcher” block, the shortcode [opentranslate_switcher], or a custom menu link whose address is #opentranslate.', 'opentranslate' ) )
					)
				)
		);
	}

	/* Settings. */

	/** What the importers count, in words. */
	const importCounts = {
		languages: __( 'languages', 'opentranslate' ),
		posts: __( 'pages and posts', 'opentranslate' ),
		terms: __( 'categories, tags and other terms', 'opentranslate' ),
		segments: __( 'sentences', 'opentranslate' ),
		seo: __( 'SEO texts', 'opentranslate' ),
		strings: __( 'site texts', 'opentranslate' ),
		slug_only_drafts: __( 'drafts with a translated address only', 'opentranslate' ),
		skipped: __( 'already translated here, left as they are', 'opentranslate' ),
		no_original: __( 'without an original, not imported', 'opentranslate' ),
		segments_missing: __( 'sentences still to translate', 'opentranslate' ),
		seo_without_version: __( 'SEO texts of pages without a translation, not imported', 'opentranslate' ),
		strings_unplaced: __( 'site texts of unknown origin, not imported', 'opentranslate' ),
		media_skipped: __( 'media, not imported', 'opentranslate' ),
		type_not_translatable: __( 'of types that are not translated, not imported', 'opentranslate' ),
		errors: __( 'errors', 'opentranslate' ),
	};

	function Import( { source } ) {
		const [ state, setState ] = useState( '' );
		const [ notes, setNotes ] = useState( [] );
		const [ busy, setBusy ] = useState( false );
		const run = async ( dry ) => {
			setBusy( true );
			const counts = {};
			const all = new Set();
			let offset = 0;
			try {
				for ( ;; ) {
					const step = await api( '/import', { source: source.key, offset, dry_run: dry } );
					Object.keys( step.counts ).forEach( ( key ) => ( counts[ key ] = ( counts[ key ] || 0 ) + step.counts[ key ] ) );
					step.notes.forEach( ( note ) => all.add( note ) );
					const text = Object.keys( importCounts ).filter( ( key ) => counts[ key ] ).map( ( key ) => counts[ key ] + ' ' + importCounts[ key ] ).join( '; ' ) || __( 'nothing to import', 'opentranslate' );
					setState( ( dry ? __( 'Found', 'opentranslate' ) : __( 'Imported', 'opentranslate' ) ) + ': ' + text );
					if ( step.done ) {
						break;
					}
					offset = step.next;
				}
			} catch ( error ) {
				setState( message( error ) );
			}
			setNotes( [ ...all ] );
			setBusy( false );
		};
		return h(
			'div',
			null,
			h( 'div', { className: 'ot-actions' }, h( 'strong', null, source.label ), h( Button, { variant: 'secondary', disabled: busy, onClick: () => run( true ) }, __( 'Check', 'opentranslate' ) ), h( Button, { variant: 'primary', disabled: busy, onClick: () => run( false ) }, __( 'Import', 'opentranslate' ) ), busy && h( Spinner ) ),
			h( 'p', { role: 'status' }, state ),
			notes.map( ( note, i ) => h( 'p', { key: i, className: 'description' }, note ) )
		);
	}

	function Settings() {
		const [ s, setS ] = useState( cfg.settings );
		const [ keys, setKeys ] = useState( {} );
		const [ busy, setBusy ] = useState( false );
		const [ dirty, setDirty ] = useState( false );
		const [ notice, setNotice ] = useNotice();
		useLeaveWarning( dirty );
		const set = ( part ) => {
			setDirty( true );
			setS( ( old ) => ( { ...old, ...part } ) );
		};
		const toggle = ( key, label, help ) => h( ToggleControl, { __nextHasNoMarginBottom: true, label, help, checked: !! s[ key ], onChange: ( value ) => set( { [ key ]: value } ) } );
		const checks = ( key, items ) => {
			const chosen = s[ key ].length ? s[ key ] : cfg.active[ key ];
			return h(
				'div',
				{ className: 'ot-checks' },
				items.map( ( item ) =>
					h( CheckboxControl, {
						__nextHasNoMarginBottom: true,
						key: item.name,
						label: item.label,
						checked: chosen.includes( item.name ),
						onChange: ( on ) => set( { [ key ]: on ? [ ...chosen, item.name ] : chosen.filter( ( n ) => n !== item.name ) } ),
					} )
				)
			);
		};
		const provider = cfg.providers.find( ( p ) => p.key === s.machine_provider );
		const labels = { key: __( 'API key', 'opentranslate' ), url: __( 'Address of the service', 'opentranslate' ), model: __( 'Model', 'opentranslate' ) };
		const save = () => {
			setBusy( true );
			api( '/settings', { ...s, credentials: keys } )
				.then( () => {
					setDirty( false );
					setNotice( __( 'Saved.', 'opentranslate' ) );
				} )
				.catch( ( error ) => setNotice( message( error ), 'error' ) )
				.finally( () => setBusy( false ) );
		};
		return h(
			Fragment,
			null,
			notice,
			h(
				'div',
				{ className: 'ot-box' },
				h( 'h2', null, __( 'Addresses', 'opentranslate' ) ),
				h(
					'div',
					{ className: 'ot-form' },
					h( RadioControl, {
						label: __( 'Where the language goes', 'opentranslate' ),
						selected: s.url_mode,
						options: [
							{ value: 'prefix', label: __( 'Folder: example.com/it/', 'opentranslate' ) },
							{ value: 'domain', label: __( 'Domain or subdomain: it.example.com', 'opentranslate' ) },
						],
						onChange: ( value ) => set( { url_mode: value } ),
					} ),
					s.url_mode === 'domain' && h( 'p', { className: 'description' }, __( 'Point every domain to this site first, then enter the domains in the Languages screen.', 'opentranslate' ) ),
					s.url_mode === 'prefix' && toggle( 'prefix_default', __( 'Use a folder for the original language too', 'opentranslate' ) ),
					h( RadioControl, {
						label: __( 'When a page is not translated', 'opentranslate' ),
						selected: s.untranslated,
						options: [
							{ value: 'original', label: __( 'Show the original text', 'opentranslate' ) },
							{ value: 'default', label: __( 'Send visitors to the original page', 'opentranslate' ) },
						],
						onChange: ( value ) => set( { untranslated: value } ),
					} ),
					toggle( 'localize_links', __( 'Keep visitors in their language when they follow links in the text', 'opentranslate' ) ),
					toggle( 'suggest_language', __( 'Offer visitors their own language', 'opentranslate' ), __( 'Shows a small notice that can be closed. It never redirects.', 'opentranslate' ) )
				)
			),
			h(
				'div',
				{ className: 'ot-box' },
				h( 'h2', null, __( 'Automatic translation', 'opentranslate' ) ),
				h(
					'div',
					{ className: 'ot-form' },
					h( SelectControl, {
						...flat,
						label: __( 'Service', 'opentranslate' ),
						help: __( 'Optional. The texts you choose to translate are sent to this service, and only when you ask for it.', 'opentranslate' ),
						value: s.machine_provider,
						options: [ { value: '', label: __( 'None', 'opentranslate' ) }, ...cfg.providers.map( ( p ) => ( { value: p.key, label: p.label } ) ) ],
						onChange: ( value ) => set( { machine_provider: value } ),
					} ),
					provider &&
						Object.keys( provider.fields ).map( ( field ) => {
							const own = ( keys[ provider.key ] || {} )[ field ];
							return h( TextControl, {
								...flat,
								key: provider.key + field,
								type: field === 'key' ? 'password' : 'text',
								autoComplete: 'off',
								label: labels[ field ],
								disabled: provider.fields[ field ].locked,
								help: provider.fields[ field ].locked ? __( 'Set in wp-config.php.', 'opentranslate' ) : undefined,
								value: own === undefined ? provider.fields[ field ].value : own,
								onFocus: ( event ) => event.target.select(),
								onChange: ( value ) => {
									setDirty( true );
									setKeys( { ...keys, [ provider.key ]: { ...keys[ provider.key ], [ field ]: value } } );
								},
							} );
						} ),
					provider &&
						h( SelectControl, {
							...flat,
							label: __( 'New automatic translations are', 'opentranslate' ),
							help: s.machine_status === 'draft' ? __( 'On pages that visitors already see, automatic texts wait as suggestions.', 'opentranslate' ) : undefined,
							value: s.machine_status,
							options: [
								{ value: 'draft', label: __( 'Drafts, until someone reviews them', 'opentranslate' ) },
								{ value: 'publish', label: __( 'Published at once', 'opentranslate' ) },
							],
							onChange: ( value ) => set( { machine_status: value } ),
						} ),
					provider &&
						h( TextareaControl, {
							__nextHasNoMarginBottom: true,
							label: __( 'Notes for the translator', 'opentranslate' ),
							help: __( 'Tone, form of address, names that must not be translated. Used by AI services.', 'opentranslate' ),
							value: s.machine_notes,
							onChange: ( value ) => set( { machine_notes: value } ),
						} )
				)
			),
			h(
				'div',
				{ className: 'ot-box' },
				h( 'h2', null, __( 'What can be translated', 'opentranslate' ) ),
				h( 'div', { className: 'ot-form' }, checks( 'post_types', cfg.postTypes ), checks( 'taxonomies', cfg.taxonomies ), h( TextareaControl, { __nextHasNoMarginBottom: true, label: __( 'Extra custom fields', 'opentranslate' ), help: __( 'One name per line. Common SEO and shop fields are already included.', 'opentranslate' ), value: s.meta_keys, onChange: ( value ) => set( { meta_keys: value } ) } ) )
			),
			h(
				'div',
				{ className: 'ot-box' },
				h( 'h2', null, __( 'Your data', 'opentranslate' ) ),
				toggle( 'delete_data', __( 'Delete all translations when the plugin is deleted', 'opentranslate' ), __( 'This cannot be undone. Leave it off to keep your work.', 'opentranslate' ) )
			),
			h( Button, { variant: 'primary', isBusy: busy, disabled: busy || ! dirty, onClick: save }, __( 'Save settings', 'opentranslate' ) ),
			cfg.importers.length > 0 &&
				h(
					'div',
					{ className: 'ot-box' },
					h( 'h2', null, __( 'Import', 'opentranslate' ) ),
					h( 'p', null, __( 'Translations made with these plugins were found. Importing copies them and changes nothing in the other plugin. Translations you already have are not replaced.', 'opentranslate' ) ),
					cfg.importers.map( ( source ) => h( Import, { key: source.key, source } ) )
				)
		);
	}

	const screens = {
		overview: Bulk,
		translate: cfg.object ? ( cfg.object.lang === 'all' ? TranslateAll : Translate ) : () => h( 'p', null, __( 'This content cannot be translated, or you are not allowed to translate it.', 'opentranslate' ) ),
		strings: Strings,
		languages: LanguagesScreen,
		settings: Settings,
	};
	createRoot( root ).render( h( screens[ cfg.screen ] ) );
} )( window.wp, window.openTranslate );
