/**
 * The app frame: navigation, header and the active screen.
 */
import { Spinner } from '@wordpress/components';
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

/**
 * Keeps one failing screen from blanking the whole app.
 */
class ScreenBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { failed: false };
	}

	static getDerivedStateFromError() {
		return { failed: true };
	}

	componentDidCatch( error ) {
		// After a plugin update, a tab opened earlier still runs the old app.js, whose screen
		// files are gone. Reload once to pick up the new version.
		if ( error?.name !== 'ChunkLoadError' ) {
			return;
		}
		try {
			const last = Number( window.sessionStorage.getItem( 'scrmChunkReload' ) || 0 );
			if ( Date.now() - last > 60000 ) {
				window.sessionStorage.setItem( 'scrmChunkReload', String( Date.now() ) );
				window.location.reload();
			}
		} catch {
			// Storage blocked: leave the message to the person.
		}
	}

	componentDidUpdate( previous ) {
		if ( previous.screenId !== this.props.screenId && this.state.failed ) {
			this.setState( { failed: false } );
		}
	}

	render() {
		if ( this.state.failed ) {
			return (
				<p role="alert">
					{ __( 'This screen ran into a problem. Reload the page to try again.', 'stedica-crm' ) }
				</p>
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
						<h1 className="scrm__title">
							<img className="scrm__title-icon" src={ data.urls.icon } alt="" width="28" height="28" />
							{ active.title }
						</h1>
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
