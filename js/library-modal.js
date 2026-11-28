/**
 * The library modal. With one product it is that product's library. With
 * several (a site with Tableberg and Ultimate Blocks, say) a tab row picks
 * the product; each tab keeps its own categories and search.
 */
import { Button, Modal } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { products, libraryTitle } from './products';
import { ProductLibrary } from './product-library';
import { store } from './store';

export function LibraryModal() {
	const { requested, replaceClientId } = useSelect(
		( select ) => ( {
			requested: select( store ).getProduct(),
			replaceClientId: select( store ).getReplaceClientId(),
		} ),
		[]
	);
	const { close } = useDispatch( store );

	// The tab asked for (e.g. by Tableberg's placeholder), else the first.
	const [ current, setCurrent ] = useState(
		() => ( products.find( ( product ) => product.slug === requested ) ?? products[ 0 ] ).slug
	);
	const product = products.find( ( item ) => item.slug === current ) ?? products[ 0 ];

	return (
		<Modal title={ libraryTitle() } onRequestClose={ close } isFullScreen className="dotcamp-library-modal">
			{ products.length > 1 && (
				<div className="dotcamp-library__tabs" role="tablist" aria-label={ __( 'Products', 'dotcamp-library' ) }>
					{ products.map( ( item ) => (
						<Button
							key={ item.slug }
							role="tab"
							aria-selected={ item.slug === product.slug }
							className="dotcamp-library__tab"
							isPressed={ item.slug === product.slug }
							onClick={ () => setCurrent( item.slug ) }
						>
							{ item.label }
						</Button>
					) ) }
				</div>
			) }
			{ /* key: a new tab starts with fresh state (category, search, loaded previews). */ }
			<ProductLibrary
				key={ product.slug }
				product={ product }
				replaceClientId={ replaceClientId }
				onDone={ close }
			/>
		</Modal>
	);
}
