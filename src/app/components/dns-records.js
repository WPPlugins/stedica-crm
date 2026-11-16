/**
 * The result of a DNS check of a sending address: SPF, DKIM and DMARC, and what to add or
 * change for any that needs it. Extensions reach it as stedicaCRM.components.DnsRecords.
 */
import { Button, ClipboardButton } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

import { notify } from '../notices';

const ICONS = { ok: '✓', missing: '!', wrong: '!', unknown: '?' };
const NAMES = { spf: 'SPF', dkim: 'DKIM', dmarc: 'DMARC' };

function Field( { label, value } ) {
	return (
		<>
			<dt>{ label }</dt>
			<dd>
				<code>{ value }</code>
			</dd>
			<ClipboardButton
				className="scrm-dns__copy"
				variant="tertiary"
				size="small"
				text={ value }
				onCopy={ () => notify( __( 'Copied.', 'stedica-crm' ) ) }
			>
				{ __( 'Copy', 'stedica-crm' ) }
			</ClipboardButton>
		</>
	);
}

function Record( { record } ) {
	return (
		<li className={ `scrm-dns__record is-${ record.status }` }>
			<span className="scrm-dns__icon" aria-hidden="true">
				{ ICONS[ record.status ] }
			</span>
			<strong>{ NAMES[ record.key ] }</strong> { record.message }
			{ record.help && <p className="scrm-dns__help">{ record.help }</p> }
			{ record.status !== 'ok' && ( record.host || record.found ) && (
				<dl className="scrm-dns__fields">
					{ record.type && (
						<>
							<dt>{ __( 'Type', 'stedica-crm' ) }</dt>
							<dd className="scrm-dns__wide">
								<code>{ record.type }</code>
							</dd>
						</>
					) }
					{ record.host && <Field label={ __( 'Name', 'stedica-crm' ) } value={ record.host } /> }
					{ record.value && <Field label={ __( 'Value', 'stedica-crm' ) } value={ record.value } /> }
					{ record.found && (
						<>
							<dt>{ __( 'There now', 'stedica-crm' ) }</dt>
							<dd className="scrm-dns__wide">
								<code>{ record.found }</code>
							</dd>
						</>
					) }
				</dl>
			) }
		</li>
	);
}

export default function DnsRecords( { check, checking, onCheck } ) {
	if ( ! check || ! check.domain ) {
		return null;
	}
	const toFix = check.records.some( ( record ) => record.status === 'missing' || record.status === 'wrong' );
	return (
		<div className="scrm-dns">
			{ check.shared && <p>{ check.note }</p> }
			{ toFix && (
				<p>
					{ sprintf(
						/* translators: %s: domain name. */
						__( 'Make these changes where the DNS for %s is managed, usually your domain registrar or host. Some DNS panels add the domain themselves: there, enter only the part of the name before it, or @ for the domain itself. Changes can take from a few minutes to a day to show.', 'stedica-crm' ),
						check.domain
					) }
				</p>
			) }
			{ check.records.length > 0 && (
				<ul className="scrm-dns__list">
					{ check.records.map( ( record ) => (
						<Record key={ record.key } record={ record } />
					) ) }
				</ul>
			) }
			{ ! check.shared && (
				<Button variant="secondary" onClick={ onCheck } isBusy={ checking } disabled={ checking } __next40pxDefaultSize>
					{ __( 'Check again', 'stedica-crm' ) }
				</Button>
			) }
		</div>
	);
}
