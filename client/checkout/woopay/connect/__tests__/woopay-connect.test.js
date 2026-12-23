/**
 * Internal dependencies
 */
import { getConfig } from 'wcpay/utils/checkout';

jest.mock( 'wcpay/utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );

jest.mock( 'wcpay/checkout/woopay/connect/connect-utils', () => ( {
	getConnectIframeInjectedState: jest.fn().mockReturnValue( 'INJECTED' ),
	getPostMessageTimeout: jest.fn().mockReturnValue( 5000 ),
	setConnectIframeInjectedState: jest.fn(),
	INJECTED_STATE: {
		NOT_INJECTED: 'NOT_INJECTED',
		INJECTING: 'INJECTING',
		INJECTED: 'INJECTED',
	},
} ) );

jest.mock( 'wcpay/checkout/woopay/connect/woopay-connect-iframe', () => ( {
	appendWooPayConnectIframe: jest.fn(),
} ) );

describe( 'WoopayConnect iframe injection', () => {
	let connect;

	afterEach( () => {
		connect?.detachMessageListener();
		connect = undefined;
		document.body.innerHTML = '';
		getConfig.mockReset();
	} );

	it( 'appends the connect iframe to a hidden container when none is injected', () => {
		let appendWooPayConnectIframe;
		jest.isolateModules( () => {
			require( 'wcpay/checkout/woopay/connect/connect-utils' ).getConnectIframeInjectedState.mockReturnValueOnce(
				'NOT_INJECTED'
			);
			( {
				appendWooPayConnectIframe,
			} = require( 'wcpay/checkout/woopay/connect/woopay-connect-iframe' ) );
			const WoopayConnect = require( '../woopay-connect' ).default;
			connect = new WoopayConnect();
		} );

		const container = document.getElementById(
			'woopay-connect-iframe-container'
		);
		expect( container.parentElement ).toBe( document.body );
		expect( container.style.visibility ).toBe( 'hidden' );
		expect( appendWooPayConnectIframe ).toHaveBeenCalledTimes( 1 );
		expect( appendWooPayConnectIframe.mock.calls[ 0 ][ 0 ] ).toBe(
			container
		);
	} );
} );

describe( 'WoopayConnect origin validation', () => {
	let WoopayConnect;
	let connect;

	beforeEach( () => {
		getConfig.mockImplementation( ( key ) => {
			if ( key === 'woopayHost' ) return 'https://pay.woo.com';
			return undefined;
		} );

		// Isolate module to get a fresh class each test.
		jest.isolateModules( () => {
			WoopayConnect = require( '../woopay-connect' ).default;
		} );
	} );

	afterEach( () => {
		connect?.detachMessageListener();
		connect = undefined;
		getConfig.mockReset();
	} );

	it( 'accepts messages from the exact WooPay origin', () => {
		connect = new WoopayConnect();
		connect.callbackFn = jest.fn();

		window.dispatchEvent(
			new MessageEvent( 'message', {
				origin: 'https://pay.woo.com',
				data: { action: 'test', value: true },
			} )
		);

		expect( connect.callbackFn ).toHaveBeenCalledWith( {
			action: 'test',
			value: true,
		} );
	} );

	it( 'accepts messages when woopayHost includes a path', () => {
		getConfig.mockImplementation( ( key ) => {
			if ( key === 'woopayHost' ) return 'https://pay.woo.com/woopay';
			return undefined;
		} );

		connect = new WoopayConnect();
		connect.callbackFn = jest.fn();

		window.dispatchEvent(
			new MessageEvent( 'message', {
				origin: 'https://pay.woo.com',
				data: { action: 'test' },
			} )
		);

		expect( connect.callbackFn ).toHaveBeenCalled();
	} );

	it( 'rejects messages from a prefix-matching origin', () => {
		connect = new WoopayConnect();
		connect.callbackFn = jest.fn();

		window.dispatchEvent(
			new MessageEvent( 'message', {
				origin: 'https://pay.woo.co',
				data: { action: 'test' },
			} )
		);

		expect( connect.callbackFn ).not.toHaveBeenCalled();
	} );

	it( 'rejects messages from a different origin entirely', () => {
		connect = new WoopayConnect();
		connect.callbackFn = jest.fn();

		window.dispatchEvent(
			new MessageEvent( 'message', {
				origin: 'https://evil.com',
				data: { action: 'test' },
			} )
		);

		expect( connect.callbackFn ).not.toHaveBeenCalled();
	} );

	it( 'rejects messages from a subdomain of the WooPay host', () => {
		connect = new WoopayConnect();
		connect.callbackFn = jest.fn();

		window.dispatchEvent(
			new MessageEvent( 'message', {
				origin: 'https://evil.pay.woo.com',
				data: { action: 'test' },
			} )
		);

		expect( connect.callbackFn ).not.toHaveBeenCalled();
	} );
} );
