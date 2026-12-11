/**
 * Internal dependencies
 */
// The classic checkout no longer loads the WooCommerce Blocks checkout scripts: the bundle stopped importing their
// packages, which is what made it declare them. This file stands in for the packages with ones that throw when
// evaluated, and keeps that apart from the block checkout tests in `index.test.js`: Jest gives each test file its
// own module registry.

const mockCreateRoot = jest.fn();

jest.mock( 'react-dom/client', () => ( {
	createRoot: ( ...args ) => mockCreateRoot( ...args ),
} ) );

jest.mock(
	'@woocommerce/block-data',
	() => {
		throw new Error( 'wc.wcBlocksData is not loaded' );
	},
	{ virtual: true }
);

jest.mock(
	'@woocommerce/blocks-checkout',
	() => {
		throw new Error( 'wc.blocksCheckout is not loaded' );
	},
	{ virtual: true }
);

// Loads the entry module and the real save-user section from one fresh module registry, and hands back the section
// with the entry's `load` callback.
const loadCheckoutEntry = () => {
	let CheckoutPageSaveUser;

	global.jQuery = jest.fn( ( arg ) => {
		if ( typeof arg === 'function' ) {
			arg( global.jQuery );
		}

		return { ajaxComplete: () => {} };
	} );

	// Record the listeners without registering them, so jsdom's own `load` event can't run a render.
	const addEventListenerSpy = jest
		.spyOn( window, 'addEventListener' )
		.mockImplementation( () => {} );

	jest.isolateModules( () => {
		require( 'wcpay/checkout/woopay/index' );
		CheckoutPageSaveUser =
			require( 'wcpay/components/woopay/save-user/checkout-page-save-user' ).default;
	} );

	const loadCall = addEventListenerSpy.mock.calls.find(
		( [ event ] ) => event === 'load'
	);
	addEventListenerSpy.mockRestore();

	return { CheckoutPageSaveUser, triggerLoad: loadCall[ 1 ] };
};

describe( 'renderSaveUserSection - Classic checkout', () => {
	beforeEach( () => {
		mockCreateRoot.mockReset();
		mockCreateRoot.mockImplementation( () => ( {
			render: jest.fn(),
			unmount: jest.fn(),
		} ) );
		document.body.innerHTML = '';
	} );

	it( 'renders the classic section above the place order button without evaluating the WooCommerce Blocks packages', () => {
		document.body.innerHTML = `
			<form class="checkout">
				<div class="form-row place-order"></div>
			</form>
		`;

		const { CheckoutPageSaveUser, triggerLoad } = loadCheckoutEntry();
		triggerLoad();

		const container = document.querySelector(
			'.woopay-save-new-user-container'
		);

		expect( container ).not.toBeNull();
		expect( container.nextElementSibling ).toHaveClass( 'place-order' );
		expect( mockCreateRoot ).toHaveBeenCalledTimes( 1 );
		expect( mockCreateRoot ).toHaveBeenCalledWith( container );

		const { render } = mockCreateRoot.mock.results[ 0 ].value;

		expect( render ).toHaveBeenCalledTimes( 1 );
		const [ element ] = render.mock.calls[ 0 ];
		expect( element.type ).toBe( CheckoutPageSaveUser );
		expect( element.props ).toEqual( { isBlocksCheckout: false } );
	} );
} );
