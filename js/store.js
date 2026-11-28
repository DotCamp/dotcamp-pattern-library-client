/**
 * Whether the library modal is open, on which product, and which block the
 * chosen pattern replaces. A @wordpress/data store, so the header button,
 * the modal and any plugin's placeholder (through window.dotcampLibrary.open)
 * all read and change the same state.
 */
import { createReduxStore, register } from '@wordpress/data';

const DEFAULT_STATE = { isOpen: false, product: null, replaceClientId: null };

export const store = createReduxStore( 'dotcamp/library', {
	reducer( state = DEFAULT_STATE, action ) {
		switch ( action.type ) {
			case 'OPEN':
				return {
					isOpen: true,
					product: action.product ?? null,
					replaceClientId: action.replaceClientId ?? null,
				};
			case 'CLOSE':
				return DEFAULT_STATE;
			default:
				return state;
		}
	},
	actions: {
		/**
		 * @param {Object} [options]
		 * @param {string} [options.product]         Slug of the tab to show first.
		 * @param {string} [options.replaceClientId] Block the chosen pattern replaces.
		 */
		open: ( { product, replaceClientId } = {} ) => ( { type: 'OPEN', product, replaceClientId } ),
		close: () => ( { type: 'CLOSE' } ),
	},
	selectors: {
		isOpen: ( state ) => state.isOpen,
		getProduct: ( state ) => state.product,
		getReplaceClientId: ( state ) => state.replaceClientId,
	},
} );

register( store );
