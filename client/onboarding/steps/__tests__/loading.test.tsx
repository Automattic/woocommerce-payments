/**
 * External dependencies
 */
import React from 'react';
import { render } from '@testing-library/react';
/**
 * Internal dependencies
 */
import Loading from '../loading';
import { OnboardingContextProvider } from '../../context';
import { Stepper } from 'components/stepper';
import { redirectTo } from 'wcpay/utils/navigation';

// Mock wcpaySettings
declare const global: {
	wcpaySettings: {
		connectUrl: string;
	};
};

// jsdom marks `window.location` unforgeable, so the redirect is asserted
// through the `redirectTo` helper the step calls.
jest.mock( 'wcpay/utils/navigation', () => ( {
	redirectTo: jest.fn(),
} ) );

describe( 'Loading', () => {
	it( 'redirects to Connect with the merchant self-assessment and source', () => {
		const originalSettings = global.wcpaySettings;
		const originalState = window.history.state;
		const originalUrl = window.location.href;
		global.wcpaySettings = {
			...originalSettings,
			connectUrl: 'https://store.example/wp-admin/connect?onboarding=1',
		};

		try {
			window.history.replaceState(
				{},
				'',
				'/?source=payments-settings%21'
			);
			render(
				<OnboardingContextProvider
					initialData={ {
						country: 'US',
						business_type: 'individual',
						mcc: 'most_popular__software_services',
					} }
				>
					<Stepper>{ [ <Loading key="loading" /> ] }</Stepper>
				</OnboardingContextProvider>
			);

			expect( redirectTo ).toHaveBeenCalledTimes( 1 );
			const [ destination ] = jest.mocked( redirectTo ).mock.calls[ 0 ];
			const url = new URL( destination );
			expect( url.origin ).toBe( 'https://store.example' );
			expect( url.pathname ).toBe( '/wp-admin/connect' );
			expect( Object.fromEntries( url.searchParams ) ).toStrictEqual( {
				onboarding: '1',
				'self_assessment[country]': 'US',
				'self_assessment[business_type]': 'individual',
				'self_assessment[mcc]': 'most_popular__software_services',
				source: 'payments-settings',
				from: 'WCPAY_ONBOARDING_WIZARD',
			} );
		} finally {
			global.wcpaySettings = originalSettings;
			window.history.replaceState( originalState, '', originalUrl );
		}
	} );
} );
