/**
 * External dependencies
 */
import $ from 'jquery';
import { waitFor } from '@testing-library/react';

/**
 * Internal dependencies
 */
import request from 'wcpay/checkout/utils/request';
import { stripeJsSlowLoadMs } from 'wcpay/checkout/utils/stripe-js-load';

// Stripe.js loaded with `async`: `getStripe()` stays pending until the test lets Stripe.js arrive.
let mockStripeJs;
jest.mock(
	'wcpay/checkout/api',
	() =>
		class {
			getStripe() {
				return mockStripeJs;
			}
		}
);
jest.mock( 'wcpay/checkout/utils/request', () => jest.fn() );
jest.mock( 'wcpay/checkout/upe-styles', () => ( {
	getAppearance: () => ( {} ),
	getFontRulesFromPage: () => [],
} ) );

describe( 'BNPL messaging when Stripe.js arrives after the page is ready', () => {
	const PRODUCT_AMOUNT = 1800;
	const VARIATION_ID = '30';
	const VARIATION_AMOUNT = 4500;
	const QUANTITY = '2';
	const LATER_QUANTITY = '3';
	const PRICE_MARGIN = '24px';
	const PAGE_CART_TOTAL = 5000;
	const UPDATED_CART_TOTAL = 6000;
	const STRIPE_JS_ERROR = 'Stripe object not found';
	const CART_TOTALS =
		'<div class="cart_totals"><div id="payment-method-message"></div></div>';

	let stripeJsArrives;
	let createElement;
	let messageElement;

	const loadPage = async ( html, messagingData, script ) => {
		document.body.innerHTML = html;
		window.wcpayStripeSiteMessaging = {
			shouldInitializePMME: true,
			productId: 'base_product',
			country: 'US',
			currencyCode: 'USD',
			wcAjaxUrl: '/?wc-ajax=%%endpoint%%',
			nonce: { get_cart_total: 'nonce', is_bnpl_available: 'nonce' },
			...messagingData,
		};

		let module;
		await jest.isolateModulesAsync( async () => {
			module = await import( script || '../product-and-classic-cart' );
		} );
		return module;
	};

	// Runs the page's script, or loads another module of the bundle for the test to call.
	const loadProductPage = ( script ) =>
		loadPage(
			`<p class="price" style="margin-bottom: ${ PRICE_MARGIN }"></p>
			<form class="cart">
				<div class="single_variation_wrap">
					<input name="variation_id" value="" />
					<div class="quantity"><input type="number" value="1" /></div>
				</div>
			</form>
			<div id="payment-method-message"></div>`,
			{
				productVariations: {
					base_product: { amount: PRODUCT_AMOUNT, currency: 'USD' },
					[ VARIATION_ID ]: {
						amount: VARIATION_AMOUNT,
						currency: 'USD',
					},
				},
				isCart: false,
				shouldShowPMME: true,
			},
			script
		);

	const loadClassicCart = ( script ) =>
		loadPage(
			CART_TOTALS,
			{
				productVariations: [],
				isCart: true,
				cartTotal: PAGE_CART_TOTAL,
			},
			script
		);

	const stripeJs = () => ( {
		elements: () => ( { create: createElement } ),
	} );

	// Lets everything that was waiting for a settled promise run.
	const settle = () => new Promise( ( resolve ) => setTimeout( resolve ) );

	beforeEach( () => {
		global.$ = global.jQuery = $;
		$.fn.ready = ( callback ) => callback( $ );
		$.fn.slideUp = jest.fn();
		$.fn.slideDown = jest.fn();
		messageElement = {
			// Like Stripe, which warns about a container that has child nodes, and empties it.
			mount: jest.fn( ( selector ) => {
				const container = document.querySelector( selector );
				if ( container.hasChildNodes() ) {
					// eslint-disable-next-line no-console
					console.warn( 'The container has child nodes.' );
				}
				container.innerHTML =
					'<div class="__PrivateStripeElement"></div>';
			} ),
			on: jest.fn(),
			update: jest.fn(),
		};
		createElement = jest.fn( () => messageElement );
		mockStripeJs = new Promise( ( resolve ) => {
			stripeJsArrives = () => resolve( stripeJs() );
		} );
		request.mockResolvedValue( {
			success: true,
			data: { is_available: true },
		} );
	} );

	afterEach( () => {
		jest.useRealTimers();
		$( document.body ).off();
	} );

	it( 'should give the message the last amount asked for before it existed, once, and later amounts as they come', async () => {
		await loadProductPage();

		// WooCommerce picks the default variation shortly after DOM ready: it sets the variation ID, fires
		// `change` on the quantity, then `show_variation`. The shopper then raises the quantity.
		$( 'input[name="variation_id"]' ).val( VARIATION_ID );
		$( '.quantity input' ).trigger( 'change' );
		$( '.single_variation_wrap' ).trigger( 'show_variation', [
			{ variation_id: VARIATION_ID },
		] );
		$( '.quantity input' ).val( QUANTITY ).trigger( 'change' );
		stripeJsArrives();

		await waitFor( () =>
			expect( messageElement.update ).toHaveBeenCalledWith( {
				amount: 9000,
				currency: 'USD',
			} )
		);
		expect( messageElement.update ).toHaveBeenCalledTimes( 1 );

		$( '.quantity input' ).val( LATER_QUANTITY ).trigger( 'change' );

		expect( messageElement.update ).toHaveBeenLastCalledWith( {
			amount: 13500,
			currency: 'USD',
		} );
		expect( messageElement.update ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'should not update the message when nothing changed before it existed', async () => {
		await loadProductPage();

		stripeJsArrives();

		await waitFor( () =>
			expect( messageElement.mount ).toHaveBeenCalledTimes( 1 )
		);
		await settle();
		expect( messageElement.update ).not.toHaveBeenCalled();
	} );

	it( 'should reserve the space before Stripe.js arrives and keep the placeholder until the message is ready', async () => {
		jest.useFakeTimers();
		await loadProductPage();

		const container = document.getElementById( 'payment-method-message' );
		const placeholder = container.querySelector( '.pmme-loading' );
		expect( placeholder ).not.toBeNull();
		expect(
			container.style.getPropertyValue( '--wc-bnpl-margin-bottom' )
		).toBe( '24px' );

		stripeJsArrives();

		await waitFor( () =>
			expect( messageElement.on ).toHaveBeenCalledWith(
				'ready',
				expect.any( Function )
			)
		);
		// A message that is slow to get ready keeps its placeholder: Stripe.js itself was not late.
		jest.advanceTimersByTime( stripeJsSlowLoadMs );
		expect( container.contains( placeholder ) ).toBe( true );

		messageElement.on.mock.calls[ 0 ][ 1 ]();

		expect( container.querySelector( '.pmme-loading' ) ).toBeNull();
	} );

	it( 'should stop the placeholder once Stripe.js is clearly late, and bring it back for a late message', async () => {
		jest.useFakeTimers();
		await loadProductPage();

		const container = document.getElementById( 'payment-method-message' );
		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( container.querySelector( '.pmme-loading' ) ).toBeNull();

		stripeJsArrives();

		await waitFor( () =>
			expect( messageElement.mount ).toHaveBeenCalledTimes( 1 )
		);
		expect( container.querySelector( '.pmme-loading' ) ).not.toBeNull();
	} );

	it( 'should stop the placeholder when the wait for Stripe.js fails', async () => {
		// Called directly: the page's script leaves a failed wait unhandled, which fails a test.
		const { initializeBnplSiteMessaging } =
			await loadProductPage( '../stripe-element' );
		mockStripeJs = Promise.reject( new Error( STRIPE_JS_ERROR ) );

		const messaging = initializeBnplSiteMessaging();

		expect( document.querySelector( '.pmme-loading' ) ).not.toBeNull();
		await expect( messaging ).rejects.toThrow( 'Stripe object not found' );
		expect( document.querySelector( '.pmme-loading' ) ).toBeNull();
	} );

	it( 'should mount only the newer of two cart updates when the older one sees Stripe.js last', async () => {
		const { initializeBnplSiteMessaging } =
			await loadClassicCart( '../stripe-element' );

		// Two cart updates that both read the current container, each waiting for Stripe.js on its own.
		const olderUpdate = initializeBnplSiteMessaging();
		window.wcpayStripeSiteMessaging.cartTotal = UPDATED_CART_TOTAL;
		mockStripeJs = Promise.resolve( stripeJs() );
		await initializeBnplSiteMessaging();
		stripeJsArrives();
		await olderUpdate;

		expect( createElement ).toHaveBeenCalledTimes( 1 );
		expect( createElement ).toHaveBeenCalledWith(
			'paymentMethodMessaging',
			expect.objectContaining( { amount: 6000 } )
		);
	} );

	it( 'should not mount the message when the cart was emptied before Stripe.js arrived', async () => {
		await loadClassicCart();

		// WooCommerce takes the cart totals off the page and announces no cart update.
		$( '.cart_totals' ).remove();
		stripeJsArrives();
		await settle();

		expect( createElement ).not.toHaveBeenCalled();
	} );

	it( 'should mount one message, for the new total, when the cart updates before Stripe.js arrives', async () => {
		jest.useFakeTimers();
		await loadClassicCart();
		request.mockResolvedValue( { total: UPDATED_CART_TOTAL } );

		// WooCommerce replaces `.cart_totals`, the message container included, and then announces it.
		$( '.cart_totals' ).replaceWith( CART_TOTALS );
		$( document.body ).trigger( 'updated_cart_totals' );
		await waitFor( () =>
			expect( window.wcpayStripeSiteMessaging.cartTotal ).toBe( 6000 )
		);
		stripeJsArrives();

		await waitFor( () =>
			expect( messageElement.mount ).toHaveBeenCalledTimes( 1 )
		);
		await jest.runOnlyPendingTimersAsync();
		expect( createElement ).toHaveBeenCalledTimes( 1 );
		expect( createElement ).toHaveBeenCalledWith(
			'paymentMethodMessaging',
			expect.objectContaining( { amount: 6000 } )
		);
		expect( messageElement.mount ).toHaveBeenCalledTimes( 1 );
	} );
} );
