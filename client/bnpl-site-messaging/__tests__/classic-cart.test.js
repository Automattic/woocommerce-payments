/**
 * External dependencies
 */
import $ from 'jquery';
import { waitFor } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { initializeBnplSiteMessaging } from '../stripe-element';
import request from 'wcpay/checkout/utils/request';

jest.mock( '../stripe-element', () => ( {
	initializeBnplSiteMessaging: jest.fn(),
} ) );
jest.mock( 'wcpay/checkout/utils/request', () => jest.fn() );

const PAGE_CART_TOTAL = 1500;
const RENDERED_CART_TOTAL = '3000';
const REQUESTED_CART_TOTAL = 4500;

// WooCommerce replaces `.cart_totals`, the message container included, and then announces it.
const replaceCartTotals = (
	cartTotalAttribute = `data-cart-total="${ RENDERED_CART_TOTAL }"`
) => {
	$( '.cart_totals' ).replaceWith(
		`<div class="cart_totals"><div id="payment-method-message" ${ cartTotalAttribute }></div></div>`
	);
	$( document.body ).trigger( 'updated_cart_totals' );
};

const loadMessaging = async ( pageHtml, siteMessaging ) => {
	global.$ = global.jQuery = $;
	$.fn.ready = ( callback ) => callback( $ );
	$.fn.slideUp = jest.fn();
	$.fn.slideDown = jest.fn();
	document.body.innerHTML = pageHtml;
	window.wcpayStripeSiteMessaging = {
		shouldInitializePMME: true,
		productId: 'base_product',
		country: 'US',
		wcAjaxUrl: '/?wc-ajax=%%endpoint%%',
		nonce: { get_cart_total: 'nonce', is_bnpl_available: 'nonce' },
		...siteMessaging,
	};

	await jest.isolateModulesAsync( async () => {
		await import( '../product-and-classic-cart' );
	} );
	await waitFor( () =>
		expect( initializeBnplSiteMessaging ).toHaveBeenCalledTimes( 1 )
	);
};

afterEach( () => {
	$( document.body ).off();
} );

describe( 'BNPL messaging on the classic cart', () => {
	beforeEach( async () => {
		initializeBnplSiteMessaging.mockReset();
		initializeBnplSiteMessaging.mockResolvedValue( { update: jest.fn() } );
		request.mockReset();
		request.mockResolvedValue( { total: REQUESTED_CART_TOTAL } );
		await loadMessaging(
			`<form class="woocommerce-cart-form"><div class="quantity"><input type="number" value="1" /></div></form>
			<div class="cart_totals"><div id="payment-method-message" data-cart-total="${ PAGE_CART_TOTAL }"></div></div>`,
			{
				productVariations: [],
				isCart: true,
				cartTotal: PAGE_CART_TOTAL,
			}
		);
	} );

	it( 'should take the new total from the re-rendered cart totals, without requesting it', async () => {
		replaceCartTotals();

		await waitFor( () =>
			expect( initializeBnplSiteMessaging ).toHaveBeenCalledTimes( 2 )
		);
		expect( request ).not.toHaveBeenCalled();
		expect( Number( window.wcpayStripeSiteMessaging.cartTotal ) ).toBe(
			3000
		);
	} );

	it.each( [
		[
			'were not re-rendered',
			() => $( document.body ).trigger( 'updated_cart_totals' ),
		],
		[ 'were re-rendered without the total', () => replaceCartTotals( '' ) ],
	] )(
		'should request the total when the cart totals %s',
		async ( _, updateCartTotals ) => {
			updateCartTotals();

			await waitFor( () =>
				expect( initializeBnplSiteMessaging ).toHaveBeenCalledTimes( 2 )
			);
			expect( request ).toHaveBeenCalledWith(
				'/?wc-ajax=wcpay_get_cart_total',
				{ security: 'nonce' }
			);
			expect( window.wcpayStripeSiteMessaging.cartTotal ).toBe( 4500 );
		}
	);

	it( 'should request the total when the totals are announced again without a re-render', async () => {
		replaceCartTotals();
		await waitFor( () =>
			expect( initializeBnplSiteMessaging ).toHaveBeenCalledTimes( 2 )
		);

		// The container still carries the previous update's total, which may be out of date by now.
		$( document.body ).trigger( 'updated_cart_totals' );

		await waitFor( () =>
			expect( initializeBnplSiteMessaging ).toHaveBeenCalledTimes( 3 )
		);
		expect( request ).toHaveBeenCalledTimes( 1 );
		expect( window.wcpayStripeSiteMessaging.cartTotal ).toBe( 4500 );
	} );

	it.each( [
		[ 'the rendered cart', replaceCartTotals, 3000 ],
		[
			'a second request',
			() => $( document.body ).trigger( 'updated_cart_totals' ),
			4500,
		],
	] )(
		'should ignore a late response after getting a newer total from %s',
		async ( _, updateCartTotals, expectedTotal ) => {
			const pending = Promise.withResolvers();
			request.mockReturnValueOnce( pending.promise );
			const mountedTotals = [];
			initializeBnplSiteMessaging.mockImplementation( async () => {
				mountedTotals.push(
					Number( window.wcpayStripeSiteMessaging.cartTotal )
				);
			} );

			const firstUpdate = $( document.body ).triggerHandler(
				'updated_cart_totals'
			);
			updateCartTotals();

			await waitFor( () =>
				expect( mountedTotals ).toEqual( [ expectedTotal ] )
			);

			pending.resolve( { total: PAGE_CART_TOTAL } );
			await firstUpdate;

			expect( mountedTotals ).toEqual( [ expectedTotal ] );
			expect( Number( window.wcpayStripeSiteMessaging.cartTotal ) ).toBe(
				expectedTotal
			);
		}
	);

	it( 'should ignore a pending total when the shopper empties the cart', async () => {
		const pending = Promise.withResolvers();
		request.mockReturnValueOnce( pending.promise );
		const update = $( document.body ).triggerHandler(
			'updated_cart_totals'
		);

		$( '.cart_totals' ).remove();
		$( document.body ).trigger( 'wc_cart_emptied' );
		pending.resolve( { total: REQUESTED_CART_TOTAL } );
		await update;

		expect( initializeBnplSiteMessaging ).toHaveBeenCalledTimes( 1 );
		expect( window.wcpayStripeSiteMessaging.cartTotal ).toBe( 1500 );
	} );

	it( 'should keep the new message hidden until its own timer finishes', async () => {
		jest.useFakeTimers();
		try {
			replaceCartTotals();
			await jest.advanceTimersByTimeAsync( 500 );
			replaceCartTotals();
			const message = document.getElementById( 'payment-method-message' );
			await jest.advanceTimersByTimeAsync( 500 );

			expect( message ).not.toBeVisible();
			expect( $( '.pmme-loading' ) ).toHaveLength( 1 );

			await jest.advanceTimersByTimeAsync( 500 );

			expect( message ).toBeVisible();
			expect( $( '.pmme-loading' ) ).toHaveLength( 0 );
		} finally {
			jest.useRealTimers();
		}
	} );

	it( 'should neither check availability nor hide the message when a cart quantity changes', async () => {
		$( '.quantity input' ).val( '2' ).trigger( 'change' );

		// The availability answer would arrive, and hide the message, a few microtasks later.
		await new Promise( ( resolve ) => setTimeout( resolve ) );
		expect( request ).not.toHaveBeenCalled();
		expect( $.fn.slideUp ).not.toHaveBeenCalled();
	} );
} );

describe( 'BNPL messaging on the product page', () => {
	const PRODUCT_AMOUNT = 1000;
	const QUANTITY = '2';
	let paymentMessageElement;

	beforeEach( async () => {
		paymentMessageElement = { update: jest.fn() };
		initializeBnplSiteMessaging.mockReset();
		initializeBnplSiteMessaging.mockResolvedValue( paymentMessageElement );
		request.mockReset();
		request.mockResolvedValue( {
			success: true,
			data: { is_available: true },
		} );
		await loadMessaging(
			`<form class="cart"><div class="quantity"><input type="number" value="1" /></div></form>
			<div id="payment-method-message"></div>`,
			{
				productVariations: {
					base_product: { amount: PRODUCT_AMOUNT, currency: 'USD' },
				},
				isCart: false,
			}
		);
	} );

	it( 'should update the message and check availability when the quantity changes', async () => {
		$( '.quantity input' ).val( QUANTITY ).trigger( 'change' );

		await waitFor( () => expect( $.fn.slideDown ).toHaveBeenCalled() );
		expect( paymentMessageElement.update ).toHaveBeenCalledWith( {
			amount: 2000,
			currency: 'USD',
		} );
		expect( request ).toHaveBeenCalledWith(
			'/?wc-ajax=wcpay_check_bnpl_availability',
			{ security: 'nonce', price: 2000, currency: 'USD', country: 'US' }
		);
	} );
} );
