/**
 * Editor script of the DotCamp library client. Only the newest copy's build
 * is enqueued (see load.php and Library::enqueue_editor_assets()).
 *
 * Public API for plugins, e.g. a block placeholder's "Browse Library":
 *
 *   window.dotcampLibrary.open( { product: 'tableberg', replaceClientId } );
 *
 * Plugins should check that it exists (the library may be missing, e.g. on
 * an older WordPress) and add 'dotcamp-library' to their script's
 * dependencies, or call it only on a click, long after page load.
 */
import { dispatch, useSelect } from '@wordpress/data';
import { registerPlugin } from '@wordpress/plugins';

import './style.scss';
import { HeaderButton } from './header-button';
import { LibraryModal } from './library-modal';
import { products } from './products';
import { store } from './store';

window.dotcampLibrary = {
	/** Library client version, e.g. "0.1.0". */
	version: window.dotcampLibraryData?.version ?? '',

	/**
	 * Opens the library.
	 *
	 * @param {Object} [options]
	 * @param {string} [options.product]         Slug of the tab to show first.
	 * @param {string} [options.replaceClientId] Block the chosen pattern replaces
	 *                                           (an empty placeholder block).
	 */
	open: ( options = {} ) => dispatch( store ).open( options ),

	close: () => dispatch( store ).close(),
};

function Library() {
	const isOpen = useSelect( ( select ) => select( store ).isOpen(), [] );

	return (
		<>
			<HeaderButton />
			{ isOpen && <LibraryModal /> }
		</>
	);
}

if ( products.length ) {
	registerPlugin( 'dotcamp-library', { render: Library } );
}
