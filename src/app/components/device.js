/**
 * "This device" in the installable app: the offline copy, push reminders and changes waiting
 * to be sent; and the banner shown while offline or while changes wait.
 */
import { Button, CheckboxControl, Modal, Notice, SelectControl, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { normalizeError, post, request } from '../api';
import data, { can } from '../data';
import { timeAgo } from '../i18n';
import { notify } from '../notices';
import { currentSubscription, discard, forgetDevice, isApp, pushSupported, replay, setOffline, subscribePush, unsubscribePush, useDevice } from '../offline';

const LEADS = () => [
	{ value: '0', label: __( 'At the due time', 'stedica-crm' ) },
	{ value: '15', label: __( '15 minutes before', 'stedica-crm' ) },
	{ value: '60', label: __( '1 hour before', 'stedica-crm' ) },
];

/**
 * What a queued change is, in words.
 *
 * @param {Object} item Queued change.
 * @return {string} Label.
 */
function changeLabel( item ) {
	if ( /\/activities$/.test( item.path ) ) {
		return __( 'Timeline entry', 'stedica-crm' );
	}
	if ( item.path.startsWith( '/tasks' ) ) {
		return item.path === '/tasks' ? __( 'New task', 'stedica-crm' ) : __( 'Task change', 'stedica-crm' );
	}
	return __( 'Contact change', 'stedica-crm' );
}

/**
 * Push reminders on this device.
 */
function Reminders() {
	const [ state, setState ] = useState( null );
	const [ subscribed, setSubscribed ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		Promise.all( [ request( '/push' ), currentSubscription().catch( () => null ) ] )
			.then( ( [ payload, subscription ] ) => {
				setState( payload );
				setSubscribed( !! subscription && payload.devices.some( ( device ) => device.endpoint === subscription.endpoint ) );
			} )
			.catch( async ( failure ) => setError( ( await normalizeError( failure ) ).message ) );
	}, [] );

	if ( ! data.push ) {
		return (
			<p className="scrm-muted">
				{ can( 'settings' ) ? __( 'Push reminders are off for this site. Turn them on under Settings, General.', 'stedica-crm' ) : __( 'Push reminders are off for this site. An admin can turn them on.', 'stedica-crm' ) }
			</p>
		);
	}
	if ( ! pushSupported() ) {
		return <p className="scrm-muted">{ __( 'This browser cannot show reminders. On an iPhone or iPad, add the app to your Home Screen first, then open it from there.', 'stedica-crm' ) }</p>;
	}
	if ( ! state ) {
		return error ? <p role="alert">{ error }</p> : <Spinner />;
	}

	async function toggle( on ) {
		setBusy( true );
		setError( null );
		try {
			if ( on ) {
				const permission = await window.Notification.requestPermission();
				if ( permission !== 'granted' ) {
					throw new Error( __( 'Notifications are blocked for this site in your browser’s settings.', 'stedica-crm' ) );
				}
				setState( await subscribePush( state.public_key ) );
			} else {
				setState( await unsubscribePush() );
			}
			setSubscribed( on );
		} catch ( failure ) {
			setError( failure?.message || ( await normalizeError( failure ) ).message );
		} finally {
			setBusy( false );
		}
	}

	async function lead( value ) {
		try {
			setState( await post( '/push', { lead: Number( value ) } ) );
		} catch ( failure ) {
			notify( ( await normalizeError( failure ) ).message );
		}
	}

	async function test() {
		try {
			const result = await post( '/push/test' );
			notify( result.sent > 0 ? __( 'Test sent. It should appear in a moment.', 'stedica-crm' ) : __( 'The test could not be delivered. Turn reminders off and on again.', 'stedica-crm' ) );
		} catch ( failure ) {
			notify( ( await normalizeError( failure ) ).message );
		}
	}

	return (
		<>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<CheckboxControl
				label={ __( 'Remind me of my tasks on this device', 'stedica-crm' ) }
				help={ __( 'Notifications show the task’s title. They are encrypted on the way, so your browser’s push service cannot read them.', 'stedica-crm' ) }
				checked={ subscribed }
				disabled={ busy }
				onChange={ toggle }
				__nextHasNoMarginBottom
			/>
			<SelectControl label={ __( 'When', 'stedica-crm' ) } value={ String( state.lead ) } options={ LEADS() } onChange={ lead } __next40pxDefaultSize __nextHasNoMarginBottom />
			{ subscribed && (
				<Button variant="secondary" size="compact" onClick={ test }>
					{ __( 'Send a test', 'stedica-crm' ) }
				</Button>
			) }
			{ state.devices.length > 0 && (
				<p className="scrm-hint">
					{ /* translators: %d: number of devices. */ sprintf( _n( 'Reminders go to %d device.', 'Reminders go to %d devices.', state.devices.length, 'stedica-crm' ), state.devices.length ) }
				</p>
			) }
		</>
	);
}

/**
 * The "This device" panel.
 *
 * @param {Object}   props
 * @param {Function} props.onClose Closes it.
 */
function DevicePanel( { onClose } ) {
	const device = useDevice();
	return (
		<Modal title={ __( 'This device', 'stedica-crm' ) } onRequestClose={ onClose } size="medium">
			<div className="scrm-device">
				<section>
					<h2 className="scrm-card__title">{ __( 'Offline', 'stedica-crm' ) }</h2>
					<CheckboxControl
						label={ __( 'Keep a copy on this device', 'stedica-crm' ) }
						help={ __( 'What you open is saved on this device, so you can read it without a connection. Notes, tasks and contact changes made offline are sent when you are back online. Do not turn this on for a shared device: the copy stays until you turn this off or log out, or for 7 days.', 'stedica-crm' ) }
						checked={ device.offline }
						onChange={ ( on ) => setOffline( on ) }
						__nextHasNoMarginBottom
					/>
				</section>
				<section>
					<h2 className="scrm-card__title">{ __( 'Reminders', 'stedica-crm' ) }</h2>
					<Reminders />
				</section>
				{ device.items.length > 0 && (
					<section>
						<h2 className="scrm-card__title">{ __( 'Waiting to be sent', 'stedica-crm' ) }</h2>
						<ul className="scrm-device__queue">
							{ device.items.map( ( item ) => (
								<li key={ item.id }>
									<span>
										<strong>{ changeLabel( item ) }</strong> <span className="scrm-muted">{ timeAgo( item.created ) }</span>
										{ item.error && <span className="scrm-device__error">{ item.error }</span> }
									</span>
									<Button variant="tertiary" size="compact" isDestructive onClick={ () => discard( item.id ) }>
										{ __( 'Discard', 'stedica-crm' ) }
									</Button>
								</li>
							) ) }
						</ul>
						<Button variant="secondary" onClick={ () => replay() } disabled={ ! device.online } __next40pxDefaultSize>
							{ __( 'Send now', 'stedica-crm' ) }
						</Button>
					</section>
				) }
			</div>
		</Modal>
	);
}

/**
 * The header button that opens the panel, in the installable app only.
 */
export function DeviceButton() {
	const [ open, setOpen ] = useState( false );
	if ( ! isApp() ) {
		return null;
	}
	return (
		<>
			<Button variant="link" onClick={ () => setOpen( true ) }>
				{ __( 'This device', 'stedica-crm' ) }
			</Button>
			{ open && <DevicePanel onClose={ () => setOpen( false ) } /> }
		</>
	);
}

/**
 * Shown while offline, or while changes wait to be sent.
 */
export function DeviceBanner() {
	const device = useDevice();
	if ( ! isApp() ) {
		return null;
	}
	const waiting = device.items.filter( ( item ) => ! item.error ).length;
	const refused = device.items.length - waiting;
	if ( device.online && ! device.items.length ) {
		return null;
	}
	let text;
	if ( ! device.online ) {
		text = device.offline ? __( 'You are offline. You are seeing the copy saved on this device; changes are kept and sent when you are back online.', 'stedica-crm' ) : __( 'You are offline. Turn on the offline copy under This device to keep working without a connection.', 'stedica-crm' );
	} else if ( refused > 0 ) {
		/* translators: %d: number of changes. */
		text = sprintf( _n( '%d change made offline could not be saved. Open This device to see why.', '%d changes made offline could not be saved. Open This device to see why.', refused, 'stedica-crm' ), refused );
	} else {
		/* translators: %d: number of changes. */
		text = sprintf( _n( 'Sending %d change made offline…', 'Sending %d changes made offline…', waiting, 'stedica-crm' ), waiting );
	}
	return (
		<Notice className="scrm-device-banner" status={ ! device.online || refused ? 'warning' : 'info' } isDismissible={ false }>
			{ text }
			{ ! device.online && waiting > 0 && (
				<>
					{ ' ' }
					{ /* translators: %d: number of changes. */ sprintf( _n( '%d change waiting.', '%d changes waiting.', waiting, 'stedica-crm' ), waiting ) }
				</>
			) }
		</Notice>
	);
}

/**
 * Logs out after dropping this device's copy and queue, warning first when changes still
 * wait to be sent.
 *
 * @param {Event}    event      Click.
 * @param {Object[]} items      Queued changes.
 */
export async function logOut( event, items ) {
	event.preventDefault();
	const href = event.currentTarget.href;
	const waiting = items.filter( ( item ) => ! item.error ).length;
	// eslint-disable-next-line no-alert
	if ( waiting > 0 && ! window.confirm( sprintf( /* translators: %d: number of changes. */ _n( '%d change made offline has not been sent yet and will be lost. Log out anyway?', '%d changes made offline have not been sent yet and will be lost. Log out anyway?', waiting, 'stedica-crm' ), waiting ) ) ) {
		return;
	}
	await forgetDevice();
	window.location.href = href;
}
