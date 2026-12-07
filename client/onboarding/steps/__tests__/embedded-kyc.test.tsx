/**
 * External dependencies
 */
import React from 'react';
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import EmbeddedKyc from '../embedded-kyc';
import { OnboardingContextProvider } from 'wcpay/onboarding/context';
import { redirectTo } from 'wcpay/utils/navigation';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( 'wcpay/utils/navigation', () => ( { redirectTo: jest.fn() } ) );
jest.mock( '@stripe/connect-js', () => ( {
	loadConnectAndInitialize: jest.fn( () => ( {} ) ),
} ) );
jest.mock( '@stripe/react-connect-js', () => ( {
	ConnectComponentsProvider: ( { children }: React.PropsWithChildren ) => (
		<>{ children }</>
	),
	ConnectAccountOnboarding: ( { onExit }: { onExit: () => void } ) => (
		<button onClick={ onExit }>Finish Stripe onboarding</button>
	),
} ) );

declare const global: {
	wcpaySettings: { devMode?: boolean; devModeReason?: string };
};

const devModeReason =
	'A plugin or custom code turned it on using the wcpay_dev_mode filter.';
const api = jest.mocked( apiFetch );

const renderKyc = async () => {
	const view = render(
		<OnboardingContextProvider
			initialData={ {
				country: 'US',
				business_type: 'company',
				'company.structure': 'single_member_llc',
				mcc: 'software_services',
			} }
		>
			<EmbeddedKyc />
		</OnboardingContextProvider>
	);
	await screen.findByRole( 'button', { name: 'Finish Stripe onboarding' } );
	return view;
};

describe( 'EmbeddedKyc Component', () => {
	let originalSettings: typeof global.wcpaySettings;
	let originalUrl: string;
	let originalState: unknown;

	beforeEach( () => {
		originalSettings = global.wcpaySettings;
		originalUrl = window.location.href;
		originalState = window.history.state;
		global.wcpaySettings = {
			...originalSettings,
			devMode: false,
			devModeReason: undefined,
		};
		api.mockResolvedValueOnce( {
			clientSecret: 'kyc-client-secret',
			publishableKey: 'pk_test_kyc',
			locale: 'en_US',
		} );
	} );

	afterEach( () => {
		global.wcpaySettings = originalSettings;
		window.history.replaceState( originalState, '', originalUrl );
		api.mockReset();
	} );

	it( 'finalizes the merchant session on Stripe exit and opens Payments Overview', async () => {
		window.history.replaceState(
			{},
			'',
			'/?source=payment-settings%21&capabilities=card_payments,transfers'
		);
		api.mockResolvedValueOnce( {
			success: true,
			mode: 'live',
			params: {
				promo: 'onboarding-offer',
				from: 'WCPAY_ONBOARDING_WIZARD',
				source: 'payment-settings',
				'wcpay-connection-success': '1',
			},
		} );
		await renderKyc();

		expect( api.mock.calls ).toStrictEqual( [
			[
				{
					path: '/wc/v3/payments/onboarding/kyc/session',
					method: 'POST',
					data: {
						self_assessment: {
							country: 'US',
							business_type: 'company',
							company: { structure: 'single_member_llc' },
							mcc: 'software_services',
						},
						capabilities: 'card_payments,transfers',
						mode: 'live',
					},
				},
			],
		] );
		expect( redirectTo ).not.toHaveBeenCalled();

		await act( async () => {
			await userEvent.click(
				screen.getByRole( 'button', {
					name: 'Finish Stripe onboarding',
				} )
			);
		} );

		expect( api ).toHaveBeenCalledTimes( 2 );
		expect( api.mock.calls[ 1 ] ).toStrictEqual( [
			{
				path: '/wc/v3/payments/onboarding/kyc/finalize',
				method: 'POST',
				data: {
					source: 'payment-settings',
					from: 'WCPAY_ONBOARDING_WIZARD',
				},
			},
		] );
		expect( redirectTo ).toHaveBeenCalledTimes( 1 );
		const [ destination ] = jest.mocked( redirectTo ).mock.calls[ 0 ];
		const url = new URL( destination, window.location.href );
		expect( url.origin ).toBe( window.location.origin );
		expect( url.pathname ).toBe( '/admin.php' );
		expect( Object.fromEntries( url.searchParams ) ).toStrictEqual( {
			page: 'wc-admin',
			path: '/payments/overview',
			source: 'payment-settings',
			from: 'WCPAY_ONBOARDING_WIZARD',
			promo: 'onboarding-offer',
			'wcpay-connection-success': '1',
		} );
	} );

	it( 'shows dev mode warning banner when dev mode is active', async () => {
		global.wcpaySettings.devMode = true;
		global.wcpaySettings.devModeReason = devModeReason;

		const { container } = await renderKyc();

		expect( container ).toHaveTextContent(
			'Your store is in development mode, so payments are simulated. ' +
				'A plugin or custom code turned it on using the wcpay_dev_mode filter. Live accounts can only be set up on your live store. Learn more'
		);
	} );

	it( 'leaves out the development mode reason when there is none', async () => {
		global.wcpaySettings.devMode = true;

		const { container } = await renderKyc();

		expect( container ).toHaveTextContent(
			'Your store is in development mode, so payments are simulated. ' +
				'Live accounts can only be set up on your live store. Learn more'
		);
	} );

	it( 'does not show dev mode warning when dev mode is not active', async () => {
		const { container } = await renderKyc();

		expect( container ).not.toHaveTextContent(
			'Your store is in development mode'
		);
	} );
} );
