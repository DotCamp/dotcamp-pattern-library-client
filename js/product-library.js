/**
 * One product's library inside the modal: categories and search on the
 * left, the pattern grid on the right.
 *
 * Moved here from Tableberg (the body of src/pattern-library/library-modal.tsx).
 */
import { store as blockEditorStore } from '@wordpress/block-editor';
import { parse } from '@wordpress/blocks';
import { Button, Notice, SearchControl, Spinner } from '@wordpress/components';
import { select, useDispatch } from '@wordpress/data';
import { useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

import { PatternCard } from './pattern-card';
import { importPattern, useLibraryIndex, usePatternContents } from './use-library';

/** Patterns shown at first, and added by each "Load more". */
const PAGE_SIZE = 24;
const ALL = '';

/**
 * Where a pattern goes: the editor's insertion point, or after the
 * top-level block that holds it when the pattern's blocks are not allowed
 * there (for example while a table cell is selected).
 *
 * @param {string[]} blockNames Top-level block names of the pattern.
 */
function insertionPoint( blockNames ) {
	const editor = select( blockEditorStore );
	const point = editor.getBlockInsertionPoint();

	if ( blockNames.every( ( name ) => editor.canInsertBlockType( name, point.rootClientId ) ) ) {
		return point;
	}

	const selected = editor.getSelectedBlockClientId();
	const top = selected ? editor.getBlockHierarchyRootClientId( selected ) : null;

	return {
		rootClientId: undefined,
		index: top ? editor.getBlockIndex( top ) + 1 : editor.getBlockCount(),
	};
}

/**
 * @param {Object}      props
 * @param {Object}      props.product         { slug, label, upgradeUrl }.
 * @param {string|null} props.replaceClientId Block the chosen pattern replaces, or null to insert.
 * @param {Function}    props.onDone          Called after a pattern went in.
 */
export function ProductLibrary( { product, replaceClientId, onDone } ) {
	const { index, isLoading, error, refresh } = useLibraryIndex( product.slug );
	const [ category, setCategory ] = useState( ALL );
	const [ search, setSearch ] = useState( '' );
	const [ shown, setShown ] = useState( PAGE_SIZE );
	// Slug of the pattern being imported (its images copied); one at a time.
	const [ inserting, setInserting ] = useState( null );

	const { insertBlocks, replaceBlocks } = useDispatch( blockEditorStore );
	const { createSuccessNotice } = useDispatch( noticesStore );

	const patterns = useMemo( () => index?.patterns ?? [], [ index ] );

	// Administrators also see why the library could not be reached.
	const errorDetail = index?.error ? (
		<span className="dotcamp-library__error">
			{ ' ' }
			{ sprintf(
				/* translators: %s: error message, e.g. "HTTP 404" */
				__( 'Last error: %s.', 'dotcamp-library' ),
				index.error
			) }
		</span>
	) : null;

	const counts = useMemo( () => {
		const result = {};
		patterns.forEach( ( pattern ) =>
			pattern.categories.forEach( ( slug ) => {
				result[ slug ] = ( result[ slug ] ?? 0 ) + 1;
			} )
		);
		return result;
	}, [ patterns ] );

	const filtered = useMemo( () => {
		const term = search.trim().toLowerCase();
		return patterns.filter(
			( pattern ) =>
				( category === ALL || pattern.categories.includes( category ) ) &&
				( term === '' ||
					pattern.title.toLowerCase().includes( term ) ||
					pattern.description.toLowerCase().includes( term ) )
		);
	}, [ patterns, category, search ] );

	const visible = useMemo( () => filtered.slice( 0, shown ), [ filtered, shown ] );
	const { contents, licenseRejected, reset } = usePatternContents( product.slug, visible );

	const choose = ( slug ) => {
		setCategory( slug );
		setShown( PAGE_SIZE );
	};

	/**
	 * Copies the pattern's images into the media library first, then
	 * inserts. If that fails the pattern goes in as loaded, its images
	 * still on the library site: better than nothing.
	 */
	const insert = async ( pattern, content ) => {
		if ( inserting ) {
			return;
		}
		setInserting( pattern.slug );

		let markup = content;
		let images = null;
		try {
			const imported = await importPattern( product.slug, pattern.slug );
			markup = imported.content;
			images = imported.images;
		} catch {
			// Keep the loaded markup.
		}

		const blocks = parse( markup );
		if ( replaceClientId ) {
			replaceBlocks( replaceClientId, blocks );
		} else {
			const { rootClientId, index: position } = insertionPoint( blocks.map( ( block ) => block.name ) );
			insertBlocks( blocks, position, rootClientId );
		}
		let message = sprintf(
			/* translators: %s: pattern title */
			__( 'Pattern “%s” inserted.', 'dotcamp-library' ),
			pattern.title
		);
		if ( images?.copied ) {
			message +=
				' ' +
				sprintf(
					/* translators: %d: number of images */
					_n( '%d image added to the media library.', '%d images added to the media library.', images.copied, 'dotcamp-library' ),
					images.copied
				);
		}
		createSuccessNotice( message, { type: 'snackbar' } );
		setInserting( null );
		onDone();
	};

	return (
		<div className="dotcamp-library">
			<aside className="dotcamp-library__sidebar">
				<SearchControl
					__nextHasNoMarginBottom
					value={ search }
					onChange={ ( value ) => {
						setSearch( value );
						setShown( PAGE_SIZE );
					} }
					placeholder={ __( 'Search patterns', 'dotcamp-library' ) }
				/>
				<nav className="dotcamp-library__categories" aria-label={ __( 'Categories', 'dotcamp-library' ) }>
					{ [
						{ slug: ALL, label: __( 'All', 'dotcamp-library' ), count: patterns.length },
						...( index?.categories ?? [] ).map( ( item ) => ( { ...item, count: counts[ item.slug ] ?? 0 } ) ),
					].map( ( item ) => (
						<Button
							key={ item.slug || 'all' }
							className="dotcamp-library__category"
							isPressed={ category === item.slug }
							onClick={ () => choose( item.slug ) }
						>
							<span>{ item.label }</span>
							<span className="dotcamp-library__count">{ item.count }</span>
						</Button>
					) ) }
				</nav>
				<Button
					variant="link"
					className="dotcamp-library__refresh"
					disabled={ isLoading }
					onClick={ () => {
						reset();
						refresh();
					} }
				>
					{ __( 'Refresh library', 'dotcamp-library' ) }
				</Button>
			</aside>

			<div className="dotcamp-library__main">
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ index?.state === 'unavailable' && (
					<Notice status="warning" isDismissible={ false }>
						{ __( 'The pattern library cannot be reached right now. Please try again later.', 'dotcamp-library' ) }
						{ errorDetail }
					</Notice>
				) }
				{ index?.state === 'stale' && (
					<Notice status="info" isDismissible={ false }>
						{ __( 'The pattern library cannot be reached right now, so a saved copy is shown.', 'dotcamp-library' ) }
						{ errorDetail }
					</Notice>
				) }
				{ licenseRejected && (
					<Notice status="warning" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: plugin name, e.g. Tableberg */
							__( 'Your %s Pro license could not be verified, so Pro patterns are not available.', 'dotcamp-library' ),
							product.label
						) }
					</Notice>
				) }

				{ isLoading && ! index ? (
					<div className="dotcamp-library__loading">
						<Spinner />
					</div>
				) : (
					<>
						{ index?.state !== 'unavailable' && filtered.length === 0 && (
							<p className="dotcamp-library__empty">{ __( 'No patterns found.', 'dotcamp-library' ) }</p>
						) }
						<div className="dotcamp-library__grid">
							{ visible.map( ( pattern ) => (
								<PatternCard
									key={ pattern.slug }
									product={ product }
									pattern={ pattern }
									content={ contents[ pattern.slug ] }
									onInsert={ insert }
									isInserting={ inserting === pattern.slug }
									isBusy={ inserting !== null }
								/>
							) ) }
						</div>
						{ filtered.length > shown && (
							<div className="dotcamp-library__more">
								<Button variant="secondary" onClick={ () => setShown( shown + PAGE_SIZE ) }>
									{ __( 'Load more', 'dotcamp-library' ) }
								</Button>
							</div>
						) }
					</>
				) }
			</div>
		</div>
	);
}
