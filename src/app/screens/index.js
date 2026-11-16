/**
 * The free plugin's screens. Each loads its own chunk the first time it opens, so the
 * phone app starts with the frame and the Today screen only.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { backup, cart, chartBar, check, connection, envelope, funnel, home, people, postContent, receipt, settings, starFilled, store, upload } from '@wordpress/icons';

import data from '../data';
import { registerScreen } from '../registry';

registerScreen( {
	id: 'today',
	path: '/today',
	title: __( 'Today', 'stedica-crm' ),
	icon: home,
	order: 10,
	mobileTab: true,
	component: lazy( () => import( /* webpackChunkName: "today" */ './today-screen' ) ),
} );

registerScreen( {
	id: 'contacts',
	path: '/contacts',
	title: __( 'Contacts', 'stedica-crm' ),
	icon: people,
	order: 20,
	mobileTab: true,
	component: lazy( () => import( /* webpackChunkName: "contacts" */ './contacts-screen' ) ),
} );

registerScreen( {
	id: 'deals',
	path: '/deals',
	title: __( 'Deals', 'stedica-crm' ),
	icon: funnel,
	order: 25,
	mobileTab: true,
	component: lazy( () => import( /* webpackChunkName: "deals" */ './deals-screen' ) ),
} );

registerScreen( {
	id: 'documents',
	path: '/documents',
	title: __( 'Quotes and invoices', 'stedica-crm' ),
	icon: receipt,
	order: 27,
	component: lazy( () => import( /* webpackChunkName: "documents" */ './documents-screen' ) ),
} );

registerScreen( {
	id: 'companies',
	path: '/companies',
	title: __( 'Companies', 'stedica-crm' ),
	icon: store,
	order: 30,
	component: lazy( () => import( /* webpackChunkName: "companies" */ './companies-screen' ) ),
} );

registerScreen( {
	id: 'tasks',
	path: '/tasks',
	title: __( 'Tasks', 'stedica-crm' ),
	icon: check,
	order: 40,
	mobileTab: true,
	component: lazy( () => import( /* webpackChunkName: "tasks" */ './tasks-screen' ) ),
} );

registerScreen( {
	id: 'email',
	path: '/email',
	title: __( 'Email', 'stedica-crm' ),
	icon: envelope,
	order: 45,
	cap: 'email',
	component: lazy( () => import( /* webpackChunkName: "email" */ './email-screen' ) ),
} );

registerScreen( {
	id: 'automations',
	path: '/automations',
	title: __( 'Automations', 'stedica-crm' ),
	icon: connection,
	order: 47,
	cap: 'automate',
	component: lazy( () => import( /* webpackChunkName: "automations" */ './automations-screen' ) ),
} );

registerScreen( {
	id: 'reports',
	path: '/reports',
	title: __( 'Reports', 'stedica-crm' ),
	icon: chartBar,
	order: 60,
	cap: 'reports',
	component: lazy( () => import( /* webpackChunkName: "reports" */ './reports-screen' ) ),
} );

if ( data.woocommerce || data.edd ) {
	registerScreen( {
		id: 'store',
		path: '/store',
		title: __( 'Store', 'stedica-crm' ),
		icon: cart,
		order: 50,
		cap: 'reports',
		component: lazy( () => import( /* webpackChunkName: "store" */ './store-screen' ) ),
	} );
}

registerScreen( {
	id: 'scoring',
	path: '/scoring',
	title: __( 'Scoring', 'stedica-crm' ),
	icon: starFilled,
	order: 55,
	cap: 'reports',
	component: lazy( () => import( /* webpackChunkName: "scoring" */ './scoring-screen' ) ),
} );

registerScreen( {
	id: 'forms',
	path: '/forms',
	title: __( 'Forms', 'stedica-crm' ),
	icon: postContent,
	order: 65,
	cap: 'import',
	component: lazy( () => import( /* webpackChunkName: "forms" */ './forms-screen' ) ),
} );

registerScreen( {
	id: 'import',
	path: '/import',
	title: __( 'Import contacts', 'stedica-crm' ),
	icon: upload,
	order: 70,
	cap: 'import',
	component: lazy( () => import( /* webpackChunkName: "import" */ './import-screen' ) ),
} );

registerScreen( {
	id: 'audit',
	path: '/audit',
	title: __( 'Activity log', 'stedica-crm' ),
	icon: backup,
	order: 80,
	cap: 'audit',
	component: lazy( () => import( /* webpackChunkName: "audit" */ './audit-screen' ) ),
} );

registerScreen( {
	id: 'settings',
	path: '/settings',
	title: __( 'Settings', 'stedica-crm' ),
	icon: settings,
	order: 90,
	cap: 'settings',
	component: lazy( () => import( /* webpackChunkName: "settings" */ './settings-screen' ) ),
} );

// Reached from Today and from Settings, so it takes no place in the navigation.
registerScreen( {
	id: 'setup',
	path: '/setup',
	title: __( 'Setup', 'stedica-crm' ),
	icon: settings,
	order: 95,
	cap: 'settings',
	nav: false,
	component: lazy( () => import( /* webpackChunkName: "setup" */ './setup-screen' ) ),
} );
