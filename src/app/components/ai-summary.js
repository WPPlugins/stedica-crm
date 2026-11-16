/**
 * A short AI summary of a contact, company or deal, written only when someone asks for it.
 * Shown while AI assist is on.
 */
import { Button, Spinner } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { normalizeError, post } from '../api';
import data from '../data';

/**
 * @param {Object} props
 * @param {string} props.type contacts, companies or deals.
 * @param {number} props.id   Record.
 */
export default function AiSummary( { type, id } ) {
	const [ summary, setSummary ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );

	if ( ! data.ai ) {
		return null;
	}

	async function summarise() {
		setBusy( true );
		setError( null );
		try {
			setSummary( ( await post( '/ai/summary', { type, id } ) ).summary );
		} catch ( failure ) {
			setError( ( await normalizeError( failure ) ).message );
		} finally {
			setBusy( false );
		}
	}

	return (
		<section className="scrm-card scrm-ai-summary">
			<div className="scrm-card__head">
				<h2 className="scrm-card__title">{ __( 'Summary', 'stedica-crm' ) }</h2>
				<Button variant="secondary" size="compact" onClick={ summarise } isBusy={ busy } disabled={ busy }>
					{ summary ? __( 'Summarise again', 'stedica-crm' ) : __( 'Summarise', 'stedica-crm' ) }
				</Button>
			</div>
			{ busy && ! summary && <Spinner /> }
			{ error && <p role="alert">{ error }</p> }
			{ summary ? (
				<>
					<p className="scrm-ai-summary__text">{ summary }</p>
					<p className="scrm-hint">{ __( 'Written by AI from this record. Check it before you rely on it.', 'stedica-crm' ) }</p>
				</>
			) : (
				! busy && ! error && <p className="scrm-muted">{ __( 'A short AI summary of this record and its recent history. Nothing is sent until you ask.', 'stedica-crm' ) }</p>
			) }
		</section>
	);
}
