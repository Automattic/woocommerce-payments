/**
 * The cart bundle only tracks clicks on the checkout buttons. It must not bundle WooPay Direct
 * Checkout (the class, its WooPay connections and their iframe code) to read the buttons'
 * selectors: the Direct Checkout bundle already loads them on the cart page.
 */
const mockRecordUserEvent = jest.fn();

jest.mock( 'tracks', () => ( {
	recordUserEvent: ( ...args ) => mockRecordUserEvent( ...args ),
} ) );
jest.mock( 'wcpay/utils/checkout', () => ( { getConfig: () => true } ) );
jest.mock( 'wcpay/checkout/woopay/utils', () => ( {
	shouldSkipWooPay: () => false,
} ) );
jest.mock(
	'wcpay/checkout/woopay/direct-checkout/woopay-direct-checkout',
	() => {
		throw new Error( 'The cart bundle imported WooPay Direct Checkout' );
	}
);
jest.mock( 'wcpay/checkout/woopay/connect/session-connect', () => {
	throw new Error( 'The cart bundle imported a WooPay connection' );
} );

describe( 'Cart checkout button tracking', () => {
	let loadHandler;

	beforeEach( () => {
		mockRecordUserEvent.mockClear();
		document.body.innerHTML = `
			<div class="wp-block-woocommerce-proceed-to-checkout-block"><a href="#checkout">Proceed to checkout</a></div>
		`;
		const addEventListener = window.addEventListener.bind( window );
		jest.spyOn( window, 'addEventListener' ).mockImplementation(
			( type, listener, options ) => {
				if ( type === 'load' ) {
					loadHandler = listener;
					return;
				}
				return addEventListener( type, listener, options );
			}
		);
		jest.isolateModules( () => {
			require( '../index.js' );
		} );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		document.body.innerHTML = '';
	} );

	it( 'records a click on the Cart block checkout button', () => {
		loadHandler();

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
