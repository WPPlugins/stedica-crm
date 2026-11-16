/**
 * Where the app's screen files live. Webpack would work it out from the address app.js was
 * loaded from, but optimisation plugins (SiteGround Optimizer, WP Rocket, Autoptimize) move
 * a minified copy of app.js elsewhere, and every screen then failed to load in the /crm/ app.
 * The plugin's own build folder comes from the server instead. Imported first by index.js.
 */
/* global __webpack_public_path__:writable */
const build = window.stedicaCRMData?.urls?.build;
if ( build ) {
	// eslint-disable-next-line camelcase, no-global-assign
	__webpack_public_path__ = build;
}
