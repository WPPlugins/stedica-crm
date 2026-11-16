/**
 * Toast messages ("Contact saved"), shown by <Notices /> at the bottom of the app.
 */
import { SnackbarList } from '@wordpress/components';
import { useSyncExternalStore } from '@wordpress/element';

let notices = [];
let nextId = 1;
const listeners = new Set();

const emit = () => listeners.forEach( ( listener ) => listener() );

/**
 * Shows a toast.
 *
 * @param {string} content Translated message.
 */
export function notify( content ) {
	notices = [ ...notices, { id: String( nextId++ ), content } ];
	emit();
}

function dismiss( id ) {
	notices = notices.filter( ( notice ) => notice.id !== id );
	emit();
}

const subscribe = ( listener ) => {
	listeners.add( listener );
	return () => listeners.delete( listener );
};

export function Notices() {
	const current = useSyncExternalStore( subscribe, () => notices );
	return (
		<SnackbarList
			className="scrm-notices"
			notices={ current }
			onRemove={ dismiss }
		/>
	);
}
