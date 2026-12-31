/**
 * External dependencies
 */
import { act, render, screen, waitFor, within } from '@testing-library/react';
import $ from 'jquery';
import { recordUserEvent } from 'tracks';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { setImmediate as nodeSetImmediate } from 'timers';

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

const flushPromises = () =>
	new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
// Settles every promise chain that waits on no timer, also under fake timers:
// Node's own `setImmediate` runs after the microtask queue is empty.
const flushMicrotasks = () =>
	new Promise( ( resolve ) => nodeSetImmediate( resolve ) );

jest.mock( 'tracks', () => ( {
	recordUserEvent: jest.fn(),
} ) );
jest.mock( '@wordpress/a11y', () => ( {
	speak: jest.fn(),
} ) );
jest.mock( '../debounce', () => ( wait, callback ) => callback );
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

	// `withinModules` runs in the module registry of the script under test.
	const initialize = async ( withinModules = async () => {} ) => {
		const stopCollecting = listeners.start();
		try {
			await jest.isolateModulesAsync( async () => {
				await import( '..' );
				await withinModules();
			} );
		} finally {
			stopCollecting();
		}
	};

	// The wallets this browser has. A describe block can change it in `beforeAll`.
	let availablePaymentMethods = { googlePay: true };
	const reportWallets = () =>
		stripeElementMock.getRegisteredEvent( 'ready' )( {
			availablePaymentMethods,
		} );
	const showReadyWallet = async () => {
		await waitFor( () =>
			expect( stripeElementMock.getRegisteredEvent( 'ready' ) ).toEqual(
				expect.any( Function )
			)
		);
		reportWallets();
	};

	const NEW_TOTAL = '5000';
	const cartWith = ( { totals = {}, ...rest } = {} ) => ( {
		...cartWithItemsMock,
		...rest,
		totals: { ...cartWithItemsMock.totals, ...totals },
	} );
	const serveCart = ( cart ) =>
		apiFetch.mockImplementation( async () =>
			Promise.resolve( {
				json: () => Promise.resolve( cart ),
				headers: new Map(),
			} )
		);
	const refreshAndSettle = async () => {
		$.fn.unblock.mockClear();
		$( document.body ).trigger( 'updated_checkout' );
		await waitFor( () => expect( $.fn.unblock ).toHaveBeenCalled() );
	};
	const firstElements = () => stripeInstance.elements.mock.results[ 0 ].value;
	const click = () => {
		const event = {
			resolve: jest.fn(),
			reject: jest.fn(),
			expressPaymentType: 'google_pay',
		};
		stripeElementMock.getRegisteredEvent( 'click' )( event );
		return event;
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
					elements: jest.fn( () => {
						const groupEventCallbacks = {};
						return {
							create: jest.fn( () => stripeElementMock ),
							update: jest.fn( () => Promise.resolve() ),
							on: jest.fn( ( event, callback ) => {
								groupEventCallbacks[ event ] = callback;
							} ),
							__emit: ( event ) =>
								groupEventCallbacks[ event ]?.(),
						};
					} ),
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
		const BUTTON_HEIGHT = '44';
		global.wcpayExpressCheckoutParams.button = { height: BUTTON_HEIGHT };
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
		// The row opens at the merchant's button height, in one step.
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toHaveStyle( { minHeight: '44px' } );
		expect( screen.getByText( '— OR —' ) ).toBeVisible();
	} );

	it( 'should close the row but leave the separator to the WooPay button when Stripe finds no wallet', async () => {
		// WooPay prints its button above the row, and the separator shown.
		const row = screen.getByTestId( 'wcpay-express-checkout-element' );
		const woopayButton = document.createElement( 'div' );
		woopayButton.id = 'wcpay-woopay-button';
		row.before( woopayButton );
		const separator = screen.getByText( '— OR —' );
		separator.style.display = '';
		await initialize();
		await refreshAndSettle();
		reportWallets();
		// A new currency needs a new button, and the open row closes with it.
		serveCart( cartWith( { totals: { currency_code: 'EUR' } } ) );
		await refreshAndSettle();

		stripeElementMock.getRegisteredEvent( 'ready' )( {
			availablePaymentMethods: { googlePay: false },
		} );

		expect( row ).not.toBeVisible();
		expect( separator ).toBeVisible();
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
		await waitFor( () => expect( $.fn.unblock ).toHaveBeenCalled() );

		// Once the refresh completes, the button can open against the fresh cart data.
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

	// `getStripe()` polls `window.Stripe` every 100 ms until Stripe.js has
	// loaded, so a setup can be superseded while it waits there, after it has
	// already published its cart data. A is the older setup, B the newer one.
	it.each( [
		{
			name: 'a refresh superseded by a later refresh',
			buttonContext: 'checkout',
			firstEvent: 'updated_checkout',
			secondEvent: 'updated_checkout',
		},
		{
			// The cart page sets the button up on load, with no refresh number.
			name: 'the cart page load superseded by a refresh',
			buttonContext: 'cart',
			firstEvent: null,
			secondEvent: 'updated_cart_totals',
		},
	] )(
		'should not let $name while Stripe.js is still loading build Elements over the newer one',
		async ( { buttonContext, firstEvent, secondEvent } ) => {
			const clock = installScopedBrowserClock();
			const restoreStripe = replaceProperties( window, {
				Stripe: undefined,
			} );
			delete global.Stripe;
			global.wcpayExpressCheckoutParams.button_context = buttonContext;

			try {
				// A carries a different total than B, so the generation that
				// ends up owning Elements is observable.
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
				if ( firstEvent ) {
					$( document.body ).trigger( firstEvent );
				}
				await act( async () => {
					await Promise.resolve();
				} );

				// B starts 50 ms later, so its poll ticks between A's.
				apiFetch.mockImplementation( async () =>
					Promise.resolve( {
						json: () => Promise.resolve( cartWithItemsMock ),
						headers: new Map(),
					} )
				);
				await act( async () => {
					clock.advanceBy( 50 );
				} );
				$( document.body ).trigger( secondEvent );
				await act( async () => {
					await Promise.resolve();
				} );

				// Stripe.js lands right after A's tick at 100 ms found it
				// missing: B's tick at 150 ms proceeds first, A's at 200 ms
				// resumes last.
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
				expect( stripeElementMock.destroy ).not.toHaveBeenCalled();
				// Nor did A reuse B's button with its own amount.
				expect( firstElements().update ).not.toHaveBeenCalled();
			} finally {
				try {
					restoreStripe();
					await act( async () => clock.runAllTimersAsync() );
				} finally {
					clock.restore();
				}
			}
		}
	);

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
		// A fading overlay would still intercept taps on the ready button.
		expect( $.fn.unblock ).toHaveBeenCalledWith( { fadeOut: 0 } );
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

	it( 'should keep the row open when a replaced button reports no wallet after its replacement showed one', async () => {
		await initialize();
		await refreshAndSettle();
		const reportOnReplacedButton =
			stripeElementMock.getRegisteredEvent( 'ready' );
		// A new currency needs a new button.
		serveCart( cartWith( { totals: { currency_code: 'EUR' } } ) );
		await refreshAndSettle();
		reportWallets();
		const row = screen.getByTestId( 'wcpay-express-checkout-element' );
		expect( row ).toBeVisible();

		reportOnReplacedButton( {
			availablePaymentMethods: { googlePay: false },
		} );

		expect( row ).toBeVisible();
	} );

	describe( 'replacing the button during a refresh', () => {
		beforeEach( async () => {
			global.jQuery.unblockUI = jest.fn();
			await initialize();

			$( document.body ).trigger( 'updated_checkout' );
			await showReadyWallet();
		} );

		// A new currency needs a new button; a new amount alone updates the mounted one.
		const refresh = async () => {
			apiFetch.mockImplementation( async () =>
				Promise.resolve( {
					json: () =>
						Promise.resolve( {
							...cartWithItemsMock,
							totals: {
								...cartWithItemsMock.totals,
								currency_code: 'EUR',
							},
						} ),
					headers: new Map(),
				} )
			);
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

	describe( 'keeping the mounted button across refreshes', () => {
		beforeEach( async () => {
			await initialize();
			await refreshAndSettle();
			reportWallets();
		} );

		it( 'should update the amount of the mounted button when only the total changes', async () => {
			serveCart( cartWith( { totals: { total_price: NEW_TOTAL } } ) );

			await refreshAndSettle();

			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
			expect( stripeElementMock.mount ).toHaveBeenCalledTimes( 1 );
			expect( stripeElementMock.destroy ).not.toHaveBeenCalled();
			expect( firstElements().update ).toHaveBeenCalledWith( {
				amount: 5000,
			} );
			expect(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).toBeVisible();
		} );

		describe( 'in a browser with no wallet', () => {
			beforeAll( () => {
				availablePaymentMethods = { googlePay: false };
			} );
			afterAll( () => {
				availablePaymentMethods = { googlePay: true };
			} );

			it( 'should keep the row hidden when only the total changes', async () => {
				serveCart( cartWith( { totals: { total_price: NEW_TOTAL } } ) );

				await refreshAndSettle();

				expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
				expect(
					screen.getByTestId( 'wcpay-express-checkout-element' )
				).not.toBeVisible();
				expect(
					document.getElementById(
						'wcpay-express-checkout-button-separator'
					)
				).not.toBeVisible();
			} );
		} );

		it( 'should leave the mounted button alone when nothing it shows changed', async () => {
			await refreshAndSettle();

			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
			expect( firstElements().update ).not.toHaveBeenCalled();
			expect( stripeElementMock.destroy ).not.toHaveBeenCalled();
		} );

		it( 'should show the kept button again, with the new cart, once a free cart has a total again', async () => {
			serveCart( cartWithItemsAndCouponMock );
			await refreshAndSettle();
			expect(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).not.toBeVisible();

			serveCart( cartWith( { totals: { total_price: NEW_TOTAL } } ) );
			await refreshAndSettle();

			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
			expect(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).toBeVisible();
			expect( firstElements().update ).toHaveBeenCalledWith( {
				amount: 5000,
			} );
			expect( click().resolve ).toHaveBeenCalledWith(
				expect.objectContaining( {
					lineItems: [
						{ amount: 2399, name: 'Beanie' },
						{ amount: 1100, name: 'Shipping' },
						{ amount: 198, name: 'Tax' },
					],
				} )
			);
		} );

		it( 'should keep the button a free cart hid out of reach when a variation form on the page changes', async () => {
			serveCart( cartWithItemsAndCouponMock );
			await refreshAndSettle();

			// A quick view or an order bump. The cart it reads is payable, but
			// only the next order review refresh confirms the button's amount.
			serveCart( cartWithItemsMock );
			$.fn.unblock.mockClear();
			$( document.body )
				.trigger( 'woocommerce_variation_has_changed' )
				.trigger( 'show_variation' );
			await waitFor( () => expect( $.fn.unblock ).toHaveBeenCalled() );
			await act( flushMicrotasks );

			expect(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).not.toBeVisible();
			expect( click().reject ).toHaveBeenCalledTimes( 1 );
		} );

		// What a kept button can't follow by updating its amount.
		it.each( [
			[
				'the currency changes',
				() =>
					serveCart(
						cartWith( { totals: { currency_code: 'EUR' } } )
					),
				{ currency: 'eur' },
			],
			[
				// The cart's currency or country left no card wallet available.
				'the available express methods change',
				() =>
					serveCart(
						cartWith( {
							extensions: {
								wcpay: { express_checkout_methods: [] },
							},
						} )
					),
				{ paymentMethodTypes: [] },
			],
			[
				'the cart starts or stops needing a saved payment method',
				() =>
					serveCart(
						cartWith( {
							extensions: {
								wcpay: { setup_future_usage: 'off_session' },
							},
						} )
					),
				{ setupFutureUsage: 'off_session' },
			],
			// Replacing the button is what ends a sheet left open on it.
			[ 'a wallet sheet is open on the mounted one', () => click(), {} ],
			[
				'WooCommerce replaced its container',
				() => {
					const container = screen.getByTestId(
						'wcpay-express-checkout-element'
					);
					container.replaceWith( container.cloneNode( false ) );
				},
				{},
			],
			[
				// Stripe.js `dahlia`: a failed update resolves with the error.
				'the in-place update fails',
				() => {
					firstElements().update.mockImplementation( () =>
						Promise.resolve( {
							error: { message: 'update failed' },
						} )
					);
					serveCart(
						cartWith( { totals: { total_price: NEW_TOTAL } } )
					);
				},
				{ amount: 5000 },
			],
		] )(
			'should build a new button when %s',
			async ( _, arrange, expectedOptions ) => {
				arrange();

				await refreshAndSettle();

				expect( stripeInstance.elements ).toHaveBeenCalledTimes( 2 );
				expect( stripeInstance.elements ).toHaveBeenLastCalledWith(
					expect.objectContaining( expectedOptions )
				);
				expect( stripeElementMock.mount ).toHaveBeenCalledTimes( 2 );
				// A row already shown stays open and reachable meanwhile.
				const row = screen.getByTestId(
					'wcpay-express-checkout-element'
				);
				expect( row ).toBeVisible();
				expect( row ).not.toHaveAttribute( 'inert' );
			}
		);

		it( 'should close the row, and build a new button, after Stripe failed to load the mounted one', async () => {
			stripeElementMock.getRegisteredEvent( 'loaderror' )();
			expect(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).not.toBeVisible();

			await refreshAndSettle();

			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 2 );
			expect( stripeElementMock.mount ).toHaveBeenCalledTimes( 2 );
		} );

		it( 'should close the row, and hide the separator, when Stripe finds no wallet for a new button', async () => {
			serveCart( cartWith( { totals: { currency_code: 'EUR' } } ) );
			await refreshAndSettle();

			stripeElementMock.getRegisteredEvent( 'ready' )( {
				availablePaymentMethods: { googlePay: false },
			} );

			expect(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).not.toBeVisible();
			expect( screen.getByText( '— OR —' ) ).not.toBeVisible();
		} );

		// Each sheet callback writes the sheet's amount to the group, which the
		// order review doesn't follow once the shopper cancels.
		it.each( [
			[
				'shippingaddresschange',
				{
					name: 'Jane Doe',
					address: { country: 'US', postal_code: '94110' },
				},
			],
			[ 'shippingratechange', { shippingRate: { id: 'flat_rate:5' } } ],
		] )(
			'should build a new button after %s in a wallet sheet changed the amount, and keep its late response off the new one',
			async ( eventName, eventData ) => {
				// $18 + $3 Standard; in the sheet, the total becomes $26.
				const standardCart = cartWith( {
					totals: { total_price: '2100' },
				} );
				serveCart( standardCart );
				await refreshAndSettle();

				click();
				let releaseSheetResponse;
				apiFetch.mockImplementationOnce(
					() =>
						new Promise( ( resolve ) => {
							releaseSheetResponse = () =>
								resolve( {
									json: () =>
										Promise.resolve(
											cartWith( {
												totals: { total_price: '2600' },
											} )
										),
									headers: new Map(),
								} );
						} )
				);
				const lateSheetChange = stripeElementMock.getRegisteredEvent(
					eventName
				)( {
					...eventData,
					resolve: jest.fn(),
					reject: jest.fn(),
				} );
				await waitFor( () =>
					expect( releaseSheetResponse ).toBeDefined()
				);
				stripeElementMock.getRegisteredEvent( 'cancel' )();

				// WooCommerce refreshes the order review at the old total.
				serveCart( standardCart );
				await refreshAndSettle();
				releaseSheetResponse();
				await lateSheetChange;

				const currentElements =
					stripeInstance.elements.mock.results.at( -1 ).value;
				expect( stripeInstance.elements ).toHaveBeenCalledTimes( 2 );
				expect( stripeInstance.elements ).toHaveBeenLastCalledWith(
					expect.objectContaining( { amount: 2100 } )
				);
				expect( currentElements.update ).not.toHaveBeenCalled();
				expect(
					firstElements().update.mock.calls.at( -1 )?.[ 0 ].amount
				).toBe( 2600 );
			}
		);

		describe( 'while Stripe applies an amount', () => {
			// Stripe.js v3: `update()` returns nothing, and the group reports
			// `update-end` once the amount is applied.
			const useStripeJsV3Updates = () =>
				firstElements().update.mockImplementation( () => undefined );
			// Starts a refresh to NEW_TOTAL and waits until Stripe was asked for it.
			const startAmountUpdate = async () => {
				serveCart( cartWith( { totals: { total_price: NEW_TOTAL } } ) );
				$.fn.unblock.mockClear();
				$( document.body ).trigger( 'updated_checkout' );
				await waitFor( () =>
					expect( firstElements().update ).toHaveBeenCalledWith( {
						amount: 5000,
					} )
				);
			};

			it( 'should reject clicks until Stripe applied a new amount', async () => {
				useStripeJsV3Updates();
				await startAmountUpdate();
				await flushPromises();
				const earlyClick = click();

				expect( earlyClick.reject ).toHaveBeenCalledTimes( 1 );
				expect( earlyClick.resolve ).not.toHaveBeenCalled();
				expect( $.fn.unblock ).not.toHaveBeenCalled();

				firstElements().__emit( 'update-end' );
				await waitFor( () =>
					expect( $.fn.unblock ).toHaveBeenCalled()
				);
				expect( click().resolve ).toHaveBeenCalled();
			} );

			// Stripe.js `dahlia` reports each update twice, through its promise
			// and through `update-end`. The event of the update before must
			// not count for the one in flight.
			it( 'should wait for the promise of the update in flight, not for an earlier update-end', async () => {
				let applyUpdate;
				firstElements().update.mockImplementation(
					() =>
						new Promise( ( resolve ) => {
							applyUpdate = resolve;
						} )
				);
				await startAmountUpdate();
				firstElements().__emit( 'update-end' );
				await flushPromises();

				expect( click().reject ).toHaveBeenCalledTimes( 1 );
				expect( $.fn.unblock ).not.toHaveBeenCalled();

				applyUpdate( {} );
				await waitFor( () =>
					expect( $.fn.unblock ).toHaveBeenCalled()
				);
				expect( click().resolve ).toHaveBeenCalled();
			} );

			it( 'should hold the next refresh until the amount in flight is applied', async () => {
				useStripeJsV3Updates();
				await startAmountUpdate();
				const cartRequests = apiFetch.mock.calls.length;

				// The shopper restores the address before `update-end`: the order
				// review is back at the amount the group had before the update.
				serveCart( cartWithItemsMock );
				$( document.body ).trigger( 'updated_checkout' );
				await waitFor( () =>
					expect( apiFetch ).toHaveBeenCalledTimes( cartRequests + 1 )
				);
				await flushPromises();
				const earlyClick = click();

				expect( earlyClick.reject ).toHaveBeenCalledTimes( 1 );
				expect( earlyClick.resolve ).not.toHaveBeenCalled();
				expect( $.fn.unblock ).not.toHaveBeenCalled();
				expect( firstElements().update ).toHaveBeenCalledTimes( 1 );

				firstElements().__emit( 'update-end' );
				await waitFor( () =>
					expect( firstElements().update ).toHaveBeenLastCalledWith( {
						amount: 3697,
					} )
				);
				firstElements().__emit( 'update-end' );
				await waitFor( () =>
					expect( $.fn.unblock ).toHaveBeenCalled()
				);
				expect( firstElements().update ).toHaveBeenCalledTimes( 2 );
				expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
				expect( click().resolve ).toHaveBeenCalled();
			} );

			it( 'should build a new button for a refresh waiting on an update that timed out', async () => {
				useStripeJsV3Updates();
				jest.useFakeTimers();

				try {
					await startAmountUpdate();
					const cartRequests = apiFetch.mock.calls.length;
					serveCart(
						cartWith( { totals: { total_price: '6000' } } )
					);
					$( document.body ).trigger( 'updated_checkout' );
					await waitFor( () =>
						expect( apiFetch ).toHaveBeenCalledTimes(
							cartRequests + 1
						)
					);
					// Let the 6000 refresh reach the update in flight.
					await act( flushMicrotasks );
					$.fn.unblock.mockClear();
					jest.advanceTimersByTime( 10000 );

					await waitFor( () =>
						expect( stripeInstance.elements ).toHaveBeenCalledTimes(
							2
						)
					);
					await waitFor( () =>
						expect( $.fn.unblock ).toHaveBeenCalled()
					);
				} finally {
					jest.useRealTimers();
				}

				// The 5000 update completes late on the old group.
				firstElements().__emit( 'update-end' );
				await flushPromises();

				expect( stripeInstance.elements ).toHaveBeenLastCalledWith(
					expect.objectContaining( { amount: 6000 } )
				);
				expect( firstElements().update ).toHaveBeenCalledTimes( 1 );
				expect(
					stripeInstance.elements.mock.results.at( -1 ).value.update
				).not.toHaveBeenCalled();
			} );

			it( 'should build a new button when its container was replaced while Stripe applied the amount', async () => {
				useStripeJsV3Updates();
				await startAmountUpdate();
				const container = screen.getByTestId(
					'wcpay-express-checkout-element'
				);
				container.replaceWith( container.cloneNode( false ) );
				firstElements().__emit( 'update-end' );
				await waitFor( () =>
					expect( $.fn.unblock ).toHaveBeenCalled()
				);

				expect( stripeInstance.elements ).toHaveBeenCalledTimes( 2 );
				expect( stripeInstance.elements ).toHaveBeenLastCalledWith(
					expect.objectContaining( { amount: 5000 } )
				);
				expect( stripeElementMock.mount ).toHaveBeenCalledTimes( 2 );
			} );
		} );
	} );

	describe( 'mounting from the cart total the page was rendered with', () => {
		// `wp_localize_script()` prints the total as a string.
		const PAGE_TOTAL = '3697';
		const container = () =>
			screen.getByTestId( 'wcpay-express-checkout-element' );
		const mountEarly = async () => {
			global.wcpayExpressCheckoutParams.cart_total = PAGE_TOTAL;
			await initialize();
			await waitFor( () =>
				expect( stripeElementMock.mount ).toHaveBeenCalledTimes( 1 )
			);
		};

		it( 'should mount the button at DOM ready, out of reach, before any cart request', async () => {
			await mountEarly();

			expect( stripeInstance.elements ).toHaveBeenCalledWith(
				expect.objectContaining( { amount: 3697, currency: 'usd' } )
			);
			expect( apiFetch ).not.toHaveBeenCalled();
			expect( container() ).toHaveAttribute( 'inert' );
		} );

		it( 'should update the amount in place, then show the button and record its load, once the cart data arrives', async () => {
			await mountEarly();
			await showReadyWallet();
			expect( container() ).not.toBeVisible();
			expect( recordUserEvent ).not.toHaveBeenCalled();

			serveCart( cartWith( { totals: { total_price: NEW_TOTAL } } ) );
			await refreshAndSettle();

			expect( container() ).toBeVisible();
			expect( container() ).not.toHaveAttribute( 'inert' );
			expect( firstElements().update ).toHaveBeenCalledWith( {
				amount: 5000,
			} );
			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
			expect( recordUserEvent ).toHaveBeenCalledTimes( 1 );
			expect( recordUserEvent ).toHaveBeenCalledWith(
				'gpay_button_load',
				expect.objectContaining( { source: 'checkout' } )
			);
		} );

		it( 'should show the one button as built, and record its load once, when the cart total is the page total', async () => {
			await mountEarly();
			await showReadyWallet();

			await refreshAndSettle();

			expect( container() ).toBeVisible();
			expect( container() ).not.toHaveAttribute( 'inert' );
			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
			expect( firstElements().update ).not.toHaveBeenCalled();
			expect( recordUserEvent.mock.calls ).toEqual( [
				[
					'gpay_button_load',
					expect.objectContaining( { source: 'checkout' } ),
				],
			] );
		} );

		it( 'should build the button from the cart data when the mount from the page total fails', async () => {
			const createStripe = global.Stripe.getMockImplementation();
			global.Stripe.mockImplementation( () => {
				const stripe = createStripe();
				stripe.elements.mockImplementationOnce( () => {
					throw new Error( 'Stripe could not build the button.' );
				} );
				return stripe;
			} );
			global.wcpayExpressCheckoutParams.cart_total = PAGE_TOTAL;
			await initialize();

			serveCart( cartWith( { totals: { total_price: NEW_TOTAL } } ) );
			await refreshAndSettle();
			await showReadyWallet();

			expect( stripeInstance.elements ).toHaveBeenLastCalledWith(
				expect.objectContaining( { amount: 5000 } )
			);
			expect( container() ).toBeVisible();
		} );

		it( 'should keep the button hidden, and record no load, when the last fetched cart is not eligible', async () => {
			await mountEarly();

			// A paid cart stood behind the button first, before Stripe
			// reported a wallet for it.
			await refreshAndSettle();
			serveCart( cartWithItemsAndCouponMock );
			await refreshAndSettle();
			await showReadyWallet();

			expect( container() ).not.toBeVisible();
			expect( recordUserEvent ).not.toHaveBeenCalled();
		} );

		it( 'should keep the button hidden when a product change on the page empties the cart before Stripe reports a wallet', async () => {
			global.wcpayExpressCheckoutParams.cart_total = PAGE_TOTAL;
			let doAction;
			await initialize( async () => {
				( { doAction } = await import( '@wordpress/hooks' ) );
			} );
			await waitFor( () =>
				expect( stripeElementMock.mount ).toHaveBeenCalledTimes( 1 )
			);
			// A paid cart stood behind the button first.
			await refreshAndSettle();

			// A variation form on the page, such as a product block, made the
			// cart free.
			serveCart( cartWithItemsAndCouponMock );
			doAction( 'wcpay.express-checkout.update-button-data' );
			await waitFor( () =>
				expect( firstElements().update ).toHaveBeenCalled()
			);
			await flushPromises();
			await showReadyWallet();

			expect( container() ).not.toBeVisible();
		} );

		describe( 'in a browser with no wallet', () => {
			beforeAll( () => {
				availablePaymentMethods = { googlePay: false };
			} );
			afterAll( () => {
				availablePaymentMethods = { googlePay: true };
			} );

			it.each( [
				[
					'before the cart data',
					async () => {
						await showReadyWallet();
						await refreshAndSettle();
					},
				],
				[
					'after the cart data',
					async () => {
						await refreshAndSettle();
						// Nothing is known about the wallets yet.
						expect( container() ).not.toBeVisible();
						await showReadyWallet();
					},
				],
			] )(
				'should keep the row hidden when Stripe reports no wallet %s',
				async ( _, reportAndRefresh ) => {
					await mountEarly();

					await reportAndRefresh();

					expect( container() ).not.toBeVisible();
					expect(
						document.getElementById(
							'wcpay-express-checkout-button-separator'
						)
					).not.toBeVisible();
				}
			);
		} );

		it( 'should reject and announce a click before the cart data arrived', async () => {
			await mountEarly();

			const event = click();

			expect( event.reject ).toHaveBeenCalledTimes( 1 );
			expect( event.resolve ).not.toHaveBeenCalled();
			expect( speak ).toHaveBeenCalledWith(
				'Updating payment details. Please try again in a moment.',
				'assertive'
			);
		} );

		describe( 'when the cart page gets its cart while Stripe.js still loads', () => {
			let clock, restoreStripe, cart;
			const holdCart = ( data ) => {
				const response = heldResponses.hold( {
					json: async () => data,
					headers: new Map(),
				} );
				apiFetch.mockImplementationOnce( () => response.promise );
				return response;
			};
			const land = async ( response ) => {
				response.release();
				await act( flushMicrotasks );
			};
			const refreshWithFreeCart = () => {
				const response = holdCart( cartWithItemsAndCouponMock );
				$( document.body ).trigger( 'updated_cart_totals' );
				return response;
			};
			// Stripe.js lands after the mount's tick at 100 ms, so the tick at
			// 150 ms, which the build from cart data would own, is first.
			const loadStripeJs = async () => {
				await act( async () => {
					clock.advanceBy( 60 );
				} );
				restoreStripe();
				await act( async () => clock.advanceByAsync( 100 ) );
				reportWallets();
			};

			beforeEach( async () => {
				clock = installScopedBrowserClock();
				restoreStripe = replaceProperties( window, {
					Stripe: undefined,
				} );
				delete global.Stripe;
				global.wcpayExpressCheckoutParams.button_context = 'cart';
				global.wcpayExpressCheckoutParams.cart_total = PAGE_TOTAL;
				// The cart page fetches its cart at DOM ready, next to the mount.
				cart = holdCart(
					cartWith( { totals: { total_price: NEW_TOTAL } } )
				);

				// `getStripe()` polls every 100 ms: the mount from 0 ms, the
				// build from cart data from 50 ms.
				await initialize();
				await act( async () => {
					clock.advanceBy( 50 );
				} );
			} );

			afterEach( async () => {
				try {
					restoreStripe();
					await act( async () => clock.runAllTimersAsync() );
				} finally {
					clock.restore();
				}
			} );

			it( 'should leave the cart amount on the one button', async () => {
				await land( cart );
				await loadStripeJs();

				expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
				expect( firstElements().update.mock.calls ).toEqual( [
					[ { amount: 5000 } ],
				] );
				expect( container() ).toBeVisible();
			} );

			it( 'should leave the button to a refresh that starts while the build waits', async () => {
				await land( cart );
				const freeCart = refreshWithFreeCart();

				await loadStripeJs();
				expect( container() ).not.toBeVisible();
				await land( freeCart );

				expect( container() ).not.toBeVisible();
				// The older cart's total never reached the button.
				expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
				expect( firstElements().update ).not.toHaveBeenCalled();
			} );

			it( 'should keep the button hidden when the cart a refresh published while the build waits is free', async () => {
				const freeCart = refreshWithFreeCart();
				await land( cart );
				await land( freeCart );

				await loadStripeJs();

				expect( container() ).not.toBeVisible();
				expect( firstElements().update ).not.toHaveBeenCalled();
			} );
		} );

		it( 'should wait for the cart data when the page prints a zero cart total', async () => {
			global.wcpayExpressCheckoutParams.cart_total = '0';

			await initialize();
			await act( flushMicrotasks );

			expect( global.Stripe ).not.toHaveBeenCalled();
		} );

		it( 'should wait for the cart data when the page has no button slot', async () => {
			global.wcpayExpressCheckoutParams.cart_total = PAGE_TOTAL;
			container().remove();

			await initialize();
			await act( flushMicrotasks );

			expect( global.Stripe ).not.toHaveBeenCalled();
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

	describe( 'with Amazon Pay as its own Element', () => {
		// Each Element's map lists the other Element's wallets as unavailable.
		const CARD_WALLETS = {
			applePay: true,
			googlePay: true,
			amazonPay: false,
			link: false,
			paypal: false,
		};
		const AMAZON_PAY_ONLY = {
			applePay: false,
			googlePay: false,
			amazonPay: true,
			link: false,
			paypal: false,
		};
		let walletElements;
		const elementsGroup = ( index ) =>
			stripeInstance.elements.mock.results[ index ].value;
		const clickOn = ( walletElement, expressPaymentType ) => {
			const event = {
				resolve: jest.fn(),
				reject: jest.fn(),
				expressPaymentType,
			};
			walletElement.trigger( 'click', event );
			return event;
		};

		beforeEach( () => {
			walletElements = [];
			global.wcpayExpressCheckoutParams.enabled_methods = [
				'payment_request',
				'amazon_pay',
			];
			// Each Element gets its own event callbacks.
			const createStripe = global.Stripe.getMockImplementation();
			global.Stripe.mockImplementation( () => {
				const stripe = createStripe();
				const createGroup = stripe.elements.getMockImplementation();
				stripe.elements.mockImplementation( ( ...args ) => {
					const group = createGroup( ...args );
					group.create.mockImplementation( ( type, options ) => {
						const callbacks = new Map();
						const walletElement = {
							...classicWalletMount(),
							options,
							on: ( event, callback ) =>
								callbacks.set( event, callback ),
							trigger: ( event, payload ) =>
								callbacks.get( event )( payload ),
							reportReady: ( wallets ) =>
								callbacks.get( 'ready' )( {
									availablePaymentMethods: wallets,
								} ),
						};
						walletElements.push( walletElement );
						return walletElement;
					} );
					return group;
				} );
				return stripe;
			} );
		} );

		it.each( [
			[ 'Apple Pay and Google Pay first', [ 0, 1 ] ],
			[ 'Amazon Pay first', [ 1, 0 ] ],
		] )(
			'should record the load of every wallet once the cart data arrives, with %s',
			async ( _, readyOrder ) => {
				global.wcpayExpressCheckoutParams.cart_total = '3697';
				await initialize();
				await waitFor( () =>
					expect( walletElements ).toHaveLength( 2 )
				);
				const wallets = [ CARD_WALLETS, AMAZON_PAY_ONLY ];
				readyOrder.forEach( ( index ) =>
					walletElements[ index ].reportReady( wallets[ index ] )
				);
				expect( recordUserEvent ).not.toHaveBeenCalled();

				serveCart( cartWith( { totals: { total_price: NEW_TOTAL } } ) );
				await refreshAndSettle();

				expect(
					screen.getByTestId( 'wcpay-express-checkout-element' )
				).toBeVisible();
				expect( recordUserEvent.mock.calls ).toEqual(
					expect.arrayContaining( [
						[
							'gpay_button_load',
							expect.objectContaining( { source: 'checkout' } ),
						],
						[
							'applepay_button_load',
							expect.objectContaining( { source: 'checkout' } ),
						],
					] )
				);
			}
		);

		it( 'should send a new amount to both Elements and reject clicks until both applied it', async () => {
			await initialize();
			await refreshAndSettle();
			walletElements[ 0 ].reportReady( CARD_WALLETS );
			walletElements[ 1 ].reportReady( AMAZON_PAY_ONLY );
			// Stripe.js v3: `update()` returns nothing, and each group reports
			// `update-end` once its amount is applied.
			elementsGroup( 0 ).update.mockImplementation( () => undefined );
			elementsGroup( 1 ).update.mockImplementation( () => undefined );

			serveCart( cartWith( { totals: { total_price: NEW_TOTAL } } ) );
			$.fn.unblock.mockClear();
			$( document.body ).trigger( 'updated_checkout' );
			await waitFor( () =>
				expect( elementsGroup( 1 ).update ).toHaveBeenCalledWith( {
					amount: 5000,
				} )
			);
			expect( elementsGroup( 0 ).update ).toHaveBeenCalledWith( {
				amount: 5000,
			} );

			// Google Pay's group applied it, Amazon Pay's not yet.
			elementsGroup( 0 ).__emit( 'update-end' );
			await flushPromises();
			const earlyClick = clickOn( walletElements[ 1 ], 'amazon_pay' );
			expect( earlyClick.reject ).toHaveBeenCalledTimes( 1 );
			expect( earlyClick.resolve ).not.toHaveBeenCalled();
			expect( $.fn.unblock ).not.toHaveBeenCalled();

			elementsGroup( 1 ).__emit( 'update-end' );
			await waitFor( () => expect( $.fn.unblock ).toHaveBeenCalled() );
			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 2 );
			expect(
				clickOn( walletElements[ 1 ], 'amazon_pay' ).resolve
			).toHaveBeenCalled();
		} );
	} );
} );
