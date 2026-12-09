/**
 * External dependencies
 */
import React from 'react';
import { render, screen, fireEvent } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { useCurrencies, useStoreSettings } from 'multi-currency/data';
import { useSettings, useMultiCurrency } from 'multi-currency/interface/data';
import { WizardTaskContext } from 'multi-currency/interface/functions';
import StoreSettingsTask from '..';

jest.mock( 'multi-currency/data', () => ( {
	useStoreSettings: jest.fn(),
	useCurrencies: jest.fn(),
} ) );
jest.mock( 'multi-currency/interface/data', () => ( {
	useSettings: jest.fn(),
	useMultiCurrency: jest.fn(),
} ) );

const autoCurrencyLabel =
	'Automatically switch customers to their local currency if it has been enabled';
const currencySwitcherLabel =
	'Add a currency switcher to the Storefront theme on breadcrumb section.';

const mockUpdateStoreSettingValues = jest.fn();
const mockSaveStoreSettings = jest.fn();

useCurrencies.mockReturnValue( {
	currencies: {
		enabled: {
			USD: {},
			GBP: {},
		},
		default: {
			code: 'USD',
		},
	},
} );

const mockStoreSettings = ( settings = {}, state = {} ) => {
	useStoreSettings.mockReturnValue( {
		storeSettings: {
			enable_storefront_switcher: false,
			enable_auto_currency: false,
			site_theme: 'Storefront',
			store_url: 'store_path',
			...settings,
		},
		isDirty: false,
		isSaving: false,
		updateStoreSettingValues: mockUpdateStoreSettingValues,
		saveStoreSettings: mockSaveStoreSettings,
		...state,
	} );
};

useSettings.mockReturnValue( {
	saveSettings: jest.fn().mockResolvedValue( {} ),
	isSaving: false,
} );

const setCompletedMock = jest.fn();

const renderTask = () =>
	render(
		<WizardTaskContext.Provider
			value={ { isActive: true, setCompleted: setCompletedMock } }
		>
			<StoreSettingsTask />
		</WizardTaskContext.Provider>
	);

describe( 'Multi-Currency store settings', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockStoreSettings();
		useMultiCurrency.mockReturnValue( [ true, jest.fn() ] );
	} );

	test( 'offers both settings, Preview and Continue in the review step', () => {
		renderTask();
		expect( screen.getByText( 'Review store settings' ) ).toBeVisible();
		expect(
			screen.getByText(
				'These settings can be changed any time by visiting the Multi-Currency settings'
			)
		).toBeVisible();
		expect(
			screen.getByRole( 'checkbox', { name: autoCurrencyLabel } )
		).toHaveAccessibleDescription(
			'Customers will be notified via store alert banner.'
		);
		expect(
			screen.getByRole( 'checkbox', { name: currencySwitcherLabel } )
		).toHaveAccessibleDescription(
			'A currency switcher is also available in your widgets.'
		);
		expect(
			screen.getByRole( 'button', { name: 'Preview' } )
		).toBeEnabled();
		expect(
			screen.getByRole( 'button', { name: 'Continue' } )
		).toBeEnabled();
	} );

	test( 'store settings are default unchecked', () => {
		renderTask();
		expect(
			screen.getByRole( 'checkbox', { name: autoCurrencyLabel } )
		).not.toBeChecked();
		expect(
			screen.getByRole( 'checkbox', { name: currencySwitcherLabel } )
		).not.toBeChecked();
	} );

	test( 'store settings checkbox calls updateStoreSettingValues on click', () => {
		renderTask();
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: autoCurrencyLabel } )
		);
		expect( mockUpdateStoreSettingValues ).toHaveBeenCalledWith( {
			enable_auto_currency: true,
		} );

		fireEvent.click(
			screen.getByRole( 'checkbox', { name: currencySwitcherLabel } )
		);
		expect( mockUpdateStoreSettingValues ).toHaveBeenCalledWith( {
			enable_storefront_switcher: true,
		} );
	} );

	test( 'multi-currency is enabled if it was previously disabled', () => {
		useMultiCurrency.mockReturnValue( [ false, jest.fn() ] );

		renderTask();
		const { saveSettings } = useSettings();
		const [ , updateIsMultiCurrencyEnabled ] = useMultiCurrency();

		fireEvent.click(
			screen.getByRole( 'button', {
				name: /Continue/,
			} )
		);

		expect( saveSettings ).toHaveBeenCalled();
		expect( updateIsMultiCurrencyEnabled ).toHaveBeenCalledWith( true );
		expect( mockSaveStoreSettings ).toHaveBeenCalledWith( true );
	} );

	test( 'store settings are saved with continue button click', () => {
		renderTask();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: /Continue/,
			} )
		);
		expect( mockSaveStoreSettings ).toHaveBeenCalledWith( false );
	} );

	test( 'store settings preview should open a modal with an iframe', () => {
		renderTask();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: /Preview/,
			} )
		);
		expect(
			screen.getByRole( 'dialog', { name: /Preview/ } )
		).toBeInTheDocument();

		expect(
			screen
				.getByRole( 'dialog', { name: /Preview/ } )
				.querySelector( 'iframe' )
		).toHaveAttribute(
			'src',
			'/store_path?is_mc_onboarding_simulation=1&enable_storefront_switcher=false&enable_auto_currency=false'
		);
	} );

	test( 'store settings preview should open a modal with an iframe with the correct settings', () => {
		mockStoreSettings(
			{ enable_storefront_switcher: true },
			{ isDirty: true }
		);

		renderTask();

		fireEvent.click(
			screen.getByRole( 'button', {
				name: /Preview/,
			} )
		);

		expect(
			screen.getByRole( 'dialog', { name: /Preview/ } )
		).toBeInTheDocument();

		expect(
			screen
				.getByRole( 'dialog', { name: /Preview/ } )
				.querySelector( 'iframe' )
		).toHaveAttribute(
			'src',
			'/store_path?is_mc_onboarding_simulation=1&enable_storefront_switcher=true&enable_auto_currency=false'
		);
	} );
} );
