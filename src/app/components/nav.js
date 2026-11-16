/**
 * Navigation: a sidebar on wide screens, grouped under headings, and a bottom tab bar on
 * phones. Screens marked `mobileTab` get a tab; the rest sit behind "More".
 */
import { Dropdown, MenuGroup, MenuItem } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Icon, moreVertical } from '@wordpress/icons';

import { useIsPhone } from '../hooks';
import { navigate } from '../router';

function NavLink( { screen, isActive } ) {
	return (
		<a
			href={ `#${ screen.path }` }
			className={ `scrm-nav__link${ isActive ? ' is-active' : '' }` }
			aria-current={ isActive ? 'page' : undefined }
			title={ screen.title }
		>
			<Icon icon={ screen.icon } size={ 24 } />
			<span className="scrm-nav__label">{ screen.title }</span>
		</a>
	);
}

/**
 * The sidebar groups, in order.
 *
 * @return {Array<{id: string, title: string}>} Groups.
 */
const groups = () => [
	{ id: 'sales', title: __( 'Sales', 'stedica-crm' ) },
	{ id: 'marketing', title: __( 'Marketing', 'stedica-crm' ) },
	{ id: 'insights', title: __( 'Insights', 'stedica-crm' ) },
	{ id: 'connect', title: __( 'Connect', 'stedica-crm' ) },
	{ id: 'admin', title: __( 'Admin', 'stedica-crm' ) },
];

/**
 * A screen's sidebar group: its own, or one from its place in the order, so extensions'
 * screens land beside their neighbours.
 *
 * @param {Object} screen Screen.
 * @return {string} Group id.
 */
function groupOf( screen ) {
	if ( groups().some( ( group ) => group.id === screen.group ) ) {
		return screen.group;
	}
	const order = Number( screen.order ) || 50;
	if ( order < 45 ) {
		return 'sales';
	}
	if ( order < 55 ) {
		return 'marketing';
	}
	if ( order < 65 ) {
		return 'insights';
	}
	return order < 80 ? 'connect' : 'admin';
}

export default function Nav( { screens, active } ) {
	const isPhone = useIsPhone();

	if ( ! isPhone ) {
		const listed = screens.filter( ( screen ) => false !== screen.nav );
		return (
			<nav className="scrm-nav" aria-label={ __( 'CRM sections', 'stedica-crm' ) }>
				{ groups().map( ( group ) => {
					const members = listed.filter( ( screen ) => groupOf( screen ) === group.id );
					if ( members.length === 0 ) {
						return null;
					}
					return (
						<div key={ group.id } className="scrm-nav__group">
							<p className="scrm-nav__heading" id={ `scrm-nav-${ group.id }` }>
								{ group.title }
							</p>
							<ul className="scrm-nav__list" aria-labelledby={ `scrm-nav-${ group.id }` }>
								{ members.map( ( screen ) => (
									<li key={ screen.id }>
										<NavLink screen={ screen } isActive={ screen.id === active?.id } />
									</li>
								) ) }
							</ul>
						</div>
					);
				} ) }
			</nav>
		);
	}

	const listed = screens.filter( ( screen ) => false !== screen.nav );
	const tabs = listed.filter( ( screen ) => screen.mobileTab );
	const more = listed.filter( ( screen ) => ! screen.mobileTab );

	return (
		<nav className="scrm-nav" aria-label={ __( 'CRM sections', 'stedica-crm' ) }>
			<ul className="scrm-nav__list">
				{ tabs.map( ( screen ) => (
					<li key={ screen.id }>
						<NavLink screen={ screen } isActive={ screen.id === active?.id } />
					</li>
				) ) }
				{ more.length > 0 && (
					<li>
						<Dropdown
							popoverProps={ { placement: 'top-end' } }
							renderToggle={ ( { isOpen, onToggle } ) => (
								<button
									type="button"
									className={ `scrm-nav__link${
										more.some( ( screen ) => screen.id === active?.id ) ? ' is-active' : ''
									}` }
									aria-expanded={ isOpen }
									onClick={ onToggle }
								>
									<Icon icon={ moreVertical } size={ 24 } />
									<span className="scrm-nav__label">{ __( 'More', 'stedica-crm' ) }</span>
								</button>
							) }
							renderContent={ ( { onClose } ) => (
								<MenuGroup>
									{ more.map( ( screen ) => (
										<MenuItem
											key={ screen.id }
											icon={ screen.icon }
											iconPosition="left"
											isSelected={ screen.id === active?.id }
											onClick={ () => {
												navigate( screen.path );
												onClose();
											} }
										>
											{ screen.title }
										</MenuItem>
									) ) }
								</MenuGroup>
							) }
						/>
					</li>
				) }
			</ul>
		</nav>
	);
}
