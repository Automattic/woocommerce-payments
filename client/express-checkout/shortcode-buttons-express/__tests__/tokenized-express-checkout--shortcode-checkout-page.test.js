/**
 * External dependencies
 */
import { act, render, screen, waitFor, within } from '@testing-library/react';
import $ from 'jquery';
import { recordUserEvent } from 'tracks';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import { installScopedBrowserClock } from 'jest-utils/browser-state';
import {
	classicElementBlockUi,
	classicHeldResponses,
	classicPageListeners,
	classicWalletMount,
	classicWalletStyles,
} from '../../__fixtures__/classic-page';
import { replaceProperties } from '../../__fixtures__/properties';
import {
	cartWithItemsMock,
	cartWithItemsAndCouponMock,
} from '../../__fixtures__/cart';

jest.mock( 'tracks', () => ( {
	recordUserEvent: jest.fn(),
} ) );
jest.mock( '@wordpress/a11y', () => ( {
	speak: jest.fn(),
} ) );
jest.mock( 'lodash', () => ( {
	...jest.requireActual( 'lodash' ),
	debounce: jest.fn( ( callback ) => callback ),
} ) );
jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

const shippedTrialCart = ( { total, expressSelected, tax = '0' } ) => ( {
	items: [
		{
			name: 'Coffee subscription',
			quantity: 1,
			totals: { line_subtotal: '0', currency_minor_unit: 2 },
			extensions: {
				subscriptions: {
					trial_length: 1,
					billing_period: 'month',
				},
			},
		},
	],
	totals: {
		currency_code: 'USD',
		currency_minor_unit: 2,
		total_price: '0',
	},
	// WooCommerce Subscriptions puts deferred shipping on the subscription package.
	shipping_rates: [],
	extensions: {
		subscriptions: [
			{
				billing_period: 'month',
				next_payment_date: 'May 9, 2027',
				totals: {
					total_price: total,
					total_items: '2000',
					total_tax: tax,
					currency_minor_unit: 2,
					currency_prefix: '$',
				},
				shipping_rates: [
					{
						package_id: 'sub_month_0',
						shipping_rates: [
							{
								rate_id: 'flat_rate:1',
								name: 'Standard shipping',
								price: '600',
								taxes: '0',
								currency_minor_unit: 2,
								meta_data: [],
								selected: ! expressSelected,
							},
							{
								rate_id: 'flat_rate:2',
								name: 'Express shipping',
								price: '1250',
								taxes: '0',
								currency_minor_unit: 2,
								meta_data: [],
								selected: expressSelected,
							},
						],
					},
				],
			},
		],
	},
} );

describe( 'Tokenized Express Checkout Element - Shortcode checkout page logic', () => {
	let stripeElementMock, stripeInstance;
	let walletCallbacks,
		listeners,
		heldResponses,
		removeWalletStyles,
		stripeJsTag,
		restoreGlobals,
		restoreJQuery,
		restoreElementBlockUi;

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

	const showReadyWallet = async () => {
		await waitFor( () =>
			expect( stripeElementMock.getRegisteredEvent( 'ready' ) ).toEqual(
				expect.any( Function )
			)
		);
		stripeElementMock.getRegisteredEvent( 'ready' )( {
			availablePaymentMethods: { googlePay: true },
		} );
	};

	beforeEach( () => {
		// The Stripe.js origin check needs a genuine tag before Stripe is created.
		stripeJsTag = null;
		if ( ! document.getElementById( 'stripe-js' ) ) {
			stripeJsTag = document.createElement( 'script' );
			stripeJsTag.id = 'stripe-js';
			stripeJsTag.src = 'https://js.stripe.com/v3/';
			document.head.appendChild( stripeJsTag );
		}
		listeners = classicPageListeners( $ );
		heldResponses = classicHeldResponses();
		removeWalletStyles = classicWalletStyles();
		apiFetch.mockReset();
		apiFetch.mockImplementation( async () =>
			Promise.resolve( {
				json: () => Promise.resolve( cartWithItemsMock ),
				headers: new Map(),
			} )
		);
		restoreJQuery = replaceProperties( $, {
			blockUI: () => null,
			unblockUI: () => null,
		} );
		restoreElementBlockUi = classicElementBlockUi( $ );

		restoreGlobals = replaceProperties( global, {
			$,
			jQuery: $,
			Stripe: jest.fn( () => {
				stripeInstance = {
					elements: jest.fn( () => ( {
						create: jest.fn( () => stripeElementMock ),
					} ) ),
				};

				return stripeInstance;
			} ),
			wcpayExpressCheckoutParams: {
				nonce: { store_api_nonce: 'store_api_nonce' },
				stripe: {
					accountId: 'acc_id',
					locale: 'it',
					publishableKey: 'stripe_public_key',
				},
				checkout: {
					country_code: 'US',
					currency_code: 'usd',
					currency_decimals: 2,
					needs_payer_phone: false,
					needs_shipping: true,
					allowed_shipping_countries: [ 'US' ],
				},
				store_name: 'My fancy store',
				button_context: 'checkout',
				enabled_methods: [ 'payment_request' ],
			},
		} );

		render(
			<div>
				<div className="woocommerce-notices-wrapper" />
				<form
					className="checkout woocommerce-checkout"
					aria-label="Checkout"
				>
					<div className="wcpay-express-checkout-wrapper">
						<div
							id="wcpay-express-checkout-element"
							data-testid="wcpay-express-checkout-element"
						/>
						<p
							id="wcpay-express-checkout-button-separator"
							style={ { display: 'none' } }
						>
							— OR —
						</p>
					</div>
				</form>
			</div>
		);

		walletCallbacks = new Map();
		stripeElementMock = {
			submit: jest.fn(),
			...classicWalletMount(),
			getRegisteredEvent: ( eventName ) =>
				walletCallbacks.get( eventName ),
			on: ( event, callback ) => walletCallbacks.set( event, callback ),
		};
	} );

	afterEach( async () => {
		try {
			await heldResponses.releaseAll();
		} finally {
			walletCallbacks.clear();
			listeners.dispose();
			removeWalletStyles();
			stripeJsTag?.remove();
			apiFetch.mockReset();
			restoreElementBlockUi();
			restoreJQuery();
			restoreGlobals();
		}
	} );

	it( 'should not initialize Stripe if there is no publishable key', async () => {
		global.wcpayExpressCheckoutParams.stripe.publishableKey = '';

		await initialize();
		await act( async () => {
			$( document.body ).trigger( 'updated_checkout' );
		} );

		expect( apiFetch ).not.toHaveBeenCalled();
		expect( global.Stripe ).not.toHaveBeenCalled();
		expect( recordUserEvent ).not.toHaveBeenCalled();
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).not.toBeVisible();
		expect( screen.getByText( '— OR —' ) ).not.toBeVisible();
	} );

	it( 'should track the initialization', async () => {
		await initialize();

		expect( global.Stripe ).not.toHaveBeenCalled();

		$( document.body ).trigger( 'updated_checkout' );

		await waitFor( () =>
			expect( apiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( {
					method: 'GET',
					path: expect.stringContaining( '/wc/store/v1/cart' ),
				} )
			)
		);
		await waitFor( () => expect( global.Stripe ).toHaveBeenCalled() );
		expect( stripeInstance.elements ).toHaveBeenCalledWith( {
			mode: 'payment',
			amount: 3697,
			currency: 'usd',
			appearance: expect.anything(),
			locale: 'it',
			paymentMethodTypes: [ 'card' ],
		} );

		// triggering the `ready` event on the ECE button, to test its callback.
		stripeElementMock.getRegisteredEvent( 'ready' )( {
			availablePaymentMethods: {
				link: false,
				applePay: true,
				googlePay: true,
				paypal: false,
				amazonPay: false,
			},
		} );

		expect( recordUserEvent ).toHaveBeenNthCalledWith(
			1,
			'applepay_button_load',
			expect.objectContaining( { source: 'checkout' } )
		);
		expect( recordUserEvent ).toHaveBeenNthCalledWith(
			2,
			'gpay_button_load',
			expect.objectContaining( { source: 'checkout' } )
		);
		expect(
			within(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).getByTitle( 'Express payment' )
		).toBeVisible();
		expect( screen.getByText( '— OR —' ) ).toBeVisible();
	} );

	it( 'should ensure that new cart totals are fetched on the `updated_checkout` event', async () => {
		await initialize();

		$( document.body ).trigger( 'updated_checkout' );

		await showReadyWallet();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toBeVisible();

		// triggering the `click` event on the ECE button, to test its callback.
		const clickEventResolveMock = jest.fn();
		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: clickEventResolveMock,
			expressPaymentType: 'google_pay',
		} );

		expect( clickEventResolveMock ).toHaveBeenCalledWith(
			expect.objectContaining( {
				lineItems: [
					{ amount: 2399, name: 'Beanie' },
					{ amount: 1100, name: 'Shipping' },
					{ amount: 198, name: 'Tax' },
				],
				shippingAddressRequired: true,
				shippingRates: [
					{
						amount: 1100,
						deliveryEstimate: '',
						displayName: 'Flat rate',
						id: 'flat_rate:1',
					},
					{
						amount: 2200,
						deliveryEstimate: '',
						displayName: 'Express shipping',
						id: 'flat_rate:5',
					},
				],
			} )
		);

		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: clickEventResolveMock,
			expressPaymentType: 'google_pay',
		} );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );

		apiFetch.mockImplementation( async () =>
			Promise.resolve( {
				json: () => Promise.resolve( cartWithItemsAndCouponMock ),
				headers: new Map(),
			} )
		);

		// with the new API response, trigger `updated_checkout` again.
		$( document.body ).trigger( 'updated_checkout' );

		// The coupon removes the total, so wait for the storefront to hide its slot.
		await waitFor( () =>
			expect(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).not.toBeVisible()
		);
		await waitFor( () =>
			expect( screen.getByText( '— OR —' ) ).not.toBeVisible()
		);
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'should reject the click event while a cart refresh is in flight', async () => {
		await initialize();

		$( document.body ).trigger( 'updated_checkout' );
		await showReadyWallet();

		// Hold the second cart response pending, to sit inside the re-init window.
		const refresh = heldResponses.hold( {
			json: async () => cartWithItemsMock,
			headers: new Map(),
		} );
		apiFetch.mockImplementationOnce( () => refresh.promise );
		$( document.body ).trigger( 'updated_checkout' );
		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 2 ) );

		// The button is still mounted and visible, so it can still be clicked here.
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toBeVisible();

		const clickEventResolveMock = jest.fn();
		const clickEventRejectMock = jest.fn();
		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: clickEventResolveMock,
			reject: clickEventRejectMock,
			expressPaymentType: 'google_pay',
		} );

		expect( clickEventRejectMock ).toHaveBeenCalledTimes( 1 );
		expect( clickEventResolveMock ).not.toHaveBeenCalled();
		// The overlay is visual only; screen-reader users get told why the tap did nothing.
		expect( speak ).toHaveBeenCalledWith(
			'Updating payment details. Please try again in a moment.',
			'assertive'
		);

		refresh.release();
		await waitFor( () =>
			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 2 )
		);

		// Once the refresh completes, the newly initialized button can open
		// against the fresh cart data.
		const postRefreshResolveMock = jest.fn();
		const postRefreshRejectMock = jest.fn();
		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: postRefreshResolveMock,
			reject: postRefreshRejectMock,
			expressPaymentType: 'google_pay',
		} );

		expect( postRefreshResolveMock ).toHaveBeenCalledWith(
			expect.objectContaining( {
				shippingAddressRequired: true,
				shippingRates: expect.any( Array ),
			} )
		);
		expect( postRefreshRejectMock ).not.toHaveBeenCalled();
	} );

	it( 'should not let a superseded refresh publish its cart data or remount Elements', async () => {
		await initialize();

		$( document.body ).trigger( 'updated_checkout' );
		await showReadyWallet();

		// Refresh A is slow and carries the coupon cart, whose total is 0. If A
		// ever published, the button would hide - which is what makes this
		// observable rather than a no-op assertion.
		let slowResponseConsumed = false;
		const slowRefresh = heldResponses.hold( {
			json: async () => {
				slowResponseConsumed = true;
				return cartWithItemsAndCouponMock;
			},
			headers: new Map(),
		} );
		apiFetch.mockImplementationOnce( () => slowRefresh.promise );
		$( document.body ).trigger( 'updated_checkout' );
		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 2 ) );

		// Refresh B starts after A and answers first, with a payable cart.
		apiFetch.mockImplementation( async () =>
			Promise.resolve( {
				json: () => Promise.resolve( cartWithItemsMock ),
				headers: new Map(),
			} )
		);
		$( document.body ).trigger( 'updated_checkout' );
		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 3 ) );

		const elementsGenerationsAfterB =
			stripeInstance.elements.mock.calls.length;
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toBeVisible();

		// Release A and synchronize on A actually resuming past its fetch, so the
		// assertions below run after A had its chance to publish.
		slowRefresh.release();
		await waitFor( () => expect( slowResponseConsumed ).toBe( true ) );
		await act( async () => {
			await Promise.resolve();
		} );

		// A's zero-total cart was discarded: the button is still B's.
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toBeVisible();
		expect( stripeInstance.elements.mock.calls.length ).toBe(
			elementsGenerationsAfterB
		);

		const clickEventResolveMock = jest.fn();
		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: clickEventResolveMock,
			reject: jest.fn(),
			expressPaymentType: 'google_pay',
		} );
		expect( clickEventResolveMock ).toHaveBeenCalledWith(
			expect.objectContaining( {
				lineItems: [
					{ amount: 2399, name: 'Beanie' },
					{ amount: 1100, name: 'Shipping' },
					{ amount: 198, name: 'Tax' },
				],
			} )
		);
	} );

	it( 'should not let a refresh superseded while Stripe.js is still loading build Elements over the newer one', async () => {
		// `getStripe()` polls `window.Stripe` every 100 ms until Stripe.js has
		// loaded, so a refresh can be superseded while it waits there, after it
		// has already published its cart data.
		const clock = installScopedBrowserClock();
		const restoreStripe = replaceProperties( window, {
			Stripe: undefined,
		} );
		delete global.Stripe;

		try {
			// Refresh A carries a different total than B, so the generation
			// that ends up owning Elements is observable.
			apiFetch.mockImplementation( async () =>
				Promise.resolve( {
					json: () =>
						Promise.resolve( {
							...cartWithItemsMock,
							totals: {
								...cartWithItemsMock.totals,
								total_price: '5000',
							},
						} ),
					headers: new Map(),
				} )
			);
			await initialize();
			$( document.body ).trigger( 'updated_checkout' );
			await act( async () => {
				await Promise.resolve();
			} );

			// Refresh B starts 50 ms later, so its poll ticks between A's.
			apiFetch.mockImplementation( async () =>
				Promise.resolve( {
					json: () => Promise.resolve( cartWithItemsMock ),
					headers: new Map(),
				} )
			);
			await act( async () => {
				clock.advanceBy( 50 );
			} );
			$( document.body ).trigger( 'updated_checkout' );
			await act( async () => {
				await Promise.resolve();
			} );

			// Stripe.js lands right after A's tick at 100 ms found it missing:
			// B's tick at 150 ms proceeds first, A's at 200 ms resumes last.
			await act( async () => {
				clock.advanceBy( 60 );
			} );
			restoreStripe();
			await act( async () => {
				clock.advanceBy( 50 );
			} );
			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
			await act( async () => {
				clock.advanceBy( 100 );
			} );

			// Only B built and mounted a generation; A's stale total never did.
			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
			expect( stripeInstance.elements ).toHaveBeenCalledWith(
				expect.objectContaining( { amount: 3697 } )
			);
			expect( stripeElementMock.mount ).toHaveBeenCalledTimes( 1 );
		} finally {
			try {
				restoreStripe();
				await act( async () => clock.runAllTimersAsync() );
			} finally {
				clock.restore();
			}
		}
	} );

	it( 'should not let the cart page load build Elements over a refresh that started while Stripe.js was still loading', async () => {
		// The cart page sets the button up on load, with no refresh number, and
		// waits on the same 100 ms `getStripe()` poll as the refreshes above.
		const clock = installScopedBrowserClock();
		const restoreStripe = replaceProperties( window, {
			Stripe: undefined,
		} );
		delete global.Stripe;
		global.wcpayExpressCheckoutParams.button_context = 'cart';

		try {
			// The page loads with a different total than the refresh brings.
			apiFetch.mockImplementation( async () =>
				Promise.resolve( {
					json: () =>
						Promise.resolve( {
							...cartWithItemsMock,
							totals: {
								...cartWithItemsMock.totals,
								total_price: '5000',
							},
						} ),
					headers: new Map(),
				} )
			);
			await initialize();
			await act( async () => {
				await Promise.resolve();
			} );

			// The shopper changes the cart 50 ms later, so the refresh's poll
			// ticks between the page load's.
			apiFetch.mockImplementation( async () =>
				Promise.resolve( {
					json: () => Promise.resolve( cartWithItemsMock ),
					headers: new Map(),
				} )
			);
			await act( async () => {
				clock.advanceBy( 50 );
			} );
			$( document.body ).trigger( 'updated_cart_totals' );
			await act( async () => {
				await Promise.resolve();
			} );

			// Stripe.js lands right after the page load's tick found it missing:
			// the refresh's next tick proceeds first, the page load's resumes last.
			await act( async () => {
				clock.advanceBy( 60 );
			} );
			restoreStripe();
			await act( async () => {
				clock.advanceBy( 50 );
			} );
			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
			await act( async () => {
				clock.advanceBy( 100 );
			} );

			// The refresh's button is still the only one, at the cart's new total.
			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
			expect( stripeInstance.elements ).toHaveBeenCalledWith(
				expect.objectContaining( { amount: 3697 } )
			);
			expect( stripeElementMock.mount ).toHaveBeenCalledTimes( 1 );
			expect( stripeElementMock.destroy ).not.toHaveBeenCalled();
		} finally {
			try {
				restoreStripe();
				await act( async () => clock.runAllTimersAsync() );
			} finally {
				clock.restore();
			}
		}
	} );

	it( 'should hide the button, lift the overlay, and reject clicks when the cart data could not be fetched', async () => {
		await initialize();

		$( document.body ).trigger( 'updated_checkout' );
		await showReadyWallet();
		$.fn.unblock.mockClear();

		// A failed refresh leaves the button with nothing to describe the purchase with.
		apiFetch.mockImplementation( async () =>
			Promise.reject( new Error( 'Store API is unavailable' ) )
		);
		$( document.body ).trigger( 'updated_checkout' );
		await waitFor( () =>
			expect(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).not.toBeVisible()
		);
		// The overlay must not be left latched on the hidden container:
		// `blockButton()` would then skip the next refresh's overlay.
		await waitFor( () => expect( $.fn.unblock ).toHaveBeenCalled() );

		// The element from the previous init can still invoke its handler - it must not throw.
		const clickEventResolveMock = jest.fn();
		const clickEventRejectMock = jest.fn();
		expect( () =>
			stripeElementMock.getRegisteredEvent( 'click' )( {
				resolve: clickEventResolveMock,
				reject: clickEventRejectMock,
				expressPaymentType: 'google_pay',
			} )
		).not.toThrow();
		expect( clickEventResolveMock ).not.toHaveBeenCalled();
		expect( clickEventRejectMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'should overlay the button while a cart refresh is in flight and lift it once the refresh settles', async () => {
		await initialize();

		$( document.body ).trigger( 'updated_checkout' );
		await showReadyWallet();
		$.fn.block.mockClear();
		$.fn.unblock.mockClear();

		const refresh = heldResponses.hold( {
			json: async () => cartWithItemsMock,
			headers: new Map(),
		} );
		apiFetch.mockImplementationOnce( () => refresh.promise );
		$( document.body ).trigger( 'updated_checkout' );
		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 2 ) );

		// Same white overlay WooCommerce paints over the order review.
		expect( $.fn.block ).toHaveBeenCalledWith( {
			message: null,
			overlayCSS: { background: '#fff', opacity: 0.6 },
		} );
		expect( $.fn.unblock ).not.toHaveBeenCalled();
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toHaveAttribute( 'aria-busy', 'true' );

		refresh.release();
		await waitFor( () => expect( $.fn.unblock ).toHaveBeenCalled() );
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toBeVisible();
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).not.toHaveAttribute( 'aria-busy' );
	} );

	it( 'should keep the overlay up until the newest refresh settles, even if a superseded one finishes first', async () => {
		await initialize();

		$( document.body ).trigger( 'updated_checkout' );
		await waitFor( () => expect( global.Stripe ).toHaveBeenCalled() );

		const older = heldResponses.hold( {
			json: async () => cartWithItemsMock,
			headers: new Map(),
		} );
		const newer = heldResponses.hold( {
			json: async () => cartWithItemsMock,
			headers: new Map(),
		} );
		apiFetch
			.mockImplementationOnce( () => older.promise )
			.mockImplementationOnce( () => newer.promise );
		$.fn.block.mockClear();
		$( document.body ).trigger( 'updated_checkout' );
		$( document.body ).trigger( 'updated_checkout' );
		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 3 ) );
		$.fn.unblock.mockClear();

		// B found the button already covered by A: re-blocking would blink the overlay.
		expect( $.fn.block ).toHaveBeenCalledTimes( 1 );

		// A (superseded) settles first: B still owns the button, so no unblock.
		older.release();
		await act( async () => {
			await Promise.resolve();
		} );
		expect( $.fn.unblock ).not.toHaveBeenCalled();

		newer.release();
		await waitFor( () => expect( $.fn.unblock ).toHaveBeenCalled() );
	} );

	describe( 'replacing the button during a refresh', () => {
		beforeEach( async () => {
			global.jQuery.unblockUI = jest.fn();
			await initialize();

			$( document.body ).trigger( 'updated_checkout' );
			await showReadyWallet();
		} );

		const refresh = async () => {
			$( document.body ).trigger( 'updated_checkout' );
			await waitFor( () =>
				expect( stripeInstance.elements ).toHaveBeenCalledTimes( 2 )
			);
		};

		const openWallet = () =>
			stripeElementMock.getRegisteredEvent( 'click' )( {
				resolve: jest.fn(),
				reject: jest.fn(),
				expressPaymentType: 'google_pay',
			} );

		it( 'should end an open wallet session and lift the page overlay', async () => {
			openWallet();

			await refresh();

			// Destroying the Element removes Stripe's overlay, but Stripe sends
			// no `cancel` for it.
			expect( stripeElementMock.destroy ).toHaveBeenCalledTimes( 1 );
			expect( global.jQuery.unblockUI ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'should not touch the page overlay when no wallet is open', async () => {
			openWallet();
			stripeElementMock.getRegisteredEvent( 'cancel' )();
			global.jQuery.unblockUI.mockClear();

			await refresh();

			expect( stripeElementMock.destroy ).toHaveBeenCalledTimes( 1 );
			expect( global.jQuery.unblockUI ).not.toHaveBeenCalled();
		} );

		it( 'should keep the page overlay while the payment is being confirmed', async () => {
			const submission = Promise.withResolvers();
			const elements = stripeInstance.elements.mock.results[ 0 ].value;
			elements.submit = jest.fn( () => submission.promise );
			openWallet();
			const restoreAnimation = replaceProperties( $.fx, { off: true } );
			const confirm = stripeElementMock.getRegisteredEvent( 'confirm' );
			let confirmation;
			try {
				confirmation = confirm( {
					expressPaymentType: 'google_pay',
					billingDetails: { email: 'shopper@example.com' },
					paymentFailed: jest.fn(),
				} );
				await refresh();

				expect( elements.submit ).toHaveBeenCalledTimes( 1 );
				expect( global.jQuery.unblockUI ).not.toHaveBeenCalled();
			} finally {
				try {
					submission.resolve( {
						error: {
							message: 'Wallet details could not be submitted.',
						},
					} );
					await confirmation;
				} finally {
					restoreAnimation();
				}
			}

			expect(
				screen.getByText( 'Wallet details could not be submitted.' )
			).toBeInTheDocument();
			expect( global.jQuery.unblockUI ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'should reject address and rate changes from a sheet still open on the old button', async () => {
			openWallet();
			const onStaleAddressChange = stripeElementMock.getRegisteredEvent(
				'shippingaddresschange'
			);
			const onStaleRateChange =
				stripeElementMock.getRegisteredEvent( 'shippingratechange' );
			await refresh();
			const newElements = stripeInstance.elements.mock.results[ 1 ].value;
			newElements.update = jest.fn();
			apiFetch.mockClear();
			const addressEvent = {
				name: 'Jane Doe',
				address: { country: 'US', postal_code: '94110' },
				resolve: jest.fn(),
				reject: jest.fn(),
			};
			const rateEvent = {
				shippingRate: { id: 'flat_rate:1' },
				resolve: jest.fn(),
				reject: jest.fn(),
			};

			await onStaleAddressChange( addressEvent );
			await onStaleRateChange( rateEvent );

			expect( addressEvent.reject ).toHaveBeenCalledTimes( 1 );
			expect( addressEvent.resolve ).not.toHaveBeenCalled();
			expect( rateEvent.reject ).toHaveBeenCalledTimes( 1 );
			expect( rateEvent.resolve ).not.toHaveBeenCalled();
			expect( apiFetch ).not.toHaveBeenCalled();
			expect( newElements.update ).not.toHaveBeenCalled();
			expect(
				screen.getByText(
					'Please reopen the payment window and try again.'
				)
			).toBeInTheDocument();
		} );

		it( 'should not place an order from a sheet still open on the old button', async () => {
			openWallet();
			const onStaleConfirm =
				stripeElementMock.getRegisteredEvent( 'confirm' );
			await refresh();
			const newElements = stripeInstance.elements.mock.results[ 1 ].value;
			newElements.submit = jest.fn( () => Promise.resolve( {} ) );
			apiFetch.mockClear();
			const confirmEvent = { paymentFailed: jest.fn() };

			await onStaleConfirm( confirmEvent );

			expect( newElements.submit ).not.toHaveBeenCalled();
			expect( apiFetch ).not.toHaveBeenCalled();
			expect( confirmEvent.paymentFailed ).toHaveBeenCalledTimes( 1 );
			expect(
				screen.getByText(
					'Please reopen the payment window and try again.'
				)
			).toBeInTheDocument();
		} );

		it( 'should handle address, rate and payment events from the current button', async () => {
			global.wcpayExpressCheckoutParams.flags = {
				isEceUsingConfirmationTokens: true,
			};
			const currentElements =
				stripeInstance.elements.mock.results[ 0 ].value;
			currentElements.update = jest.fn();
			currentElements.submit = jest.fn().mockResolvedValue( {} );
			stripeInstance.createConfirmationToken = jest
				.fn()
				.mockResolvedValue( {
					confirmationToken: { id: 'ctoken_wallet_choice' },
				} );

			openWallet();
			apiFetch.mockClear();
			apiFetch
				.mockResolvedValueOnce( {
					headers: new Map(),
					json: () =>
						shippedTrialCart( {
							total: '2600',
							expressSelected: false,
						} ),
				} )
				.mockResolvedValueOnce( {
					headers: new Map( [ [ 'Nonce', 'selected_rate_nonce' ] ] ),
					// The server recalculates tax, so replacing the earlier shipping charge cannot produce this total.
					json: () =>
						shippedTrialCart( {
							total: '3330',
							expressSelected: true,
							tax: '80',
						} ),
				} )
				.mockResolvedValueOnce( {
					headers: new Map(),
					json: () => ( {
						payment_result: { payment_status: 'failure' },
						message: 'Your card was declined.',
					} ),
				} );

			const addressEvent = {
				name: 'Jane Doe',
				address: { country: 'US', postal_code: '94110' },
				resolve: jest.fn(),
				reject: jest.fn(),
			};
			const rateEvent = {
				shippingRate: { id: 'flat_rate:2' },
				resolve: jest.fn(),
				reject: jest.fn(),
			};
			const confirmEvent = {
				expressPaymentType: 'google_pay',
				billingDetails: { email: 'jane@example.com' },
				shippingAddress: {
					name: addressEvent.name,
					address: {
						...addressEvent.address,
						line1: '17 Main St',
						city: 'San Francisco',
						state: 'CA',
					},
				},
				paymentFailed: jest.fn(),
			};

			await stripeElementMock.getRegisteredEvent(
				'shippingaddresschange'
			)( addressEvent );
			await stripeElementMock.getRegisteredEvent( 'shippingratechange' )(
				rateEvent
			);
			const restoreAnimation = replaceProperties( $.fx, { off: true } );
			try {
				await stripeElementMock.getRegisteredEvent( 'confirm' )(
					confirmEvent
				);
			} finally {
				restoreAnimation();
			}

			expect( addressEvent.resolve.mock.calls ).toStrictEqual( [
				[
					{
						shippingRates: [
							{
								id: 'flat_rate:1',
								displayName: 'Standard shipping',
								amount: 600,
								deliveryEstimate: '',
							},
							{
								id: 'flat_rate:2',
								displayName: 'Express shipping',
								amount: 1250,
								deliveryEstimate: '',
							},
						],
						lineItems: [
							{
								name: expect.stringContaining( '$26.00' ),
								amount: 2000,
							},
							{ name: 'Shipping', amount: 600 },
						],
					},
				],
			] );
			expect( addressEvent.reject ).not.toHaveBeenCalled();
			expect( rateEvent.resolve.mock.calls ).toStrictEqual( [
				[
					{
						lineItems: [
							{
								name: expect.stringContaining( '$33.30' ),
								amount: 2000,
							},
							{ name: 'Shipping', amount: 1250 },
							{ name: 'Tax', amount: 80 },
						],
					},
				],
			] );
			expect( rateEvent.reject ).not.toHaveBeenCalled();
			expect( currentElements.update.mock.calls ).toStrictEqual( [
				[ { amount: 2600, setupFutureUsage: null } ],
				[ { amount: 3330, setupFutureUsage: null } ],
			] );
			expect( apiFetch ).toHaveBeenCalledTimes( 3 );
			expect( apiFetch ).toHaveBeenNthCalledWith(
				1,
				expect.objectContaining( {
					method: 'POST',
					path: '/wc/store/v1/cart/update-customer?currency=USD',
					data: {
						shipping_address: {
							first_name: 'Jane',
							last_name: 'Doe',
							company: '',
							address_1: '',
							address_2: '',
							city: '',
							state: '',
							postcode: '94110',
							country: 'US',
						},
					},
				} )
			);
			expect( apiFetch ).toHaveBeenNthCalledWith(
				2,
				expect.objectContaining( {
					method: 'POST',
					path: '/wc/store/v1/cart/select-shipping-rate?currency=USD',
					data: { package_id: 'sub_month_0', rate_id: 'flat_rate:2' },
				} )
			);
			expect( apiFetch ).toHaveBeenNthCalledWith(
				3,
				expect.objectContaining( {
					method: 'POST',
					path: '/wc/store/v1/checkout?currency=USD',
					headers: expect.objectContaining( {
						Nonce: 'selected_rate_nonce',
						'X-WooPayments-Payment-Currency': 'usd',
					} ),
					data: expect.objectContaining( {
						shipping_address: expect.objectContaining( {
							address_1: '17 Main St',
							postcode: '94110',
							country: 'US',
						} ),
						payment_data: expect.arrayContaining( [
							{
								key: 'wcpay-confirmation-token',
								value: 'ctoken_wallet_choice',
							},
							{
								key: 'express_payment_type',
								value: 'google_pay',
							},
						] ),
					} ),
				} )
			);
			expect( currentElements.submit ).toHaveBeenCalledTimes( 1 );
			expect( confirmEvent.paymentFailed ).not.toHaveBeenCalled();
			expect(
				screen.getByText( 'Your card was declined.' )
			).toBeVisible();
			expect(
				screen.queryByText(
					'Please reopen the payment window and try again.'
				)
			).not.toBeInTheDocument();
		} );

		it( 'should still mount the new button when Stripe already destroyed the old one', async () => {
			// Stripe destroys the Element itself after `loaderror`, and a second
			// `destroy()` throws.
			stripeElementMock.destroy.mockImplementation( () => {
				throw new Error( 'This Element has already been destroyed.' );
			} );

			await refresh();

			expect( stripeElementMock.mount ).toHaveBeenCalledTimes( 2 );
		} );
	} );

	it( 'should leave the button available while WooCommerce refreshes its order review', async () => {
		await initialize();

		$( document.body ).trigger( 'updated_checkout' );
		await waitFor( () => expect( global.Stripe ).toHaveBeenCalled() );
		$.fn.block.mockClear();

		$( document.body ).trigger( 'update_checkout' );

		expect( $.fn.block ).not.toHaveBeenCalled();

		const clickEventResolveMock = jest.fn();
		const clickEventRejectMock = jest.fn();
		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: clickEventResolveMock,
			reject: clickEventRejectMock,
			expressPaymentType: 'google_pay',
		} );
		expect( clickEventResolveMock ).toHaveBeenCalledWith(
			expect.objectContaining( { shippingAddressRequired: true } )
		);
		expect( clickEventRejectMock ).not.toHaveBeenCalled();
	} );

	it( 'should initialize Elements with setupFutureUsage when the server declared it on the cart', async () => {
		const cartWithSubscription = {
			...cartWithItemsMock,
			extensions: {
				wcpay: { setup_future_usage: 'off_session' },
			},
		};
		apiFetch.mockImplementation( async () =>
			Promise.resolve( {
				json: () => Promise.resolve( cartWithSubscription ),
				headers: new Map(),
			} )
		);

		await initialize();

		$( document.body ).trigger( 'updated_checkout' );

		await waitFor( () => expect( global.Stripe ).toHaveBeenCalled() );

		expect( stripeInstance.elements ).toHaveBeenCalledWith(
			expect.objectContaining( {
				setupFutureUsage: 'off_session',
			} )
		);
	} );
} );
