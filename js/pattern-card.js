/**
 * One pattern in the library grid. A pattern this site can insert shows a
 * live preview and inserts on click. A locked pro pattern shows its
 * thumbnail, since the pro blocks it needs are not registered here.
 *
 * Moved here from Tableberg (src/pattern-library/pattern-card.tsx).
 */
import { BlockPreview } from '@wordpress/block-editor';
import { parse } from '@wordpress/blocks';
import { ExternalLink, Icon, Spinner } from '@wordpress/components';
import { useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { lock } from './icons';

/**
 * @param {Object}                props
 * @param {Object}                props.product  { slug, label, upgradeUrl }.
 * @param {Object}                props.pattern  Index pattern.
 * @param {string|null|undefined} props.content  Markup; null when it could not be loaded, undefined while loading.
 * @param {Function}              props.onInsert    ( pattern, content ) => void.
 * @param {boolean}               props.isInserting This pattern is being imported.
 * @param {boolean}               props.isBusy      Some pattern is being imported.
 */
export function PatternCard( { product, pattern, content, onInsert, isInserting, isBusy } ) {
	const blocks = useMemo( () => ( typeof content === 'string' ? parse( content ) : null ), [ content ] );

	const title = (
		<div className="dotcamp-library-card__footer">
			<span className="dotcamp-library-card__title">{ pattern.title }</span>
			{ pattern.pro && <span className="dotcamp-library-card__badge">{ __( 'Pro', 'dotcamp-library' ) }</span> }
		</div>
	);

	if ( pattern.locked ) {
		return (
			<div className="dotcamp-library-card is-locked">
				<div className="dotcamp-library-card__preview">
					{ pattern.thumbnail ? (
						<img src={ pattern.thumbnail } alt="" loading="lazy" />
					) : (
						<span className="dotcamp-library-card__message">{ pattern.title }</span>
					) }
					<div className="dotcamp-library-card__overlay">
						<Icon icon={ lock } />
						{ product.upgradeUrl ? (
							<ExternalLink href={ product.upgradeUrl }>{ __( 'Upgrade to Pro', 'dotcamp-library' ) }</ExternalLink>
						) : (
							<span>{ __( 'Pro', 'dotcamp-library' ) }</span>
						) }
					</div>
				</div>
				{ title }
			</div>
		);
	}

	if ( pattern.needsUpdate ) {
		return (
			<div className="dotcamp-library-card is-disabled">
				<div className="dotcamp-library-card__preview">
					<span className="dotcamp-library-card__message">
						{ sprintf(
							/* translators: %s: plugin name, e.g. Tableberg */
							__( 'Update %s to use this pattern.', 'dotcamp-library' ),
							product.label
						) }
					</span>
				</div>
				{ title }
			</div>
		);
	}

	if ( content === null || ( blocks && ! blocks.length ) ) {
		return (
			<div className="dotcamp-library-card is-disabled">
				<div className="dotcamp-library-card__preview">
					<span className="dotcamp-library-card__message">
						{ __( 'This pattern could not be loaded.', 'dotcamp-library' ) }
					</span>
				</div>
				{ title }
			</div>
		);
	}

	return (
		<button
			type="button"
			className={ `dotcamp-library-card is-insertable${ isInserting ? ' is-inserting' : '' }` }
			disabled={ ! blocks || isBusy }
			aria-busy={ isInserting }
			onClick={ () => content && onInsert( pattern, content ) }
			aria-label={ pattern.title }
		>
			<div className="dotcamp-library-card__preview">
				{ blocks ? (
					// BlockPreview renders a width probe next to the preview
					// and scales by what the probe measures, so both need a
					// full-width block parent (in a flex row they would split
					// the width and the preview would shrink).
					<div className="dotcamp-library-card__frame">
						<BlockPreview blocks={ blocks } viewportWidth={ 800 } />
					</div>
				) : (
					<Spinner />
				) }
				{ isInserting && (
					<div className="dotcamp-library-card__overlay">
						<Spinner />
						<span>{ __( 'Adding images…', 'dotcamp-library' ) }</span>
					</div>
				) }
			</div>
			{ title }
		</button>
	);
}
