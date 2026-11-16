/**
 * The body of a DataViews delete action: confirm, delete, report.
 */
import { Button } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { normalizeError, remove } from '../api';
import { notify } from '../notices';

export default function ConfirmDelete( { resource, items, closeModal, onDeleted } ) {
	const [ isDeleting, setIsDeleting ] = useState( false );
	const [ error, setError ] = useState( null );
	const item = items[ 0 ];

	async function confirm() {
		setIsDeleting( true );
		try {
			await remove( resource, item.id );
			notify( __( 'Deleted.', 'stedica-crm' ) );
			closeModal?.();
			onDeleted();
		} catch ( rejection ) {
			setError( ( await normalizeError( rejection ) ).message );
			setIsDeleting( false );
		}
	}

	return (
		<div className="scrm-confirm">
			<p>
				{ sprintf(
					/* translators: %s: record name. */
					__( 'Delete “%s”? This cannot be undone.', 'stedica-crm' ),
					item.name || `#${ item.id }`
				) }
			</p>
			{ error && <p role="alert">{ error }</p> }
			<div className="scrm-form__actions">
				<Button variant="tertiary" onClick={ closeModal } __next40pxDefaultSize>
					{ __( 'Cancel', 'stedica-crm' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					isBusy={ isDeleting }
					disabled={ isDeleting }
					onClick={ confirm }
					__next40pxDefaultSize
				>
					{ __( 'Delete', 'stedica-crm' ) }
				</Button>
			</div>
		</div>
	);
}
