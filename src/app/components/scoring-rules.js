/**
 * The scoring rule editor for extensions, loaded with the scoring screen's own code only when
 * it is shown.
 */
import { Spinner } from '@wordpress/components';
import { lazy, Suspense } from '@wordpress/element';

const Rules = lazy( () => import( /* webpackChunkName: "scoring" */ '../screens/scoring-screen' ).then( ( module ) => ( { default: module.ScoringRules } ) ) );

/**
 * See ScoringRules in the scoring screen for its props.
 *
 * @param {Object} props Props.
 */
export default function ScoringRules( props ) {
	return (
		<Suspense fallback={ <Spinner /> }>
			<Rules { ...props } />
		</Suspense>
	);
}
