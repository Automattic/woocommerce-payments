/**
 * External dependencies
 */
import React from 'react';
import { render, screen, fireEvent } from '@testing-library/react';

/**
 * Internal dependencies
 */
import AddCurrenciesTask from '..';
import { WizardTaskContext } from 'multi-currency/interface/functions';
import {
	useCurrencies,
	useAvailableCurrencies,
	useDefaultCurrency,
	useEnabledCurrencies,
} from 'multi-currency/data';

jest.mock( 'multi-currency/data', () => ( {
	useCurrencies: jest.fn(),
	useAvailableCurrencies: jest.fn(),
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
	AUD: {
		code: 'AUD',
		rate: 1.79,
		name: 'Australian dollar',
		id: 'aud',
		is_default: false,
		flag: '🇦🇺',
		symbol: '$',
	},
	JPY: {
		code: 'JPY',
		rate: 1,
		name: 'Japanese yen',
		id: 'jpy',
		is_default: false,
		flag: '🇯🇵',
		symbol: '¥',
	},
	INR: {
		code: 'INR',
		rate: 1,
		name: 'Indian rupee',
		id: 'inr',
		is_default: false,
		flag: '🇮🇳',
		symbol: '₹',
		is_zero_decimal: false,
		last_updated: 1630070442,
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

const defaultCurrency = availableCurrencies.USD;
const enabledCurrencies = { USD: defaultCurrency };
const submitEnabledCurrenciesUpdate = jest.fn();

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

const setCompletedMock = jest.fn();

const renderTask = () =>
	render(
		<WizardTaskContext.Provider
			value={ { isActive: true, setCompleted: setCompletedMock } }
		>
			<AddCurrenciesTask />
		</WizardTaskContext.Provider>
	);

const recommendedCurrencyLabels = [
	/Euro \(€ EUR\)/,
	/Japanese yen \(¥ JPY\)/,
	/Pound sterling \(£ GBP\)/,
	/Australian dollar \(\$ AUD\)/,
	/Canadian dollar \(\$ CAD\)/,
	/Indian rupee \(₹ INR\)/,
];

const getCurrencyCheckbox = ( name ) =>
	screen.getByRole( 'checkbox', { name } );

const getSearch = () => screen.getByRole( 'searchbox', { name: 'Search' } );

describe( 'Multi-Currency enabled currencies list', () => {
	let settingsDescriptor;

	beforeEach( () => {
		jest.clearAllMocks();
		settingsDescriptor = Object.getOwnPropertyDescriptor(
			window,
			'wcpaySettings'
		);
		window.wcpaySettings = {
			...window.wcpaySettings,
			zeroDecimalCurrencies: [],
		};
		useAvailableCurrencies.mockReturnValue( availableCurrencies );
		useEnabledCurrencies.mockReturnValue( {
			enabledCurrencies,
			submitEnabledCurrenciesUpdate,
		} );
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

	test( 'shows the default currency and the available currency sections', () => {
		renderTask();

		expect( screen.getByText( 'Add currencies' ) ).toBeVisible();
		const storeCurrency = screen.getByText(
			'United States (US) dollar ($ USD)',
			{ selector: 'strong' }
		);
		expect( storeCurrency ).toBeVisible();
		expect( storeCurrency.closest( 'p' ) ).toHaveTextContent(
			"Your store's default currency is United States (US) dollar ($ USD)."
		);
		const recommendedHeading = screen.getByRole( 'heading', {
			name: 'Recommended currencies',
		} );
		const allCurrenciesHeading = screen.getByRole( 'heading', {
			name: 'All currencies',
		} );
		expect( recommendedHeading ).toBeVisible();
		expect( allCurrenciesHeading ).toBeVisible();

		const currencyChoices = screen.getAllByRole( 'checkbox' );
		const recommendedChoices = currencyChoices.filter(
			( choice ) =>
				recommendedHeading.compareDocumentPosition( choice ) ===
					Node.DOCUMENT_POSITION_FOLLOWING &&
				allCurrenciesHeading.compareDocumentPosition( choice ) ===
					Node.DOCUMENT_POSITION_PRECEDING
		);
		expect( recommendedChoices ).toHaveLength( 6 );
		for ( const label of recommendedCurrencyLabels ) {
			expect( recommendedChoices ).toContain(
				getCurrencyCheckbox( label )
			);
		}
		expect( getSearch() ).toHaveAttribute(
			'placeholder',
			'Search currencies'
		);
		expect( getSearch() ).toHaveValue( '' );
		for ( const label of [
			/United Arab Emirates dirham \(د\.إ AED\)/,
			/Congolese franc \(Fr CDF\)/,
			/Danish krone \(DKK\)/,
			/Burundian franc \(Fr BIF\)/,
			/Chilean peso \(\$ CLP\)/,
		] ) {
			expect( getCurrencyCheckbox( label ) ).not.toBeChecked();
		}
		expect( currencyChoices ).toHaveLength( 11 );
		expect(
			screen.getByRole( 'button', { name: 'Add 6 currencies' } )
		).toBeEnabled();
	} );

	test( 'recommended currencies are checked by default', () => {
		renderTask();

		for ( const label of recommendedCurrencyLabels ) {
			expect( getCurrencyCheckbox( label ) ).toBeChecked();
		}
	} );

	test( 'the displayed store currency cannot be selected', () => {
		renderTask();

		expect(
			screen.queryByRole( 'checkbox', {
				name: /United States \(US\) dollar/,
			} )
		).not.toBeInTheDocument();
	} );

	test.each( [
		[ 'name', 'Danish krone', /Danish krone \(DKK\)/, /Euro/, false ],
		[ 'code', 'BIF', /Burundian franc \(Fr BIF\)/, /Euro/, false ],
		[ 'symbol', '€', /Euro \(€ EUR\)/, /Danish krone/, true ],
	] )(
		'currency search works with currency %s',
		( _field, search, result, excluded, checked ) => {
			renderTask();

			fireEvent.change( getSearch(), { target: { value: search } } );

			expect( getSearch() ).toHaveValue( search );
			expect(
				screen.getByRole( 'button', { name: 'Reset search' } )
			).toBeEnabled();
			expect(
				screen.getByRole( 'heading', {
					name: 'Search results (1 currencies)',
				} )
			).toBeVisible();
			expect(
				screen.queryByRole( 'heading', {
					name: 'Recommended currencies',
				} )
			).not.toBeInTheDocument();
			expect(
				screen.queryByRole( 'heading', { name: 'All currencies' } )
			).not.toBeInTheDocument();
			expect( screen.getAllByRole( 'checkbox' ) ).toHaveLength( 1 );
			expect( getCurrencyCheckbox( result ) ).toBeVisible();
			expect( getCurrencyCheckbox( result ).checked ).toBe( checked );
			expect(
				screen.queryByRole( 'checkbox', { name: excluded } )
			).not.toBeInTheDocument();
			expect(
				screen.getByRole( 'button', { name: 'Add 6 currencies' } )
			).toBeEnabled();
		}
	);

	test( 'requires a selection and shows singular and plural add actions', () => {
		useAvailableCurrencies.mockReturnValue( {
			USD: availableCurrencies.USD,
			EUR: availableCurrencies.EUR,
			GBP: availableCurrencies.GBP,
		} );
		renderTask();

		fireEvent.click( getCurrencyCheckbox( /Euro/ ) );
		fireEvent.click( getCurrencyCheckbox( /Pound sterling/ ) );
		expect(
			screen.getByRole( 'button', { name: 'Add currencies' } )
		).toBeDisabled();

		fireEvent.click( getCurrencyCheckbox( /Euro/ ) );
		expect(
			screen.getByRole( 'button', { name: 'Add 1 currency' } )
		).toBeEnabled();

		fireEvent.click( getCurrencyCheckbox( /Pound sterling/ ) );
		expect(
			screen.getByRole( 'button', { name: 'Add 2 currencies' } )
		).toBeEnabled();
	} );

	test( 'shows the enabled currencies and Continue when all currencies are already enabled', () => {
		useEnabledCurrencies.mockReturnValue( {
			enabledCurrencies: availableCurrencies,
			submitEnabledCurrenciesUpdate,
		} );
		renderTask();

		const storeCurrency = screen.getByText(
			'United States (US) dollar ($ USD)',
			{ selector: 'strong' }
		);
		expect( storeCurrency ).toBeVisible();
		expect( storeCurrency.closest( 'p' ) ).toHaveTextContent(
			"Your store's default currency is United States (US) dollar ($ USD)."
		);
		const enabledCurrenciesText =
			'Canadian dollar ($ CAD), Pound sterling (£ GBP), Euro (€ EUR), United Arab Emirates dirham (د.إ AED), ' +
			'Congolese franc (Fr CDF), Australian dollar ($ AUD), Japanese yen (¥ JPY), Indian rupee (₹ INR), ' +
			'Danish krone (DKK), Burundian franc (Fr BIF), and Chilean peso ($ CLP)';
		const enabledCurrencySummary = screen.getByText(
			enabledCurrenciesText,
			{ selector: 'strong' }
		);
		expect( enabledCurrencySummary ).toBeVisible();
		expect( enabledCurrencySummary.closest( 'p' ) ).toHaveTextContent(
			`You've already added ${ enabledCurrenciesText } to your store.`
		);
		expect( getSearch() ).toHaveAttribute(
			'placeholder',
			'Search currencies'
		);
		expect( getSearch() ).toHaveValue( '' );
		expect( screen.queryAllByRole( 'checkbox' ) ).toHaveLength( 0 );
		expect(
			screen.queryByRole( 'heading', { name: 'Recommended currencies' } )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { name: 'All currencies' } )
		).toBeVisible();
		expect(
			screen.getByRole( 'button', { name: 'Continue' } )
		).toBeEnabled();
	} );

	test( 'saves the selected codes in order and passes the original currencies to the next step', () => {
		useAvailableCurrencies.mockReturnValue( {
			USD: availableCurrencies.USD,
			JPY: availableCurrencies.JPY,
			EUR: availableCurrencies.EUR,
			GBP: availableCurrencies.GBP,
		} );
		renderTask();

		fireEvent.click( getCurrencyCheckbox( /Japanese yen/ ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add 2 currencies' } )
		);

		expect( submitEnabledCurrenciesUpdate ).toHaveBeenCalledTimes( 1 );
		expect( submitEnabledCurrenciesUpdate ).toHaveBeenCalledWith( [
			'EUR',
			'GBP',
			'USD',
		] );
		expect( setCompletedMock ).toHaveBeenCalledWith(
			{ initialCurrencies: [ 'USD' ] },
			'multi-currency-settings'
		);
	} );
} );
