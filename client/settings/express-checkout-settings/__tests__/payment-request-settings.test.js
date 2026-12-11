/** @format */

/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import PaymentRequestSettings from '../payment-request-settings';
import ExpressCheckoutButtonsPreview from '../express-checkout-buttons-preview';
import {
	usePaymentRequestEnabledSettings,
	usePaymentRequestLocations,
	usePaymentRequestButtonType,
	usePaymentRequestButtonSize,
	usePaymentRequestButtonTheme,
	useWooPayEnabledSettings,
	useExpressCheckoutInPaymentMethodsEnabledSettings,
} from 'wcpay/data/settings';
import WCPaySettingsContext from 'wcpay/settings/wcpay-settings-context';

jest.mock( 'wcpay/data/settings', () => ( {
	usePaymentRequestEnabledSettings: jest.fn(),
	usePaymentRequestLocations: jest.fn(),
	useTestMode: jest.fn().mockReturnValue( [ false ] ),
	usePaymentRequestButtonType: jest.fn().mockReturnValue( [ 'default' ] ),
	usePaymentRequestButtonBorderRadius: jest.fn().mockReturnValue( [ 4 ] ),
	usePaymentRequestButtonSize: jest.fn().mockReturnValue( [ 'small' ] ),
	usePaymentRequestButtonTheme: jest.fn().mockReturnValue( [ 'dark' ] ),
	useWooPayEnabledSettings: jest.fn(),
	useGetAvailablePaymentMethodIds: jest.fn().mockReturnValue( [] ),
	useWooPayShowIncompatibilityNotice: jest.fn().mockReturnValue( false ),
	useExpressCheckoutInPaymentMethodsEnabledSettings: jest.fn(),
	useAmazonPayEnabledSettings: jest
		.fn()
		.mockReturnValue( [ false, jest.fn() ] ),
} ) );

jest.mock( '../express-checkout-buttons-preview' );
ExpressCheckoutButtonsPreview.mockImplementation( () => 'Preview' );

jest.mock( 'utils/express-checkout', () => ( {
	getExpressCheckoutConfig: jest.fn().mockReturnValue( {
		publishableKey: '123',
		accountId: '0001',
		locale: 'en',
	} ),
} ) );

const getMockPaymentRequestEnabledSettings = (
	isEnabled,
	updateIsPaymentRequestEnabledHandler
) => [ isEnabled, updateIsPaymentRequestEnabledHandler ];

const getMockWooPayEnabledSettings = ( isEnabled ) => [ isEnabled ];

const getMockExpressCheckoutInPaymentMethodsEnabledSettings = (
	isEnabled,
	updateIsExpressCheckoutInPaymentMethodsEnabledHandler
) => [ isEnabled, updateIsExpressCheckoutInPaymentMethodsEnabledHandler ];

const getMockPaymentRequestLocations = (
	isCheckoutEnabled,
	isProductPageEnabled,
	isCartEnabled,
	updatePaymentRequestLocationsHandler
) => [
	[
		isCheckoutEnabled && 'checkout',
		isProductPageEnabled && 'product',
		isCartEnabled && 'cart',
	].filter( Boolean ),
	updatePaymentRequestLocationsHandler,
];

// Mock CSS imports to prevent CSS parsing errors due to RangeControl.
jest.mock( '../index.scss', () => ( {} ) );

// Suppress CSS parsing errors from components
// eslint-disable-next-line no-console
const originalError = console.error;
beforeAll( () => {
	// eslint-disable-next-line no-console
	console.error = ( ...args ) => {
		// Suppress CSS parsing errors
		if (
			args[ 0 ] &&
			args[ 0 ].message &&
			args[ 0 ].message.includes( 'Could not parse CSS stylesheet' )
		) {
			return;
		}
		originalError.call( console, ...args );
	};
} );

afterAll( () => {
	// eslint-disable-next-line no-console
	console.error = originalError;
} );

const renderWithSettingsProvider = ( ui ) =>
	render(
		<WCPaySettingsContext.Provider
			value={ { accountStatus: {}, featureFlags: {} } }
		>
			{ ui }
		</WCPaySettingsContext.Provider>
	);

describe( 'PaymentRequestSettings', () => {
	const originalSettings = global.wcpaySettings;

	beforeEach( () => {
		// Mock the global wcpaySettings
		global.wcpaySettings = {
			accountStatus: {},
			restUrl: 'http://example.com/wp-json/',
			featureFlags: {
				isDynamicCheckoutPlaceOrderButtonEnabled: true,
			},
		};

		usePaymentRequestEnabledSettings.mockReturnValue(
			getMockPaymentRequestEnabledSettings( true, jest.fn() )
		);

		usePaymentRequestLocations.mockReturnValue(
			getMockPaymentRequestLocations( true, true, true, jest.fn() )
		);

		useWooPayEnabledSettings.mockReturnValue(
			getMockWooPayEnabledSettings( true )
		);

		useExpressCheckoutInPaymentMethodsEnabledSettings.mockReturnValue(
			getMockExpressCheckoutInPaymentMethodsEnabledSettings(
				false,
				jest.fn()
			)
		);
	} );

	afterEach( () => {
		global.wcpaySettings = originalSettings;
	} );

	it( 'renders enable settings with defaults', () => {
		renderWithSettingsProvider(
			<PaymentRequestSettings section="enable" />
		);

		expect( screen.getAllByRole( 'checkbox' ) ).toHaveLength( 5 );
		expect(
			screen.getByRole( 'checkbox', {
				name: 'Enable Apple Pay / Google Pay as express payment buttons',
			} )
		).toBeChecked();
		expect(
			screen.getByRole( 'checkbox', {
				name: 'Enable express checkout methods as options in the payment methods list',
			} )
		).not.toBeChecked();
		for ( const name of [
			'Show on checkout page',
			'Show on product page',
			'Show on cart page',
		] ) {
			expect( screen.getByRole( 'checkbox', { name } ) ).toBeChecked();
		}
	} );

	it( 'renders express checkout in payment methods checkbox when feature flag is enabled', () => {
		renderWithSettingsProvider(
			<PaymentRequestSettings section="enable" />
		);

		expect(
			screen.getByLabelText(
				'Enable express checkout methods as options in the payment methods list'
			)
		).toBeInTheDocument();
	} );

	it( 'does not render express checkout in payment methods checkbox when feature flag is disabled', () => {
		// Mock the feature flag as disabled
		global.wcpaySettings.featureFlags.isDynamicCheckoutPlaceOrderButtonEnabled = false;

		renderWithSettingsProvider(
			<PaymentRequestSettings section="enable" />
		);

		expect(
			screen.queryByLabelText(
				'Enable express checkout methods as options in the payment methods list'
			)
		).not.toBeInTheDocument();
	} );

	it( 'triggers the hooks when the enable setting is being interacted with', async () => {
		const updateIsPaymentRequestEnabledHandler = jest.fn();

		usePaymentRequestEnabledSettings.mockReturnValue(
			getMockPaymentRequestEnabledSettings(
				true,
				updateIsPaymentRequestEnabledHandler
			)
		);

		renderWithSettingsProvider(
			<PaymentRequestSettings section="enable" />
		);

		expect( updateIsPaymentRequestEnabledHandler ).not.toHaveBeenCalled();

		expect(
			screen.getByLabelText( 'Show on checkout page' )
		).toBeChecked();
		expect( screen.getByLabelText( 'Show on product page' ) ).toBeChecked();
		expect( screen.getByLabelText( 'Show on cart page' ) ).toBeChecked();

		await userEvent.click(
			screen.getByLabelText( /Enable Apple Pay.*express payment buttons/ )
		);
		expect( updateIsPaymentRequestEnabledHandler ).toHaveBeenCalledWith(
			false
		);
	} );

	it( 'triggers the express checkout in payment methods hook when the checkbox is interacted with', async () => {
		const updateIsExpressCheckoutInPaymentMethodsEnabledHandler = jest.fn();

		useExpressCheckoutInPaymentMethodsEnabledSettings.mockReturnValue(
			getMockExpressCheckoutInPaymentMethodsEnabledSettings(
				true,
				updateIsExpressCheckoutInPaymentMethodsEnabledHandler
			)
		);

		renderWithSettingsProvider(
			<PaymentRequestSettings section="enable" />
		);

		const checkbox = screen.getByLabelText(
			'Enable express checkout methods as options in the payment methods list'
		);

		expect( checkbox ).toBeChecked();
		expect(
			updateIsExpressCheckoutInPaymentMethodsEnabledHandler
		).not.toHaveBeenCalled();

		await userEvent.click( checkbox );
		expect(
			updateIsExpressCheckoutInPaymentMethodsEnabledHandler
		).toHaveBeenCalledWith( false );
	} );

	it( 'renders general settings with defaults', () => {
		renderWithSettingsProvider(
			<PaymentRequestSettings section="general" />
		);

		// confirm settings labels
		expect(
			screen.queryByRole( 'combobox', { name: 'Call to action' } )
		).toBeInTheDocument();
		expect( screen.queryByText( 'Button size' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Theme' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Preview' ) ).toBeInTheDocument();

		// confirm radio button groups displayed
		const [ sizeRadio, themeRadio ] = screen.queryAllByRole( 'radio' );

		expect( sizeRadio ).toBeInTheDocument();
		expect( themeRadio ).toBeInTheDocument();

		// confirm default values
		expect(
			screen.getByRole( 'combobox', {
				name: 'Call to action',
			} )
		).toHaveValue( 'default' );
		expect( screen.getByLabelText( 'Small (40 px)' ) ).toBeChecked();
		expect( screen.getByLabelText( /Dark/ ) ).toBeChecked();
	} );

	it( 'triggers the location update handler when checking location checkboxes', async () => {
		const updatePaymentRequestLocationsHandler = jest.fn();
		usePaymentRequestLocations.mockReturnValue(
			getMockPaymentRequestLocations(
				false,
				false,
				false,
				updatePaymentRequestLocationsHandler
			)
		);
		renderWithSettingsProvider(
			<PaymentRequestSettings section="enable" />
		);

		expect( updatePaymentRequestLocationsHandler ).not.toHaveBeenCalled();

		await userEvent.click(
			screen.getByLabelText( /Show on checkout page/ )
		);
		expect( updatePaymentRequestLocationsHandler ).toHaveBeenLastCalledWith(
			'checkout',
			true
		);

		await userEvent.click(
			screen.getByLabelText( /Show on product page/ )
		);
		expect( updatePaymentRequestLocationsHandler ).toHaveBeenLastCalledWith(
			'product',
			true
		);

		await userEvent.click( screen.getByLabelText( /Show on cart page/ ) );
		expect( updatePaymentRequestLocationsHandler ).toHaveBeenLastCalledWith(
			'cart',
			true
		);
	} );

	it( 'triggers the hooks when the general settings are being interacted with', async () => {
		const setButtonTypeMock = jest.fn();
		const setButtonSizeMock = jest.fn();
		const setButtonThemeMock = jest.fn();

		usePaymentRequestButtonType.mockReturnValue( [
			'default',
			setButtonTypeMock,
		] );
		usePaymentRequestButtonSize.mockReturnValue( [
			'small',
			setButtonSizeMock,
		] );
		usePaymentRequestButtonTheme.mockReturnValue( [
			'dark',
			setButtonThemeMock,
		] );

		renderWithSettingsProvider(
			<PaymentRequestSettings section="general" />
		);

		expect( setButtonTypeMock ).not.toHaveBeenCalled();
		expect( setButtonSizeMock ).not.toHaveBeenCalled();
		expect( setButtonThemeMock ).not.toHaveBeenCalled();

		await userEvent.click( screen.getByLabelText( /Light/ ) );
		expect( setButtonThemeMock ).toHaveBeenCalledWith( 'light' );

		await userEvent.selectOptions(
			screen.getByRole( 'combobox', {
				name: 'Call to action',
			} ),
			'book'
		);
		expect( setButtonTypeMock ).toHaveBeenCalledWith(
			'book',
			expect.anything()
		);

		await userEvent.click( screen.getByLabelText( 'Large (55 px)' ) );
		expect( setButtonSizeMock ).toHaveBeenCalledWith( 'large' );
	} );

	it( 'disables and overrides location checkboxes when express checkout in payment methods is enabled', () => {
		useExpressCheckoutInPaymentMethodsEnabledSettings.mockReturnValue(
			getMockExpressCheckoutInPaymentMethodsEnabledSettings(
				true,
				jest.fn()
			)
		);

		usePaymentRequestLocations.mockReturnValue(
			getMockPaymentRequestLocations( true, true, true, jest.fn() )
		);

		renderWithSettingsProvider(
			<PaymentRequestSettings section="enable" />
		);

		expect(
			screen.getByLabelText( 'Show on product page' )
		).toBeDisabled();
		expect( screen.getByLabelText( 'Show on cart page' ) ).toBeDisabled();
		expect(
			screen.getByLabelText( 'Show on checkout page' )
		).toBeDisabled();

		expect(
			screen.getByLabelText( 'Show on product page' )
		).not.toBeChecked();
		expect(
			screen.getByLabelText( 'Show on cart page' )
		).not.toBeChecked();
		expect(
			screen.getByLabelText( 'Show on checkout page' )
		).toBeChecked();
	} );

	it( 'keeps location checkboxes interactive when express checkout in payment methods is disabled', async () => {
		const updatePaymentRequestLocationsHandler = jest.fn();

		useExpressCheckoutInPaymentMethodsEnabledSettings.mockReturnValue(
			getMockExpressCheckoutInPaymentMethodsEnabledSettings(
				false,
				jest.fn()
			)
		);

		usePaymentRequestLocations.mockReturnValue(
			getMockPaymentRequestLocations(
				true,
				true,
				true,
				updatePaymentRequestLocationsHandler
			)
		);

		renderWithSettingsProvider(
			<PaymentRequestSettings section="enable" />
		);

		// Location checkboxes should still be interactive when express checkout in payment methods is disabled
		await userEvent.click(
			screen.getByLabelText( 'Show on product page' )
		);
		expect( updatePaymentRequestLocationsHandler ).toHaveBeenLastCalledWith(
			'product',
			false
		);
	} );

	it( 'should trigger an action to save the checked locations when un-checking the location checkboxes', async () => {
		const updatePaymentRequestLocationsHandler = jest.fn();

		usePaymentRequestLocations.mockReturnValue(
			getMockPaymentRequestLocations(
				true,
				true,
				true,
				updatePaymentRequestLocationsHandler
			)
		);

		renderWithSettingsProvider(
			<PaymentRequestSettings section="enable" />
		);

		// Uncheck each checkbox, and verify them what kind of action should have been called
		await userEvent.click( screen.getByText( 'Show on product page' ) );
		expect( updatePaymentRequestLocationsHandler ).toHaveBeenLastCalledWith(
			'product',
			false
		);

		await userEvent.click( screen.getByText( 'Show on checkout page' ) );
		expect( updatePaymentRequestLocationsHandler ).toHaveBeenLastCalledWith(
			'checkout',
			false
		);

		await userEvent.click( screen.getByText( 'Show on cart page' ) );
		expect( updatePaymentRequestLocationsHandler ).toHaveBeenLastCalledWith(
			'cart',
			false
		);
	} );
} );
