/**
 * Internal dependencies
 */
import { appendWooPayConnectIframe } from '../woopay-connect-iframe';
import { getConfig } from 'wcpay/utils/checkout';
import { getTracksIdentity } from 'tracks';
import {
	INJECTED_STATE,
	setConnectIframeInjectedState,
} from 'wcpay/checkout/woopay/connect/connect-utils';

jest.mock( 'wcpay/utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );

jest.mock( 'tracks', () => ( {
	getTracksIdentity: jest.fn(),
} ) );

jest.mock( 'wcpay/checkout/woopay/connect/connect-utils', () => ( {
	setConnectIframeInjectedState: jest.fn(),
	INJECTED_STATE: { INJECTED: 'INJECTED' },
} ) );

describe( 'appendWooPayConnectIframe', () => {
	const mockTestMode = '1';
	const mockWoopayHost = 'https://woopay.test';
	const mockMerchantId = '42';
	const mockTracksUserId = '123';
	let container;

	beforeEach( () => {
		jest.clearAllMocks();
		getConfig.mockImplementation( ( key ) => {
			if ( key === 'testMode' ) return mockTestMode;
			if ( key === 'woopayHost' ) return mockWoopayHost;
			if ( key === 'woopayMerchantId' ) return mockMerchantId;
		} );
		getTracksIdentity.mockResolvedValue( mockTracksUserId );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
	} );

	afterEach( () => {
		container.remove();
		jest.restoreAllMocks();
	} );

	it( 'appends a hidden connect iframe pointing at the WooPay connect page', async () => {
		await appendWooPayConnectIframe( container );

		const iframe = container.querySelector( 'iframe' );
		expect( iframe.id ).toBe( 'woopay-connect-iframe' );
		expect( iframe.title ).toBe( 'WooPay Connect Direct Checkout' );
		const url = new URL( iframe.src );
		expect( url.origin + url.pathname ).toBe(
			'https://woopay.test/connect/'
		);
		expect( url.searchParams.get( 'testMode' ) ).toBe( '1' );
		expect( url.searchParams.get( 'blogId' ) ).toBe( '42' );
		expect( url.searchParams.get( 'source_url' ) ).toBe(
			window.location.href
		);
		expect( url.searchParams.get( 'tracksUserIdentity' ) ).toBe( '123' );
		expect( iframe.style.visibility ).toBe( 'hidden' );
		expect( iframe.style.position ).toBe( 'fixed' );
		expect( iframe.style.height ).toBe( '0px' );
		expect( iframe.style.width ).toBe( '0px' );
		expect( iframe.style.pointerEvents ).toBe( 'none' );
	} );

	it( 'leaves the tracks identity out of the URL when there is none', async () => {
		getTracksIdentity.mockResolvedValue( undefined );

		await appendWooPayConnectIframe( container );

		const url = new URL( container.querySelector( 'iframe' ).src );
		expect( url.searchParams.has( 'tracksUserIdentity' ) ).toBe( false );
	} );

	it( 'marks the iframe injected and announces its postMessage function once it loads', async () => {
		const dispatched = [];
		const listener = ( event ) => dispatched.push( event );
		window.addEventListener( 'message', listener );

		const iframe = await appendWooPayConnectIframe( container );

		expect( setConnectIframeInjectedState ).not.toHaveBeenCalled();
		iframe.dispatchEvent( new Event( 'load' ) );
		window.removeEventListener( 'message', listener );

		expect( setConnectIframeInjectedState ).toHaveBeenCalledWith(
			INJECTED_STATE.INJECTED
		);
		const announced = dispatched.find(
			( event ) =>
				event.data?.action === 'get_iframe_post_message_success'
		);
		expect( announced.origin ).toBe( 'https://woopay.test' );

		const postMessage = jest
			.spyOn( iframe.contentWindow, 'postMessage' )
			.mockImplementation( () => {} );
		announced.data.value( { action: 'ping' } );
		expect( postMessage ).toHaveBeenCalledWith(
			{ action: 'ping' },
			'https://woopay.test'
		);
	} );
} );
