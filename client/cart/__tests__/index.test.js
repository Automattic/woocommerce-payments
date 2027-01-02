/**
 * The cart script only records clicks on the checkout buttons. It must not bundle WooPay Direct
 * Checkout (the class, its WooPay connections and their iframe code) or React and i18n with it.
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
jest.mock( 'react', () => {
	throw new Error( 'The cart script imported react' );
} );
jest.mock( '@wordpress/i18n', () => {
	throw new Error( 'The cart script imported @wordpress/i18n' );
} );

const CLASSIC_CART_TOTALS =
	'<div class="wc-proceed-to-checkout"><a href="#checkout" class="checkout-button">Proceed to checkout</a></div>';

describe( 'Cart checkout button tracking', () => {
	beforeEach( () => {
		window.wcpayConfig = { isWooPayDirectCheckoutEnabled: true };
		jest.spyOn( window, 'addEventListener' );
	} );

	afterEach( () => {
		// Each load of the script adds a load listener, which a later test's load event would also run.
		for ( const [ type, listener ] of window.addEventListener.mock.calls ) {
			window.removeEventListener( type, listener );
		}
		window.addEventListener.mockRestore();
		mockRecordUserEvent.mockClear();
		document.body.innerHTML = '';
		delete window.wcpayConfig;
	} );

	const loadCartScript = () => {
		jest.isolateModules( () => {
			require( '../index.js' );
		} );
		window.dispatchEvent( new Event( 'load' ) );
	};

	it( 'records a click on the Cart block checkout button', () => {
		document.body.innerHTML =
			'<div class="wp-block-woocommerce-proceed-to-checkout-block"><a href="#checkout">Proceed to checkout</a></div>';

		loadCartScript();
		document
			.querySelector( '.wp-block-woocommerce-proceed-to-checkout-block' )
			.click();

		expect( mockRecordUserEvent ).toHaveBeenCalledTimes( 1 );
		expect( mockRecordUserEvent ).toHaveBeenCalledWith(
			'wcpay_proceed_to_checkout_button_click',
			{ woopay_direct_checkout: true }
		);
	} );

	it( 'records a click on the classic cart checkout button', () => {
		document.body.innerHTML = `<div class="cart-collaterals">${ CLASSIC_CART_TOTALS }</div>`;

		loadCartScript();
		document.querySelector( '.checkout-button' ).click();

		expect( mockRecordUserEvent ).toHaveBeenCalledTimes( 1 );
		expect( mockRecordUserEvent ).toHaveBeenCalledWith(
			'wcpay_proceed_to_checkout_button_click',
			{ woopay_direct_checkout: true }
		);
	} );

	it( 'records a click on the classic cart checkout button after the cart totals re-render', async () => {
		document.body.innerHTML = `<div class="cart-collaterals">${ CLASSIC_CART_TOTALS }</div>`;

		loadCartScript();
		// Update cart replaces the cart totals, button included.
		document.querySelector( '.cart-collaterals' ).innerHTML =
			CLASSIC_CART_TOTALS;
		// MutationObserver callbacks run as a microtask.
		await Promise.resolve();
		document.querySelector( '.checkout-button' ).click();

		expect( mockRecordUserEvent ).toHaveBeenCalledTimes( 1 );
	} );
} );
