/**
 * External dependencies
 */
import { render } from '@testing-library/react';
import { loadStripe } from '@stripe/stripe-js/pure';

/**
 * Internal dependencies
 */
import StripeButtonsPreview from '../stripe-buttons-preview';

jest.mock( '@stripe/stripe-js/pure', () => ( {
	loadStripe: jest.fn().mockReturnValue( null ),
} ) );
jest.mock(
	'wcpay/express-checkout/block-buttons/components/express-checkout-preview',
	() => ( {
		ExpressCheckoutPreviewComponent: () => null,
	} )
);
jest.mock( 'utils/express-checkout', () => ( {
	getExpressCheckoutConfig: jest.fn().mockReturnValue( {
		publishableKey: 'pk_test_123',
		accountId: 'acct_123',
		locale: 'en',
	} ),
} ) );

const DAHLIA_URL = 'https://js.stripe.com/dahlia/stripe.js';

describe( 'StripeButtonsPreview', () => {
	let originalWcpaySettings;

	beforeEach( () => {
		originalWcpaySettings = global.wcpaySettings;
		global.wcpaySettings = { stripeJsUrl: DAHLIA_URL };
	} );

	afterEach( () => {
		global.wcpaySettings = originalWcpaySettings;
		document.body.innerHTML = '';
	} );

	// Stripe is loaded once per page, so this test also covers that a re-render
	// doesn't load it again.
	it( 'adds the configured Stripe.js tag before loading Stripe, once', () => {
		let sourcesWhenLoading = [];
		loadStripe.mockImplementation( () => {
			sourcesWhenLoading = Array.from(
				document.querySelectorAll(
					'script[src^="https://js.stripe.com/"]'
				)
			).map( ( script ) => script.src );
			return null;
		} );

		const { rerender } = render(
			<StripeButtonsPreview height={ 48 } theme="dark" radius={ 4 } />
		);
		rerender(
			<StripeButtonsPreview height={ 55 } theme="dark" radius={ 4 } />
		);

		expect( sourcesWhenLoading ).toEqual( [
			'https://js.stripe.com/dahlia/stripe.js',
		] );
		expect( loadStripe ).toHaveBeenCalledTimes( 1 );
	} );
} );
