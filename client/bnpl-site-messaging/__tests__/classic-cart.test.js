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
const replaceCartTotals = () => {
	$( '.cart_totals' ).replaceWith(
		`<div class="cart_totals"><div id="payment-method-message" data-cart-total="${ RENDERED_CART_TOTAL }"></div></div>`
	);
	$( document.body ).trigger( 'updated_cart_totals' );
};

describe( 'BNPL messaging on the classic cart', () => {
	beforeEach( async () => {
		global.$ = global.jQuery = $;
		$.fn.ready = ( callback ) => callback( $ );
		$.fn.slideUp = jest.fn();
		initializeBnplSiteMessaging.mockReset();
		initializeBnplSiteMessaging.mockResolvedValue( { update: jest.fn() } );
		request.mockReset();
		request.mockResolvedValue( { total: REQUESTED_CART_TOTAL } );
		document.body.innerHTML = `
			<form class="woocommerce-cart-form"><div class="quantity"><input type="number" value="1" /></div></form>
			<div class="cart_totals"><div id="payment-method-message" data-cart-total="${ PAGE_CART_TOTAL }"></div></div>`;
		window.wcpayStripeSiteMessaging = {
			shouldInitializePMME: true,
			productVariations: [],
			productId: 'base_product',
			isCart: true,
			cartTotal: PAGE_CART_TOTAL,
			country: 'US',
			wcAjaxUrl: '/?wc-ajax=%%endpoint%%',
			nonce: { get_cart_total: 'nonce', is_bnpl_available: 'nonce' },
		};

		await jest.isolateModulesAsync( async () => {
			await import( '../product-and-classic-cart' );
		} );
		await waitFor( () =>
			expect( initializeBnplSiteMessaging ).toHaveBeenCalledTimes( 1 )
		);
	} );

	afterEach( () => {
		$( document.body ).off();
	} );

	it( 'should take the new total from the re-rendered cart totals, without requesting it', async () => {
		replaceCartTotals();

		await waitFor( () =>
			expect( initializeBnplSiteMessaging ).toHaveBeenCalledTimes( 2 )
		);
		expect( request ).not.toHaveBeenCalled();
		expect( window.wcpayStripeSiteMessaging.cartTotal ).toBe( '3000' );
	} );

	it( 'should request the total when the cart totals were not re-rendered', async () => {
		$( document.body ).trigger( 'updated_cart_totals' );

		await waitFor( () =>
			expect( initializeBnplSiteMessaging ).toHaveBeenCalledTimes( 2 )
		);
		expect( request ).toHaveBeenCalledWith(
			'/?wc-ajax=wcpay_get_cart_total',
			{ security: 'nonce' }
		);
		expect( window.wcpayStripeSiteMessaging.cartTotal ).toBe( 4500 );
	} );

	it( 'should neither check availability nor hide the message when a cart quantity changes', async () => {
		$( '.quantity input' ).val( '2' ).trigger( 'change' );

		// The availability answer would arrive, and hide the message, a few microtasks later.
		await new Promise( ( resolve ) => setTimeout( resolve ) );
		expect( request ).not.toHaveBeenCalled();
		expect( $.fn.slideUp ).not.toHaveBeenCalled();
	} );
} );
