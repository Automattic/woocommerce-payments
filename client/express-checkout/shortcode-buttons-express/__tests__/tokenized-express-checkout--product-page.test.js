/**
 * External dependencies
 */
import { act, render, screen, waitFor, within } from '@testing-library/react';
import $ from 'jquery';
import { recordUserEvent } from 'tracks';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { installScopedBrowserClock } from 'jest-utils/browser-state';
import { cartWithItemsMock } from '../../__fixtures__/cart';
import {
	classicElementBlockUi,
	classicHeldResponses,
	classicPageListeners,
	classicWalletMount,
	classicWalletStyles,
} from '../../__fixtures__/classic-page';
import { replaceProperties } from '../../__fixtures__/properties';

jest.mock( 'tracks', () => ( {
	recordUserEvent: jest.fn(),
} ) );
jest.mock( '../debounce', () => ( wait, callback ) => callback );

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn( () => Promise.resolve() ),
} ) );

const productPage = ( form ) => (
	<div>
		<div
			className="woocommerce-notices-wrapper"
			data-testid="checkout-notices"
		/>
		{ form }
		<div className="wcpay-express-checkout-wrapper">
			<div
				id="wcpay-express-checkout-element"
				data-testid="wcpay-express-checkout-element"
			/>
			<p
				id="wcpay-express-checkout-button-separator"
				data-testid="wcpay-express-checkout-button-separator"
				style={ { display: 'none' } }
			>
				OR
			</p>
		</div>
	</div>
);

describe( 'Tokenized Express Checkout Element - Product page logic', () => {
	let stripeElementMock, stripeInstance, stripeJsTag, walletCallbacks, page;
	let createWalletElement;
	let listeners,
		heldResponses,
		removeWalletStyles,
		restoreGlobals,
		restoreJQuery,
		restoreBlockUi,
		restoreAnimation;

	const initialize = async ( beforeImport = () => {} ) => {
		const stopCollecting = listeners.start();
		try {
			await jest.isolateModulesAsync( async () => {
				await beforeImport();
				await import( '..' );
			} );
		} finally {
			stopCollecting();
		}
	};

	const reportReady = ( availablePaymentMethods ) =>
		stripeElementMock.getRegisteredEvent( 'ready' )( {
			availablePaymentMethods,
		} );

	beforeEach( () => {
		// The Stripe.js origin check needs a genuine tag before Stripe is created.
		stripeJsTag = null;
		if ( ! document.getElementById( 'stripe-js' ) ) {
			stripeJsTag = document.createElement( 'script' );
			stripeJsTag.id = 'stripe-js';
			stripeJsTag.src = 'https://js.stripe.com/v3/';
			document.head.appendChild( stripeJsTag );
		}
		apiFetch.mockReset();
		heldResponses = classicHeldResponses();
		removeWalletStyles = classicWalletStyles();
		listeners = classicPageListeners( $ );
		restoreBlockUi = classicElementBlockUi( $ );
		restoreAnimation = replaceProperties( $.fx, { off: true } );
		restoreJQuery = replaceProperties( $, {
			blockUI: () => null,
			unblockUI: () => null,
		} );

		// One shared wallet Element, unless a test needs one per `create`.
		createWalletElement = () => stripeElementMock;

		restoreGlobals = replaceProperties( window, {
			$,
			jQuery: $,
			wcpayAsyncPriceConfig: undefined,
			wc_price_based_country_ajax_geo_params: undefined,
			Stripe: jest.fn( () => {
				stripeInstance = {
					elements: jest.fn( () => ( {
						create: jest.fn( ( type, options ) =>
							createWalletElement( options )
						),
						update: jest.fn(),
						submit: jest.fn().mockResolvedValue( {} ),
					} ) ),
					createConfirmationToken: jest.fn().mockResolvedValue( {
						confirmationToken: { id: 'ctoken_test_product' },
					} ),
				};
				return stripeInstance;
			} ),
			wcpayExpressCheckoutParams: {},
		} );
		global.wcpayExpressCheckoutParams.flags = {};
		global.wcpayExpressCheckoutParams.nonce = {
			store_api_nonce: 'store_api_nonce',
		};
		global.wcpayExpressCheckoutParams.stripe = {
			accountId: 'acc_id',
			locale: 'it',
			publishableKey: 'stripe_public_key',
		};
		global.wcpayExpressCheckoutParams.checkout = {
			country_code: 'US',
			currency_code: 'usd',
			currency_decimals: 2,
			needs_payer_phone: false,
			needs_shipping: true,
			allowed_shipping_countries: [ 'US' ],
		};
		global.wcpayExpressCheckoutParams.store_name = 'My fancy store';
		global.wcpayExpressCheckoutParams.button_context = 'product';
		global.wcpayExpressCheckoutParams.enabled_methods = [
			'payment_request',
		];
		global.wcpayExpressCheckoutParams.product = {
			product_type: 'simple',
			needs_shipping: true,
			country_code: 'US',
			currency: 'usd',
			total: { amount: 1100 },
			shippingOptions: {
				id: 'pending',
				label: 'Pending server-side',
				detail: '',
				amount: 0,
			},
			displayItems: [
				{
					label: 'Beanie server-side',
					amount: 1000,
				},
				{
					label: 'Tax server-side',
					amount: 100,
					pending: false,
				},
				{
					label: 'Shipping server-side',
					amount: 0,
					pending: true,
				},
			],
		};

		page = render(
			productPage(
				<form className="cart">
					<button
						type="submit"
						className="single_add_to_cart_button"
						value="333"
					>
						Add to cart
					</button>
				</form>
			)
		);

		walletCallbacks = new Map();
		stripeElementMock = {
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
			restoreBlockUi();
			restoreAnimation();
			restoreJQuery();
			restoreGlobals();
		}
	} );

	it( 'should not initialize Stripe if there is no publishable key', async () => {
		global.wcpayExpressCheckoutParams.stripe.publishableKey = '';

		await initialize();

		expect( global.Stripe ).not.toHaveBeenCalled();
		expect( recordUserEvent ).not.toHaveBeenCalled();
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).not.toHaveClass( 'is-ready' );
	} );

	it( 'should not initialize Stripe if the total amount is 0', async () => {
		global.wcpayExpressCheckoutParams.product.total.amount = 0;
		global.wcpayExpressCheckoutParams.product.displayItems = [];
		await initialize();

		expect( global.Stripe ).not.toHaveBeenCalled();
		expect( recordUserEvent ).not.toHaveBeenCalled();
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).not.toBeVisible();
	} );

	it.each( [
		[ 'no supported wallet', false, [] ],
		[
			'Apple Pay and Google Pay',
			true,
			[
				[
					'applepay_button_load',
					expect.objectContaining( { source: 'product' } ),
				],
				[
					'gpay_button_load',
					expect.objectContaining( { source: 'product' } ),
				],
			],
		],
	] )(
		'reports initial readiness for %s',
		async ( _, available, expectedTracking ) => {
			const BUTTON_HEIGHT = '44';
			global.wcpayExpressCheckoutParams.button = {
				height: BUTTON_HEIGHT,
			};

			await initialize();
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			const frame = await within( slot ).findByTitle( 'Express payment' );

			expect( stripeInstance.elements ).toHaveBeenCalledWith( {
				mode: 'payment',
				amount: 1100,
				currency: 'usd',
				appearance: expect.anything(),
				locale: 'it',
				paymentMethodTypes: [ 'card' ],
			} );

			expect( frame ).not.toBeVisible();
			reportReady( {
				link: false,
				applePay: available,
				googlePay: available,
				paypal: false,
				amazonPay: false,
			} );

			expect( recordUserEvent.mock.calls ).toEqual( expectedTracking );
			// Only a row with a wallet takes the merchant's button height.
			if ( available ) {
				expect( frame ).toBeVisible();
				expect( slot ).toHaveStyle( { minHeight: '44px' } );
			} else {
				expect( frame ).not.toBeVisible();
				expect( slot ).not.toHaveStyle( { minHeight: '44px' } );
			}
		}
	);

	describe( 'with Apple Pay, Google Pay and Amazon Pay enabled', () => {
		let walletElements, separator;

		const cartResponse = ( cart ) => ( {
			json: async () => cart,
			headers: new Map(),
		} );
		const elementsInstance = ( index ) =>
			stripeInstance.elements.mock.results[ index ].value;

		beforeEach( () => {
			walletElements = [];
			separator = screen.getByTestId(
				'wcpay-express-checkout-button-separator'
			);
			global.wcpayExpressCheckoutParams.enabled_methods = [
				'payment_request',
				'amazon_pay',
			];
			// Each Element gets its own frame and its own event callbacks.
			createWalletElement = ( options ) => {
				const callbacks = new Map();
				const walletElement = {
					...classicWalletMount(),
					options,
					on: ( event, callback ) => callbacks.set( event, callback ),
					trigger: ( event, payload ) =>
						callbacks.get( event )( payload ),
					reportReady: ( availablePaymentMethods ) =>
						callbacks.get( 'ready' )( { availablePaymentMethods } ),
				};
				walletElements.push( walletElement );

				return walletElement;
			};
		} );

		it( 'mounts Amazon Pay as its own Element, after Apple Pay and Google Pay', async () => {
			await initialize();
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			const frames =
				await within( slot ).findAllByTitle( 'Express payment' );

			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 2 );
			expect( frames ).toHaveLength( 2 );
			expect( slot.children ).toHaveLength( 2 );
			expect( walletElements[ 0 ].mount ).toHaveBeenCalledWith(
				slot.children[ 0 ]
			);
			expect( walletElements[ 1 ].mount ).toHaveBeenCalledWith(
				slot.children[ 1 ]
			);
			// Stripe measures the container it mounts into, so neither is hidden.
			expect( slot.children[ 0 ] ).not.toHaveAttribute( 'hidden' );
			expect( slot.children[ 1 ] ).not.toHaveAttribute( 'hidden' );
			expect( walletElements[ 0 ].options.paymentMethods ).toEqual( {
				applePay: 'always',
				googlePay: 'always',
				amazonPay: 'never',
				link: 'never',
				paypal: 'never',
				klarna: 'never',
			} );
			expect( walletElements[ 1 ].options.paymentMethods ).toEqual( {
				applePay: 'never',
				googlePay: 'never',
				amazonPay: 'auto',
				link: 'never',
				paypal: 'never',
				klarna: 'never',
			} );
		} );

		it( 'shows only the Element that has a wallet to offer', async () => {
			await initialize();
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			const [ walletsFrame, amazonPayFrame ] =
				await within( slot ).findAllByTitle( 'Express payment' );

			walletElements[ 0 ].reportReady( {
				applePay: false,
				googlePay: false,
				amazonPay: false,
			} );
			walletElements[ 1 ].reportReady( {
				applePay: false,
				googlePay: false,
				amazonPay: true,
			} );

			expect( slot ).toHaveClass( 'is-ready' );
			expect( amazonPayFrame ).toBeVisible();
			expect( walletsFrame ).not.toBeVisible();
		} );

		it( 'hides the Amazon Pay Element when only Apple Pay is available', async () => {
			await initialize();
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			const [ walletsFrame, amazonPayFrame ] =
				await within( slot ).findAllByTitle( 'Express payment' );

			walletElements[ 0 ].reportReady( {
				applePay: true,
				googlePay: false,
				amazonPay: false,
			} );
			walletElements[ 1 ].reportReady( {
				applePay: false,
				googlePay: false,
				amazonPay: false,
			} );

			expect( slot ).toHaveClass( 'is-ready' );
			expect( walletsFrame ).toBeVisible();
			expect( amazonPayFrame ).not.toBeVisible();
			expect( separator ).toBeVisible();
		} );

		it( 'keeps the separator when one Element fails to load after the other is ready', async () => {
			await initialize();
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			const [ walletsFrame ] =
				await within( slot ).findAllByTitle( 'Express payment' );

			walletElements[ 0 ].reportReady( {
				applePay: true,
				googlePay: true,
				amazonPay: false,
			} );
			walletElements[ 1 ].trigger( 'loaderror', {} );

			expect( walletsFrame ).toBeVisible();
			expect( separator ).toBeVisible();
		} );

		it( 'hides the separator when an Element fails to load before any is ready', async () => {
			await initialize();
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			await within( slot ).findAllByTitle( 'Express payment' );

			walletElements[ 1 ].trigger( 'loaderror', {} );

			expect( separator ).not.toBeVisible();

			walletElements[ 0 ].reportReady( {
				applePay: true,
				googlePay: true,
				amazonPay: false,
			} );

			expect( separator ).toBeVisible();
		} );

		it( 'sends a new total to both Elements', async () => {
			apiFetch.mockImplementation( async () =>
				cartResponse( {
					...cartWithItemsMock,
					totals: {
						...cartWithItemsMock.totals,
						total_price: '5000',
					},
				} )
			);
			let doAction;
			await initialize( async () => {
				( { doAction } = await import( '@wordpress/hooks' ) );
			} );
			await waitFor( () => expect( walletElements ).toHaveLength( 2 ) );

			doAction( 'wcpay.express-checkout.update-button-data' );

			await waitFor( () =>
				expect( elementsInstance( 0 ).update ).toHaveBeenCalledWith(
					expect.objectContaining( { amount: 5000 } )
				)
			);
			expect( elementsInstance( 1 ).update ).toHaveBeenCalledWith(
				expect.objectContaining( { amount: 5000 } )
			);
		} );

		it( 'keeps the row closed when Amazon Pay reports ready after a failed refresh, until a refresh brings the new total', async () => {
			let isStoreApiDown = true;
			apiFetch.mockImplementation( async () => {
				if ( isStoreApiDown ) {
					throw new Error( 'Store API is unavailable' );
				}

				return cartResponse( {
					...cartWithItemsMock,
					totals: {
						...cartWithItemsMock.totals,
						total_price: '5000',
					},
				} );
			} );
			let doAction;
			await initialize( async () => {
				( { doAction } = await import( '@wordpress/hooks' ) );
			} );
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			await waitFor( () => expect( walletElements ).toHaveLength( 2 ) );
			const [ walletsElement, amazonPayElement ] = walletElements;
			walletsElement.reportReady( {
				applePay: false,
				googlePay: true,
				amazonPay: false,
			} );
			expect( slot ).toBeVisible();

			// A quantity change whose refresh fails while Amazon Pay still loads.
			doAction( 'wcpay.express-checkout.update-button-data' );
			await waitFor( () => expect( slot ).not.toBeVisible() );
			amazonPayElement.reportReady( {
				applePay: false,
				googlePay: false,
				amazonPay: true,
			} );

			expect( slot ).not.toBeVisible();
			const staleClick = {
				resolve: jest.fn(),
				reject: jest.fn(),
				expressPaymentType: 'amazon_pay',
			};
			amazonPayElement.trigger( 'click', staleClick );
			expect( staleClick.reject ).toHaveBeenCalled();
			expect( staleClick.resolve ).not.toHaveBeenCalled();

			// The next change brings the cart, and its total, to both Elements.
			isStoreApiDown = false;
			doAction( 'wcpay.express-checkout.update-button-data' );
			await waitFor( () => expect( slot ).toBeVisible() );
			expect( elementsInstance( 0 ).update ).toHaveBeenCalledWith(
				expect.objectContaining( { amount: 5000 } )
			);
			expect( elementsInstance( 1 ).update ).toHaveBeenCalledWith(
				expect.objectContaining( { amount: 5000 } )
			);
			const click = {
				resolve: jest.fn(),
				reject: jest.fn(),
				expressPaymentType: 'amazon_pay',
			};
			amazonPayElement.trigger( 'click', click );
			expect( click.reject ).not.toHaveBeenCalled();
			expect( click.resolve ).toHaveBeenCalledWith(
				expect.objectContaining( {
					lineItems: expect.not.arrayContaining( [
						expect.objectContaining( {
							name: 'Beanie server-side',
						} ),
					] ),
				} )
			);
		} );

		it( 'keeps the row closed when Amazon Pay reports ready after a refresh to a free variation', async () => {
			apiFetch.mockImplementation( async () =>
				cartResponse( {
					...cartWithItemsMock,
					totals: { ...cartWithItemsMock.totals, total_price: '0' },
				} )
			);
			let doAction;
			await initialize( async () => {
				( { doAction } = await import( '@wordpress/hooks' ) );
			} );
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			await waitFor( () => expect( walletElements ).toHaveLength( 2 ) );
			const [ walletsElement, amazonPayElement ] = walletElements;
			walletsElement.reportReady( { googlePay: true } );

			doAction( 'wcpay.express-checkout.update-button-data' );
			await waitFor( () => expect( slot ).not.toBeVisible() );
			amazonPayElement.reportReady( { amazonPay: true } );

			expect( slot ).not.toBeVisible();
			const click = {
				resolve: jest.fn(),
				reject: jest.fn(),
				expressPaymentType: 'amazon_pay',
			};
			amazonPayElement.trigger( 'click', click );
			expect( click.reject ).toHaveBeenCalled();
			expect( click.resolve ).not.toHaveBeenCalled();
		} );

		it( 'unmounts only the clicked Element when adding to the cart fails, then replaces both', async () => {
			apiFetch.mockImplementation( async ( { path, method } ) => {
				if (
					path.includes( '/wc/store/v1/cart/add-item' ) &&
					method === 'POST'
				) {
					throw new Error( 'Store API is unavailable' );
				}

				// Nothing was added, so the cart being emptied has no items.
				return cartResponse( { items: [] } );
			} );
			let doAction;
			await initialize( async () => {
				( { doAction } = await import( '@wordpress/hooks' ) );
			} );
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			await waitFor( () => expect( walletElements ).toHaveLength( 2 ) );
			const [ walletsElement, amazonPayElement ] = walletElements;
			walletsElement.reportReady( { googlePay: true } );
			// Stripe has already destroyed an Element that failed to load.
			amazonPayElement.trigger( 'loaderror', {} );
			amazonPayElement.unmount.mockImplementation( () => {
				throw new Error( 'This Element has already been destroyed.' );
			} );

			walletsElement.trigger( 'click', {
				resolve: jest.fn(),
				reject: jest.fn(),
				expressPaymentType: 'google_pay',
			} );

			const recoveryMessage =
				'There was an error processing the product with this payment method. Please add the product to the cart, instead.';
			expect( await screen.findByText( recoveryMessage ) ).toBeVisible();
			expect( walletsElement.unmount ).toHaveBeenCalledTimes( 1 );
			expect( amazonPayElement.unmount ).not.toHaveBeenCalled();
			expect( slot ).not.toBeVisible();

			// The cart being emptied may still be in flight, so removing an
			// item has to leave it empty.
			apiFetch.mockImplementation( async ( { path } ) =>
				cartResponse(
					path.includes( '/wc/store/v1/cart/remove-item' )
						? { items: [] }
						: cartWithItemsMock
				)
			);
			doAction( 'wcpay.express-checkout.update-button-data' );

			await waitFor( () => expect( walletElements ).toHaveLength( 4 ) );
			expect( walletsElement.destroy ).toHaveBeenCalledTimes( 1 );
			expect( amazonPayElement.destroy ).toHaveBeenCalledTimes( 1 );
			expect( slot.children ).toHaveLength( 2 );
			expect(
				within( slot ).getAllByTitle( 'Express payment' )
			).toHaveLength( 2 );
		} );

		it( 'keeps the buttons hidden on a blocked product after adding to the cart fails', async () => {
			apiFetch.mockImplementation( async ( { path, method } ) => {
				if (
					path.includes( '/wc/store/v1/cart/add-item' ) &&
					method === 'POST'
				) {
					throw new Error( 'Store API is unavailable' );
				}

				return cartResponse( { items: [] } );
			} );
			let doAction;
			await initialize( async () => {
				( { doAction } = await import( '@wordpress/hooks' ) );
			} );
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			const [ , amazonPayFrame ] =
				await within( slot ).findAllByTitle( 'Express payment' );
			const [ walletsElement, amazonPayElement ] = walletElements;
			walletsElement.reportReady( { googlePay: true } );
			amazonPayElement.reportReady( { amazonPay: true } );
			expect( amazonPayFrame ).toBeVisible();

			walletsElement.trigger( 'click', {
				resolve: jest.fn(),
				reject: jest.fn(),
				expressPaymentType: 'google_pay',
			} );
			await waitFor( () => expect( slot ).not.toBeVisible() );

			// A blocked product mounts no new buttons, and the ones that no
			// longer work stay hidden.
			screen
				.getByRole( 'button', { name: 'Add to cart' } )
				.classList.add( 'disabled' );
			doAction( 'wcpay.express-checkout.update-button-data' );

			expect( slot ).not.toBeVisible();
			expect( amazonPayFrame ).not.toBeVisible();
			expect( walletElements ).toHaveLength( 2 );
		} );

		it( 'keeps the buttons hidden when the other Element reports ready after adding to the cart fails', async () => {
			apiFetch.mockImplementation( async ( { path, method } ) => {
				if (
					path.includes( '/wc/store/v1/cart/add-item' ) &&
					method === 'POST'
				) {
					throw new Error( 'Store API is unavailable' );
				}

				return cartResponse( { items: [] } );
			} );
			await initialize();
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			await waitFor( () => expect( walletElements ).toHaveLength( 2 ) );
			const [ walletsElement, amazonPayElement ] = walletElements;
			walletsElement.reportReady( { googlePay: true } );

			walletsElement.trigger( 'click', {
				resolve: jest.fn(),
				reject: jest.fn(),
				expressPaymentType: 'google_pay',
			} );
			await waitFor( () => expect( slot ).not.toBeVisible() );
			expect( separator ).not.toBeVisible();

			// Amazon Pay can finish loading after the shopper clicked.
			amazonPayElement.reportReady( { amazonPay: true } );

			expect( slot ).not.toBeVisible();
			expect( separator ).not.toBeVisible();
		} );

		it( 'confirms an Amazon Pay payment through the Amazon Pay Element', async () => {
			apiFetch.mockImplementation( async () =>
				cartResponse( cartWithItemsMock )
			);
			await initialize();
			await waitFor( () => expect( walletElements ).toHaveLength( 2 ) );
			const [ walletsElement, amazonPayElement ] = walletElements;
			walletsElement.reportReady( { googlePay: true } );
			amazonPayElement.reportReady( { amazonPay: true } );
			// Stop the payment right after Stripe validates the Elements.
			elementsInstance( 1 ).submit.mockResolvedValue( {
				error: { message: 'Stopped by the test.' },
			} );

			const resolve = jest.fn();
			amazonPayElement.trigger( 'click', {
				resolve,
				reject: jest.fn(),
				expressPaymentType: 'amazon_pay',
			} );
			expect( resolve ).toHaveBeenCalled();
			await amazonPayElement.trigger( 'confirm', {
				expressPaymentType: 'amazon_pay',
				billingDetails: { email: 'shopper@example.com' },
				paymentFailed: jest.fn(),
			} );

			expect( elementsInstance( 1 ).submit ).toHaveBeenCalledTimes( 1 );
			expect( elementsInstance( 0 ).submit ).not.toHaveBeenCalled();
		} );

		it( 'mounts a single Element when the resolved methods drop Amazon Pay', async () => {
			// Without server-side product data, the methods come from the cart.
			global.wcpayExpressCheckoutParams.product = undefined;
			global.wcpayExpressCheckoutParams.methods_enabled_at_location = [
				'payment_request',
				'amazon_pay',
			];
			apiFetch.mockImplementation( async () =>
				cartResponse( {
					...cartWithItemsMock,
					extensions: {
						wcpay: {
							express_checkout_methods: [ 'payment_request' ],
						},
					},
				} )
			);

			await initialize();
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			await waitFor( () => expect( walletElements ).toHaveLength( 1 ) );

			expect( stripeInstance.elements ).toHaveBeenCalledTimes( 1 );
			expect(
				slot.querySelectorAll(
					'.wcpay-express-checkout-element__group'
				)
			).toHaveLength( 0 );
			expect( walletElements[ 0 ].options.paymentMethods ).toEqual(
				expect.objectContaining( {
					applePay: 'always',
					googlePay: 'always',
					amazonPay: 'auto',
				} )
			);
		} );
	} );

	it( 'should keep the row closed after a product change when Stripe found no wallet', async () => {
		apiFetch.mockResolvedValue( {
			json: async () => cartWithItemsMock,
			headers: new Map(),
		} );
		let doAction;
		await initialize( async () => {
			( { doAction } = await import( '@wordpress/hooks' ) );
		} );
		const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
		await waitFor( () =>
			expect( stripeElementMock.mount ).toHaveBeenCalled()
		);
		reportReady( { googlePay: false } );

		// A quantity or variation change the cart accepts.
		doAction( 'wcpay.express-checkout.update-button-data' );
		const group = stripeInstance.elements.mock.results[ 0 ].value;
		await waitFor( () => expect( group.update ).toHaveBeenCalled() );
		await act( async () => {
			await Promise.resolve();
		} );
		expect( slot ).not.toBeVisible();

		// A selection that cannot be added to the cart.
		screen
			.getByRole( 'button', { name: 'Add to cart' } )
			.classList.add( 'disabled' );
		doAction( 'wcpay.express-checkout.update-button-data' );
		expect( slot ).not.toBeVisible();
	} );

	it( 'should keep the row closed after a product change when Stripe could not load the button', async () => {
		apiFetch.mockResolvedValue( {
			json: async () => cartWithItemsMock,
			headers: new Map(),
		} );
		let doAction;
		await initialize( async () => {
			( { doAction } = await import( '@wordpress/hooks' ) );
		} );
		const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
		await waitFor( () =>
			expect( stripeElementMock.mount ).toHaveBeenCalled()
		);
		reportReady( { googlePay: true } );
		stripeElementMock.getRegisteredEvent( 'loaderror' )();
		expect( slot ).not.toBeVisible();

		// A quantity or variation change the cart accepts.
		doAction( 'wcpay.express-checkout.update-button-data' );
		const group = stripeInstance.elements.mock.results[ 0 ].value;
		await waitFor( () => expect( group.update ).toHaveBeenCalled() );
		await act( async () => {
			await Promise.resolve();
		} );

		expect( slot ).not.toBeVisible();
	} );

	it( 'should show the row with a wallet again when a selection that cannot be added follows a failed refresh', async () => {
		apiFetch.mockRejectedValue( new Error( 'Store API is unavailable' ) );
		let doAction;
		await initialize( async () => {
			( { doAction } = await import( '@wordpress/hooks' ) );
		} );
		const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
		await waitFor( () =>
			expect( stripeElementMock.mount ).toHaveBeenCalled()
		);
		reportReady( { googlePay: true } );
		doAction( 'wcpay.express-checkout.update-button-data' );
		await waitFor( () => expect( slot ).not.toBeVisible() );

		// WooCommerce's own events, so the row is blocked as it is for a shopper.
		screen
			.getByRole( 'button', { name: 'Add to cart' } )
			.classList.add( 'disabled' );
		await act( async () => {
			$( document.body ).trigger( 'woocommerce_variation_has_changed' );
			$( document.body ).trigger( 'hide_variation' );
		} );

		await waitFor( () => expect( slot ).toBeVisible() );
		expect( slot ).not.toHaveAttribute( 'aria-busy' );
	} );

	it( 'should ask for product options on a tap when a failed refresh left no cart data', async () => {
		apiFetch.mockRejectedValue( new Error( 'Store API is unavailable' ) );
		let doAction;
		await initialize( async () => {
			( { doAction } = await import( '@wordpress/hooks' ) );
		} );
		const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
		await waitFor( () =>
			expect( stripeElementMock.mount ).toHaveBeenCalled()
		);
		reportReady( { googlePay: true } );
		doAction( 'wcpay.express-checkout.update-button-data' );
		await waitFor( () => expect( slot ).not.toBeVisible() );
		screen
			.getByRole( 'button', { name: 'Add to cart' } )
			.classList.add( 'disabled' );

		const alert = jest
			.spyOn( window, 'alert' )
			.mockImplementation( () => undefined );
		try {
			const click = {
				resolve: jest.fn(),
				reject: jest.fn(),
				expressPaymentType: 'google_pay',
			};
			stripeElementMock.getRegisteredEvent( 'click' )( click );
			expect( alert ).toHaveBeenCalledWith(
				'Please select your product options before proceeding.'
			);
			expect( click.reject ).not.toHaveBeenCalled();
		} finally {
			alert.mockRestore();
		}
	} );

	it( 'should unmount and show an error message if a network issue happens after clicking the button', async () => {
		apiFetch.mockImplementation( async ( { path, method } ) => {
			if (
				path.includes( '/wc/store/v1/cart/add-item' ) &&
				method === 'POST'
			) {
				throw new Error( 'Store API is unavailable' );
			}

			if ( path.includes( '/wc/store/v1/cart' ) && method === 'GET' ) {
				return Promise.resolve( {
					json: () => Promise.resolve( { items: [] } ),
					headers: new Map(),
				} );
			}

			if (
				path.includes( '/wc/store/v1/checkout' ) &&
				method === 'POST'
			) {
				return {
					headers: new Map(),
					json: async () => ( {
						payment_result: { payment_status: 'failure' },
						message: 'Your order could not be processed.',
					} ),
				};
			}

			throw new Error(
				`Unexpected Store API request: ${ method } ${ path }`
			);
		} );

		let doAction;
		await initialize( async () => {
			( { doAction } = await import( '@wordpress/hooks' ) );
		} );
		await waitFor( () =>
			expect( stripeElementMock.mount ).toHaveBeenCalled()
		);
		reportReady( { googlePay: true } );
		recordUserEvent.mockClear();
		const { submit } = stripeInstance.elements.mock.results[ 0 ].value;

		// triggering the `click` event on the ECE button, to test its callback.
		const clickEventResolveMock = jest.fn();
		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: clickEventResolveMock,
			expressPaymentType: 'google_pay',
		} );

		expect( recordUserEvent ).toHaveBeenCalledWith(
			'gpay_button_click',
			expect.objectContaining( { source: 'product' } )
		);
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toBeVisible();
		expect( clickEventResolveMock ).toHaveBeenCalledWith( {
			allowedShippingCountries: [ 'US' ],
			business: { name: 'My fancy store' },
			emailRequired: true,
			lineItems: [
				{ amount: 1000, name: 'Beanie server-side' },
				{ amount: 100, name: 'Tax server-side' },
				{ amount: 0, name: 'Shipping server-side' },
			],
			phoneNumberRequired: false,
			shippingAddressRequired: true,
			shippingRates: [
				{ amount: 0, displayName: 'Pending', id: 'pending' },
			],
		} );

		const recoveryMessage =
			'There was an error processing the product with this payment method. Please add the product to the cart, instead.';
		expect( await screen.findByText( recoveryMessage ) ).toBeVisible();
		expect( stripeElementMock.unmount ).toHaveBeenCalledTimes( 1 );
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).not.toBeVisible();

		// A later product change must not open the row for the unmounted button.
		screen
			.getByRole( 'button', { name: 'Add to cart' } )
			.classList.add( 'disabled' );
		doAction( 'wcpay.express-checkout.update-button-data' );
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).not.toBeVisible();

		const confirm = stripeElementMock.getRegisteredEvent( 'confirm' );
		await expect(
			confirm( {
				expressPaymentType: 'google_pay',
				billingDetails: { email: 'shopper@example.com' },
				paymentFailed: jest.fn(),
			} )
		).resolves.toBeUndefined();

		expect( submit ).not.toHaveBeenCalled();
		expect( stripeInstance.createConfirmationToken ).not.toHaveBeenCalled();
		const notices = within( screen.getByTestId( 'checkout-notices' ) );
		expect( notices.getByText( recoveryMessage ) ).toBeVisible();
		expect(
			screen.queryByText(
				'Please reopen the payment window and try again.'
			)
		).not.toBeInTheDocument();
		expect( apiFetch ).not.toHaveBeenCalledWith(
			expect.objectContaining( {
				path: expect.stringContaining( '/wc/store/v1/checkout' ),
			} )
		);
	} );

	it( 'should provide fallback shipping rates on click', async () => {
		apiFetch.mockImplementation( async () => {
			return Promise.resolve( {
				json: () => Promise.resolve( { items: [] } ),
				headers: new Map(),
			} );
		} );

		await initialize();
		await waitFor( () =>
			expect( stripeElementMock.mount ).toHaveBeenCalled()
		);
		reportReady( { googlePay: true } );

		// triggering the `click` event on the ECE button, to test its callback.
		const clickEventResolveMock = jest.fn();
		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: clickEventResolveMock,
			expressPaymentType: 'google_pay',
		} );

		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toBeVisible();
		expect( clickEventResolveMock ).toHaveBeenCalledWith(
			expect.objectContaining( {
				lineItems: [
					{ amount: 1000, name: 'Beanie server-side' },
					{ amount: 100, name: 'Tax server-side' },
					{ amount: 0, name: 'Shipping server-side' },
				],
				shippingAddressRequired: true,
				shippingRates: [
					{
						amount: 0,
						displayName: 'Pending',
						id: 'pending',
					},
				],
			} )
		);
	} );

	it( 'should provide real shipping rates on click and release the held cart item on cancellation', async () => {
		const sessionHeader = 'X-WooPayments-Tokenized-Cart-Session';
		const ephemeralHeader =
			'X-WooPayments-Tokenized-Cart-Is-Ephemeral-Cart';
		const shopperAdd = Promise.withResolvers();
		const item = { key: 'held-beanie' };
		const response = ( body, session ) => ( {
			json: async () => body,
			headers: new Map( [ [ sessionHeader, session ] ] ),
		} );

		try {
			global.wcpayExpressCheckoutParams.product = undefined;
			apiFetch.mockImplementation(
				async ( { path, method, headers } ) => {
					const endpoint = path.split( '?' )[ 0 ];
					if (
						endpoint === '/wc/store/v1/cart/add-item' &&
						method === 'POST'
					) {
						return headers[ ephemeralHeader ]
							? response( cartWithItemsMock, 'quote-cart' )
							: shopperAdd.promise;
					}
					if (
						endpoint === '/wc/store/v1/cart' &&
						method === 'GET'
					) {
						return response( { items: [ item ] }, 'shopper-cart' );
					}
					if (
						endpoint === '/wc/store/v1/cart/remove-item' &&
						method === 'POST'
					) {
						return response( { items: [] }, 'shopper-cart' );
					}
					throw new Error(
						`Unexpected Store API request: ${ method } ${ path }`
					);
				}
			);

			await initialize();
			await waitFor( () =>
				expect( stripeElementMock.mount ).toHaveBeenCalled()
			);
			reportReady( { googlePay: true } );
			expect( apiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( {
					path: '/wc/store/v1/cart/add-item?currency=USD',
					method: 'POST',
					headers: expect.objectContaining( {
						'X-WooPayments-Tokenized-Cart-Is-Ephemeral-Cart': '1',
					} ),
				} )
			);

			const clickEventResolveMock = jest.fn();
			stripeElementMock.getRegisteredEvent( 'click' )( {
				resolve: clickEventResolveMock,
				expressPaymentType: 'google_pay',
			} );
			const shopperRequest = apiFetch.mock.calls[ 1 ][ 0 ];
			expect( shopperRequest.path ).toBe(
				'/wc/store/v1/cart/add-item?currency=USD'
			);
			expect( shopperRequest.method ).toBe( 'POST' );
			expect( shopperRequest.headers ).not.toHaveProperty(
				ephemeralHeader
			);
			expect( shopperRequest.headers[ sessionHeader ] ).toBe( '' );
			expect(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).toBeVisible();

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

			await act( async () => {
				stripeElementMock.getRegisteredEvent( 'cancel' )();
			} );
			expect( apiFetch ).toHaveBeenCalledTimes( 2 );

			shopperAdd.resolve(
				response( { items: [ item ] }, 'shopper-cart' )
			);
			await waitFor( () =>
				expect( apiFetch ).toHaveBeenCalledWith(
					expect.objectContaining( {
						path: '/wc/store/v1/cart/remove-item?currency=USD',
						method: 'POST',
						headers: expect.objectContaining( {
							'X-WooPayments-Tokenized-Cart-Session':
								'shopper-cart',
						} ),
						data: { key: 'held-beanie' },
					} )
				)
			);
		} finally {
			await act( async () => {
				shopperAdd.resolve(
					response( { items: [ item ] }, 'shopper-cart' )
				);
				await shopperAdd.promise;
			} );
		}
	} );

	it( 'should not provide shipping rates when the shipping address is not needed', async () => {
		global.wcpayExpressCheckoutParams.product.shippingOptions = undefined;
		global.wcpayExpressCheckoutParams.product.needs_shipping = false;
		global.wcpayExpressCheckoutParams.product.displayItems = [
			{
				label: 'Beanie',
				amount: 1000,
			},
			{
				label: 'Tax',
				amount: 100,
				pending: false,
			},
		];

		apiFetch.mockImplementation( async () => {
			return Promise.resolve( {
				json: () => Promise.resolve( { items: [] } ),
				headers: new Map(),
			} );
		} );

		await initialize();
		await waitFor( () =>
			expect( stripeElementMock.mount ).toHaveBeenCalled()
		);
		reportReady( { googlePay: true } );

		// triggering the `click` event on the ECE button, to test its callback.
		const clickEventResolveMock = jest.fn();
		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: clickEventResolveMock,
			expressPaymentType: 'google_pay',
		} );

		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toBeVisible();
		expect( clickEventResolveMock ).toHaveBeenCalledWith(
			expect.objectContaining( {
				lineItems: [
					{ amount: 1000, name: 'Beanie' },
					{ amount: 100, name: 'Tax' },
				],
				shippingAddressRequired: false,
				shippingRates: undefined,
			} )
		);
	} );

	it.each( [ 'subscription', 'variable-subscription', 'simple' ] )(
		'uses the server-declared setupFutureUsage for a %s product',
		async ( productType ) => {
			global.wcpayExpressCheckoutParams.flags.isEceUsingConfirmationTokens = true;
			global.wcpayExpressCheckoutParams.setup_future_usage =
				'off_session';
			global.wcpayExpressCheckoutParams.product.product_type =
				productType;

			await initialize();
			await waitFor( () =>
				expect( stripeInstance?.elements ).toHaveBeenCalledWith(
					expect.objectContaining( {
						mode: 'payment',
						amount: 1100,
						currency: 'usd',
						paymentMethodTypes: [ 'card' ],
						setupFutureUsage: 'off_session',
					} )
				)
			);
		}
	);

	it( 'should omit setupFutureUsage when the server declares none', async () => {
		global.wcpayExpressCheckoutParams.flags.isEceUsingConfirmationTokens = true;
		global.wcpayExpressCheckoutParams.setup_future_usage = null;

		await initialize();
		await waitFor( () =>
			expect( stripeElementMock.mount ).toHaveBeenCalled()
		);

		expect(
			Object.hasOwn(
				stripeInstance.elements.mock.calls[ 0 ][ 0 ],
				'setupFutureUsage'
			)
		).toBe( false );
	} );

	it( 'should lift the overlay when the cart refresh behind `update-button-data` fails', async () => {
		apiFetch.mockImplementation( async () => Promise.reject() );

		// The action must be dispatched on the hooks registry the isolated
		// module registered with, not the test file's own copy.
		let doAction;
		await initialize( async () => {
			( { doAction } = await import( '@wordpress/hooks' ) );
		} );
		await waitFor( () =>
			expect( stripeElementMock.mount ).toHaveBeenCalled()
		);
		reportReady( { googlePay: true } );
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toBeVisible();
		// A wallet sheet changed the amount: no refresh may reuse the button,
		// but it is still the one in the row.
		await stripeElementMock.getRegisteredEvent( 'shippingratechange' )( {
			shippingRate: { id: 'flat_rate:1' },
			resolve: jest.fn(),
			reject: jest.fn(),
		} );
		$.fn.unblock.mockClear();

		doAction( 'wcpay.express-checkout.update-button-data' );

		await waitFor( () =>
			expect(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).not.toBeVisible()
		);
		// Otherwise `blockUI.isBlocked` stays truthy on the container and
		// `blockButton()` skips the overlay for the rest of the page life.
		expect( $.fn.block ).toHaveBeenCalled();
		await waitFor( () => expect( $.fn.unblock ).toHaveBeenCalled() );

		// A later refresh that succeeds shows that button again.
		apiFetch.mockResolvedValue( {
			json: async () => cartWithItemsMock,
			headers: new Map(),
		} );
		doAction( 'wcpay.express-checkout.update-button-data' );
		await waitFor( () =>
			expect(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).toBeVisible()
		);
	} );
	it( 'should reject the click while the cart refresh behind `update-button-data` is in flight', async () => {
		const refresh = heldResponses.hold( {
			json: async () => cartWithItemsMock,
			headers: new Map(),
		} );
		apiFetch.mockImplementationOnce( () => refresh.promise );

		let doAction;
		await initialize( async () => {
			( { doAction } = await import( '@wordpress/hooks' ) );
		} );
		await waitFor( () =>
			expect( stripeElementMock.mount ).toHaveBeenCalled()
		);
		reportReady( { googlePay: true } );

		// Variation or quantity change: `cachedCartData` still describes the
		// previous selection until the re-fetch lands.
		doAction( 'wcpay.express-checkout.update-button-data' );
		await waitFor( () => expect( $.fn.block ).toHaveBeenCalled() );

		const midRefreshResolveMock = jest.fn();
		const midRefreshRejectMock = jest.fn();
		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: midRefreshResolveMock,
			reject: midRefreshRejectMock,
			expressPaymentType: 'google_pay',
		} );
		expect( midRefreshRejectMock ).toHaveBeenCalledTimes( 1 );
		expect( midRefreshResolveMock ).not.toHaveBeenCalled();

		refresh.release();
		await waitFor( () => expect( $.fn.unblock ).toHaveBeenCalled() );
		// The re-fetch succeeded, so the button is back for real, not hidden
		// by the failure path (which also unblocks).
		expect(
			screen.getByTestId( 'wcpay-express-checkout-element' )
		).toBeVisible();

		const postRefreshResolveMock = jest.fn();
		const postRefreshRejectMock = jest.fn();
		const readShopperCart = jest
			.fn()
			.mockResolvedValue( cartWithItemsMock );
		apiFetch.mockResolvedValueOnce( {
			json: readShopperCart,
			headers: new Map(),
		} );
		await act( async () => {
			stripeElementMock.getRegisteredEvent( 'click' )( {
				resolve: postRefreshResolveMock,
				reject: postRefreshRejectMock,
				expressPaymentType: 'google_pay',
			} );
		} );
		expect( postRefreshRejectMock ).not.toHaveBeenCalled();
		expect( postRefreshResolveMock ).toHaveBeenCalled();
		expect( readShopperCart ).toHaveBeenCalledTimes( 1 );
	} );
	it( 'should not let a superseded refetch publish its cart data', async () => {
		const supersededVariation = {
			...cartWithItemsMock,
			totals: { ...cartWithItemsMock.totals, total_price: '4000' },
			items: [
				{
					...cartWithItemsMock.items[ 0 ],
					name: 'Superseded variation',
				},
			],
		};
		const selectedVariation = {
			...cartWithItemsMock,
			totals: { ...cartWithItemsMock.totals, total_price: '5000' },
			items: [
				{ ...cartWithItemsMock.items[ 0 ], name: 'Selected variation' },
			],
		};

		// `elements()` hands back a fresh object per generation, so hold a single
		// `update` spy that outlives them all.
		const updateMock = jest.fn();
		global.Stripe = jest.fn( () => {
			stripeInstance = {
				elements: jest.fn( () => ( {
					create: jest.fn( () => stripeElementMock ),
					update: updateMock,
				} ) ),
			};

			return stripeInstance;
		} );

		let supersededResponseConsumed = false;
		const slowRefresh = heldResponses.hold( {
			json: async () => {
				supersededResponseConsumed = true;
				return supersededVariation;
			},
			headers: new Map(),
		} );
		apiFetch.mockImplementationOnce( () => slowRefresh.promise );

		let doAction;
		await initialize( async () => {
			( { doAction } = await import( '@wordpress/hooks' ) );
		} );
		await waitFor( () => expect( global.Stripe ).toHaveBeenCalled() );

		// Two variation changes in a row: `show_variation` is
		// not debounced, so both refetches are in flight at the same time.
		doAction( 'wcpay.express-checkout.update-button-data' );
		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 1 ) );

		// The second change answers first, carrying the variation the shopper is
		// actually looking at.
		apiFetch.mockImplementation( async () =>
			Promise.resolve( {
				json: () => Promise.resolve( selectedVariation ),
				headers: new Map(),
			} )
		);
		doAction( 'wcpay.express-checkout.update-button-data' );
		await waitFor( () =>
			expect( updateMock ).toHaveBeenCalledWith(
				expect.objectContaining( { amount: 5000 } )
			)
		);

		// Release the first refetch and synchronize on it resuming, so the
		// assertions below run after it had its chance to publish.
		slowRefresh.release();
		await waitFor( () =>
			expect( supersededResponseConsumed ).toBe( true )
		);
		await act( async () => {
			await Promise.resolve();
		} );

		expect( updateMock ).toHaveBeenCalledTimes( 1 );

		const clickEventResolveMock = jest.fn();
		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: clickEventResolveMock,
			reject: jest.fn(),
			expressPaymentType: 'google_pay',
		} );
		expect( clickEventResolveMock ).toHaveBeenCalledWith(
			expect.objectContaining( {
				lineItems: expect.arrayContaining( [
					expect.objectContaining( { name: 'Selected variation' } ),
				] ),
			} )
		);
	} );
	it( 'should reject the click after a failed refetch leaves no cart data', async () => {
		let refetchCount = 0;
		apiFetch.mockImplementation( () => {
			refetchCount++;

			// The first refetch publishes cart data and clears the localized
			// product data, so the second one fails with nothing to fall back on.
			return refetchCount === 1
				? Promise.resolve( {
						json: () => Promise.resolve( cartWithItemsMock ),
						headers: new Map(),
					} )
				: Promise.reject( new Error( 'Store API is unavailable' ) );
		} );

		let doAction;
		await initialize( async () => {
			( { doAction } = await import( '@wordpress/hooks' ) );
		} );
		await waitFor( () => expect( global.Stripe ).toHaveBeenCalled() );

		doAction( 'wcpay.express-checkout.update-button-data' );
		await waitFor( () => expect( $.fn.unblock ).toHaveBeenCalled() );

		doAction( 'wcpay.express-checkout.update-button-data' );
		await waitFor( () =>
			expect(
				screen.getByTestId( 'wcpay-express-checkout-element' )
			).not.toBeVisible()
		);

		const afterFailureResolveMock = jest.fn();
		const afterFailureRejectMock = jest.fn();
		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: afterFailureResolveMock,
			reject: afterFailureRejectMock,
			expressPaymentType: 'google_pay',
		} );
		expect( afterFailureRejectMock ).toHaveBeenCalledTimes( 1 );
		expect( afterFailureResolveMock ).not.toHaveBeenCalled();
	} );
	it( 'should show the button and take clicks again on a variation or quantity change, after a cart refresh hid it', async () => {
		let isStoreApiDown = false;
		apiFetch.mockImplementation( async () => {
			if ( isStoreApiDown ) {
				throw new Error( 'Store API is unavailable' );
			}
			return { json: async () => cartWithItemsMock, headers: new Map() };
		} );
		let doAction;
		await initialize( async () => {
			( { doAction } = await import( '@wordpress/hooks' ) );
		} );
		await waitFor( () =>
			expect( stripeElementMock.mount ).toHaveBeenCalled()
		);
		reportReady( { googlePay: true } );
		const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
		const changeQuantity = async () => {
			$.fn.unblock.mockClear();
			doAction( 'wcpay.express-checkout.update-button-data' );
			await waitFor( () => expect( $.fn.unblock ).toHaveBeenCalled() );
		};

		// The first change replaces the localized product data with the cart,
		// so the failed refresh has no total left and hides the button.
		await changeQuantity();
		isStoreApiDown = true;
		$( document.body ).trigger( 'updated_cart_totals' );
		await waitFor( () => expect( slot ).not.toBeVisible() );
		isStoreApiDown = false;
		await changeQuantity();

		expect( slot ).toBeVisible();
		const click = {
			resolve: jest.fn(),
			reject: jest.fn(),
			expressPaymentType: 'google_pay',
		};
		await act( async () => {
			stripeElementMock.getRegisteredEvent( 'click' )( click );
		} );
		expect( click.reject ).not.toHaveBeenCalled();
		expect( click.resolve ).toHaveBeenCalled();
	} );
	it( 'should keep the button hidden when the first refetch fails before Stripe reports ready', async () => {
		apiFetch.mockRejectedValueOnce(
			new Error( 'Store API is unavailable' )
		);

		let doAction;
		await initialize( async () => {
			( { doAction } = await import( '@wordpress/hooks' ) );
		} );
		await waitFor( () =>
			expect( stripeElementMock.mount ).toHaveBeenCalled()
		);

		// Stands in for any refetch that fails between the mount and Stripe
		// reporting the wallets, such as a replayed early selection.
		$.fn.unblock.mockClear();
		doAction( 'wcpay.express-checkout.update-button-data' );
		await waitFor( () => expect( $.fn.unblock ).toHaveBeenCalled() );
		reportReady( { googlePay: true } );

		const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
		expect( slot ).not.toBeVisible();
		const rejectMock = jest.fn();
		stripeElementMock.getRegisteredEvent( 'click' )( {
			resolve: jest.fn(),
			reject: rejectMock,
			expressPaymentType: 'google_pay',
		} );
		expect( rejectMock ).toHaveBeenCalledTimes( 1 );

		// The next selection change brings the button back.
		apiFetch.mockResolvedValueOnce( {
			json: () => Promise.resolve( cartWithItemsMock ),
			headers: new Map(),
		} );
		doAction( 'wcpay.express-checkout.update-button-data' );
		await waitFor( () => expect( slot ).toBeVisible() );
	} );
	it( 'should replay a variation change made while the express checkout was still loading', async () => {
		global.wcpayExpressCheckoutParams.product.product_type = 'variable';
		page.rerender(
			productPage(
				<form
					className="cart variations_form"
					aria-label="Beanie options"
				>
					<table className="variations">
						<tbody>
							<tr>
								<td>
									<label htmlFor="pa_color">Color</label>
									<select
										id="pa_color"
										data-attribute_name="attribute_pa_color"
										name="attribute_pa_color"
									>
										<option value="">Choose a color</option>
										<option value="blue">Blue</option>
									</select>
								</td>
							</tr>
						</tbody>
					</table>
					<div className="single_variation_wrap">
						<input type="hidden" name="product_id" value="140" />
						<input
							type="hidden"
							name="variation_id"
							defaultValue="0"
						/>
						<button
							type="submit"
							className="single_add_to_cart_button"
						>
							Add to cart
						</button>
					</div>
				</form>
			)
		);
		apiFetch.mockImplementation( async () =>
			Promise.resolve( {
				json: () => Promise.resolve( cartWithItemsMock ),
				headers: new Map(),
			} )
		);
		// Hold init on the currency resolver, as an async currency plugin does.
		const currency = Promise.withResolvers();
		const filter = 'wcpay.express-checkout.resolved-currency';
		const namespace = 'test/product-currency';
		let removeCurrencyFilter;
		try {
			await initialize( async () => {
				const { addFilter, removeFilter } =
					await import( '@wordpress/hooks' );
				addFilter( filter, namespace, () => currency.promise );
				removeCurrencyFilter = () => removeFilter( filter, namespace );
			} );

			// The shopper picks a variation before init registers the handler.
			const $form = $(
				screen.getByRole( 'form', { name: 'Beanie options' } )
			);
			$( screen.getByRole( 'combobox', { name: 'Color' } ) ).val(
				'blue'
			);
			$form.find( 'input[name="variation_id"]' ).val( '141' );
			await act( async () => {
				$form.trigger( 'woocommerce_variation_has_changed' );
				$form.trigger( 'show_variation' );
			} );
			const slot = screen.getByTestId( 'wcpay-express-checkout-element' );
			expect( slot ).toHaveAttribute( 'aria-busy', 'true' );
			expect( apiFetch ).not.toHaveBeenCalled();

			currency.resolve( 'usd' );

			await waitFor( () =>
				expect( apiFetch ).toHaveBeenCalledWith(
					expect.objectContaining( {
						method: 'POST',
						path: expect.stringContaining(
							'/wc/store/v1/cart/add-item'
						),
						data: {
							id: 140,
							quantity: 1,
							variation: expect.arrayContaining( [
								{ attribute: 'Color', value: 'blue' },
								{
									attribute: 'attribute_pa_color',
									value: 'blue',
								},
							] ),
						},
					} )
				)
			);
			await waitFor( () =>
				expect( slot ).not.toHaveAttribute( 'aria-busy' )
			);
			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		} finally {
			await act( async () => {
				currency.resolve( 'usd' );
				await currency.promise;
			} );
			removeCurrencyFilter?.();
		}
	} );
	it( 'should replay a selection made in the Add to Cart with Options block while Stripe.js was still loading', async () => {
		const selectedVariationCart = {
			...cartWithItemsMock,
			totals: { ...cartWithItemsMock.totals, total_price: '5000' },
		};
		global.wcpayExpressCheckoutParams.product.product_type = 'variable';
		page.rerender(
			productPage(
				<form
					className="wp-block-add-to-cart-with-options is-invalid"
					aria-label="Beanie options"
				>
					<div
						className="wp-block-woocommerce-add-to-cart-with-options-variation-selector-attribute"
						data-wp-context='{"name":"attribute_pa_color"}'
					>
						<button
							type="button"
							role="radio"
							value="blue"
							aria-checked="false"
						>
							Blue
						</button>
					</div>
					<div className="single_variation_wrap">
						<input type="hidden" name="product_id" value="140" />
					</div>
					<button type="submit">Add to cart</button>
				</form>
			)
		);
		apiFetch.mockImplementation( async () =>
			Promise.resolve( {
				json: () => Promise.resolve( selectedVariationCart ),
				headers: new Map(),
			} )
		);
		// `getStripe()` polls `window.Stripe` every 100 ms until Stripe.js has
		// loaded, and only then does init register the handler.
		const clock = installScopedBrowserClock();
		const restoreStripe = replaceProperties( window, {
			Stripe: undefined,
		} );
		delete global.Stripe;

		try {
			await initialize();

			// The block reports a selection by re-rendering its selectors, and
			// the change is dispatched once they have been still for 250 ms.
			await act( async () => {
				screen
					.getByRole( 'radio', { name: 'Blue' } )
					.setAttribute( 'aria-checked', 'true' );
				screen
					.getByRole( 'form', { name: 'Beanie options' } )
					.classList.remove( 'is-invalid' );
			} );
			await act( async () => clock.advanceByAsync( 250 ) );
			expect( apiFetch ).not.toHaveBeenCalled();

			restoreStripe();
			await act( async () => clock.advanceByAsync( 100 ) );

			// The button is built for the page's price, then moved to the
			// selected variation's.
			expect( stripeInstance.elements ).toHaveBeenCalledWith(
				expect.objectContaining( { amount: 1100 } )
			);
			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
			expect( apiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( {
					method: 'POST',
					path: expect.stringContaining(
						'/wc/store/v1/cart/add-item'
					),
					data: {
						id: 140,
						quantity: 1,
						variation: [
							{ attribute: 'attribute_pa_color', value: 'blue' },
						],
					},
				} )
			);
			expect(
				stripeInstance.elements.mock.results[ 0 ].value.update
			).toHaveBeenCalledWith(
				expect.objectContaining( { amount: 5000 } )
			);
		} finally {
			try {
				restoreStripe();
				await act( async () => clock.runAllTimersAsync() );
			} finally {
				clock.restore();
			}
		}
	} );
} );
