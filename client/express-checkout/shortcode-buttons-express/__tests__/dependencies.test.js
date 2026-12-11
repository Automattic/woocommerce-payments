/**
 * The express checkout bundle loads on every product page with Apple Pay / Google Pay. When its module graph imports
 * the bare `lodash` package, the bundle declares the `lodash` WordPress script as a dependency, which adds that script
 * (73 KB, 26 KB gzipped) to every page that loads the bundle.
 */
jest.mock( 'lodash', () => {
	throw new Error( 'The express checkout bundle imported lodash' );
} );
// These are WordPress scripts the build leaves external, so their own imports never reach the bundle. The older npm
// copies Jest resolves import lodash, so they are stubbed.
jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );
jest.mock( '@wordpress/url', () => ( {
	addQueryArgs: jest.fn(),
} ) );

describe( 'Express checkout bundle dependencies', () => {
	beforeEach( () => {
		global.jQuery = jest.fn();
		global.wcpayExpressCheckoutParams = {};
	} );

	afterEach( () => {
		delete global.jQuery;
		delete global.wcpayExpressCheckoutParams;
	} );

	// The entry loads the cart API and the tracking helpers, which the blocks checkout bundle shares. A module in that
	// graph importing lodash makes the mock above throw, which fails this test.
	it( 'loads without lodash', () => {
		require( '../index.js' );
	} );
} );
