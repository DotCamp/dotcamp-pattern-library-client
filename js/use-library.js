/**
 * Data hooks for one product's library, through this site's REST routes
 * (src/Rest_Controller.php), never straight to the library server.
 *
 * Moved here from Tableberg (src/pattern-library/use-library.ts).
 */
import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { addQueryArgs } from '@wordpress/url';

const base = ( product ) => `/dotcamp-library/v1/${ encodeURIComponent( product ) }`;

/**
 * The product's index, loaded when its tab opens. `refresh()` asks the
 * library server again instead of using the copy saved on this site.
 *
 * Index shape: { state: 'fresh'|'stale'|'unavailable', checkedAt, proActive,
 * updated, categories[{slug,label}], patterns[{slug,title,description,
 * categories,pro,minVersion,thumbnail,modified,locked,needsUpdate}],
 * error?, retryAt? } (error only for administrators).
 *
 * @param {string} product Product slug.
 */
export function useLibraryIndex( product ) {
	const [ index, setIndex ] = useState( null );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( '' );

	const load = useCallback(
		( refresh ) => {
			setIsLoading( true );
			setError( '' );
			apiFetch( {
				path: addQueryArgs( `${ base( product ) }/index`, refresh ? { refresh: true } : {} ),
			} )
				.then( setIndex )
				.catch( ( fetchError ) => setError( fetchError?.message ?? '' ) )
				.finally( () => setIsLoading( false ) );
		},
		[ product ]
	);

	useEffect( () => load( false ), [ load ] );

	return {
		index,
		isLoading,
		error,
		refresh: useCallback( () => load( true ), [ load ] ),
	};
}

/**
 * The markup to insert for one pattern, with its images copied into this
 * site's media library (src/Media_Importer.php).
 *
 * @param {string} product Product slug.
 * @param {string} slug    Pattern slug.
 * @return {Promise<{content: string, images: {copied: number, reused: number, failed: number}}>} Import result.
 */
export function importPattern( product, slug ) {
	return apiFetch( {
		path: `${ base( product ) }/import`,
		method: 'POST',
		data: { slug },
	} );
}

/**
 * Loads the markup of the patterns on screen, once each. Locked and
 * needs-update patterns have no markup to load.
 *
 * `contents` maps slug to markup: a string once loaded, null when it could
 * not be loaded. A missing slug has not been asked for yet.
 *
 * @param {string}   product Product slug.
 * @param {Object[]} visible Index patterns on screen.
 */
export function usePatternContents( product, visible ) {
	const [ contents, setContents ] = useState( {} );
	const [ licenseRejected, setLicenseRejected ] = useState( false );
	const requested = useRef( new Set() );

	useEffect( () => {
		const slugs = visible
			.filter( ( pattern ) => ! pattern.locked && ! pattern.needsUpdate && ! requested.current.has( pattern.slug ) )
			.map( ( pattern ) => pattern.slug );
		if ( ! slugs.length ) {
			return;
		}
		slugs.forEach( ( slug ) => requested.current.add( slug ) );

		// Anything the answer leaves out could not be loaded.
		const markFailed = ( next ) => {
			slugs.forEach( ( slug ) => {
				if ( ! ( slug in next ) ) {
					next[ slug ] = null;
				}
			} );
			return next;
		};

		apiFetch( {
			path: addQueryArgs( `${ base( product ) }/content`, { slugs: slugs.join( ',' ) } ),
		} )
			.then( ( response ) => {
				setContents( ( previous ) => {
					const next = { ...previous };
					response.patterns.forEach( ( pattern ) => {
						next[ pattern.slug ] = pattern.content;
					} );
					return markFailed( next );
				} );
				if ( response.licenseRejected ) {
					setLicenseRejected( true );
				}
			} )
			.catch( () => setContents( ( previous ) => markFailed( { ...previous } ) ) );
	}, [ product, visible ] );

	const reset = useCallback( () => {
		requested.current.clear();
		setContents( {} );
		setLicenseRejected( false );
	}, [] );

	return { contents, licenseRejected, reset };
}
