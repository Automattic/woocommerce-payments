/* eslint-disable @typescript-eslint/naming-convention */
/**
 * External dependencies
 */
import { defineConfig, devices } from '@playwright/test';
import { config } from 'dotenv';
import path from 'path';

config( { path: path.resolve( __dirname, '../e2e/config', '.env' ) } );
config( { path: path.resolve( __dirname, '../e2e/config', 'local.env' ) } );

const { BASE_URL, NODE_ENV, E2E_GROUP, E2E_BRANCH } = process.env;

const validGroups = [ 'wcpay', 'subscriptions', 'blocks' ];
const validBranches = [ 'merchant', 'shopper' ];

const buildTestDir = ( group: string, branch: string ) => {
	const baseDir = `\/specs`;

	if ( ! group || ! validGroups.includes( group ) ) {
		return baseDir;
	}

	if ( ! branch || ! validBranches.includes( branch ) ) {
		return `${ baseDir }\/${ group }`;
	}

	return `${ baseDir }\/${ group }\/${ branch }`;
};

const getTestMatch = ( group: string, branch: string ) => {
	const testDir = buildTestDir( group, branch );

	if ( group === 'blocks' ) {
		// For blocks group, look in wcpay directory - actual @blocks tag filtering happens via grep config
		const wcpayTestDir = buildTestDir( 'wcpay', branch );
		return new RegExp( `${ wcpayTestDir }\/.*\\.spec\\.ts` );
	}

	return new RegExp( `${ testDir }\/.*\\.spec\\.ts` );
};

const getBaseUrl = () => {
	if ( NODE_ENV === 'atomic' ) {
		return 'https://wcpaytestecomm.wpcomstaging.com/';
	}

	return BASE_URL ?? 'http://localhost:8084';
};

/*
 * The HTML report stays in the repo root's playwright-report/, where CI uploads it
 * and `playwright show-report` looks. Without a path, Playwright would put it next to
 * tests/e2e/package.json.
 */
const HTML_REPORT_DIR = path.resolve( __dirname, '../../playwright-report' );

/**
 * See https://playwright.dev/docs/test-configuration.
 */
export default defineConfig( {
	testDir: './specs/',
	/* Run tests in files in parallel */
	fullyParallel: false,
	/* Fail the build on CI if you accidentally left test.only in the source code. */
	forbidOnly: !! process.env.CI,
	// Retry once in CI to handle transient failures; keep 0 locally for fast feedback.
	retries: process.env.CI ? 1 : 0,
	/* Opt out of parallel tests — merchant tests share global state (settings, capture mode). */
	workers: 1,
	/* Reporters to use. See https://playwright.dev/docs/test-reporters */
	reporter: process.env.CI
		? [
				/* If running on CI, include the dot reporter and JSON reporter. */
				[ 'dot' ],
				[ 'json', { outputFile: 'results.json' } ],
				[ 'html', { outputFolder: HTML_REPORT_DIR } ],
				[ './reporters/slack-reporter.ts' ],
			]
		: [ [ 'html', { open: 'never', outputFolder: HTML_REPORT_DIR } ] ],
	outputDir: './test-results',
	/* Shared settings for all the projects below. See https://playwright.dev/docs/api/class-testoptions. */
	use: {
		baseURL: getBaseUrl(),
		screenshot: 'only-on-failure',
		// Retain a trace whenever a test is retried, so flaky tests that recover on
		// the retry still leave a trace to diagnose (retain-on-failure discards them).
		trace: 'on-first-retry',
		video: 'on-first-retry',
		viewport: { width: 1280, height: 720 },
	},
	timeout: 120 * 1000, // Default is 30s, sometimes it is not enough for local tests due to long setup.
	expect: {
		toHaveScreenshot: {
			maxDiffPixelRatio:
				process.env.E2E_WC_VERSION === '7.7.0' ? 0.035 : 0.025,
		},
		//=* Increase expect timeout to 10 seconds. See https://playwright.dev/docs/test-timeouts#set-expect-timeout-in-the-config.*/
		timeout: 20 * 1000,
	},
	snapshotPathTemplate: '{testDir}/__snapshots__/{testFilePath}/{arg}{ext}',

	testMatch: getTestMatch( E2E_GROUP, E2E_BRANCH ),
	testIgnore: /specs\/performance/,

	/* Configure projects for major browsers */
	projects: [
		{
			name: 'basic',
			use: { ...devices[ 'Desktop Chrome' ] },
			testMatch: /basic.spec.ts/,
			// When running blocks tests, filter by @blocks tag (project-level).
			// This ensures it doesn't exclude setup tests from the setup project.
			grep: E2E_GROUP === 'blocks' ? /@blocks/ : undefined,
			dependencies: [ 'setup' ],
		},
		{
			name: 'chromium',
			use: { ...devices[ 'Desktop Chrome' ] },
			grep: E2E_GROUP === 'blocks' ? /@blocks/ : undefined,
			dependencies: [ 'setup' ],
		},
		// Setup project
		{ name: 'setup', testMatch: /.*\.setup\.ts/ },
	],
} );
