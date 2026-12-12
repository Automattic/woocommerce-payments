/**
 * The cart script only records clicks on the checkout buttons. It must not bundle WooPay Direct
 * Checkout (the class, its WooPay connections and their iframe code) to read the buttons' selectors.
 */
const mockRecordUserEvent = jest.fn();

jest.mock( 'tracks', () => ( {
	recordUserEvent: ( ...args ) => mockRecordUserEvent( ...args ),
} ) );
jest.mock(
	'wcpay/checkout/woopay/direct-checkout/woopay-direct-checkout',
	() => {
		throw new Error( 'The cart script imported WooPay Direct Checkout' );
	}
);

describe( 'Cart checkout button tracking', () => {
	it( 'records a click on the Cart block checkout button', () => {
		window.wcpayConfig = { isWooPayDirectCheckoutEnabled: true };
		document.body.innerHTML =
			'<div class="wp-block-woocommerce-proceed-to-checkout-block"><a href="#checkout">Proceed to checkout</a></div>';

		jest.isolateModules( () => {
			require( '../index.js' );
		} );
		window.dispatchEvent( new Event( 'load' ) );
		document
			.querySelector( '.wp-block-woocommerce-proceed-to-checkout-block' )
			.click();

		expect( mockRecordUserEvent ).toHaveBeenCalledTimes( 1 );
		expect( mockRecordUserEvent ).toHaveBeenCalledWith(
			'wcpay_proceed_to_checkout_button_click',
			{ woopay_direct_checkout: true }
		);
	} );
} );
