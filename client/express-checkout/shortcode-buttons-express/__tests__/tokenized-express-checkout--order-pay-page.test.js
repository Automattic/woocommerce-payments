/**
 * External dependencies
 */
import { render, screen, waitFor } from '@testing-library/react';
import $ from 'jquery';
import { recordUserEvent } from 'tracks';
import { http, HttpResponse } from 'msw';

/**
 * Internal dependencies
 */
import { server } from 'jest-utils/msw-server';
import { classicPageListeners } from '../../__fixtures__/classic-page';
import { replaceProperties } from '../../__fixtures__/properties';

jest.mock( 'tracks', () => ( {
	recordUserEvent: jest.fn(),
} ) );
jest.mock( '../debounce', () => ( wait, callback ) => callback );

describe( 'Tokenized Express Checkout Element - Pay-for-order page logic', () => {
	let stripeElementMock, stripeInstance, stripeJsTag;
	let listeners, walletCallbacks, restoreGlobals, restoreJQuery;
	const requestListener = jest.fn();
	// MSW passes the URL as a string.
	const onRequestStart = ( { request } ) =>
		requestListener( {
			method: request.method,
			url: new URL( request.url ),
		} );

	const initialize = async () => {
		const stopCollecting = listeners.start();
		try {
			await jest.isolateModulesAsync( async () => {
				await import( '..' );
			} );
		} finally {
			stopCollecting();
		}
	};

	beforeEach( () => {
		stripeJsTag = null;
		// The Stripe origin check looks for the SDK script.
		if ( ! document.getElementById( 'stripe-js' ) ) {
			stripeJsTag = document.createElement( 'script' );
			stripeJsTag.id = 'stripe-js';
			stripeJsTag.src = 'https://js.stripe.com/v3/';
			document.head.appendChild( stripeJsTag );
		}
		listeners = classicPageListeners( $ );
		server.events.on( 'request:start', onRequestStart );
		restoreJQuery = replaceProperties( $, {
			blockUI: jest.fn(),
			unblockUI: jest.fn(),
		} );
		restoreGlobals = replaceProperties( global, {
			$,
			jQuery: $,
			wcpayConfig: {
				order_id: 999,
				key: 'wc_order_fAk3nUmB3R', // gitleaks:allow
				billing_email: 'cheese@toast.com',
			},
			wcpayExpressCheckoutParams: {
				flags: { isEceUsingConfirmationTokens: true },
				nonce: { store_api_nonce: 'store_api_nonce' },
				stripe: {
					accountId: 'acc_id',
					locale: 'it',
					publishableKey: 'stripe_public_key',
				},
				checkout: {
					currency_decimals: 2,
					allowed_shipping_countries: [ 'US' ],
				},
				store_name: 'My fancy store',
				button_context: 'pay_for_order',
				enabled_methods: [ 'payment_request' ],
			},
			Stripe: jest.fn( () => {
				stripeInstance = {
					elements: jest.fn( () => ( {
						create: jest.fn( () => stripeElementMock ),
						submit: jest.fn().mockResolvedValue( {} ),
					} ) ),
					createConfirmationToken: jest.fn().mockResolvedValue( {
						confirmationToken: { id: 'ctoken_saved_shipping' },
					} ),
				};

				return stripeInstance;
			} ),
		} );

		render(
			<div>
				<div className="woocommerce-notices-wrapper" />
				<div id="wcpay-express-checkout-wrapper">
					<div
						id="wcpay-express-checkout-element"
						data-testid="wcpay-express-checkout-element"
						style={ { display: 'none' } }
					/>
				</div>
			</div>
		);

		walletCallbacks = new Map();
		stripeElementMock = {
			mount: jest.fn(),
			on: ( event, callback ) => walletCallbacks.set( event, callback ),
		};
	} );

	afterEach( () => {
		walletCallbacks.clear();
		listeners.dispose();
		stripeJsTag?.remove();
		server.events.removeListener( 'request:start', onRequestStart );
		restoreJQuery();
		restoreGlobals();
	} );

	it( 'should not initialize Stripe if there is no publishable key', async () => {
		global.wcpayExpressCheckoutParams.stripe.publishableKey = '';

		await initialize();

		expect( global.Stripe ).not.toHaveBeenCalled();
		expect( recordUserEvent ).not.toHaveBeenCalled();
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).not.toBeVisible();
		expect( requestListener ).not.toHaveBeenCalled();
	} );

	it( 'opens the wallet at the saved order total without collecting shipping again', async () => {
		const savedShipping = {
			first_name: 'Fake',
			last_name: 'User',
			address_1: '17 Market Square',
			city: 'Bruges',
			postcode: '8000',
			country: 'BE',
		};
		let checkoutRequest;
		server.use(
			http.get( '/wc/store/v1/order/:id', () =>
				HttpResponse.json( {
					needs_shipping: true,
					items: [
						{
							name: 'Cap',
							quantity: 2,
							totals: {
								line_subtotal: '3200',
								currency_minor_unit: 2,
							},
						},
						{
							name: 'T-Shirt',
							quantity: 1,
							totals: {
								line_subtotal: '1800',
								currency_minor_unit: 2,
							},
						},
					],
					totals: {
						currency_code: 'EUR',
						currency_minor_unit: 2,
						total_price: '6510',
						total_shipping: '200',
						total_fees: '1000',
						total_tax: '310',
					},
					shipping_address: savedShipping,
					billing_address: {
						...savedShipping,
						email: 'cheese@toast.com',
					},
				} )
			),
			http.post( '/wc/store/v1/checkout/:id', async ( { request } ) => {
				checkoutRequest = await request.json();
				return HttpResponse.json( {
					payment_result: { payment_status: 'failure' },
					message: 'Your card was declined.',
				} );
			} )
		);

		await initialize();

		await waitFor( () =>
			expect( stripeInstance?.elements ).toHaveBeenCalledWith( {
				mode: 'payment',
				amount: 6510,
				currency: 'eur',
				appearance: expect.anything(),
				locale: 'it',
				paymentMethodTypes: [ 'card' ],
			} )
		);

		expect( requestListener ).toHaveBeenCalledTimes( 1 );
		const [ orderRequest ] = requestListener.mock.calls[ 0 ];
		expect( orderRequest.method ).toBe( 'GET' );
		expect( orderRequest.url.pathname ).toBe( '/wc/store/v1/order/999' );
		expect(
			orderRequest.url.searchParams.getAll( 'billing_email' )
		).toStrictEqual( [ 'cheese@toast.com' ] );
		expect( orderRequest.url.searchParams.getAll( 'key' ) ).toStrictEqual( [
			'wc_order_fAk3nUmB3R', // gitleaks:allow
		] );

		walletCallbacks.get( 'ready' )( {
			availablePaymentMethods: {
				link: false,
				applePay: true,
				googlePay: true,
				paypal: false,
				amazonPay: false,
			},
		} );

		expect( recordUserEvent ).toHaveBeenCalledTimes( 2 );
		expect( recordUserEvent ).toHaveBeenNthCalledWith(
			1,
			'applepay_button_load',
			expect.objectContaining( { source: 'pay_for_order' } )
		);
		expect( recordUserEvent ).toHaveBeenNthCalledWith(
			2,
			'gpay_button_load',
			expect.objectContaining( { source: 'pay_for_order' } )
		);
		expect( stripeElementMock.mount ).toHaveBeenCalledWith(
			'#wcpay-express-checkout-element'
		);
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toBeVisible();

		const click = {
			expressPaymentType: 'google_pay',
			resolve: jest.fn(),
			reject: jest.fn(),
		};
		walletCallbacks.get( 'click' )( click );

		expect( click.reject ).not.toHaveBeenCalled();
		expect( click.resolve ).toHaveBeenCalledTimes( 1 );
		const [ walletOptions ] = click.resolve.mock.calls[ 0 ];
		expect( walletOptions.shippingAddressRequired ).toBe( false );
		expect( walletOptions.shippingRates ).toBeUndefined();
		expect( walletOptions.lineItems ).toStrictEqual( [
			{ name: 'Cap (x2)', amount: 3200 },
			{ name: 'T-Shirt', amount: 1800 },
			{ name: 'Shipping', amount: 200 },
			{ name: 'Fees', amount: 1000 },
			{ name: 'Tax', amount: 310 },
		] );

		const restoreAnimation = replaceProperties( $.fx, { off: true } );
		try {
			await walletCallbacks.get( 'confirm' )( {
				expressPaymentType: 'google_pay',
				billingDetails: {
					email: 'wallet@example.com',
					phone: '(123) 456-7890',
				},
			} );
		} finally {
			restoreAnimation();
		}

		// Payment targets the saved order and reuses merchant shipping without a wallet address.
		expect(
			requestListener.mock.calls.map( ( [ request ] ) => [
				request.method,
				request.url.pathname,
			] )
		).toStrictEqual( [
			[ 'GET', '/wc/store/v1/order/999' ],
			[ 'POST', '/wc/store/v1/checkout/999' ],
		] );
		expect( checkoutRequest ).toMatchObject( {
			key: 'wc_order_fAk3nUmB3R', // gitleaks:allow
			billing_email: 'cheese@toast.com',
			shipping_address: {
				first_name: 'Fake',
				last_name: 'User',
				address_1: '17 Market Square',
				city: 'Bruges',
				postcode: '8000',
				country: 'BE',
				phone: '1234567890',
			},
			payment_data: expect.arrayContaining( [
				{
					key: 'wcpay-confirmation-token',
					value: 'ctoken_saved_shipping',
				},
			] ),
		} );
		expect( screen.getByText( 'Your card was declined.' ) ).toBeVisible();
	} );
} );
