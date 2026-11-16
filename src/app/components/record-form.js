/**
 * Create or edit one record in a modal, built on DataForm.
 *
 * Saving an existing record sends only the changed fields plus the version it was loaded
 * at. If someone else saved in between, the server answers 409 with their version; the
 * form then shows it and keeps the user's own edits on top, so nothing typed is lost.
 */
import { Button, Modal, Notice } from '@wordpress/components';
import { DataForm } from '@wordpress/dataviews/wp';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { create, normalizeError, update } from '../api';
import { mergeEdits } from '../custom-fields';

export default function RecordForm( {
	resource,
	title,
	record,
	defaults = {},
	fields,
	formFields,
	onClose,
	onSaved,
} ) {
	const [ base, setBase ] = useState( record );
	const [ edits, setEdits ] = useState( {} );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ conflict, setConflict ] = useState( false );

	const start = base || defaults;
	const data = { ...start, ...edits, fields: { ...( start.fields || {} ), ...( edits.fields || {} ) } };
	const hasEdits = Object.keys( edits ).length > 0;

	async function save( event ) {
		event.preventDefault();
		setIsSaving( true );
		setError( null );
		try {
			const saved = base
				? await update( resource, base.id, { ...edits, version: base.version } )
				: await create( resource, mergeEdits( defaults, edits ) );
			onSaved( saved );
		} catch ( rejection ) {
			const failure = await normalizeError( rejection );
			if ( failure.code === 'stedica_crm_conflict' && failure.data.current ) {
				setBase( failure.data.current );
				setConflict( true );
			} else {
				setError( failure.message );
			}
		} finally {
			setIsSaving( false );
		}
	}

	return (
		<Modal title={ title } onRequestClose={ onClose } size="medium">
			<form className="scrm-form" onSubmit={ save } noValidate>
				{ conflict && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'Someone else changed this record while you were editing it. The form now shows their version with your changes on top. Check it, then save again.',
							'stedica-crm'
						) }
					</Notice>
				) }
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<DataForm
					data={ data }
					fields={ fields }
					form={ { layout: { type: 'regular' }, fields: formFields } }
					onChange={ ( changes ) => setEdits( ( previous ) => mergeEdits( previous, changes ) ) }
				/>
				<div className="scrm-form__actions">
					<Button variant="tertiary" onClick={ onClose } __next40pxDefaultSize>
						{ __( 'Cancel', 'stedica-crm' ) }
					</Button>
					<Button
						variant="primary"
						type="submit"
						isBusy={ isSaving }
						disabled={ isSaving || ( base && ! hasEdits ) }
						__next40pxDefaultSize
					>
						{ base ? __( 'Save changes', 'stedica-crm' ) : __( 'Create', 'stedica-crm' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}
