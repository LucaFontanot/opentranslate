/**
 * Closes the dropdown switcher and shows the optional language suggestion.
 */
( function () {
	'use strict';
	// Clicking or moving the keyboard focus elsewhere closes it.
	[ 'click', 'focusin' ].forEach( function ( type ) {
		document.addEventListener( type, function ( event ) {
			document.querySelectorAll( '.opentranslate-switcher[open]' ).forEach( function ( menu ) {
				if ( ! menu.contains( event.target ) ) {
					menu.open = false;
				}
			} );
		} );
	} );
	// A menu near the edge of the screen opens towards the inside.
	document.addEventListener( 'toggle', function ( event ) {
		const menu = event.target;
		if ( ! menu.matches || ! menu.matches( '.opentranslate-switcher' ) ) {
			return;
		}
		menu.classList.remove( 'is-end' );
		if ( menu.open ) {
			const box = menu.querySelector( 'ul' ).getBoundingClientRect();
			menu.classList.toggle( 'is-end', box.right > document.documentElement.clientWidth || box.left < 0 );
		}
	}, true );
	document.addEventListener( 'keydown', function ( event ) {
		const menu = event.key === 'Escape' && document.querySelector( '.opentranslate-switcher[open]' );
		if ( menu ) {
			menu.open = false;
			menu.querySelector( 'summary' ).focus();
		}
	} );

	const box = document.querySelector( '.opentranslate-suggestion' );
	if ( ! box ) {
		return;
	}
	const key = 'opentranslate-suggestion';
	try {
		if ( window.localStorage.getItem( key ) ) {
			return;
		}
	} catch ( e ) {
		return; // It could not be dismissed for good, so it is not shown.
	}
	const languages = JSON.parse( box.dataset.languages );
	const base = function ( tag ) {
		return tag.toLowerCase().split( '-' )[ 0 ];
	};
	let match = null;
	for ( const tag of navigator.languages || [ navigator.language ] ) {
		const wanted = tag.toLowerCase();
		if ( base( wanted ) === base( box.dataset.current ) ) {
			return; // The visitor already reads this language.
		}
		match = languages.find( ( l ) => l.tag === wanted ) || languages.find( ( l ) => base( l.tag ) === base( wanted ) );
		if ( match ) {
			break;
		}
	}
	if ( ! match ) {
		return;
	}
	const dismiss = function () {
		window.localStorage.setItem( key, '1' );
	};
	const link = box.querySelector( 'a' );
	link.href = match.url;
	link.lang = match.tag;
	link.textContent = match.name;
	link.addEventListener( 'click', dismiss );
	box.querySelector( 'button' ).addEventListener( 'click', function () {
		dismiss();
		box.hidden = true;
	} );
	box.hidden = false;
} )();
