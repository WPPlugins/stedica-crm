/**
 * A record's timeline: a composer to log notes, calls, meetings and emails, and the history
 * newest first, with the CRM's own events written as sentences.
 */
import { Button, Spinner, TextareaControl, TextControl } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Icon, backup, calendar, cart, check, close, commentContent, connection, envelope, formatListBullets, help, institution, key, lock, page, people, plus, postComments, receipt, repeat, starFilled, tag as tagIcon, upload, home } from '@wordpress/icons';

import { list, normalizeError, post, request } from '../api';
import { consentPurposes } from '../consent';
import { timelineType } from '../extensions';
import data from '../data';
import { formatMoney } from '../money';
import { notify } from '../notices';
import { ownersResource, useStages } from '../resources';
import { listSeparator, timeAgo } from '../i18n';

const TYPES = () => [
	{ value: 'note', label: __( 'Note', 'stedica-crm' ) },
	{ value: 'call', label: __( 'Call', 'stedica-crm' ) },
	{ value: 'meeting', label: __( 'Meeting', 'stedica-crm' ) },
	{ value: 'email', label: __( 'Email', 'stedica-crm' ) },
];

const ICONS = {
	note: commentContent,
	call: postComments,
	meeting: people,
	email: page,
	task_completed: check,
	won: starFilled,
	lost: close,
	reopened: backup,
	tag_added: tagIcon,
	tag_removed: tagIcon,
	created: plus,
	consent: lock,
	score_qualified: starFilled,
	form_submitted: upload,
	order_placed: cart,
	order_refunded: cart,
	order_cancelled: cart,
	cart_abandoned: cart,
	cart_recovered: cart,
	email_clicked: envelope,
	email_unsubscribed: envelope,
	email_bounced: envelope,
	email_complained: envelope,
	email_confirmed: envelope,
	automation_started: connection,
	automation_finished: connection,
	automation_stopped: connection,
	document: receipt,
	portal: home,
	course: institution,
	membership: key,
	subscription: repeat,
	booking: calendar,
	ticket: help,
	survey: formatListBullets,
};

/**
 * Timeline types written by integrations with other plugins.
 */
const FAMILIES = [ 'course', 'membership', 'subscription', 'booking', 'ticket', 'survey' ];

/**
 * A stored UTC time ("2026-11-04 15:00:00") in the site's date and time format.
 *
 * @param {string} utc Time in UTC.
 * @return {string} Text, or an empty string.
 */
function when( utc ) {
	if ( ! utc ) {
		return '';
	}
	return dateI18n( getSettings().formats.datetime, `${ String( utc ).replace( ' ', 'T' ) }Z` );
}

/**
 * An event from another plugin (a course, membership, subscription, booking, support ticket
 * or survey) as a sentence. The subject is the course, plan, service, ticket or survey name.
 *
 * @param {string} name Subject.
 * @param {Object} meta Event and its details.
 * @return {string} Text.
 */
function describeIntegration( name, meta ) {
	switch ( meta.event ) {
		case 'course_enrolled':
			/* translators: %s: course name. */
			return sprintf( __( 'Enrolled in the course “%s”', 'stedica-crm' ), name );
		case 'course_completed':
			/* translators: %s: course name. */
			return sprintf( __( 'Completed the course “%s”', 'stedica-crm' ), name );
		case 'course_left':
			/* translators: %s: course name. */
			return sprintf( __( 'Left the course “%s”', 'stedica-crm' ), name );
		case 'quiz_finished':
			if ( meta.passed === true || meta.passed === 1 || meta.passed === '1' ) {
				/* translators: %s: quiz name. */
				return sprintf( __( 'Passed the quiz “%s”', 'stedica-crm' ), name );
			}
			if ( meta.passed === false || meta.passed === 0 || meta.passed === '0' || meta.passed === '' ) {
				/* translators: %s: quiz name. */
				return sprintf( __( 'Did not pass the quiz “%s”', 'stedica-crm' ), name );
			}
			/* translators: %s: quiz name. */
			return sprintf( __( 'Finished the quiz “%s”', 'stedica-crm' ), name );
		case 'certificate_earned':
			/* translators: %s: certificate or course name. */
			return sprintf( __( 'Earned the certificate “%s”', 'stedica-crm' ), name );
		case 'membership_started':
			/* translators: %s: membership plan name. */
			return sprintf( __( 'Joined the membership “%s”', 'stedica-crm' ), name );
		case 'membership_ended':
			if ( meta.status === 'expired' ) {
				/* translators: %s: membership plan name. */
				return sprintf( __( 'The membership “%s” expired', 'stedica-crm' ), name );
			}
			if ( meta.status === 'cancelled' ) {
				/* translators: %s: membership plan name. */
				return sprintf( __( 'Cancelled the membership “%s”', 'stedica-crm' ), name );
			}
			/* translators: %s: membership plan name. */
			return sprintf( __( 'The membership “%s” ended', 'stedica-crm' ), name );
		case 'subscription_started':
			/* translators: %s: subscription or plan name. */
			return sprintf( __( 'Started the subscription “%s”', 'stedica-crm' ), name );
		case 'subscription_renewed':
			/* translators: %s: subscription or plan name. */
			return sprintf( __( 'Renewed the subscription “%s”', 'stedica-crm' ), name );
		case 'subscription_failed':
			/* translators: %s: subscription or plan name. */
			return sprintf( __( 'A renewal payment for “%s” failed', 'stedica-crm' ), name );
		case 'subscription_ended':
			if ( meta.status === 'expired' ) {
				/* translators: %s: subscription or plan name. */
				return sprintf( __( 'The subscription “%s” expired', 'stedica-crm' ), name );
			}
			if ( meta.status === 'cancelled' ) {
				/* translators: %s: subscription or plan name. */
				return sprintf( __( 'Cancelled the subscription “%s”', 'stedica-crm' ), name );
			}
			/* translators: %s: subscription or plan name. */
			return sprintf( __( 'The subscription “%s” ended', 'stedica-crm' ), name );
		case 'booking_made':
			return meta.starts_at
				? /* translators: 1: service or event name, 2: date and time. */ sprintf( __( 'Booked “%1$s” for %2$s', 'stedica-crm' ), name, when( meta.starts_at ) )
				: /* translators: %s: service or event name. */ sprintf( __( 'Booked “%s”', 'stedica-crm' ), name );
		case 'booking_changed':
			return meta.starts_at
				? /* translators: 1: service or event name, 2: date and time. */ sprintf( __( 'Moved the booking “%1$s” to %2$s', 'stedica-crm' ), name, when( meta.starts_at ) )
				: /* translators: %s: service or event name. */ sprintf( __( 'Changed the booking “%s”', 'stedica-crm' ), name );
		case 'booking_cancelled':
			/* translators: %s: service or event name. */
			return sprintf( __( 'Cancelled the booking “%s”', 'stedica-crm' ), name );
		case 'ticket_opened':
			/* translators: %s: support ticket subject. */
			return sprintf( __( 'Opened the support ticket “%s”', 'stedica-crm' ), name );
		case 'ticket_closed':
			/* translators: %s: support ticket subject. */
			return sprintf( __( 'The support ticket “%s” was closed', 'stedica-crm' ), name );
		case 'survey_submitted':
			return meta.result
				? /* translators: 1: survey name, 2: the result the answers led to, such as a recommended plan. */ sprintf( __( 'Answered the survey “%1$s”, result: %2$s', 'stedica-crm' ), name, meta.result )
				: /* translators: %s: survey name. */ sprintf( __( 'Answered the survey “%s”', 'stedica-crm' ), name );
		default:
			return name;
	}
}

/**
 * A client portal event as a sentence.
 *
 * @param {Object} meta Event, and name for files.
 * @return {string} Text.
 */
function describePortal( meta ) {
	switch ( meta.event ) {
		case 'granted':
			return meta.created ? __( 'Given access to the client portal, with a new account', 'stedica-crm' ) : __( 'Given access to the client portal', 'stedica-crm' );
		case 'revoked':
			return __( 'Access to the client portal removed', 'stedica-crm' );
		case 'file_shared':
			/* translators: %s: file name. */
			return sprintf( __( 'Shared the file “%s”', 'stedica-crm' ), meta.name );
		case 'file_downloaded':
			/* translators: %s: file name. */
			return sprintf( __( 'Downloaded the file “%s” from the client portal', 'stedica-crm' ), meta.name );
		case 'profile':
			return __( 'Updated their details in the client portal', 'stedica-crm' );
		case 'export_requested':
			return __( 'Asked for a copy of their data in the client portal', 'stedica-crm' );
		case 'erase_requested':
			return __( 'Asked for their data to be deleted in the client portal', 'stedica-crm' );
		default:
			return __( 'Client portal', 'stedica-crm' );
	}
}

/**
 * A quote or invoice event as a sentence.
 *
 * @param {Object} meta Event, document_id, doc_type, number, total, currency, and amount, name or reason.
 * @return {string} Text.
 */
function describeDocument( meta ) {
	const money = ( value ) => formatMoney( value, meta.currency || undefined );
	const number = meta.number || '';
	if ( meta.doc_type === 'quote' ) {
		switch ( meta.event ) {
			case 'sent':
				/* translators: 1: quote number, 2: its total. */
				return sprintf( __( 'Quote %1$s sent, for %2$s', 'stedica-crm' ), number, money( meta.total ) );
			case 'viewed':
				/* translators: %s: quote number. */
				return sprintf( __( 'Opened quote %s', 'stedica-crm' ), number );
			case 'accepted':
				return meta.name
					? /* translators: 1: quote number, 2: its total, 3: the name the client typed. */ sprintf( __( 'Accepted quote %1$s for %2$s, as %3$s', 'stedica-crm' ), number, money( meta.total ), meta.name )
					: /* translators: 1: quote number, 2: its total. */ sprintf( __( 'Accepted quote %1$s for %2$s', 'stedica-crm' ), number, money( meta.total ) );
			case 'declined':
				return meta.reason
					? /* translators: 1: quote number, 2: the reason the client gave. */ sprintf( __( 'Declined quote %1$s: %2$s', 'stedica-crm' ), number, meta.reason )
					: /* translators: %s: quote number. */ sprintf( __( 'Declined quote %s', 'stedica-crm' ), number );
		}
		/* translators: %s: quote number. */
		return sprintf( __( 'Quote %s', 'stedica-crm' ), number );
	}
	switch ( meta.event ) {
		case 'sent':
			/* translators: 1: invoice number, 2: its total. */
			return sprintf( __( 'Invoice %1$s sent, for %2$s', 'stedica-crm' ), number, money( meta.total ) );
		case 'issued':
			/* translators: 1: invoice number, 2: its total. */
			return sprintf( __( 'Invoice %1$s issued, for %2$s', 'stedica-crm' ), number, money( meta.total ) );
		case 'viewed':
			/* translators: %s: invoice number. */
			return sprintf( __( 'Opened invoice %s', 'stedica-crm' ), number );
		case 'payment':
			/* translators: 1: amount paid, 2: invoice number. */
			return sprintf( __( 'Paid %1$s on invoice %2$s', 'stedica-crm' ), money( meta.amount ), number );
		case 'payment_removed':
			/* translators: %s: invoice number. */
			return sprintf( __( 'A payment was removed from invoice %s', 'stedica-crm' ), number );
		case 'paid':
			/* translators: %s: invoice number. */
			return sprintf( __( 'Invoice %s is paid in full', 'stedica-crm' ), number );
		case 'overdue':
			/* translators: %s: invoice number. */
			return sprintf( __( 'Invoice %s is overdue', 'stedica-crm' ), number );
		case 'voided':
			/* translators: %s: invoice number. */
			return sprintf( __( 'Invoice %s was voided', 'stedica-crm' ), number );
	}
	/* translators: %s: invoice number. */
	return sprintf( __( 'Invoice %s', 'stedica-crm' ), number );
}

/**
 * One activity as a sentence.
 *
 * @param {Object}   activity Activity.
 * @param {Function} stage    Stage key → label.
 * @param {Function} owner    User id → name.
 * @return {string} Text.
 */
export function describe( activity, stage, owner ) {
	const { type, subject, meta } = activity;
	switch ( type ) {
		case 'created':
			if ( meta?.source === 'import' ) {
				return __( 'Added by an import', 'stedica-crm' );
			}
			if ( meta?.source === 'woocommerce' ) {
				return __( 'Added by a store order', 'stedica-crm' );
			}
			if ( meta?.source === 'cart' ) {
				return __( 'Added from a cart left at checkout', 'stedica-crm' );
			}
			if ( meta?.source === 'automation' ) {
				return __( 'Added by an automation', 'stedica-crm' );
			}
			if ( meta?.source === 'webhook' ) {
				return __( 'Added by a webhook', 'stedica-crm' );
			}
			if ( meta?.source === 'user_account' ) {
				return __( 'Added from a WordPress account', 'stedica-crm' );
			}
			if ( data.integrations?.[ meta?.source ] ) {
				/* translators: %s: plugin name, such as LearnDash. */
				return sprintf( __( 'Added by %s', 'stedica-crm' ), data.integrations[ meta.source ] );
			}
			return meta?.source === 'form' ? __( 'Added by a form', 'stedica-crm' ) : __( 'Created', 'stedica-crm' );
		case 'form_submitted':
			/* translators: %s: form name. */
			return sprintf( __( 'Sent the form “%s”', 'stedica-crm' ), subject );
		case 'consent': {
			const purpose = consentPurposes()[ meta?.purpose ] ?? meta?.purpose;
			if ( meta?.status === 'granted' ) {
				/* translators: %s: consent purpose, e.g. Email marketing. */
				return sprintf( __( 'Consent given: %s', 'stedica-crm' ), purpose );
			}
			if ( meta?.status === 'objected' ) {
				/* translators: %s: consent purpose, e.g. Email marketing. */
				return sprintf( __( 'Objected: %s', 'stedica-crm' ), purpose );
			}
			/* translators: %s: consent purpose, e.g. Email marketing. */
			return sprintf( __( 'Consent withdrawn: %s', 'stedica-crm' ), purpose );
		}
		case 'stage_changed':
			if ( meta?.by === 'scoring' ) {
				/* translators: 1: previous stage, 2: new stage. */
				return sprintf( __( 'Scoring moved the stage from %1$s to %2$s', 'stedica-crm' ), stage( meta?.from ), stage( meta?.to ) );
			}
			if ( meta?.by === 'woocommerce' ) {
				/* translators: 1: previous stage, 2: new stage. */
				return sprintf( __( 'A paid order moved the stage from %1$s to %2$s', 'stedica-crm' ), stage( meta?.from ), stage( meta?.to ) );
			}
			if ( meta?.by === 'automation' ) {
				/* translators: 1: previous stage, 2: new stage. */
				return sprintf( __( 'An automation moved the stage from %1$s to %2$s', 'stedica-crm' ), meta?.from_name ?? stage( meta?.from ), meta?.to_name ?? stage( meta?.to ) );
			}
			if ( meta?.by === 'webhook' ) {
				/* translators: 1: previous stage, 2: new stage. */
				return sprintf( __( 'A webhook moved the stage from %1$s to %2$s', 'stedica-crm' ), meta?.from_name ?? stage( meta?.from ), meta?.to_name ?? stage( meta?.to ) );
			}
			// Deals carry the stage names as they were; contacts carry lifecycle keys.
			/* translators: 1: previous stage, 2: new stage. */
			return sprintf( __( 'Stage changed from %1$s to %2$s', 'stedica-crm' ), meta?.from_name ?? stage( meta?.from ), meta?.to_name ?? stage( meta?.to ) );
		case 'score_qualified':
			/* translators: 1: threshold name, 2: grade such as A1. */
			return sprintf( __( 'Reached “%1$s” (grade %2$s)', 'stedica-crm' ), subject, meta?.grade || '—' );
		case 'won':
			return __( 'Marked won', 'stedica-crm' );
		case 'lost':
			/* translators: %s: why the deal was lost. */
			return subject ? sprintf( __( 'Marked lost: %s', 'stedica-crm' ), subject ) : __( 'Marked lost', 'stedica-crm' );
		case 'reopened':
			return __( 'Reopened', 'stedica-crm' );
		case 'owner_changed':
			/* translators: %s: user name. */
			return meta?.to ? sprintf( __( 'Assigned to %s', 'stedica-crm' ), owner( meta.to ) ) : __( 'Unassigned', 'stedica-crm' );
		case 'tag_added':
			/* translators: %s: tag name. */
			return sprintf( __( 'Tagged “%s”', 'stedica-crm' ), subject );
		case 'tag_removed':
			/* translators: %s: tag name. */
			return sprintf( __( 'Tag “%s” removed', 'stedica-crm' ), subject );
		case 'list_subscribed':
			/* translators: %s: list name. */
			return sprintf( __( 'Subscribed to “%s”', 'stedica-crm' ), subject );
		case 'list_unsubscribed':
			/* translators: %s: list name. */
			return sprintf( __( 'Unsubscribed from “%s”', 'stedica-crm' ), subject );
		case 'list_removed':
			/* translators: %s: list name. */
			return sprintf( __( 'Taken off “%s”', 'stedica-crm' ), subject );
		case 'task_completed':
			/* translators: %s: task title. */
			return sprintf( __( 'Completed “%s”', 'stedica-crm' ), subject );
		case 'merged':
			return __( 'A duplicate contact was merged into this one', 'stedica-crm' );
		case 'order_placed':
			return sprintf(
				/* translators: 1: order number, 2: money amount, 3: number of items. */
				_n( 'Bought: order #%1$s, %2$s, %3$d item', 'Bought: order #%1$s, %2$s, %3$d items', meta?.items ?? 0, 'stedica-crm' ),
				subject,
				formatMoney( meta?.total, meta?.currency || undefined ),
				meta?.items ?? 0
			);
		case 'order_refunded':
			/* translators: 1: money amount, 2: order number. */
			return sprintf( __( 'Refunded %1$s on order #%2$s', 'stedica-crm' ), formatMoney( meta?.amount, meta?.currency || undefined ), subject );
		case 'order_cancelled':
			/* translators: %s: order number. */
			return sprintf( __( 'Order #%s was cancelled', 'stedica-crm' ), subject );
		case 'cart_abandoned':
			return sprintf(
				/* translators: 1: money amount, 2: number of items. */
				_n( 'Left the checkout with a cart of %1$s, %2$d item', 'Left the checkout with a cart of %1$s, %2$d items', meta?.items ?? 0, 'stedica-crm' ),
				formatMoney( meta?.total, meta?.currency || undefined ),
				meta?.items ?? 0
			);
		case 'cart_recovered':
			return __( 'Came back and bought the cart they had left', 'stedica-crm' );
		case 'email':
			/* translators: %s: email subject. */
			if ( meta?.mailbox !== undefined ) {
				return meta.direction === 'out'
					? /* translators: %s: email subject. */ sprintf( __( 'Email sent: %s', 'stedica-crm' ), subject )
					: /* translators: %s: email subject. */ sprintf( __( 'Email received: %s', 'stedica-crm' ), subject );
			}
			return meta?.sent ? sprintf( __( 'Email sent: %s', 'stedica-crm' ), subject ) : __( 'Email', 'stedica-crm' );
		case 'email_clicked':
			/* translators: %s: campaign or email name. */
			return subject ? sprintf( __( 'Clicked a link in “%s”', 'stedica-crm' ), subject ) : __( 'Clicked a link in an email', 'stedica-crm' );
		case 'email_unsubscribed':
			/* translators: %s: campaign or email name. */
			return subject ? sprintf( __( 'Unsubscribed from marketing email, from “%s”', 'stedica-crm' ), subject ) : __( 'Unsubscribed from marketing email', 'stedica-crm' );
		case 'email_bounced':
			if ( meta?.blocked ) {
				/* translators: %s: campaign or email name. */
				return subject ? sprintf( __( '“%s” was not delivered: the receiving server refused it. The address can still be emailed.', 'stedica-crm' ), subject ) : __( 'An email was not delivered: the receiving server refused it. The address can still be emailed.', 'stedica-crm' );
			}
			/* translators: %s: campaign or email name. */
			return subject ? sprintf( __( '“%s” bounced; the address is on the do-not-email list', 'stedica-crm' ), subject ) : __( 'An email bounced; the address is on the do-not-email list', 'stedica-crm' );
		case 'email_complained':
			/* translators: %s: campaign or email name. */
			return subject ? sprintf( __( 'Marked “%s” as spam', 'stedica-crm' ), subject ) : __( 'Marked an email as spam', 'stedica-crm' );
		case 'email_confirmed':
			/* translators: %s: list name. */
			return sprintf( __( 'Confirmed the subscription to “%s”', 'stedica-crm' ), subject );
		case 'automation_started':
			/* translators: %s: automation name. */
			return sprintf( __( 'Started the automation “%s”', 'stedica-crm' ), subject );
		case 'automation_finished':
			/* translators: %s: automation name. */
			return sprintf( __( 'Finished the automation “%s”', 'stedica-crm' ), subject );
		case 'document':
			return describeDocument( meta ?? {} );
		case 'portal':
			return describePortal( meta ?? {} );
		case 'course':
		case 'membership':
		case 'subscription':
		case 'booking':
		case 'ticket':
		case 'survey':
			return describeIntegration( subject, meta ?? {} );
		case 'automation_stopped':
			if ( meta?.reason === 'removed' ) {
				/* translators: %s: automation name. */
				return sprintf( __( 'Taken out of the automation “%s”', 'stedica-crm' ), subject );
			}
			/* translators: %s: automation name. */
			return sprintf( __( 'Left the automation “%s” before the end', 'stedica-crm' ), subject );
		default: {
			const registered = timelineType( type );
			if ( registered ) {
				try {
					return registered.describe( activity );
				} catch ( error ) {
					// eslint-disable-next-line no-console
					console.error( `Stedica CRM: the timeline type “${ type }” failed.`, error );
				}
			}
			return TYPES().find( ( t ) => t.value === type )?.label ?? type;
		}
	}
}

function Composer( { path, onLogged } ) {
	const [ type, setType ] = useState( 'note' );
	const [ body, setBody ] = useState( '' );
	const [ saving, setSaving ] = useState( false );

	async function save() {
		setSaving( true );
		try {
			await post( path, { type, body } );
			setBody( '' );
			onLogged();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		} finally {
			setSaving( false );
		}
	}

	return (
		<div className="scrm-composer">
			<div className="scrm-segmented" role="radiogroup" aria-label={ __( 'What to log', 'stedica-crm' ) }>
				{ TYPES().map( ( option ) => (
					<button
						key={ option.value }
						type="button"
						role="radio"
						aria-checked={ type === option.value }
						className={ type === option.value ? 'is-active' : '' }
						onClick={ () => setType( option.value ) }
					>
						{ option.label }
					</button>
				) ) }
			</div>
			<TextareaControl
				label={ __( 'Details', 'stedica-crm' ) }
				hideLabelFromVision
				placeholder={ __( 'What happened?', 'stedica-crm' ) }
				value={ body }
				onChange={ setBody }
				rows={ 3 }
				__nextHasNoMarginBottom
			/>
			<div className="scrm-form__actions">
				<Button variant="primary" onClick={ save } isBusy={ saving } disabled={ saving || ! body.trim() } __next40pxDefaultSize>
					{ __( 'Log it', 'stedica-crm' ) }
				</Button>
			</div>
		</div>
	);
}

// Longer bodies (a logged email) show their start until opened.
const LONG_BODY = 600;

function Entry( { activity, stage, owner, onChanged } ) {
	const [ editing, setEditing ] = useState( false );
	const [ body, setBody ] = useState( activity.body || '' );
	const [ expanded, setExpanded ] = useState( false );
	// A sent or received email is a record of what went out or came in, so it cannot be edited.
	const logged = activity.meta?.mailbox !== undefined;
	const manual = [ 'note', 'call', 'meeting', 'email' ].includes( activity.type ) && ! activity.meta?.sent && ! logged;
	const long = ( activity.body || '' ).length > LONG_BODY;

	async function save() {
		try {
			await request( `/activities/${ activity.id }`, { method: 'PATCH', data: { body, version: activity.version } } );
			setEditing( false );
			onChanged();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	async function remove() {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Delete this entry?', 'stedica-crm' ) ) ) {
			return;
		}
		try {
			await request( `/activities/${ activity.id }`, { method: 'DELETE' } );
			onChanged();
		} catch ( rejection ) {
			notify( ( await normalizeError( rejection ) ).message );
		}
	}

	return (
		<li className={ `scrm-entry scrm-entry--${ manual ? 'manual' : 'system' }` }>
			<span className="scrm-entry__icon" aria-hidden="true">
				<Icon icon={ ICONS[ activity.type ] || timelineType( activity.type )?.icon || backup } size={ 20 } />
			</span>
			<div className="scrm-entry__main">
				<div className="scrm-entry__head">
					<strong>{ describe( activity, stage, owner ) }</strong>
					<time
						dateTime={ activity.occurred_at }
						title={ dateI18n( getSettings().formats.datetime, activity.occurred_at ) }
					>
						{ timeAgo( activity.occurred_at ) }
					</time>
				</div>
				{ activity.user_name && <span className="scrm-entry__who">{ activity.user_name }</span> }
				{ logged && ! activity.user_name && activity.meta.from && <span className="scrm-entry__who">{ activity.meta.from }</span> }
				{ logged && activity.meta.reply_to > 0 && <span className="scrm-chip">{ __( 'Reply', 'stedica-crm' ) }</span> }
				{ logged && activity.meta.attachments?.length > 0 && (
					<span className="scrm-entry__who">
						{ /* translators: %s: list of file names. */ sprintf( __( 'Attachments: %s', 'stedica-crm' ), activity.meta.attachments.join( listSeparator() ) ) }
					</span>
				) }
				{ FAMILIES.includes( activity.type ) && data.integrations?.[ activity.meta?.plugin ] && <span className="scrm-entry__who">{ data.integrations[ activity.meta.plugin ] }</span> }
				{ activity.meta?.ai === 'drafted' && <span className="scrm-chip">{ __( 'Drafted with AI', 'stedica-crm' ) }</span> }
				{ activity.meta?.document_id > 0 && (
					<a className="scrm-entry__link" href={ `#/documents/${ activity.meta.document_id }` }>
						{ activity.meta.doc_type === 'invoice' ? __( 'Open the invoice', 'stedica-crm' ) : __( 'Open the quote', 'stedica-crm' ) }
					</a>
				) }
				{ activity.type === 'form_submitted' && activity.meta?.entry_url && (
					<a className="scrm-entry__link" href={ activity.meta.entry_url }>
						{ __( 'Open the entry', 'stedica-crm' ) }
					</a>
				) }
				{ editing ? (
					<>
						<TextareaControl label={ __( 'Details', 'stedica-crm' ) } hideLabelFromVision value={ body } onChange={ setBody } rows={ 3 } __nextHasNoMarginBottom />
						<div className="scrm-form__actions">
							<Button variant="tertiary" onClick={ () => setEditing( false ) }>{ __( 'Cancel', 'stedica-crm' ) }</Button>
							<Button variant="primary" onClick={ save }>{ __( 'Save', 'stedica-crm' ) }</Button>
						</div>
					</>
				) : (
					activity.body && (
						<>
							<p className="scrm-entry__body">{ long && ! expanded ? `${ activity.body.slice( 0, LONG_BODY ).trimEnd() }…` : activity.body }</p>
							{ long && (
								<Button variant="link" onClick={ () => setExpanded( ! expanded ) } aria-expanded={ expanded }>
									{ expanded ? __( 'Show less', 'stedica-crm' ) : __( 'Show more', 'stedica-crm' ) }
								</Button>
							) }
						</>
					)
				) }
				{ ( activity.can_edit || activity.can_delete ) && ! editing && (
					<div className="scrm-entry__actions">
						{ activity.can_edit && <Button variant="link" onClick={ () => setEditing( true ) }>{ __( 'Edit', 'stedica-crm' ) }</Button> }
						{ activity.can_delete && <Button variant="link" isDestructive onClick={ remove }>{ __( 'Delete', 'stedica-crm' ) }</Button> }
					</div>
				) }
			</div>
		</li>
	);
}

export default function Timeline( { parent, id, reloadKey = 0, canLog } ) {
	const stages = useStages();
	const owners = ownersResource.use();
	const [ state, setState ] = useState( { items: [], total: 0, page: 1, loading: true } );
	const [ version, setVersion ] = useState( 0 );
	const path = `/${ parent }/${ id }/activities`;

	const load = useCallback(
		( page ) =>
			list( `${ parent }/${ id }/activities`, { page, per_page: 30 } ).then( ( result ) =>
				setState( ( previous ) => ( {
					items: page === 1 ? result.items : [ ...previous.items, ...result.items ],
					total: result.totalItems,
					page,
					loading: false,
				} ) )
			),
		[ parent, id ]
	);

	useEffect( () => {
		setState( ( previous ) => ( { ...previous, loading: true } ) );
		load( 1 ).catch( () => setState( ( previous ) => ( { ...previous, loading: false } ) ) );
	}, [ load, reloadKey, version ] );

	const stage = ( key ) => stages.find( ( s ) => s.value === key )?.label ?? key ?? '—';
	const owner = ( userId ) => owners.find( ( o ) => o.id === Number( userId ) )?.name ?? `#${ userId }`;
	const refresh = () => setVersion( ( v ) => v + 1 );

	return (
		<section className="scrm-timeline" aria-label={ __( 'Timeline', 'stedica-crm' ) }>
			{ canLog && <Composer path={ path } onLogged={ refresh } /> }
			{ state.loading && ! state.items.length ? (
				<Spinner />
			) : (
				<ol className="scrm-entries">
					{ state.items.map( ( activity ) => (
						<Entry key={ activity.id } activity={ activity } stage={ stage } owner={ owner } onChanged={ refresh } />
					) ) }
				</ol>
			) }
			{ state.items.length < state.total && (
				<Button variant="secondary" onClick={ () => load( state.page + 1 ) } __next40pxDefaultSize>
					{ __( 'Show older', 'stedica-crm' ) }
				</Button>
			) }
		</section>
	);
}
