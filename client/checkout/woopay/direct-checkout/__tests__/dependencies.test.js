/**
 * Direct Checkout loads on every page with a Mini-Cart. Each package below becomes a WordPress
 * script dependency of the bundle when its module graph imports it.
 */
jest.mock( 'react', () => {
	throw new Error( 'Direct Checkout imported react' );
} );
jest.mock( 'react-dom', () => {
	throw new Error( 'Direct Checkout imported react-dom' );
} );
jest.mock( 'react-dom/client', () => {
	throw new Error( 'Direct Checkout imported react-dom/client' );
} );
jest.mock( 'react/jsx-runtime', () => {
	throw new Error( 'Direct Checkout imported react/jsx-runtime' );
} );
jest.mock( '@wordpress/data', () => {
	throw new Error( 'Direct Checkout imported @wordpress/data' );
} );
jest.mock( '@wordpress/element', () => {
	throw new Error( 'Direct Checkout imported @wordpress/element' );
} );
jest.mock( '@wordpress/compose', () => {
	throw new Error( 'Direct Checkout imported @wordpress/compose' );
} );
jest.mock( 'lodash', () => {
	throw new Error( 'Direct Checkout imported lodash' );
} );

describe( 'Direct Checkout bundle dependencies', () => {
	beforeEach( () => {
		global.jQuery = jest.fn( () => ( { on: jest.fn() } ) );
	} );

	afterEach( () => {
		delete global.jQuery;
	} );

	it( 'loads the entry without React, wp-data or lodash', () => {
		expect( () => {
			jest.isolateModules( () => {
				require( '../index.js' );
			} );
		} ).not.toThrow();
	} );
} );
