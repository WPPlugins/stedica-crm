/**
 * Builds src/app into build/app.js and build/app.css, src/blocks into build/blocks.js, and
 * src/email-editor into build/email-editor.js and .css.
 *
 * Stedica builds with node_modules in a devtools folder (npm is slow or broken on the exFAT
 * volume the source lives on), through `tools/devtools.sh build`. Without that folder, the
 * plugin's own node_modules are used: `npm install --legacy-peer-deps && npm run build`.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const os = require( 'os' );

const devtools =
	process.env.DEVTOOLS ||
	path.join( os.homedir(), 'stedica-devtools', 'stedica-crm' );
const modules = fs.existsSync( path.join( devtools, 'js', 'node_modules' ) )
	? path.join( devtools, 'js', 'node_modules' )
	: path.join( __dirname, 'node_modules' );

const scriptsConfig = require( path.join(
	modules,
	'@wordpress/scripts/config/webpack.config'
) );
const defaultConfig = Array.isArray( scriptsConfig )
	? scriptsConfig[ 0 ]
	: scriptsConfig;
const DependencyExtractionWebpackPlugin = require( path.join(
	modules,
	'@wordpress/dependency-extraction-webpack-plugin'
) );

// Packages WordPress does not ship as script handles. Their subpaths (such as DataViews'
// stylesheet) must be bundled too: an unknown handle in app.asset.php makes WordPress skip
// the whole script.
const BUNDLED = [ '@wordpress/dataviews', '@wordpress/icons' ];
const isBundled = ( request ) =>
	BUNDLED.some(
		( pkg ) => request === pkg || request.startsWith( `${ pkg }/` )
	);

const free = {
	...defaultConfig,
	entry: {
		app: path.resolve( __dirname, 'src/app/index.js' ),
		// The block editor controls, enqueued only in the editor by the blocks' block.json.
		blocks: path.resolve( __dirname, 'src/blocks/index.js' ),
		// The email editor, enqueued only on its own wp-admin page (includes/email/class-editor-page.php).
		'email-editor': path.resolve( __dirname, 'src/email-editor/index.js' ),
	},
	// Screens are lazy chunks. Hashed names keep a browser from pairing a new app.js with a
	// cached chunk from the previous release.
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
		chunkFilename: '[name].[contenthash:8].js',
	},
	resolve: {
		...defaultConfig.resolve,
		modules: [ modules, 'node_modules' ],
	},
	resolveLoader: {
		...( defaultConfig.resolveLoader || {} ),
		modules: [ modules, 'node_modules' ],
	},
	module: {
		...defaultConfig.module,
		rules: [
			...defaultConfig.module.rules,
			// DataViews declares "sideEffects": false, which would tree-shake its stylesheet
			// import away and ship the lists unstyled.
			{
				test: /@wordpress[\\/]dataviews[\\/]build-style[\\/].*\.css$/,
				sideEffects: true,
			},
		],
	},
	plugins: [
		...defaultConfig.plugins.filter(
			( plugin ) =>
				plugin.constructor.name !== 'DependencyExtractionWebpackPlugin'
		),
		new DependencyExtractionWebpackPlugin( {
			requestToExternal: ( request ) =>
				isBundled( request ) ? false : undefined,
			requestToHandle: ( request ) =>
				isBundled( request ) ? false : undefined,
		} ),
	],
	// One stylesheet per entry. The default config splits any file named style.css (such as
	// DataViews' own) into a separate style-app.css.
	optimization: {
		...defaultConfig.optimization,
		splitChunks: { cacheGroups: { default: false } },
	},
};

module.exports = free;
