/**
 * Direct Checkout loads on every page with a Mini-Cart. Each package below is a WordPress
 * script dependency of the bundle when its module graph imports it, and together they added
 * about 17 scripts and 125 KB gzipped to every such page. This module keeps its throwing mocks
 * to itself, so no other suite sees them.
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

	it.each( [
		[ 'the entry', '../index.js' ],
		[ 'the Direct Checkout class', '../woopay-direct-checkout.js' ],
		[ 'the cart entry', '../../../../cart/index.js' ],
	] )( 'loads %s without React, wp-data or lodash', ( _name, path ) => {
		expect( () => {
			jest.isolateModules( () => {
				require( path );
			} );
		} ).not.toThrow();
	} );

	it( 'still connects to WooPay: the connect iframe module loads', () => {
		let connectIframe;
		jest.isolateModules( () => {
			connectIframe = require( '../../connect/woopay-connect-iframe' );
		} );

		expect( typeof connectIframe.appendWooPayConnectIframe ).toBe(
			'function'
		);
	} );
} );
