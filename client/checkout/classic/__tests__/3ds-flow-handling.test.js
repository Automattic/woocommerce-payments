/**
 * Internal dependencies
 */
import { showAuthenticationModalIfRequired } from '../3ds-flow-handling';
import { redirectTo } from 'wcpay/utils/navigation';

// jsdom marks `window.location` unforgeable and refuses cross-document
// navigation, so the redirect goes through the `redirectTo` helper.
jest.mock( 'wcpay/utils/navigation', () => ( {
	redirectTo: jest.fn(),
} ) );

describe( 'showAuthenticationModalIfRequired', () => {
	const CHECKOUT_PATH = '/checkout/order-pay/123/?key=wc_order_test';
	const CONFIRMATION_PATH = `${ CHECKOUT_PATH }#wcpay-confirm-pi:123:secret:nonce`;
	const VERIFIED_DESTINATION =
		'https://example.com/checkout/order-received/123/';
	let originalUrl;
	let originalState;
	let savePayment;

	beforeEach( () => {
		originalUrl = window.location.href;
		originalState = history.state;
	} );

	afterEach( () => {
		history.replaceState( originalState, '', originalUrl );
		savePayment?.remove();
		savePayment = undefined;
	} );

	it( 'preserves the current checkout URL when no confirmation is needed', async () => {
		history.replaceState( { checkout: true }, '', CHECKOUT_PATH );
		const apiMock = {
			confirmIntent: jest.fn( () => true ),
		};

		await showAuthenticationModalIfRequired( apiMock );

		expect( apiMock.confirmIntent ).toHaveBeenCalledWith(
			new URL( CHECKOUT_PATH, window.location.origin ).href,
			false
		);
		expect( window.location.pathname + window.location.search ).toBe(
			'/checkout/order-pay/123/?key=wc_order_test'
		);
		expect( history.state ).toEqual( { checkout: true } );
		expect( redirectTo ).not.toHaveBeenCalled();
	} );

	it( 'clears the confirmation fragment and uses the verified redirect', async () => {
		history.replaceState( null, '', CONFIRMATION_PATH );
		savePayment = document.createElement( 'input' );
		savePayment.type = 'checkbox';
		savePayment.id = 'wc-woocommerce_payments-new-payment-method';
		savePayment.checked = true;
		document.body.appendChild( savePayment );
		const apiMock = {
			confirmIntent: jest.fn().mockResolvedValue( VERIFIED_DESTINATION ),
			waitForStripe: jest.fn().mockResolvedValue(),
		};

		await showAuthenticationModalIfRequired( apiMock );

		expect( apiMock.confirmIntent ).toHaveBeenCalledWith(
			new URL( CONFIRMATION_PATH, window.location.origin ).href,
			true
		);
		expect( window.location.pathname + window.location.search ).toBe(
			'/checkout/order-pay/123/?key=wc_order_test'
		);
		expect( window.location.hash ).toBe( '' );
		expect( redirectTo ).toHaveBeenCalledWith(
			'https://example.com/checkout/order-received/123/'
		);
	} );

	it( 'keeps the confirmation fragment until Stripe.js can start the confirmation', async () => {
		history.replaceState( null, '', CONFIRMATION_PATH );
		const stripeJs = Promise.withResolvers();
		const apiMock = {
			confirmIntent: jest.fn( () => new Promise( () => {} ) ),
			waitForStripe: jest.fn( () => stripeJs.promise ),
		};

		showAuthenticationModalIfRequired( apiMock );
		await Promise.resolve();

		// A reload now still finds the fragment and continues the payment.
		expect( window.location.hash ).toBe(
			'#wcpay-confirm-pi:123:secret:nonce'
		);

		stripeJs.resolve();
		await stripeJs.promise;
		expect( window.location.hash ).toBe( '' );
	} );
} );
