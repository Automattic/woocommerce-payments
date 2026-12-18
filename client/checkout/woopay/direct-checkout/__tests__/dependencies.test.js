/**
 * Direct Checkout loads on every page with a Mini-Cart, and the cart script on the cart page. Each
 * package below becomes a WordPress script dependency of a bundle when its module graph imports it.
 */
jest.mock( 'react', () => {
	throw new Error( 'The entry imported react' );
} );
jest.mock( 'react-dom', () => {
	throw new Error( 'The entry imported react-dom' );
} );
jest.mock( 'react-dom/client', () => {
	throw new Error( 'The entry imported react-dom/client' );
} );
jest.mock( 'react/jsx-runtime', () => {
	throw new Error( 'The entry imported react/jsx-runtime' );
} );
jest.mock( '@wordpress/data', () => {
	throw new Error( 'The entry imported @wordpress/data' );
} );
jest.mock( '@wordpress/element', () => {
	throw new Error( 'The entry imported @wordpress/element' );
} );
jest.mock( '@wordpress/compose', () => {
	throw new Error( 'The entry imported @wordpress/compose' );
} );
jest.mock( 'lodash', () => {
	throw new Error( 'The entry imported lodash' );
} );

describe( 'Direct Checkout bundle dependencies', () => {
	beforeEach( () => {
		global.jQuery = jest.fn( () => ( { on: jest.fn() } ) );
	} );

	afterEach( () => {
		delete global.jQuery;
	} );

	it.each( [
		[ 'Direct Checkout', '../index.js' ],
		[ 'WCPAY_CART', '../../../../cart/index.js' ],
	] )(
		'loads the %s entry without React, wp-data or lodash',
		( name, entry ) => {
			expect( () => {
				jest.isolateModules( () => {
					require( entry );
				} );
			} ).not.toThrow();
		}
	);
} );
