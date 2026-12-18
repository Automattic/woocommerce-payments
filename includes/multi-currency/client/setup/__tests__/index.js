/** @format */

/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import MultiCurrencySetup from '../tasks/multi-currency-setup';

/**
 * Internal dependencies
 */
import MultiCurrencySetupPage from '..';

jest.mock( '../tasks/multi-currency-setup', () => jest.fn() );

describe( 'MultiCurrencySetupPage()', () => {
	let settingsDescriptor;

	beforeEach( () => {
		settingsDescriptor = Object.getOwnPropertyDescriptor(
			window,
			'wcpaySettings'
		);
		MultiCurrencySetup.mockReset();
		MultiCurrencySetup.mockReturnValue( <p>Multi-Currency setup page</p> );
	} );

	afterEach( () => {
		if ( settingsDescriptor ) {
			Object.defineProperty(
				window,
				'wcpaySettings',
				settingsDescriptor
			);
		} else {
			delete window.wcpaySettings;
		}
	} );

	it( 'renders the setup wizard with the stored completion state', () => {
		window.wcpaySettings = {
			...window.wcpaySettings,
			multiCurrencySetup: { isSetupCompleted: 'no' },
		};

		const { rerender } = render( <MultiCurrencySetupPage /> );

		expect( screen.getByText( 'Multi-Currency setup page' ) ).toBeVisible();
		expect( MultiCurrencySetup.mock.lastCall[ 0 ] ).toMatchObject( {
			isSetupCompleted: 'no',
		} );

		window.wcpaySettings.multiCurrencySetup.isSetupCompleted = 'yes';
		rerender( <MultiCurrencySetupPage /> );

		expect( MultiCurrencySetup.mock.lastCall[ 0 ] ).toMatchObject( {
			isSetupCompleted: 'yes',
		} );
	} );
} );
