/**
 * @format
 * @jest-environment-options {"url": "http://example.com"}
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

// The HTTPS page is covered in express-checkout-buttons-preview.test.js. This
// file runs on an HTTP page, where Stripe can't render Apple Pay / Google Pay.

jest.mock( '@wordpress/a11y', () => ( {
	...jest.requireActual( '@wordpress/a11y' ),
	speak: jest.fn(),
} ) );

jest.mock( '../stripe-buttons-preview', () => () => (
	<button type="submit">Stripe button mock</button>
) );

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

jest.mock( 'wcpay/data/settings', () => {
	const actual = jest.requireActual( 'wcpay/data/settings' );
	return {
		__esModule: true,
		...actual,
		useWooPayEnabledSettings: () => [ false, jest.fn() ],
		usePaymentRequestEnabledSettings: () => [ true, jest.fn() ],
		useAmazonPayEnabledSettings: () => [ true, jest.fn() ],
		usePaymentRequestButtonSize: () => [ 'medium', jest.fn() ],
		usePaymentRequestButtonBorderRadius: () => [ 4, jest.fn() ],
	};
} );

describe( 'ExpressCheckoutButtonsPreview on an HTTP page', () => {
	it( 'shows the HTTPS notice instead of Apple Pay / Google Pay, and still shows Amazon Pay', () => {
		render( <ExpressCheckoutButtonsPreview /> );

		expect(
			screen.getByText( /ensure your store uses HTTPS/, {
				ignore: '.a11y-speak-region',
			} )
		).toBeInTheDocument();
		expect(
			screen.queryByText( 'Stripe button mock' )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Amazon Pay' } )
		).toBeInTheDocument();
	} );
} );
