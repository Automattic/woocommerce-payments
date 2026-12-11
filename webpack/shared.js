/* eslint-disable */
const path = require( 'path' );
const { mapValues } = require( 'lodash' );
const { ProvidePlugin } = require( 'webpack' );
const MiniCssExtractPlugin = require( 'mini-css-extract-plugin' );
const WooCommerceDependencyExtractionWebpackPlugin = require( '@woocommerce/dependency-extraction-webpack-plugin' );
const WebpackRTLPlugin = require( './webpack-rtl-plugin' );

// `@wordpress/dataviews` 20 (`dataviews-settings-screen`) imports these, and WordPress 7.2
// registers no script for them. WordPress does not print a script whose dependency is missing,
// so externalizing them would stop the whole settings screen from loading.
const BUNDLED_HELPERS = [
	'@wordpress/kebab-case',
	'@wordpress/react-inert-value',
];

module.exports = {
	cache: {
		type: 'filesystem',
		cacheDirectory: path.resolve(
			process.cwd(),
			'node_modules/.cache/webpack'
		),
	},
	entry: mapValues(
		{
			index: './client/index.js',
			settings: './client/settings/index.js',
			'settings-screen': './client/settings-screen/index.tsx',
			'blocks-checkout': './client/checkout/blocks/index.js',
			woopay: './client/checkout/woopay/index.js',
			'woopay-express-button':
				'./client/checkout/woopay/express-button/index.js',
			'woopay-direct-checkout':
				'./client/checkout/woopay/direct-checkout/index.js',
			cart: './client/cart/index.js',
			checkout: './client/checkout/classic/event-handlers.js',
			'express-checkout':
				'./client/express-checkout/shortcode-buttons-express/index.js',
			'subscription-edit-page':
				'./client/subscription-edit-page/index.tsx',
			tos: './client/tos/index.tsx',
			'multi-currency': './includes/multi-currency/client/index.js',
			'multi-currency-switcher-block':
				'./includes/multi-currency/client/blocks/currency-switcher.js',
			'multi-currency-analytics':
				'./includes/multi-currency/client/analytics/index.js',
			'multi-currency-async-renderer':
				'./includes/multi-currency/client/async-renderer/index.ts',
			order: './client/order/index.js',
			'subscription-product-onboarding-modal':
				'./client/subscription-product-onboarding/modal.js',
			'subscription-product-onboarding-toast':
				'./client/subscription-product-onboarding/toast.js',
			'bnpl-site-messaging':
				'./client/bnpl-site-messaging/product-and-classic-cart.js',
			'bnpl-cart-block': './client/bnpl-site-messaging/cart-block.js',
			'cart-block': './client/cart/blocks/index.js',
			'plugins-page': './client/plugins-page/index.js',
			'frontend-tracks': './client/frontend-tracks/index.js',
			success: './client/success/index.js',
			'wc-payments-settings-spotlight':
				'./client/wc-payments-settings-spotlight.js',
			'wc-payments-one-and-done-notice':
				'./client/entrypoints/attach-rate/one-and-done-notice/index.tsx',
		},
		// Override webpack public path dynamically on every entry.
		// Required for chunks loading to work on sites with JS concatenation.
		( entry ) => [ './client/public-path.js', entry ]
	),
	output: {
		clean: true,
		chunkFilename: 'chunks/[name].js?ver=[chunkhash]',
	},
	module: {
		rules: [
			// `@woocommerce/onboarding` does not declare `sideEffects: false`
			// in its package.json, which prevents webpack from tree-shaking
			// its (large) per-icon SVG modules even when only a single named
			// export (e.g. `Loader`) is imported. Marking it as side-effect
			// free here lets webpack drop the unused branches.
			{
				test: /node_modules\/@woocommerce\/onboarding\//,
				sideEffects: false,
			},
			{
				test: /\.tsx?$/,
				use: [ 'babel-loader' ],
				exclude: /node_modules/,
			},
			{
				test: /\.jsx?$/,
				use: [ 'babel-loader' ],
				exclude: /node_modules/,
			},
			{
				test: /\.(scss|css)$/,
				use: [
					MiniCssExtractPlugin.loader,
					'css-loader',
					{
						loader: 'sass-loader',
						options: {
							sassOptions: {
								loadPaths: [ 'client/stylesheets/abstracts' ],
								// Dart Sass 3.0 deprecations, also raised by @wordpress/base-styles and the
								// `additionalData` imports below. Remove once the styles move to `@use`.
								silenceDeprecations: [
									'import',
									'global-builtin',
									'color-functions',
								],
							},
							additionalData:
								'@import "~@wordpress/base-styles/_colors.scss"; ' +
								'@import "~@wordpress/base-styles/_colors.native.scss"; ' +
								'@import "~@wordpress/base-styles/_variables.scss"; ' +
								'@import "~@wordpress/base-styles/_mixins.scss"; ' +
								'@import "~@wordpress/base-styles/_breakpoints.scss"; ' +
								'@import "~@wordpress/base-styles/_animations.scss"; ' +
								'@import "~@wordpress/base-styles/_z-index.scss"; ' +
								'@import "_colors"; ' +
								'@import "_breakpoints"; ' +
								'@import "_mixins"; ' +
								'@import "_variables"; ',
						},
					},
				],
			},
			{
				test: /\.(svg|png)$/,
				exclude: [ /node_modules/ ],
				oneOf: [
					{
						resourceQuery: /asset/,
						type: 'asset/resource',
						generator: {
							emit: false,
							filename: '../[file]?ver=[hash]',
						},
					},
					{
						type: 'asset/inline',
					},
				],
			},
		],
	},
	resolve: {
		extensions: [ '.ts', '.tsx', '.json', '.js', '.jsx' ],
		modules: [
			path.join( process.cwd(), 'client' ),
			path.join( process.cwd(), 'includes/multi-currency/client' ),
			'node_modules',
		],
		alias: {
			assets: path.resolve( process.cwd(), 'assets' ),
			'multi-currency': path.resolve(
				process.cwd(),
				'includes/multi-currency/client'
			),
			wcpay: path.resolve( process.cwd(), 'client' ),
			iti: path.resolve(
				process.cwd(),
				'node_modules/intl-tel-input/build/js'
			),
		},
		fallback: {
			crypto: require.resolve( 'crypto-browserify' ),
			stream: require.resolve( 'stream-browserify' ),
			util: require.resolve( 'util' ),
		},
	},
	plugins: [
		new ProvidePlugin( {
			process: 'process/browser.js',
		} ),
		new MiniCssExtractPlugin( {
			filename: '[name].css',
			// Lazy-loaded CSS isn't enqueued through WordPress, so it needs its
			// own cache buster to be refreshed after a plugin update.
			chunkFilename: '[name].css?ver=[contenthash]',
			// Shared component stylesheets (chip, clickable-cell, etc.) are
			// imported by multiple async route chunks in different orders.
			// The styles themselves have no cross-component ordering dependency,
			// so the warning is a false positive. Revisit if a genuine
			// order-sensitive conflict is ever introduced.
			ignoreOrder: true,
		} ),
		new WebpackRTLPlugin( {
			filenameSuffix: '-rtl.css',
		} ),
		new WooCommerceDependencyExtractionWebpackPlugin( {
			// `true` made every bundle depend on the `wp-polyfill` script, on pages where nothing else loads it.
			// The bundles are built for the browsers in `.browserslistrc`, which have every API they use. A newer
			// web API needs its own polyfill, in the module that uses it.
			injectPolyfill: false,
			requestToExternal( request ) {
				if ( request.startsWith( '@wordpress/dataviews' ) ) {
					// Force-bundle DataViews from the package's plugin/theme
					// entrypoint (`@wordpress/dataviews/wp`) instead of
					// externalizing to wp.dataviews. The host WP version can
					// differ from the API contract this report expects.
					//
					// NOTE: force-bundling also pulls in DataViews'
					// transitive @wordpress/private-apis dependency plus a
					// non-deduped @wordpress/data — the bundled copy runs
					// as a separate Redux store registry from the host
					// `wp.data`, so the two don't share state. Smoke-tested
					// safe today; revisit when WooPayments can rely on the
					// host DataViews version.
					return null;
				}
				if ( BUNDLED_HELPERS.includes( request ) ) {
					return null;
				}
			},
			requestToHandle( request ) {
				if (
					request.startsWith( '@wordpress/dataviews' ) ||
					BUNDLED_HELPERS.includes( request )
				) {
					return null;
				}
			},
		} ),
	],
	resolveLoader: {
		modules: [
			path.resolve( process.cwd(), 'node_modules' ),
			path.resolve( process.cwd(), 'webpack/loaders' ),
		],
	},
};
