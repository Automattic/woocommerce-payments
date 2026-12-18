/**
 * @format
 * @jest-environment-options {"url": "https://example.com"}
 */

/**
 * External dependencies
 */
import React from 'react';
import { render as baseRender, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import PaymentRequestButtonPreview from '../payment-request-button-preview';
import {
	usePaymentRequestEnabledSettings,
	useWooPayEnabledSettings,
} from 'wcpay/data/settings';

jest.mock( '@wordpress/a11y', () => ( {
	...jest.requireActual( '@wordpress/a11y' ),
	speak: jest.fn(),
} ) );

jest.mock(
	'wcpay/express-checkout/block-buttons/components/express-checkout-preview',
	() => ( {
		ExpressCheckoutPreviewComponent: () => (
			<button type="submit">Stripe button mock</button>
		),
	} )
);

jest.mock( '@stripe/react-stripe-js', () => ( {
	useStripe: jest.fn(),
} ) );

jest.mock( 'wcpay/data/settings', () => {
	const actual = jest.requireActual( 'wcpay/data/settings' );
	return {
		__esModule: true,
		...actual,
		useWooPayEnabledSettings: jest.fn( () => [ false, jest.fn() ] ),
		usePaymentRequestEnabledSettings: jest.fn( () => [ true, jest.fn() ] ),
	};
} );

jest.mock( 'wcpay/data/pm-promotions', () => {
	const actual = jest.requireActual( 'wcpay/data/pm-promotions' );
	return {
		__esModule: true,
		...actual,
		usePmPromotions: () => ( { pmPromotions: [], isLoading: false } ),
	};
} );

const render = ( ui, options ) =>
	baseRender( ui, {
		wrapper: ( { children } ) => (
			<div
				id="wcpay-express-checkout-settings-container"
				data-method-id="payment_request"
			>
				{ children }
			</div>
		),
		...options,
	} );

// The preview only renders the buttons on an HTTPS page, which the
// `@jest-environment-options` URL above provides. `window.location` cannot be
// swapped out: jsdom marks it unforgeable.
describe( 'PaymentRequestButtonPreview', () => {
	afterEach( () => {
		jest.clearAllMocks();
		useWooPayEnabledSettings.mockReturnValue( [ false, jest.fn() ] );
		usePaymentRequestEnabledSettings.mockReturnValue( [ true, jest.fn() ] );
	} );

	it( 'displays the button preview', async () => {
		render( <PaymentRequestButtonPreview /> );

		expect(
			await screen.findByText( 'Stripe button mock' )
		).toBeInTheDocument();
		expect(
			screen.queryByText(
				/To preview the express checkout buttons, ensure your store uses/,
				{
					ignore: '.a11y-speak-region',
				}
			)
		).not.toBeInTheDocument();
	} );

	it( 'renders the WooPay button preview without injecting the connect iframe', () => {
		useWooPayEnabledSettings.mockReturnValue( [ true, jest.fn() ] );
		usePaymentRequestEnabledSettings.mockReturnValue( [
			false,
			jest.fn(),
		] );

		render( <PaymentRequestButtonPreview /> );

		expect(
			screen.getByRole( 'button', { name: 'WooPay' } )
		).toBeInTheDocument();
		expect(
			document.querySelector( '#woopay-connect-iframe-container' )
		).toBeNull();
	} );
} );
