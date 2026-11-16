/**
 * Navigation: a sidebar on wide screens, a bottom tab bar on phones. Screens marked
 * `mobileTab` get a tab; the rest sit behind "More".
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

export default function Nav( { screens, active } ) {
	const isPhone = useIsPhone();
	const listed = screens.filter( ( screen ) => false !== screen.nav );
	const tabs = isPhone ? listed.filter( ( screen ) => screen.mobileTab ) : listed;
	const more = isPhone ? listed.filter( ( screen ) => ! screen.mobileTab ) : [];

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
