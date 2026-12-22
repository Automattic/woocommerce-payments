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

describe( 'BNPL messaging on the product page', () => {
	const PRODUCT_AMOUNT = 1800;
	const VARIATION_ID = '30';
	const VARIATION_AMOUNT = 4500;
	const AFFIRM_RANGE = { min: 3500, max: 3000000 };

	let paymentMessageElement;

	const loadProductPage = async ( messagingData = {} ) => {
		document.body.innerHTML = `
			<form class="cart">
				<div class="variations"><select><option value="">Choose</option></select></div>
				<div class="single_variation_wrap">
					<input name="variation_id" value="" />
					<div class="quantity"><input type="number" value="1" /></div>
				</div>
			</form>
			<div id="payment-method-message"></div>`;
		window.wcpayStripeSiteMessaging = {
			shouldInitializePMME: true,
			productVariations: {
				base_product: { amount: PRODUCT_AMOUNT, currency: 'USD' },
				[ VARIATION_ID ]: { amount: VARIATION_AMOUNT, currency: 'USD' },
			},
			productId: 'base_product',
			isCart: false,
			country: 'US',
			wcAjaxUrl: '/?wc-ajax=%%endpoint%%',
			nonce: { get_cart_total: 'nonce', is_bnpl_available: 'nonce' },
			...messagingData,
		};

		await jest.isolateModulesAsync( async () => {
			await import( '../product-and-classic-cart' );
		} );
		await waitFor( () =>
			expect( initializeBnplSiteMessaging ).toHaveBeenCalledTimes( 1 )
		);
	};

	const changeQuantity = async ( quantity ) => {
		$( '.quantity input' ).val( quantity ).trigger( 'change' );
		// Let the change handler's awaited work settle.
		await Promise.resolve();
		await Promise.resolve();
	};

	beforeEach( () => {
		global.$ = global.jQuery = $;
		$.fn.ready = ( callback ) => callback( $ );
		$.fn.slideUp = jest.fn();
		$.fn.slideDown = jest.fn();
		paymentMessageElement = { update: jest.fn() };
		initializeBnplSiteMessaging.mockReset();
		initializeBnplSiteMessaging.mockResolvedValue( paymentMessageElement );
		request.mockReset();
		request.mockResolvedValue( {
			success: true,
			data: { is_available: true },
		} );
	} );

	afterEach( () => {
		$( document.body ).off();
		$( '.quantity input' ).off();
		$( '.single_variation_wrap' ).off();
	} );

	// WooCommerce sets the variation ID, fires `change` on the quantity, then `show_variation`.
	const selectVariation = async ( variationId ) => {
		$( 'input[name="variation_id"]' ).val( variationId );
		await changeQuantity( $( '.quantity input' ).val() );
		$( '.single_variation_wrap' ).trigger( 'show_variation', [
			{ variation_id: variationId },
		] );
		await Promise.resolve();
	};

	it( 'should update the message once per variation change', async () => {
		await loadProductPage( { bnplAmountRanges: [ AFFIRM_RANGE ] } );

		await selectVariation( VARIATION_ID );

		expect( paymentMessageElement.update ).toHaveBeenCalledTimes( 1 );
		expect( paymentMessageElement.update ).toHaveBeenCalledWith( {
			amount: 4500,
			currency: 'USD',
		} );
	} );

	it( 'should update the message when the quantity changes the amount', async () => {
		await loadProductPage( { bnplAmountRanges: [ AFFIRM_RANGE ] } );
		await selectVariation( VARIATION_ID );

		await changeQuantity( '2' );
		await changeQuantity( '1' );

		expect( paymentMessageElement.update ).toHaveBeenCalledTimes( 3 );
		expect( paymentMessageElement.update ).toHaveBeenNthCalledWith( 2, {
			amount: 9000,
			currency: 'USD',
		} );
		expect( paymentMessageElement.update ).toHaveBeenLastCalledWith( {
			amount: 4500,
			currency: 'USD',
		} );
	} );

	it( 'should update the message once when the options are cleared', async () => {
		await loadProductPage( { bnplAmountRanges: [ AFFIRM_RANGE ] } );
		await selectVariation( VARIATION_ID );

		// WooCommerce empties the options one after another.
		$( '.variations select' ).trigger( 'change' ).trigger( 'change' );

		expect( paymentMessageElement.update ).toHaveBeenCalledTimes( 2 );
		expect( paymentMessageElement.update ).toHaveBeenLastCalledWith( {
			amount: 1800,
			currency: 'USD',
		} );
	} );

	it( 'should show the message when a quantity change brings the price into a range, without a request', async () => {
		await loadProductPage( { bnplAmountRanges: [ AFFIRM_RANGE ] } );

		await changeQuantity( '2' );

		expect( $.fn.slideDown ).toHaveBeenCalledTimes( 1 );
		expect( $.fn.slideUp ).not.toHaveBeenCalled();
		expect( request ).not.toHaveBeenCalled();
	} );

	it( 'should hide the message when the price is below every range', async () => {
		await loadProductPage( { bnplAmountRanges: [ AFFIRM_RANGE ] } );

		await changeQuantity( '1' );

		expect( $.fn.slideUp ).toHaveBeenCalledTimes( 1 );
		expect( $.fn.slideDown ).not.toHaveBeenCalled();
	} );

	it( 'should use the selected variation price and hide the message above every range', async () => {
		await loadProductPage( { bnplAmountRanges: [ AFFIRM_RANGE ] } );
		$( 'input[name="variation_id"]' ).val( VARIATION_ID );

		await changeQuantity( '667' );

		expect( $.fn.slideUp ).toHaveBeenCalledTimes( 1 );
		expect( request ).not.toHaveBeenCalled();
	} );

	it.each( [
		[ 'show', 'on the lower limit of the first range', '2' ],
		[ 'hide', 'between the ranges', '3' ],
		[ 'show', 'on the upper limit of the second range', '5' ],
	] )(
		'should %s the message for a price %s',
		async ( expected, _, quantity ) => {
			await loadProductPage( {
				bnplAmountRanges: [
					{ min: 3600, max: 4000 },
					{ min: 8000, max: 9000 },
				],
			} );

			await changeQuantity( quantity );

			expect( $.fn.slideDown ).toHaveBeenCalledTimes(
				expected === 'show' ? 1 : 0
			);
			expect( $.fn.slideUp ).toHaveBeenCalledTimes(
				expected === 'hide' ? 1 : 0
			);
		}
	);

	it( 'should hide the message when no method has a range for the country and currency', async () => {
		await loadProductPage( { bnplAmountRanges: [] } );

		await changeQuantity( '2' );

		expect( $.fn.slideUp ).toHaveBeenCalledTimes( 1 );
		expect( request ).not.toHaveBeenCalled();
	} );

	it( 'should ask the server when the page carries no ranges', async () => {
		await loadProductPage();

		await changeQuantity( '2' );

		expect( request ).toHaveBeenCalledWith(
			'/?wc-ajax=wcpay_check_bnpl_availability',
			{
				security: 'nonce',
				price: 3600,
				currency: 'USD',
				country: 'US',
			}
		);
		await waitFor( () =>
			expect( $.fn.slideDown ).toHaveBeenCalledTimes( 1 )
		);
	} );
} );
