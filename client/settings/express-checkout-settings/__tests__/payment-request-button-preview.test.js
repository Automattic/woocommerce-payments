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

// Defaults are set in `beforeEach`.
const mockIsPaymentRequestEnabled = jest.fn();
const mockIsAmazonPayEnabled = jest.fn();
const mockButtonSize = jest.fn();
const mockButtonRadius = jest.fn();

jest.mock( 'wcpay/data/settings', () => {
	const actual = jest.requireActual( 'wcpay/data/settings' );
	return {
		__esModule: true,
		...actual,
		useWooPayEnabledSettings: () => [ false, jest.fn() ],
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
	beforeEach( () => {
		mockIsPaymentRequestEnabled.mockReturnValue( true );
		mockIsAmazonPayEnabled.mockReturnValue( false );
		mockButtonSize.mockReturnValue( 'medium' );
		mockButtonRadius.mockReturnValue( 4 );
	} );

	afterEach( () => {
		jest.clearAllMocks();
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
		// Amazon Pay is disabled by default.
		expect(
			screen.queryByRole( 'button', { name: 'Amazon Pay' } )
		).not.toBeInTheDocument();
	} );

	it( 'renders the Amazon Pay placeholder when Amazon Pay is enabled', async () => {
		mockIsAmazonPayEnabled.mockReturnValue( true );
		mockButtonSize.mockReturnValue( 'large' );
		mockButtonRadius.mockReturnValue( 12 );

		render( <PaymentRequestButtonPreview /> );

		const amazonPayButton = await screen.findByRole( 'button', {
			name: 'Amazon Pay',
		} );
		expect( amazonPayButton ).toHaveStyle( {
			height: '55px',
			borderRadius: '12px',
		} );
		expect( screen.getByText( 'Stripe button mock' ) ).toBeInTheDocument();
	} );

	it( 'renders the Amazon Pay placeholder when it is the only enabled express checkout', async () => {
		mockIsPaymentRequestEnabled.mockReturnValue( false );
		mockIsAmazonPayEnabled.mockReturnValue( true );

		render( <PaymentRequestButtonPreview /> );

		expect(
			await screen.findByRole( 'button', { name: 'Amazon Pay' } )
		).toBeInTheDocument();
		expect(
			screen.queryByText( /activate at least one express checkout/, {
				ignore: '.a11y-speak-region',
			} )
		).not.toBeInTheDocument();
	} );

	it( 'asks to activate an express checkout when all of them are disabled', async () => {
		mockIsPaymentRequestEnabled.mockReturnValue( false );

		render( <PaymentRequestButtonPreview /> );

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

		render( <PaymentRequestButtonPreview /> );

		expect(
			await screen.findByRole( 'button', { name: 'Amazon Pay' } )
		).toHaveStyle( { borderRadius: '0px' } );
	} );
} );
