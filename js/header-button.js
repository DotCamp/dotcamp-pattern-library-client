/**
 * The library button in the editor's top toolbar, one for all products.
 *
 * Where the button goes, newest WordPress first. WordPress has no slot for
 * adding a button to the top toolbar, so the button's container is added to
 * the header by hand (Kadence does the same for its Design Library).
 *
 * - WordPress 6.5+: next to the "Document tools" toolbar, not inside it.
 *   That toolbar rebuilds itself when an unknown element appears inside,
 *   which would throw the button out again and again. CSS `order` keeps
 *   the button after the tools wherever it lands among the siblings.
 * - Older: inside the header toolbar, as Kadence does.
 *
 * Moved here from Tableberg (src/pattern-library/toolbar-button.tsx).
 */
import { Button } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { createPortal, useEffect, useState } from '@wordpress/element';

import { library } from './icons';
import { products, libraryTitle } from './products';
import { store } from './store';

const HOSTS = [ '.editor-header__toolbar', '.edit-post-header-toolbar' ];
const CONTAINER_CLASS = 'dotcamp-library-toolbar';

function findContainer() {
	const host = HOSTS.map( ( selector ) => document.querySelector( selector ) ).find( Boolean );
	if ( ! host ) {
		return null;
	}

	let container = host.querySelector( `:scope > .${ CONTAINER_CLASS }` );
	if ( ! container ) {
		container = document.createElement( 'div' );
		container.className = CONTAINER_CLASS;
		host.appendChild( container );
	}
	return container;
}

/** One product: its own icon when it gave one. Several: a neutral icon. */
function buttonIcon() {
	if ( products.length === 1 && products[ 0 ].iconUrl ) {
		return <img src={ products[ 0 ].iconUrl } alt="" width={ 20 } height={ 20 } />;
	}
	return library;
}

/**
 * The header is not always there when plugins render, and WordPress
 * replaces it while the editor loads (and on some layout changes), which
 * throws away anything added to it. A MutationObserver puts the button's
 * container back whenever it is no longer in the page. Watching the store
 * instead (as Kadence does) misses a replacement that happens after the
 * last store change. The button is rendered through a portal, so it stays
 * part of this React tree.
 */
export function HeaderButton() {
	const [ container, setContainer ] = useState( null );
	const { open } = useDispatch( store );

	useEffect( () => {
		let current = null;
		let frame = 0;

		const place = () => {
			frame = 0;
			if ( current?.isConnected ) {
				return;
			}
			current = findContainer();
			setContainer( current );
		};
		place();

		// The editor canvas is an iframe, so typing in a block does not
		// reach this observer; the check itself is one property read.
		const observer = new MutationObserver( () => {
			if ( ! frame && ! current?.isConnected ) {
				frame = window.requestAnimationFrame( place );
			}
		} );
		observer.observe( document.getElementById( 'editor' ) ?? document.body, {
			childList: true,
			subtree: true,
		} );

		return () => {
			observer.disconnect();
			if ( frame ) {
				window.cancelAnimationFrame( frame );
			}
		};
	}, [] );

	if ( ! container ) {
		return null;
	}

	return createPortal(
		<Button className="dotcamp-library-toolbar__button" icon={ buttonIcon() } variant="tertiary" onClick={ () => open() }>
			{ libraryTitle() }
		</Button>,
		container
	);
}
