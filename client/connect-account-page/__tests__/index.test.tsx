/** @format */
/**
 * External dependencies
 */
import React from 'react';
import { act, cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import ConnectAccountPage from '..';
import { redirectTo } from 'wcpay/utils';
import {
	installScopedBrowserClock,
	overrideProperty,
	overrideWindowMethod,
} from 'jest-utils/browser-state';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const reactDomClient =
	jest.requireActual< typeof import( 'react-dom/client' ) >(
		'react-dom/client'
	);
const realSetInterval = window.setInterval;
const realClearInterval = window.clearInterval;

declare const global: {
	wcpaySettings: {
		connectUrl: string;
		connect: {
			country: string;
			availableCountries: Record< string, string >;
		};
		onBoardingDisabled?: boolean;
		isWooPayStoreCountryAvailable?: boolean;
		isJetpackConnected: boolean;
		autoStartTestDriveOnboarding?: boolean;
		isAccountConnected?: boolean;
		isAccountValid?: boolean;
		accountStatus?: {
			isLive: boolean;
			testDrive: boolean;
		};
		testModeOnboarding?: boolean;
		devMode?: boolean;
		devModeReason?: string;
	};
};

// jsdom marks `window.location` unforgeable, so the page's redirects go
// through the `redirectTo` helper, which is mocked out here.
jest.mock( 'wcpay/utils', () => ( {
	...jest.requireActual( 'wcpay/utils' ),
	redirectTo: jest.fn(),
} ) );

const mountAndSettleSetup = async () => {
	await act( async () => {
		render( <ConnectAccountPage /> );
	} );
};

describe( 'ConnectAccountPage', () => {
	let originalSettings: typeof global.wcpaySettings;

	beforeEach( () => {
		originalSettings = global.wcpaySettings;
		global.wcpaySettings = {
			connectUrl: '/wcpay-connect-url',
			connect: {
				country: 'US',
				availableCountries: { US: 'United States (US)' },
			},
			isWooPayStoreCountryAvailable: false,
			isJetpackConnected: true,
		};
	} );

	afterEach( () => {
		global.wcpaySettings = originalSettings;
	} );

	test( 'should render correctly', () => {
		const { container: page } = render( <ConnectAccountPage /> );
		expect( page ).toMatchSnapshot();
		expect( screen.queryByAltText( 'woopay' ) ).not.toBeInTheDocument();
	} );

	test( 'explains development mode instead of offering to disable test mode', () => {
		global.wcpaySettings.isAccountConnected = false;
		global.wcpaySettings.testModeOnboarding = true;
		global.wcpaySettings.devMode = true;
		global.wcpaySettings.devModeReason =
			'The WCPAY_DEV_MODE constant is set.';

		const { container } = render( <ConnectAccountPage /> );

		expect(
			container.querySelector( '.wcpay-banner-notice__content' )
		).toHaveTextContent(
			'Your store is in development mode, so payments are simulated. ' +
				'The WCPAY_DEV_MODE constant is set. Live accounts can only be set up on your live store. Learn more'
		);
		expect( container ).not.toHaveTextContent( 'please disable it' );
	} );

	test( 'explains development mode for a partially onboarded account', () => {
		global.wcpaySettings.isAccountConnected = true;
		global.wcpaySettings.isAccountValid = false;
		global.wcpaySettings.accountStatus = {
			isLive: false,
			testDrive: false,
		};
		global.wcpaySettings.testModeOnboarding = true;
		global.wcpaySettings.devMode = true;
		global.wcpaySettings.devModeReason =
			'The WCPAY_DEV_MODE constant is set.';

		const { container } = render( <ConnectAccountPage /> );

		expect(
			container.querySelector( '.sandbox-mode-notice' )
		).toHaveTextContent(
			'Your store is in development mode, so payments are simulated. ' +
				'The WCPAY_DEV_MODE constant is set. Live accounts can only be set up on your live store. Learn more'
		);
	} );

	test( 'offers to disable test mode onboarding outside development mode', () => {
		global.wcpaySettings.isAccountConnected = false;
		global.wcpaySettings.testModeOnboarding = true;
		global.wcpaySettings.devMode = false;

		const { container } = render( <ConnectAccountPage /> );

		expect(
			container.querySelector( '.wcpay-banner-notice__content' )
		).toHaveTextContent(
			'Test mode is enabled, only test accounts will be created. If you want to process live transactions, please disable it.'
		);
		expect( container ).not.toHaveTextContent(
			'Your store is in development mode'
		);
	} );

	test( 'should show the paused notice instead of the welcome when on-boarding disabled', () => {
		global.wcpaySettings.onBoardingDisabled = true;
		render( <ConnectAccountPage /> );

		expect(
			screen.getByText( /temporarily paused new account creation/ )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'heading', {
				name: 'Hi, Welcome to WooPayments!',
			} )
		).not.toBeInTheDocument();
	} );

	test( 'should list WooPay when the store country is eligible', () => {
		global.wcpaySettings.isWooPayStoreCountryAvailable = true;
		render( <ConnectAccountPage /> );

		expect( screen.getByAltText( 'woopay' ) ).toBeInTheDocument();
	} );

	test( 'should display non supported country banner', () => {
		global.wcpaySettings = {
			connectUrl: '/wcpay-connect-url',
			connect: {
				country: 'CA',
				availableCountries: {
					GB: 'United Kingdom (UK)',
					US: 'United States (US)',
				},
			},
			isJetpackConnected: true,
		};
		render( <ConnectAccountPage /> );

		expect(
			screen.queryAllByText(
				/woopayments is not currently available in your location/i
			)[ 0 ]
		).toBeInTheDocument();
	} );

	test( 'should prompt unsupported countries', async () => {
		global.wcpaySettings = {
			connectUrl: '/wcpay-connect-url',
			connect: {
				country: 'CA',
				availableCountries: {
					GB: 'United Kingdom (UK)',
					US: 'United States (US)',
				},
			},
			isJetpackConnected: true,
		};
		render( <ConnectAccountPage /> );
		// RTL owns the page root. Record roots created during the prompt interaction.
		const incomingCreateRoot = reactDomClient.createRoot;
		const interactionRoots = new Map<
			HTMLElement,
			ReturnType< typeof incomingCreateRoot >
		>();
		const restoreCreateRoot = overrideProperty(
			reactDomClient,
			'createRoot',
			( ...args: Parameters< typeof incomingCreateRoot > ) => {
				const root = incomingCreateRoot.apply( reactDomClient, args );
				const [ container ] = args;
				if ( container instanceof HTMLElement ) {
					interactionRoots.set( container, root );
				}
				return root;
			}
		);
		const warnings = jest.mocked( globalThis.console.warn ).mock.calls;
		const previousWarningCount = warnings.length;
		try {
			expect(
				screen.queryByRole( 'dialog', { name: 'WooPayments' } )
			).not.toBeInTheDocument();
			await userEvent.click(
				screen.getByRole( 'button', {
					name: 'Verify business details',
				} )
			);
			const dialog = await screen.findByRole( 'dialog', {
				name: 'WooPayments',
			} );
			const controls = within( dialog );
			expect(
				controls
					.getAllByRole( 'listitem' )
					.map( ( item ) => item.textContent )
			).toStrictEqual( [ 'United Kingdom (UK)', 'United States (US)' ] );
			await userEvent.click(
				controls.getByRole( 'button', { name: 'Cancel' } )
			);
			expect(
				screen.queryByRole( 'dialog', { name: 'WooPayments' } )
			).not.toBeInTheDocument();
			expect( redirectTo ).not.toHaveBeenCalled();
		} finally {
			restoreCreateRoot();
			for ( const [ container, root ] of interactionRoots ) {
				// The prompt container can be named after createRoot returns.
				if (
					container.id === 'wcpay-onboarding-location-check-container'
				) {
					act( () => root.unmount() );
					container.remove();
				}
			}
			const listDeprecation =
				'List with items prop is deprecated is deprecated and will be removed in version 9.0.0. Note: See ExperimentalList / ExperimentalListItem for the new API that will replace this component in future versions.';
			const warningIndex = warnings.findIndex(
				( args, index ) =>
					index >= previousWarningCount &&
					args.length === 1 &&
					args[ 0 ] === listDeprecation
			);
			if ( warningIndex !== -1 ) {
				warnings.splice( warningIndex, 1 );
			}
		}
	} );

	describe( 'test-drive auto-start', () => {
		let originalFetch: typeof window.fetch;
		let originalUrl: string;
		let originalHistoryState: unknown;
		let clock: ReturnType< typeof installScopedBrowserClock >;
		let restoreIntervals: () => void;
		const fetchSetup = jest.fn();
		const fetchStatus = jest.mocked( apiFetch );

		beforeEach( () => {
			originalFetch = window.fetch;
			originalUrl = window.location.href;
			originalHistoryState = window.history.state;
			clock = installScopedBrowserClock();
			// Keep the loader's zero-delay animation off both fake queues.
			const owned = new Set< ReturnType< typeof realSetInterval > >();
			const restoreSetInterval = overrideWindowMethod(
				'setInterval',
				( ...args: Parameters< typeof realSetInterval > ) => {
					const handle = realSetInterval.apply( window, args );
					owned.add( handle );
					return handle;
				}
			);
			const restoreClearInterval = overrideWindowMethod(
				'clearInterval',
				( handle: ReturnType< typeof realSetInterval > ) => {
					if ( owned.delete( handle ) ) {
						realClearInterval.call( window, handle );
					}
				}
			);
			restoreIntervals = () => {
				for ( const handle of owned ) {
					realClearInterval.call( window, handle );
				}
				restoreClearInterval();
				restoreSetInterval();
			};
			window.fetch = fetchSetup.mockResolvedValue( {
				json: async () => ( {
					success: true,
					data: {
						redirect_to:
							'/wp-admin/admin.php?page=wc-admin&wcpay-connection-success=1',
					},
				} ),
			} );
			fetchStatus.mockResolvedValue( { status: 'complete' } );
			window.history.replaceState(
				{},
				'',
				'/?capabilities=card_payments,transfers&source=payment-task&redirect_to_settings_page=1'
			);
		} );

		afterEach( () => {
			try {
				cleanup();
			} finally {
				try {
					restoreIntervals();
					window.fetch = originalFetch;
					window.history.replaceState(
						originalHistoryState,
						'',
						originalUrl
					);
					fetchSetup.mockReset();
					fetchStatus.mockReset();
				} finally {
					clock.restore();
				}
			}
		} );

		test( 'does not auto-start from the URL parameter without the server flag', async () => {
			window.history.replaceState(
				{},
				'',
				'?auto_start_test_drive_onboarding=true'
			);
			global.wcpaySettings.autoStartTestDriveOnboarding = false;

			await mountAndSettleSetup();

			expect( fetchSetup ).not.toHaveBeenCalled();
			expect( fetchStatus ).not.toHaveBeenCalled();
			expect( redirectTo ).not.toHaveBeenCalled();
		} );

		test( 'requests test-drive setup when the server sets the flag', async () => {
			global.wcpaySettings.autoStartTestDriveOnboarding = true;

			await mountAndSettleSetup();

			expect( fetchSetup ).toHaveBeenCalledTimes( 1 );
			const [ input, options ] = fetchSetup.mock.calls[ 0 ];
			const url = new URL( input, window.location.origin );
			expect( url.origin ).toBe( window.location.origin );
			expect( url.pathname ).toBe( '/wcpay-connect-url' );
			expect( Object.fromEntries( url.searchParams ) ).toStrictEqual( {
				test_drive: 'true',
				capabilities: 'card_payments,transfers',
			} );
			const { headers, ...requestOptions } = options;
			expect( requestOptions ).toStrictEqual( {
				method: 'GET',
				redirect: 'follow',
				credentials: 'same-origin',
			} );
			expect(
				Object.fromEntries( new Headers( headers ) )
			).toStrictEqual( {
				'content-type': 'application/json',
				pragma: 'no-cache',
				'cache-control': 'no-cache',
			} );
			expect( fetchStatus ).toHaveBeenCalledWith( {
				path: '/wc/v3/payments/accounts',
				method: 'GET',
			} );
		} );

		test( 'keeps polling after a failed request and redirects once the account is complete', async () => {
			global.wcpaySettings.autoStartTestDriveOnboarding = true;
			fetchStatus.mockRejectedValueOnce(
				new Error( 'Internal Server Error' )
			);

			await mountAndSettleSetup();
			expect( fetchStatus ).toHaveBeenCalledTimes( 1 );
			expect( redirectTo ).not.toHaveBeenCalled();
			await act( async () => {
				await clock.advanceByAsync( 2500 );
			} );

			expect( fetchStatus.mock.calls ).toStrictEqual( [
				[ { path: '/wc/v3/payments/accounts', method: 'GET' } ],
				[ { path: '/wc/v3/payments/accounts', method: 'GET' } ],
			] );
			expect( redirectTo ).toHaveBeenCalledTimes( 1 );
			const [ destination ] = jest.mocked( redirectTo ).mock.calls[ 0 ];
			const url = new URL( destination, window.location.origin );
			expect( url.origin ).toBe( window.location.origin );
			expect( url.pathname ).toBe( '/wcpay-connect-url' );
			expect( Object.fromEntries( url.searchParams ) ).toStrictEqual( {
				test_drive: 'true',
				'wcpay-sandbox-success': 'true',
				source: 'payment-task',
				from: 'WCPAY_CONNECT',
				redirect_to_settings_page: '1',
				'wcpay-connection-success': '1',
			} );
		} );
	} );
} );
