/**
 * The express checkout bundle loads on every product page with Apple Pay / Google Pay, and the blocks checkout bundle
 * on the block cart and checkout. When a bundle's module graph imports the bare `lodash` package, the bundle declares
 * the `lodash` WordPress script as a dependency, which adds that script (73 KB, 26 KB gzipped) to those pages.
 */
jest.mock( 'lodash', () => {
	throw new Error( 'The entry imported lodash' );
} );
// Both bundles include this module, which the Jest setup mocks for every test.
jest.unmock( 'tracks' );
// These are WordPress scripts the build leaves external, so their own imports never reach the bundle. The older npm
// copies Jest resolves import lodash, so they are stubbed.
jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );
jest.mock( '@wordpress/url', () => ( {
	addQueryArgs: jest.fn(),
} ) );
jest.mock( '@wordpress/data', () => ( {} ) );
jest.mock( '@wordpress/element', () => jest.requireActual( 'react' ) );
jest.mock(
	'@woocommerce/blocks-checkout',
	() => ( { registerCheckoutFilters: jest.fn() } ),
	{ virtual: true }
);

describe( 'Express checkout and blocks checkout bundle dependencies', () => {
	beforeEach( () => {
		global.jQuery = jest.fn();
		global.wcpayExpressCheckoutParams = {};
		global.wcpay_upe_config = { paymentMethodsConfig: {} };
	} );

	afterEach( () => {
		delete global.jQuery;
		delete global.wcpayExpressCheckoutParams;
		delete global.wcpay_upe_config;
	} );

	it.each( [
		[ 'express checkout', '../index.js' ],
		[ 'blocks checkout', '../../../checkout/blocks/index.js' ],
	] )( 'loads the %s entry without lodash', ( name, entry ) => {
		expect( () => {
			jest.isolateModules( () => {
				require( entry );
			} );
		} ).not.toThrow();
	} );
} );
