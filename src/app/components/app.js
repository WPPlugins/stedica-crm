/**
 * The app frame: navigation, header and the active screen.
 */
import { Button, Spinner } from '@wordpress/components';
import { Component, Suspense } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import data from '../data';
import { Notices } from '../notices';
import { getScreens, useScreensRevision } from '../registry';
import { useRoute } from '../router';
import { useDevice } from '../offline';
import Avatar from './avatar';
import { DeviceBanner, DeviceButton, logOut } from './device';
import ManualButton from './manual';
import SetupReturn from './setup-return';
import Nav from './nav';

/* global __webpack_hash__ */
/**
 * This build of the app. After a plugin update, a page opened earlier still runs the old
 * build, whose screen files are gone. The hash comes from the build itself, so it holds even
 * when an optimisation plugin renames app.js.
 *
 * @return {string} Build key.
 */
function buildKey() {
	try {
		return String( __webpack_hash__ );
	} catch {
		return String( data.version || '' );
	}
}

/**
 * Whether an error means a screen file could not be loaded (a plugin update or the network).
 *
 * @param {Error} error Error.
 * @return {boolean} Whether it is a load failure.
 */
function isLoadFailure( error ) {
	return 'ChunkLoadError' === error?.name || 'CSS_CHUNK_LOAD_FAILED' === error?.code || /Loading (CSS )?chunk/i.test( String( error?.message || '' ) );
}

/**
 * Keeps one failing screen from blanking the whole app, and recovers from an update.
 */
class ScreenBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { failed: false, loadFailure: false };
	}

	static getDerivedStateFromError( error ) {
		return { failed: true, loadFailure: isLoadFailure( error ) };
	}

	componentDidCatch( error ) {
		if ( ! isLoadFailure( error ) ) {
			return;
		}
		// Reload once per build: a page left open across several updates recovers every time,
		// while a build that truly lacks a file shows the message instead of reloading forever.
		try {
			const key = buildKey();
			if ( window.sessionStorage.getItem( 'scrmChunkReload' ) !== key ) {
				window.sessionStorage.setItem( 'scrmChunkReload', key );
				window.location.reload();
			}
		} catch {
			// Storage blocked: leave the choice to the person.
		}
	}

	componentDidUpdate( previous ) {
		if ( previous.screenId !== this.props.screenId && this.state.failed ) {
			this.setState( { failed: false, loadFailure: false } );
		}
	}

	render() {
		if ( this.state.failed ) {
			return (
				<div className="scrm-failure" role="alert">
					<h2 className="scrm-failure__title">
						{ this.state.loadFailure ? __( 'Stedica CRM was updated', 'stedica-crm' ) : __( 'This screen could not be shown', 'stedica-crm' ) }
					</h2>
					<p>
						{ this.state.loadFailure
							? __( 'This page still runs the previous version. Reload it to continue: nothing you saved is lost.', 'stedica-crm' )
							: __( 'Something went wrong while showing this screen. Reload the page to try again, or go back to Today.', 'stedica-crm' ) }
					</p>
					<div className="scrm-failure__actions">
						<Button variant="primary" onClick={ () => window.location.reload() } __next40pxDefaultSize>
							{ __( 'Reload the page', 'stedica-crm' ) }
						</Button>
						<Button variant="secondary" href="#/today" __next40pxDefaultSize>
							{ __( 'Go to Today', 'stedica-crm' ) }
						</Button>
					</div>
				</div>
			);
		}
		return this.props.children;
	}
}

/**
 * The registered screen for a path: the one with the longest matching base.
 *
 * @param {Object[]} screens Screens.
 * @param {string}   path    Route path.
 * @return {Object|undefined} Screen.
 */
function screenFor( screens, path ) {
	return screens
		.filter( ( screen ) => path === screen.path || path.startsWith( `${ screen.path }/` ) )
		.sort( ( a, b ) => b.path.length - a.path.length )[ 0 ];
}

export default function App() {
	useScreensRevision();
	const route = useRoute();
	const device = useDevice();
	const screens = getScreens();
	const active = screenFor( screens, route.path ) || screens[ 0 ];

	if ( ! active ) {
		return null;
	}

	const rest = route.path.slice( active.path.length ).split( '/' ).filter( Boolean );
	const Screen = active.component;
	// The standalone app owns the page, so it has the banner and main landmarks. Inside
	// wp-admin, WordPress already marks the page's main region: a second one confuses screen
	// readers, so there the same parts are plain containers.
	const Header = 'app' === data.shell ? 'header' : 'div';
	const Main = 'app' === data.shell ? 'main' : 'div';

	return (
		<div className={ `scrm scrm--${ data.shell }` }>
			<Nav screens={ screens } active={ active } />
			<div className="scrm__main">
				<Header className="scrm__header">
					<div className="scrm__heading">
						<div className="scrm__heading-text">
							<h1 className="scrm__title">
								<img className="scrm__title-icon" src={ data.urls.icon } alt="" width="28" height="28" />
								{ active.title }
							</h1>
							{ active.description && 0 === rest.length && <p className="scrm__description">{ active.description }</p> }
						</div>
						<ManualButton screen={ active } rest={ rest } />
					</div>
					{ data.shell === 'app' && (
						<div className="scrm__user">
							<Avatar name={ data.user?.name } size={ 28 } />
							<a className="scrm__user-admin" href={ data.urls.admin }>
								{ __( 'WordPress admin', 'stedica-crm' ) }
							</a>
							<DeviceButton />
							<a href={ data.urls.logout } onClick={ ( event ) => logOut( event, device.items ) }>
								{ __( 'Log out', 'stedica-crm' ) }
							</a>
						</div>
					) }
				</Header>
				<Main className="scrm__content">
					<DeviceBanner />
					<SetupReturn active={ active } />
					<ScreenBoundary screenId={ active.id }>
						<Suspense fallback={ <Spinner /> }>
							<Screen rest={ rest } query={ route.query } />
						</Suspense>
					</ScreenBoundary>
				</Main>
			</div>
			<Notices />
		</div>
	);
}
