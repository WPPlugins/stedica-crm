/**
 * The Stedica banner at the top of Today in wp-admin, as on the other Stedica plugins' home
 * pages. The installable app leaves it out: on a phone, Today's tasks come first.
 */
import { Icon, cart, download, funnel, mobile, people, shield, starFilled } from '@wordpress/icons';
import { __, sprintf } from '@wordpress/i18n';

import data, { can } from '../data';

export default function Banner() {
	// Only what this site has: the store pill needs WooCommerce.
	const pills = [
		[ people, __( 'Contacts and companies', 'stedica-crm' ) ],
		[ funnel, __( 'Unlimited pipelines', 'stedica-crm' ) ],
		[ starFilled, __( 'Lead scoring', 'stedica-crm' ) ],
		[ shield, __( 'Forms and consent', 'stedica-crm' ) ],
		...( data.woocommerce ? [ [ cart, __( 'WooCommerce customers', 'stedica-crm' ) ] ] : [] ),
		[ mobile, __( 'Mobile app', 'stedica-crm' ) ],
		[ download, __( 'Import and export', 'stedica-crm' ) ],
	];
	return (
		<div className="scrm-banner">
			<div className="scrm-banner__inner">
				<div className="scrm-banner__brand">
					<img className="scrm-banner__icon" src={ data.urls.icon } alt="" width="72" height="72" />
					<div>
						<p className="scrm-banner__eyebrow">{ __( 'WordPress plugin', 'stedica-crm' ) }</p>
						<p className="scrm-banner__title">
							Stedica <span className="scrm-banner__red">CRM</span>
						</p>
						<p className="scrm-banner__version">
							{ /* translators: %s: version number. */ sprintf( __( 'Version %s', 'stedica-crm' ), data.version ) }
						</p>
					</div>
				</div>
				<div className="scrm-banner__content">
					<h2 className="scrm-banner__headline">
						{ __( 'Contacts, deals and lead scoring', 'stedica-crm' ) }
						<br />
						<span className="scrm-banner__red">{ __( 'inside your own WordPress.', 'stedica-crm' ) }</span>
					</h2>
					<p className="scrm-banner__sub">
						{ __( 'Every contact with their timeline, tasks and score, a pipeline you can forecast, and forms that record consent. All of it stays in your own database.', 'stedica-crm' ) }
					</p>
					<ul className="scrm-banner__pills">
						{ pills.map( ( [ icon, label ] ) => (
							<li key={ label }>
								<Icon icon={ icon } size={ 16 } />
								{ label }
							</li>
						) ) }
					</ul>
					<div className="scrm-banner__cta">
						<a className="scrm-banner__button scrm-banner__button--red" href="#/contacts">
							{ __( 'View contacts', 'stedica-crm' ) }
						</a>
						{ can( 'import' ) && (
							<a className="scrm-banner__button" href="#/import">
								{ __( 'Import contacts', 'stedica-crm' ) }
							</a>
						) }
						<a className="scrm-banner__button" href={ data.urls.app }>
							{ __( 'Open the mobile app', 'stedica-crm' ) }
						</a>
					</div>
				</div>
			</div>
		</div>
	);
}
