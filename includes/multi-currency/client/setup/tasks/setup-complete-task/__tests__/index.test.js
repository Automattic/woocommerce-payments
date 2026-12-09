/**
 * External dependencies
 */
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { saveOption } from 'multi-currency/data/actions';
import { WizardTaskContext } from 'multi-currency/interface/functions';
import SetupCompleteTask from '../../setup-complete-task';

jest.mock( 'multi-currency/data/actions', () => ( {
	saveOption: jest.fn(),
} ) );

jest.mock( 'multi-currency/interface/data', () => ( {} ) );
jest.mock( 'multi-currency/data', () => ( {
	useDefaultCurrency: jest.fn().mockReturnValue( {
		code: 'USD',
		rate: 1,
		name: 'United States (US) dollar',
		id: 'usd',
		is_default: true,
		flag: '🇺🇸',
		symbol: '$',
	} ),
} ) );

describe( 'SetupComplete', () => {
	let settingsDescriptor;

	beforeEach( () => {
		saveOption.mockClear();
		settingsDescriptor = Object.getOwnPropertyDescriptor(
			window,
			'wcpaySettings'
		);
		window.wcpaySettings = {
			...window.wcpaySettings,
			multiCurrencySetup: {
				isSetupCompleted: 'no',
			},
		};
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

	it( 'persists setup completion and updates the task list flag when active', () => {
		render(
			<WizardTaskContext.Provider value={ { isActive: true } }>
				<SetupCompleteTask />
			</WizardTaskContext.Provider>
		);

		expect( window.wcpaySettings.multiCurrencySetup.isSetupCompleted ).toBe(
			'yes'
		);
		expect( saveOption ).toHaveBeenCalledTimes( 1 );
		expect( saveOption ).toHaveBeenCalledWith(
			'wcpay_multi_currency_setup_completed',
			true
		);
	} );

	it( 'leaves setup incomplete without persisting when inactive', () => {
		render(
			<WizardTaskContext.Provider value={ { isActive: false } }>
				<SetupCompleteTask />
			</WizardTaskContext.Provider>
		);

		expect( window.wcpaySettings.multiCurrencySetup.isSetupCompleted ).toBe(
			'no'
		);
		expect( saveOption ).not.toHaveBeenCalled();
	} );
} );
