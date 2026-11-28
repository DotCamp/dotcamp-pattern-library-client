/**
 * The products that registered on this site, printed by PHP before this
 * script (Library::enqueue_editor_assets()):
 *
 *   window.dotcampLibraryData = { products: [ { slug, label, iconUrl, upgradeUrl } ] }
 */
import { __, sprintf } from '@wordpress/i18n';

export const products = window.dotcampLibraryData?.products ?? [];

/** "Tableberg Library" for one product, "DotCamp Library" for several. */
export function libraryTitle() {
	if ( products.length === 1 ) {
		return sprintf(
			/* translators: %s: plugin name, e.g. Tableberg */
			__( '%s Library', 'dotcamp-library' ),
			products[ 0 ].label
		);
	}

	return __( 'DotCamp Library', 'dotcamp-library' );
}
