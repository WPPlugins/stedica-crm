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
	description: __( 'Everyone in your CRM: customers, leads and subscribers.', 'stedica-crm' ),
	icon: people,
	order: 20,
	mobileTab: true,
	component: lazy( () => import( /* webpackChunkName: "contacts" */ './contacts-screen' ) ),
} );

registerScreen( {
	id: 'deals',
	path: '/deals',
	title: __( 'Deals', 'stedica-crm' ),
	description: __( 'Your pipeline: move each deal through its stages to a win.', 'stedica-crm' ),
	icon: funnel,
	order: 25,
	mobileTab: true,
	component: lazy( () => import( /* webpackChunkName: "deals" */ './deals-screen' ) ),
} );

registerScreen( {
	id: 'documents',
	path: '/documents',
	title: __( 'Quotes and invoices', 'stedica-crm' ),
	description: __( 'The quotes and invoices you send, and the payments you collect.', 'stedica-crm' ),
	icon: receipt,
	order: 27,
	component: lazy( () => import( /* webpackChunkName: "documents" */ './documents-screen' ) ),
} );

registerScreen( {
	id: 'companies',
	path: '/companies',
	title: __( 'Companies', 'stedica-crm' ),
	description: __( 'The businesses your contacts work for.', 'stedica-crm' ),
	icon: store,
	order: 30,
	component: lazy( () => import( /* webpackChunkName: "companies" */ './companies-screen' ) ),
} );

registerScreen( {
	id: 'tasks',
	path: '/tasks',
	title: __( 'Tasks', 'stedica-crm' ),
	description: __( 'Calls, emails and to-dos, grouped by when they are due.', 'stedica-crm' ),
	icon: check,
	order: 40,
	mobileTab: true,
	component: lazy( () => import( /* webpackChunkName: "tasks" */ './tasks-screen' ) ),
} );

registerScreen( {
	id: 'email',
	path: '/email',
	title: __( 'Email', 'stedica-crm' ),
	description: __( 'Campaigns and templates for your lists and segments.', 'stedica-crm' ),
	icon: envelope,
	order: 45,
	cap: 'email',
	component: lazy( () => import( /* webpackChunkName: "email" */ './email-screen' ) ),
} );

registerScreen( {
	id: 'automations',
	path: '/automations',
	title: __( 'Automations', 'stedica-crm' ),
	description: __( 'Workflows that act on their own when something happens.', 'stedica-crm' ),
	icon: connection,
	order: 47,
	cap: 'automate',
	component: lazy( () => import( /* webpackChunkName: "automations" */ './automations-screen' ) ),
} );

registerScreen( {
	id: 'reports',
	path: '/reports',
	title: __( 'Reports', 'stedica-crm' ),
	description: __( 'Pipeline, activity, sources, email and more, with CSV downloads.', 'stedica-crm' ),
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
		description: __( 'Your store customers, their orders and their abandoned carts.', 'stedica-crm' ),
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
	description: __( 'Rules that score how ready each contact is to buy.', 'stedica-crm' ),
	icon: starFilled,
	order: 55,
	cap: 'reports',
	component: lazy( () => import( /* webpackChunkName: "scoring" */ './scoring-screen' ) ),
} );

registerScreen( {
	id: 'forms',
	path: '/forms',
	title: __( 'Forms', 'stedica-crm' ),
	description: __( 'Forms that add contacts to the CRM and record their consent.', 'stedica-crm' ),
	icon: postContent,
	order: 65,
	cap: 'import',
	component: lazy( () => import( /* webpackChunkName: "forms" */ './forms-screen' ) ),
} );

registerScreen( {
	id: 'import',
	path: '/import',
	title: __( 'Import contacts', 'stedica-crm' ),
	description: __( 'Bring contacts in from a CSV file or from another CRM.', 'stedica-crm' ),
	icon: upload,
	order: 70,
	cap: 'import',
	component: lazy( () => import( /* webpackChunkName: "import" */ './import-screen' ) ),
} );

registerScreen( {
	id: 'audit',
	path: '/audit',
	title: __( 'Activity log', 'stedica-crm' ),
	description: __( 'Who changed what in the CRM, and when.', 'stedica-crm' ),
	icon: backup,
	order: 80,
	cap: 'audit',
	component: lazy( () => import( /* webpackChunkName: "audit" */ './audit-screen' ) ),
} );

registerScreen( {
	id: 'settings',
	path: '/settings',
	title: __( 'Settings', 'stedica-crm' ),
	description: __( 'Pipelines, fields, email, integrations and privacy.', 'stedica-crm' ),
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
	description: __( 'Get the CRM ready for your team, step by step.', 'stedica-crm' ),
	icon: settings,
	order: 95,
	cap: 'settings',
	nav: false,
	component: lazy( () => import( /* webpackChunkName: "setup" */ './setup-screen' ) ),
} );
