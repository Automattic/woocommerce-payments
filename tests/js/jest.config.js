const { createRequire } = require( 'node:module' );

const wooCommerceComponents = require.resolve( '@woocommerce/components' );
const resolveAdminExternal = createRequire( wooCommerceComponents ).resolve;
const resolveWordPressExternal = createRequire(
	require.resolve( '@wordpress/components' )
).resolve;

module.exports = {
	rootDir: '../../',
	cacheDirectory: '<rootDir>/node_modules/.cache/jest',
	// On CI, V8 can take longer than Jest's default 500 ms to release a worker's heap.
	workerGracefulExitTimeout: 2000,
	moduleDirectories: [
		'node_modules',
		'<rootDir>/client',
		'<rootDir>/includes/multi-currency/client',
	],
	moduleNameMapper: {
		'^react$': '<rootDir>/node_modules/react',
		'^react-dom$': '<rootDir>/node_modules/react-dom',
		// WordPress and WooCommerce admin provide one shared script per handle.
		// Resolve WooCommerce admin dependencies from WooCommerce Components.
		'^@woocommerce/components$': wooCommerceComponents,
		'^@woocommerce/data$': resolveAdminExternal( '@woocommerce/data' ),
		'^@wordpress/keyboard-shortcuts$': resolveAdminExternal(
			'@wordpress/keyboard-shortcuts'
		),
		// Use the project's WordPress Components Rich Text and live-region implementation.
		'^@wordpress/rich-text$': resolveWordPressExternal(
			'@wordpress/rich-text'
		),
		'^moment$': '<rootDir>/node_modules/moment',
		'^moment-timezone$': '<rootDir>/node_modules/moment-timezone',
		'^wcpay(.*)$': '<rootDir>/client$1',
		'^multi-currency(.*)$': '<rootDir>/includes/multi-currency/client$1',
		'^iti/utils$': '<rootDir>/node_modules/intl-tel-input/build/js/utils',
		'^assets(.*?)(\\?.*)?$': '<rootDir>/assets$1',
		'^@woocommerce/blocks-registry$':
			'<rootDir>/tests/js/woocommerce-blocks-registry',
		'^@woocommerce/settings$': '<rootDir>/client/utils/wc-settings.ts',
		'^uuid$': require.resolve( 'uuid' ),
		'^jest-utils(.*)$': '<rootDir>/tests/js/utilities$1',
	},
	globalSetup: '<rootDir>/tests/js/jest-global-setup.js',
	setupFiles: [
		require.resolve( '@wordpress/jest-preset-default/scripts/setup-globals.js' ),
		'<rootDir>/tests/js/jest-test-file-setup.js',
	],
	setupFilesAfterEnv: [
		'<rootDir>/node_modules/@wordpress/jest-preset-default/scripts/setup-test-framework.js',
		'<rootDir>/tests/js/jest-extensions-setup.js',
		'<rootDir>/tests/js/jest-msw-setup.js',
	],
	preset: '@wordpress/jest-preset-default',
	testEnvironment: '<rootDir>/tests/js/jest-environment-jsdom.js',
	testMatch: [
		'**/__tests__/**/*.(js|ts|tsx)',
		'**/?(*.)(spec|test).(js|ts|tsx)',
		'**/test/*.(js|ts|tsx)',
	],
	testPathIgnorePatterns: [
		'/node_modules/',
		'/vendor/',
		// Nested git worktrees (gitignored, developer-local) carry their own
		// copies of every test; without this Jest runs all of them against the
		// current branch's node_modules and reports other branches' failures.
		'/\\.worktrees/',
		'<rootDir>/.*/build/',
		'<rootDir>/.*/build-module/',
		'<rootDir>/docker/',
		'<rootDir>/tests/e2e',
		'<rootDir>/tests/qit',
	],
	modulePathIgnorePatterns: [
		'<rootDir>/\\.worktrees/',
		'<rootDir>/docker/',
		'<rootDir>/vendor/',
		'<rootDir>/.*/build/',
		'<rootDir>/.*/build-module/',
	],
	watchPathIgnorePatterns: [
		'/node_modules/',
		'/vendor/',
		'<rootDir>/.*/build/',
		'<rootDir>/.*/build-module/',
		'<rootDir>/docker/',
		'<rootDir>/tests/e2e',
		'<rootDir>/tests/qit',
	],
	transform: {
		'^.+\\.m?jsx?$': 'babel-jest',
		'^.+\\.tsx?$': 'ts-jest',
		'^.+\\.(jpg|svg|png|gif)(\\?.*)?$': '<rootDir>/tests/js/fileMock.js',
	},
	transformIgnorePatterns: [
		// The optional `.pnpm/*/node_modules/` prefix lets these packages match
		// under pnpm's symlinked store layout as well as a flat node_modules.
		[
			'/node_modules/(?!',
			'(\\.pnpm/[^/]+/node_modules/)?',
			'(',
			'(@woocommerce/.+)',
			'|@wordpress/dataviews/',
			// From 1.0.0, @wordpress/theme ships only ES modules (`.mjs`). @wordpress/ui requires it.
			'|@wordpress/theme/',
			'|gridicons',
			'|@automattic/components/',
			'|@automattic/material-design-icons/',
			'|parsel-js/',
			// d3 packages bumped for ReDoS fix ship pure ESM and need Babel transform.
			'|d3-(color|interpolate|scale|scale-chromatic|format|time|time-format|array)/',
			'|internmap/',
			'|marked/',
			'))',
		].join( '' ),
	],
	snapshotSerializers: [ '@emotion/jest/serializer' ],
	clearMocks: true,
};
