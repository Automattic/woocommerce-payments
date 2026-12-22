/**
 * @format
 * @jest-environment-options {"url": "https://example.com"}
 */

/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import ExpressCheckoutButtonsPreview from '../express-checkout-buttons-preview';

jest.mock( '@wordpress/a11y', () => ( {
	...jest.requireActual( '@wordpress/a11y' ),
	speak: jest.fn(),
} ) );

// Stripe loading is covered in stripe-buttons-preview.test.js.
const mockStripeButtonsPreview = jest.fn( () => (
	<button type="submit">Stripe button mock</button>
) );
jest.mock(
	'../stripe-buttons-preview',
	() => ( props ) => mockStripeButtonsPreview( props )
);

// Render the real placeholder without the lazy chunk, so a missing button is
// really missing and not still loading. The lazy loading itself is covered in
// lazy-amazon-pay-preview.test.js.
jest.mock(
	'wcpay/express-checkout/block-buttons/components/lazy-amazon-pay-preview',
	() => {
		const AmazonPayPreview = jest.requireActual(
			'wcpay/express-checkout/block-buttons/components/amazon-pay-preview'
		).default;
		return ( { fallbackHeight, ...props } ) => (
			<AmazonPayPreview { ...props } />
		);
	}
);

// Defaults are set in `beforeEach`.
const mockIsWooPayEnabled = jest.fn();
const mockIsPaymentRequestEnabled = jest.fn();
const mockIsAmazonPayEnabled = jest.fn();
const mockButtonSize = jest.fn();
const mockButtonRadius = jest.fn();

jest.mock( 'wcpay/data/settings', () => {
	const actual = jest.requireActual( 'wcpay/data/settings' );
	return {
		__esModule: true,
		...actual,
		useWooPayEnabledSettings: () => [ mockIsWooPayEnabled(), jest.fn() ],
		usePaymentRequestEnabledSettings: () => [
			mockIsPaymentRequestEnabled(),
			jest.fn(),
		],
		useAmazonPayEnabledSettings: () => [
			mockIsAmazonPayEnabled(),
			jest.fn(),
		],
		usePaymentRequestButtonSize: () => [ mockButtonSize(), jest.fn() ],
		usePaymentRequestButtonBorderRadius: () => [
			mockButtonRadius(),
			jest.fn(),
		],
	};
} );

// The Apple Pay / Google Pay preview only renders on an HTTPS page, which the
// `@jest-environment-options` URL above provides. `window.location` cannot be
// swapped out: jsdom marks it unforgeable.
describe( 'ExpressCheckoutButtonsPreview', () => {
	beforeEach( () => {
		mockIsWooPayEnabled.mockReturnValue( false );
		mockIsPaymentRequestEnabled.mockReturnValue( true );
		mockIsAmazonPayEnabled.mockReturnValue( false );
		mockButtonSize.mockReturnValue( 'medium' );
		mockButtonRadius.mockReturnValue( 4 );
	} );

	afterEach( () => {
		jest.clearAllMocks();
	} );

	it( 'displays the button preview', async () => {
		render( <ExpressCheckoutButtonsPreview /> );

		expect( screen.getByText( 'Preview' ) ).toBeInTheDocument();
		expect(
			screen.getByText( /The button layout on your store may differ/ )
		).toBeInTheDocument();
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
		// Amazon Pay is disabled by default.
		expect(
			screen.queryByRole( 'button', { name: 'Amazon Pay' } )
		).not.toBeInTheDocument();
	} );

	it( 'renders the Amazon Pay placeholder when Amazon Pay is enabled', async () => {
		mockIsAmazonPayEnabled.mockReturnValue( true );
		mockButtonSize.mockReturnValue( 'large' );
		mockButtonRadius.mockReturnValue( 12 );

		render( <ExpressCheckoutButtonsPreview /> );

		const amazonPayButton = await screen.findByRole( 'button', {
			name: 'Amazon Pay',
		} );
		expect( amazonPayButton ).toHaveStyle( {
			height: '55px',
			borderRadius: '12px',
		} );
		expect( mockStripeButtonsPreview ).toHaveBeenLastCalledWith(
			expect.objectContaining( { height: 55, radius: 12 } )
		);
	} );

	it( 'renders only the Amazon Pay placeholder when it is the only enabled express checkout', async () => {
		mockIsPaymentRequestEnabled.mockReturnValue( false );
		mockIsAmazonPayEnabled.mockReturnValue( true );

		render( <ExpressCheckoutButtonsPreview /> );

		expect(
			await screen.findByRole( 'button', { name: 'Amazon Pay' } )
		).toBeInTheDocument();
		// Without Apple Pay / Google Pay, the page doesn't set up Stripe.
		expect(
			screen.queryByText( 'Stripe button mock' )
		).not.toBeInTheDocument();
		expect(
			screen.queryByText( /activate at least one express checkout/, {
				ignore: '.a11y-speak-region',
			} )
		).not.toBeInTheDocument();
	} );

	it( 'asks to activate an express checkout when all of them are disabled', async () => {
		mockIsPaymentRequestEnabled.mockReturnValue( false );

		render( <ExpressCheckoutButtonsPreview /> );

		expect(
			await screen.findByText( /activate at least one express checkout/, {
				ignore: '.a11y-speak-region',
			} )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Amazon Pay' } )
		).not.toBeInTheDocument();
	} );

	it( 'renders square Amazon Pay corners when the border radius is 0', async () => {
		mockIsAmazonPayEnabled.mockReturnValue( true );
		mockButtonRadius.mockReturnValue( 0 );

		render( <ExpressCheckoutButtonsPreview /> );

		expect(
			await screen.findByRole( 'button', { name: 'Amazon Pay' } )
		).toHaveStyle( { borderRadius: '0px' } );
	} );

	it( 'renders the WooPay button preview without injecting the connect iframe', () => {
		mockIsWooPayEnabled.mockReturnValue( true );
		mockIsPaymentRequestEnabled.mockReturnValue( false );

		render( <ExpressCheckoutButtonsPreview /> );

		expect(
			screen.getByRole( 'button', { name: 'WooPay' } )
		).toBeInTheDocument();
		expect(
			document.querySelector( '#woopay-connect-iframe-container' )
		).toBeNull();
	} );
} );
