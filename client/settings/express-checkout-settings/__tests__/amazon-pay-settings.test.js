/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import AmazonPaySettings from '../amazon-pay-settings';
import {
	useAmazonPayEnabledSettings,
	useAmazonPayLocations,
	useExpressCheckoutInPaymentMethodsEnabledSettings,
} from 'wcpay/data/settings';
import WCPaySettingsContext from 'wcpay/settings/wcpay-settings-context';

jest.mock( '@stripe/stripe-js/pure', () => ( {
	loadStripe: jest.fn().mockReturnValue( null ),
} ) );
jest.mock( '@stripe/react-stripe-js', () => ( {
	Elements: ( { children } ) => children,
} ) );
jest.mock( 'utils/express-checkout', () => ( {
	getExpressCheckoutConfig: jest.fn().mockReturnValue( {
		publishableKey: 'pk_test_123',
		accountId: 'acct_123',
		locale: 'en',
	} ),
} ) );
jest.mock( '../payment-request-button-preview', () => () => (
	<div>Express checkout buttons preview</div>
) );

jest.mock( 'wcpay/data/settings', () => ( {
	useAmazonPayEnabledSettings: jest.fn(),
	useAmazonPayLocations: jest.fn(),
	usePaymentRequestButtonSize: jest.fn().mockReturnValue( [ 'medium' ] ),
	useWooPayEnabledSettings: jest.fn().mockReturnValue( [ false ] ),
	useGetAvailablePaymentMethodIds: jest
		.fn()
		.mockReturnValue( [ 'amazon_pay' ] ),
	usePaymentRequestEnabledSettings: jest.fn().mockReturnValue( [ false ] ),
	useExpressCheckoutInPaymentMethodsEnabledSettings: jest.fn(),
} ) );

const renderWithSettingsProvider = ( ui ) =>
	render(
		<WCPaySettingsContext.Provider
			value={ { featureFlags: { woopay: false, amazonPay: false } } }
		>
			{ ui }
		</WCPaySettingsContext.Provider>
	);

describe( 'AmazonPaySettings', () => {
	const originalSettings = global.wcpaySettings;

	beforeEach( () => {
		global.wcpaySettings = {
			featureFlags: {
				isDynamicCheckoutPlaceOrderButtonEnabled: true,
			},
		};
		useAmazonPayEnabledSettings.mockReturnValue( [ true, jest.fn() ] );
		useAmazonPayLocations.mockReturnValue( [
			[ 'product', 'cart', 'checkout' ],
			jest.fn(),
		] );
		useExpressCheckoutInPaymentMethodsEnabledSettings.mockReturnValue( [
			false,
			jest.fn(),
		] );
	} );

	afterEach( () => {
		global.wcpaySettings = originalSettings;
	} );

	it( 'triggers the update handler when the enable checkbox is clicked', async () => {
		const updateIsAmazonPayEnabledHandler = jest.fn();
		useAmazonPayEnabledSettings.mockReturnValue( [
			true,
			updateIsAmazonPayEnabledHandler,
		] );

		renderWithSettingsProvider( <AmazonPaySettings section="enable" /> );

		expect( updateIsAmazonPayEnabledHandler ).not.toHaveBeenCalled();

		expect(
			screen.getByLabelText(
				'Enable Amazon Pay as an express payment button'
			)
		).toBeChecked();

		await userEvent.click(
			screen.getByLabelText(
				'Enable Amazon Pay as an express payment button'
			)
		);

		expect( updateIsAmazonPayEnabledHandler ).toHaveBeenCalledTimes( 1 );
		expect( updateIsAmazonPayEnabledHandler ).toHaveBeenCalledWith( false );
	} );

	it( 'renders location checkboxes as checked when locations are enabled', () => {
		useAmazonPayLocations.mockReturnValue( [
			[ 'product', 'cart', 'checkout' ],
			jest.fn(),
		] );

		renderWithSettingsProvider( <AmazonPaySettings section="enable" /> );

		expect(
			screen.getByLabelText( 'Show on checkout page' )
		).toBeChecked();
		expect( screen.getByLabelText( 'Show on product page' ) ).toBeChecked();
		expect( screen.getByLabelText( 'Show on cart page' ) ).toBeChecked();
	} );

	it( 'renders location checkboxes as unchecked when locations are disabled', () => {
		useAmazonPayLocations.mockReturnValue( [ [], jest.fn() ] );

		renderWithSettingsProvider( <AmazonPaySettings section="enable" /> );

		expect(
			screen.getByLabelText( 'Show on checkout page' )
		).not.toBeChecked();
		expect(
			screen.getByLabelText( 'Show on product page' )
		).not.toBeChecked();
		expect(
			screen.getByLabelText( 'Show on cart page' )
		).not.toBeChecked();
	} );

	it( 'disables location checkboxes when Amazon Pay is disabled', () => {
		useAmazonPayEnabledSettings.mockReturnValue( [ false, jest.fn() ] );

		renderWithSettingsProvider( <AmazonPaySettings section="enable" /> );

		expect(
			screen.getByLabelText(
				'Enable Amazon Pay as an express payment button'
			)
		).not.toBeChecked();
		expect(
			screen.getByLabelText( 'Show on checkout page' )
		).toBeDisabled();
		expect(
			screen.getByLabelText( 'Show on product page' )
		).toBeDisabled();
		expect( screen.getByLabelText( 'Show on cart page' ) ).toBeDisabled();
	} );

	it( 'triggers the location update handler when location checkboxes are clicked', async () => {
		const updateAmazonPayLocationsHandler = jest.fn();
		useAmazonPayLocations.mockReturnValue( [
			[ 'product' ],
			updateAmazonPayLocationsHandler,
		] );

		renderWithSettingsProvider( <AmazonPaySettings section="enable" /> );

		expect( updateAmazonPayLocationsHandler ).not.toHaveBeenCalled();

		await userEvent.click(
			screen.getByLabelText( 'Show on checkout page' )
		);
		expect( updateAmazonPayLocationsHandler ).toHaveBeenNthCalledWith(
			1,
			'checkout',
			true
		);

		await userEvent.click(
			screen.getByLabelText( 'Show on product page' )
		);
		expect( updateAmazonPayLocationsHandler ).toHaveBeenNthCalledWith(
			2,
			'product',
			false
		);

		await userEvent.click( screen.getByLabelText( 'Show on cart page' ) );
		expect( updateAmazonPayLocationsHandler ).toHaveBeenNthCalledWith(
			3,
			'cart',
			true
		);
		expect( updateAmazonPayLocationsHandler ).toHaveBeenCalledTimes( 3 );
	} );

	it( 'disables and overrides location checkboxes when express checkout in payment methods is enabled', () => {
		useExpressCheckoutInPaymentMethodsEnabledSettings.mockReturnValue( [
			true,
			jest.fn(),
		] );

		useAmazonPayLocations.mockReturnValue( [
			[ 'product', 'cart' ],
			jest.fn(),
		] );

		renderWithSettingsProvider( <AmazonPaySettings section="enable" /> );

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

	it( 'renders general settings section with button size options', () => {
		renderWithSettingsProvider( <AmazonPaySettings section="general" /> );

		expect( screen.queryByText( 'Button size' ) ).toBeInTheDocument();

		expect( screen.getAllByRole( 'radio' ) ).toHaveLength( 3 );
		expect(
			screen.getByRole( 'radio', { name: 'Small (40 px)' } )
		).not.toBeChecked();
		expect(
			screen.getByRole( 'radio', { name: 'Medium (48 px)' } )
		).toBeChecked();
		expect(
			screen.getByRole( 'radio', { name: 'Large (55 px)' } )
		).not.toBeChecked();
	} );

	it( 'renders the express checkout buttons preview in the general settings section', () => {
		renderWithSettingsProvider( <AmazonPaySettings section="general" /> );

		expect( screen.getByText( 'Preview' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'Express checkout buttons preview' )
		).toBeInTheDocument();
	} );

	it( 'does not render the preview in the enable section', () => {
		renderWithSettingsProvider( <AmazonPaySettings section="enable" /> );

		expect(
			screen.queryByText( 'Express checkout buttons preview' )
		).not.toBeInTheDocument();
	} );
} );
