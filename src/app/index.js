/**
 * Stedica CRM app. One bundle for the wp-admin page and the installable /crm/ app.
 *
 * Extensions register screens with `window.stedicaCRM.screens.register( screen )` from a
 * script that depends on the `stedica-crm-app` handle; see registry.js for the shape.
 * Panels, composer actions and timeline types are registered the same way; see
 * extensions.js.
 */
// First, so every screen file loads from the plugin's build folder.
import './public-path';
import domReady from '@wordpress/dom-ready';
import { createRoot } from '@wordpress/element';

import App from './components/app';
import { listSeparator, localizeDates, timeAgo } from './i18n';
import { list, normalizeError, post, request } from './api';
import data, { can } from './data';
import { automationInputs, composerActions, filterFields, formFieldTypes, formTemplates, listFields, manualSections, panels, reportSections, settingsTabs, suppressionReasonTypes, timelineTypes } from './extensions';
import { notify } from './notices';
import { startDevice } from './offline';
import { registerScreen } from './registry';
import './screens';
import DnsRecords from './components/dns-records';
import { GradeBadge } from './components/score-card';
import ScoringRules from './components/scoring-rules';
import '@wordpress/dataviews/build-style/style.css';
import './app.scss';

window.stedicaCRM = Object.assign( window.stedicaCRM || {}, {
	version: data.version,
	screens: { register: registerScreen },
	panels: { register: panels.register },
	reports: { registerSection: reportSections.register },
	composer: { registerAction: composerActions.register },
	timeline: { registerType: timelineTypes.register },
	settings: { registerTab: settingsTabs.register },
	filters: { registerField: filterFields.register, registerSuppressionReason: suppressionReasonTypes.register },
	lists: { registerField: listFields.register },
	manuals: { registerSection: manualSections.register },
	automation: { registerInput: automationInputs.register },
	forms: { registerFieldType: formFieldTypes.register, registerTemplate: formTemplates.register },
	// For extensions' own screens: the same REST client, permission check and notices.
	api: { request, list, post, normalizeError },
	can,
	notify,
	// Locale-aware formatting, so an extension never joins words or formats dates itself.
	i18n: { timeAgo, listSeparator },
	components: { DnsRecords, GradeBadge, ScoringRules },
} );

domReady( () => {
	const root = document.getElementById( 'stedica-crm-app' );
	if ( ! root ) {
		return;
	}
	localizeDates();
	createRoot( root ).render( <App /> );

	startDevice();
} );
