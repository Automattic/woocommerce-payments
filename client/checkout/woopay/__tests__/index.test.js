/**
 * Internal dependencies
 */
// The entry module wires renderSaveUserSection to `window.load` and jQuery's
// `ajaxComplete`. Tests drive those same callbacks rather than the (unexported)
// function, so they exercise the real public surface.

const mockCreateRoot = jest.fn();

jest.mock( 'react-dom/client', () => ( {
	createRoot: ( ...args ) => mockCreateRoot( ...args ),
} ) );

jest.mock(
	'wcpay/components/woopay/save-user/checkout-page-save-user',
	() => () => null
);

// A stand-in for the block checkout section, so a test can tell the entry rendered it.
const mockBlocksCheckoutSection = () => null;
jest.mock(
	'wcpay/components/woopay/save-user/blocks-checkout-page-save-user',
	() => mockBlocksCheckoutSection
);

// Capture this entry's load registration so it can be removed after the case.
const loadListeners = [];
const loadCheckoutEntry = () => {
	let ajaxCompleteHandler;

	const checkoutJQuery = jest.fn( ( arg ) => {
		if ( typeof arg === 'function' ) {
			arg( checkoutJQuery );
		}

		return {
			ajaxComplete: ( handler ) => {
				ajaxCompleteHandler = handler;
			},
		};
	} );

	const originalJQuery = jest
		.spyOn( global, 'jQuery' )
		.mockImplementation( checkoutJQuery );
	const addEventListenerSpy = jest.spyOn( window, 'addEventListener' );

	try {
		jest.isolateModules( () => {
			require( 'wcpay/checkout/woopay/index' );
		} );
	} finally {
		for ( const [ event, listener ] of addEventListenerSpy.mock.calls ) {
			if ( event === 'load' ) {
				loadListeners.push( listener );
			}
		}
		addEventListenerSpy.mockRestore();
		originalJQuery.mockRestore();
	}

	return {
		triggerLoad: () => window.dispatchEvent( new Event( 'load' ) ),
		triggerAjaxComplete: () => ajaxCompleteHandler(),
	};
};

describe( 'renderSaveUserSection - Blocks checkout', () => {
	let fixture;

	beforeEach( () => {
		mockCreateRoot.mockReset();
		mockCreateRoot.mockImplementation( () => ( {
			render: jest.fn(),
			unmount: jest.fn(),
		} ) );
		fixture = document.createElement( 'div' );
		document.body.appendChild( fixture );
	} );

	afterEach( () => {
		for ( const listener of loadListeners.splice( 0 ) ) {
			window.removeEventListener( 'load', listener );
		}
		fixture.remove();
	} );

	it( 'creates the React root once and reuses it across re-renders', () => {
		fixture.innerHTML = `
			<div class="wc-block-checkout">
				<div class="wp-block-woocommerce-checkout-payment-block"></div>
			</div>
		`;
		const { triggerLoad, triggerAjaxComplete } = loadCheckoutEntry();

		triggerLoad();
		triggerAjaxComplete();

		expect( mockCreateRoot ).toHaveBeenCalledTimes( 1 );

		const root = mockCreateRoot.mock.results[ 0 ].value;

		expect( root.render ).toHaveBeenCalledTimes( 2 );
		expect( root.render.mock.lastCall[ 0 ].type ).toBe(
			mockBlocksCheckoutSection
		);
	} );

	it( 'unmounts the previous root and mounts a fresh one when the container is recreated', () => {
		fixture.innerHTML = `
			<div class="wc-block-checkout">
				<div class="wp-block-woocommerce-checkout-payment-block"></div>
			</div>
		`;
		const { triggerLoad, triggerAjaxComplete } = loadCheckoutEntry();

		triggerLoad();
		const firstRoot = mockCreateRoot.mock.results[ 0 ].value;

		// Simulate WC core replacing the checkout subtree, taking our
		// container with it.
		document.querySelector( '#remember-me' ).remove();

		triggerAjaxComplete();

		expect( firstRoot.unmount ).toHaveBeenCalledTimes( 1 );
		expect( mockCreateRoot ).toHaveBeenCalledTimes( 2 );

		const newContainer = document.querySelector( '#remember-me' );

		expect( mockCreateRoot.mock.lastCall[ 0 ] ).toBe( newContainer );
	} );

	it( 'does not mount into a detached container when the payment options block is missing', () => {
		fixture.innerHTML = '<div class="wc-block-checkout"></div>';
		const { triggerLoad, triggerAjaxComplete } = loadCheckoutEntry();

		triggerLoad();

		expect( mockCreateRoot ).not.toHaveBeenCalled();
		expect( document.querySelector( '#remember-me' ) ).toBeNull();

		const paymentBlock = document.createElement( 'div' );
		paymentBlock.className = 'wp-block-woocommerce-checkout-payment-block';
		document
			.querySelector( '.wc-block-checkout' )
			.appendChild( paymentBlock );

		triggerAjaxComplete();

		expect( mockCreateRoot ).toHaveBeenCalledTimes( 1 );

		const container = document.querySelector( '#remember-me' );

		expect( container ).not.toBeNull();
		expect( mockCreateRoot.mock.lastCall[ 0 ] ).toBe( container );
	} );
} );
