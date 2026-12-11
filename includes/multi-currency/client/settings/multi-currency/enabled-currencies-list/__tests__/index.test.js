/**
 * External dependencies
 */
import React from 'react';
import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import EnabledCurrencies from '../';
import {
	useAvailableCurrencies,
	useCurrencies,
	useDefaultCurrency,
	useEnabledCurrencies,
} from 'multi-currency/data';

import MultiCurrencySettingsContext from 'multi-currency/context';

jest.mock( 'multi-currency/data', () => ( {
	useAvailableCurrencies: jest.fn(),
	useCurrencies: jest.fn(),
	useDefaultCurrency: jest.fn(),
	useEnabledCurrencies: jest.fn(),
} ) );

const availableCurrencies = {
	USD: {
		code: 'USD',
		rate: 1,
		name: 'United States (US) dollar',
		id: 'usd',
		is_default: true,
		flag: '🇺🇸',
		symbol: '$',
	},
	CAD: {
		code: 'CAD',
		rate: '1.206823',
		name: 'Canadian dollar',
		id: 'cad',
		is_default: false,
		flag: '🇨🇦',
		symbol: '$',
	},
	GBP: {
		code: 'GBP',
		rate: '0.708099',
		name: 'Pound sterling',
		id: 'gbp',
		is_default: false,
		flag: '🇬🇧',
		symbol: '£',
	},
	EUR: {
		code: 'EUR',
		rate: '0.826381',
		name: 'Euro',
		id: 'eur',
		is_default: false,
		flag: '🇪🇺',
		symbol: '€',
	},
	AED: {
		code: 'AED',
		rate: '3.6732',
		name: 'United Arab Emirates dirham',
		id: 'aed',
		is_default: false,
		flag: '🇦🇪',
		symbol: 'د.إ',
	},
	CDF: {
		code: 'CDF',
		rate: '2000',
		name: 'Congolese franc',
		id: 'cdf',
		is_default: false,
		flag: '🇨🇩',
		symbol: 'Fr',
	},
	NZD: {
		code: 'NZD',
		rate: '1.387163',
		name: 'New Zealand dollar',
		id: 'nzd',
		is_default: false,
		flag: '🇳🇿',
		symbol: '$',
	},
	DKK: {
		code: 'DKK',
		rate: '6.144615',
		name: 'Danish krone',
		id: 'dkk',
		is_default: false,
		flag: '🇩🇰',
		symbol: 'DKK',
	},
	BIF: {
		code: 'BIF',
		rate: '1974',
		name: 'Burundian franc',
		id: 'bif',
		is_default: false,
		flag: '🇧🇮',
		symbol: 'Fr',
	},
	CLP: {
		code: 'CLP',
		rate: '706.8',
		name: 'Chilean peso',
		id: 'clp',
		is_default: false,
		flag: '🇨🇱',
		symbol: '$',
	},
};

const enabledCurrencies = {
	USD: {
		code: 'USD',
		rate: 1,
		name: 'United States (US) dollar',
		id: 'usd',
		is_default: true,
		flag: '🇺🇸',
		symbol: '$',
	},
	CAD: {
		code: 'CAD',
		rate: '1.42',
		name: 'Canadian dollar',
		id: 'cad',
		is_default: false,
		flag: '🇨🇦',
		symbol: '$',
	},
	GBP: {
		code: 'GBP',
		rate: '0.708099',
		name: 'Pound sterling',
		id: 'gbp',
		is_default: false,
		flag: '🇬🇧',
		symbol: '£',
	},
	EUR: {
		code: 'EUR',
		rate: '0.826381',
		name: 'Euro',
		id: 'eur',
		is_default: false,
		flag: '🇪🇺',
		symbol: '€',
	},
};

const defaultCurrency = {
	code: 'USD',
	rate: 1,
	name: 'United States (US) dollar',
	id: 'usd',
	is_default: true,
	flag: '🇺🇸',
	symbol: '$',
};

useCurrencies.mockReturnValue( {
	currencies: {
		available: availableCurrencies,
		enabled: enabledCurrencies,
		default: defaultCurrency,
	},
	isLoading: false,
} );

useAvailableCurrencies.mockReturnValue( availableCurrencies );

useDefaultCurrency.mockReturnValue( defaultCurrency );

const submitEnabledCurrenciesUpdate = jest.fn();

useEnabledCurrencies.mockReturnValue( {
	enabledCurrencies: enabledCurrencies,
	submitEnabledCurrenciesUpdate,
} );

const containerContext = {
	currencyCodeToShowSettingsFor: null,
	setCurrencyCodeToShowSettingsFor: jest.fn(),
};

const getContainer = () => {
	return render(
		<MultiCurrencySettingsContext.Provider value={ containerContext }>
			<EnabledCurrencies />
		</MultiCurrencySettingsContext.Provider>
	);
};

describe( 'Multi-Currency enabled currencies list', () => {
	const originalGetClientRects = window.HTMLElement.prototype.getClientRects;
	let settingsDescriptor;
	let paymentMethodsMapDescriptor;

	beforeEach( () => {
		jest.clearAllMocks();
		useEnabledCurrencies.mockReturnValue( {
			enabledCurrencies: enabledCurrencies,
			submitEnabledCurrenciesUpdate,
		} );
		settingsDescriptor = Object.getOwnPropertyDescriptor(
			window,
			'wcpaySettings'
		);
		paymentMethodsMapDescriptor = Object.getOwnPropertyDescriptor(
			window,
			'multiCurrencyPaymentMethodsMap'
		);
		window.wcpaySettings = {
			...window.wcpaySettings,
			zeroDecimalCurrencies: [],
		};
		window.multiCurrencyPaymentMethodsMap = {};
		// jsdom has no layout engine, so getClientRects returns empty by default.
		// The Modal's focusOnMount logic relies on it to determine element visibility.
		// See https://github.com/WordPress/gutenberg/blob/trunk/packages/dom/src/focusable.js#L55-L61
		window.HTMLElement.prototype.getClientRects = function () {
			return [ 'mock-client-rect' ];
		};
	} );

	afterEach( () => {
		window.HTMLElement.prototype.getClientRects = originalGetClientRects;
		if ( settingsDescriptor ) {
			Object.defineProperty(
				window,
				'wcpaySettings',
				settingsDescriptor
			);
		} else {
			delete window.wcpaySettings;
		}
		if ( paymentMethodsMapDescriptor ) {
			Object.defineProperty(
				window,
				'multiCurrencyPaymentMethodsMap',
				paymentMethodsMapDescriptor
			);
		} else {
			delete window.multiCurrencyPaymentMethodsMap;
		}
	} );

	test( 'Enabled currencies list renders correctly', () => {
		const { container } = getContainer();
		expect( container ).toMatchSnapshot();
	} );

	test( 'Available currencies modal renders correctly', () => {
		getContainer();
		expect(
			screen.queryByRole( 'dialog', { name: /add enabled currencies/i } )
		).not.toBeInTheDocument();
		fireEvent.click(
			screen.getByRole( 'button', { name: /add\/remove currencies/i } )
		);
		const modal = screen.queryByRole( 'dialog', {
			name: /add enabled currencies/i,
		} );
		expect( modal ).toBeInTheDocument();
		// A different css class is generated on each run due to emotion styled div so the snapshot always fails
		// expect( modal ).toMatchSnapshot();
	} );

	test( 'removes Euro immediately when no payment method depends on it', () => {
		getContainer();
		expect(
			screen.queryByRole( 'dialog', { name: /remove euro/i } )
		).not.toBeInTheDocument();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: /remove euro as an enabled currency/i,
			} )
		);
		const modal = screen.queryByRole( 'dialog', { name: /remove euro/i } );
		expect( modal ).not.toBeInTheDocument();
		expect( submitEnabledCurrenciesUpdate ).toHaveBeenCalledTimes( 1 );
		expect( submitEnabledCurrenciesUpdate ).toHaveBeenCalledWith( [
			'USD',
			'CAD',
			'GBP',
		] );
	} );

	test( 'does not remove another currency when deleting one that is already disabled', () => {
		const mutableEnabledCurrencies = { ...enabledCurrencies };
		useEnabledCurrencies.mockReturnValue( {
			enabledCurrencies: mutableEnabledCurrencies,
			submitEnabledCurrenciesUpdate,
		} );
		getContainer();
		delete mutableEnabledCurrencies.CAD;

		fireEvent.click(
			screen.getByRole( 'button', {
				name: /remove canadian dollar as an enabled currency/i,
			} )
		);

		expect( submitEnabledCurrenciesUpdate ).not.toHaveBeenCalled();
	} );

	test( 'lists dependent payment methods and requires confirmation before removing Euro', () => {
		window.multiCurrencyPaymentMethodsMap = {
			EUR: {
				giropay: 'giropay',
				sofort: 'Sofort',
				sepa_debit: 'SEPA Direct Debit',
			},
		};
		getContainer();
		expect(
			screen.queryByRole( 'dialog', { name: /remove euro/i } )
		).not.toBeInTheDocument();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: /remove euro as an enabled currency/i,
			} )
		);
		const modal = within(
			screen.getByRole( 'dialog', { name: 'Remove Euro' } )
		);
		const currency = modal.getByText( 'Euro (EUR €)', {
			selector: 'strong',
		} );
		expect( currency ).toBeVisible();
		expect( currency.closest( 'p' ) ).toHaveTextContent(
			'Are you sure you want to remove Euro (EUR €)? Your customers will no longer be able to pay in this currency ' +
				'and use payment methods listed below.'
		);
		expect(
			modal.getByText(
				'You can add Euro (EUR €) again at any time in Multi-Currency settings.'
			)
		).toBeVisible();
		expect(
			modal.getAllByRole( 'listitem' ).map( ( item ) => item.textContent )
		).toStrictEqual( [ 'Giropay', 'Sofort', 'SEPA Direct Debit' ] );
		expect( modal.getByRole( 'button', { name: 'Close' } ) ).toBeEnabled();
		expect( modal.getByRole( 'button', { name: 'Cancel' } ) ).toBeEnabled();
		expect( submitEnabledCurrenciesUpdate ).not.toHaveBeenCalled();
		fireEvent.click( modal.getByRole( 'button', { name: 'Remove' } ) );
		expect( submitEnabledCurrenciesUpdate ).toHaveBeenCalledTimes( 1 );
		expect( submitEnabledCurrenciesUpdate ).toHaveBeenCalledWith( [
			'USD',
			'CAD',
			'GBP',
		] );
	} );

	test( 'Search input should be focused when modal opens', async () => {
		getContainer();
		await userEvent.click(
			screen.getByRole( 'button', {
				name: /add\/remove currencies/i,
			} )
		);
		await waitFor( () => {
			expect( screen.getByRole( 'searchbox' ) ).toHaveFocus();
		} );
	} );

	test( 'Modal should clear search term on cancel and update selected', async () => {
		for ( const name of [ /cancel/i, /update selected/i ] ) {
			getContainer();
			await userEvent.click(
				screen.getByRole( 'button', {
					name: /add\/remove currencies/i,
				} )
			);
			await userEvent.type( screen.getByRole( 'searchbox' ), 'dollar' );
			await userEvent.click(
				screen.getByRole( 'button', {
					name,
				} )
			);
			await userEvent.click(
				screen.getByRole( 'button', {
					name: /add\/remove currencies/i,
				} )
			);
			expect(
				screen.queryByDisplayValue( 'dollar' )
			).not.toBeInTheDocument();
			cleanup();
		}
	} );
} );
