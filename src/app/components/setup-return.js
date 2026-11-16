/**
 * "Back to setup": a step on the checklist opens another page, and this bar brings the person
 * back when they have finished there. It lives only in memory, so a reload simply ends it.
 */
import { Button } from '@wordpress/components';
import { useSyncExternalStore } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { arrowLeft, closeSmall } from '@wordpress/icons';

import { navigate } from '../router';

let waiting = false;
const listeners = new Set();
const set = ( value ) => {
	waiting = value;
	listeners.forEach( ( listener ) => listener() );
};
const subscribe = ( listener ) => {
	listeners.add( listener );
	return () => listeners.delete( listener );
};

/**
 * Opens an app page from the checklist, with the way back ready.
 *
 * @param {string} path Route.
 */
export function openFromSetup( path ) {
	set( true );
	navigate( path );
}

export default function SetupReturn( { active } ) {
	const isWaiting = useSyncExternalStore( subscribe, () => waiting );
	if ( ! isWaiting || 'setup' === active?.id ) {
		return null;
	}
	return (
		<div className="scrm-setup-return">
			<Button
				variant="link"
				icon={ arrowLeft }
				onClick={ () => {
					set( false );
					navigate( '/setup' );
				} }
			>
				{ __( 'Back to setup', 'stedica-crm' ) }
			</Button>
			<Button icon={ closeSmall } label={ __( 'Close', 'stedica-crm' ) } onClick={ () => set( false ) } size="small" />
		</div>
	);
}
