/**
 * The express checkout bundle loads on every product page with Apple Pay / Google Pay. When its module graph imports
 * the `lodash` package, the bundle declares the `lodash` WordPress script as a dependency, and that script (73 KB,
 * 26 KB gzipped) is needed by nothing else on a product page. This module keeps its throwing mock to itself, so no
 * other suite sees it.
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

	it.each( [
		[ 'the entry', '../index.js' ],
		[ 'the cart API', '../../cart-api.js' ],
		[ 'the tracking helpers', '../../tracking.js' ],
	] )( 'loads %s without lodash', ( _name, path ) => {
		expect( () => {
			jest.isolateModules( () => {
				require( path );
			} );
		} ).not.toThrow();
	} );
} );
