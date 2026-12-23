/**
 * External dependencies
 */
import { render } from '@testing-library/react';

jest.mock( '@stripe/stripe-js/pure', () => ( {
	loadStripe: jest.fn(),
} ) );
jest.mock(
	'wcpay/express-checkout/block-buttons/components/express-checkout-preview',
	() => ( {
		// Stripe's `Elements` takes the promise and handles its rejection.
		ExpressCheckoutPreviewComponent: ( { stripe } ) => {
			stripe?.catch( () => {} );
			return null;
		},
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

// The Stripe promise is cached per module, so each test gets a fresh copy.
const loadModules = () => ( {
	StripeButtonsPreview: require( '../stripe-buttons-preview' ).default,
	loadStripe: require( '@stripe/stripe-js/pure' ).loadStripe,
} );

describe( 'StripeButtonsPreview', () => {
	let originalWcpaySettings;

	beforeEach( () => {
		jest.resetModules();
		originalWcpaySettings = global.wcpaySettings;
		global.wcpaySettings = { stripeJsUrl: DAHLIA_URL };
	} );

	afterEach( () => {
		global.wcpaySettings = originalWcpaySettings;
		document.body.innerHTML = '';
	} );

	it( 'adds the configured Stripe.js tag before loading Stripe, once', () => {
		const { StripeButtonsPreview, loadStripe } = loadModules();
		let sourcesWhenLoading = [];
		loadStripe.mockImplementation( () => {
			sourcesWhenLoading = Array.from(
				document.querySelectorAll(
					'script[src^="https://js.stripe.com/"]'
				)
			).map( ( script ) => script.src );
			return Promise.resolve( {} );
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

	it( 'loads Stripe again on the next render after a failed load', async () => {
		const { StripeButtonsPreview, loadStripe } = loadModules();
		loadStripe
			.mockReturnValueOnce( Promise.reject( new Error( 'offline' ) ) )
			.mockReturnValue( Promise.resolve( {} ) );

		const { rerender } = render(
			<StripeButtonsPreview height={ 48 } theme="dark" radius={ 4 } />
		);
		// Let the rejection settle.
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		rerender(
			<StripeButtonsPreview height={ 55 } theme="dark" radius={ 4 } />
		);

		expect( loadStripe ).toHaveBeenCalledTimes( 2 );
	} );
} );
