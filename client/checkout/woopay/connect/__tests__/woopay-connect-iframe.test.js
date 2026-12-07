/**
 * External dependencies
 */
import React from 'react';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { WooPayConnectIframe } from '../woopay-connect-iframe';
import { getConfig } from 'wcpay/utils/checkout';
import { getTracksIdentity } from 'tracks';
import { getConnectIframeInjectedState } from '../connect-utils';

jest.mock( 'wcpay/utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );

jest.mock( 'tracks', () => ( {
	getTracksIdentity: jest.fn(),
} ) );

describe( 'WooPayConnectIframe', () => {
	let originalConnect;

	beforeEach( () => {
		originalConnect = Object.getOwnPropertyDescriptor(
			window,
			'WooPayConnect'
		);
		window.WooPayConnect = {};
		getConfig.mockImplementation(
			( key ) =>
				( {
					testMode: '1',
					woopayHost: 'https://woopay.test',
					woopayMerchantId: '23',
				} )[ key ]
		);
		getTracksIdentity.mockResolvedValue( '123' );
	} );

	afterEach( () => {
		if ( originalConnect ) {
			Object.defineProperty( window, 'WooPayConnect', originalConnect );
		} else {
			delete window.WooPayConnect;
		}
		getConfig.mockReset();
		getTracksIdentity.mockReset();
	} );

	it( 'fetches configuration and sets iframe URL on mount', async () => {
		render( <WooPayConnectIframe /> );

		const iframe = await screen.findByTitle(
			'WooPay Connect Direct Checkout'
		);
		const url = new URL( iframe.src );
		expect( url.origin ).toBe( 'https://woopay.test' );
		expect( url.pathname ).toBe( '/connect/' );
		expect( url.searchParams.get( 'testMode' ) ).toBe( '1' );
		expect( url.searchParams.get( 'blogId' ) ).toBe( '23' );
		expect( url.searchParams.get( 'tracksUserIdentity' ) ).toBe( '123' );
	} );

	it( 'sets up "postMessage" with success action on iframe load', async () => {
		render( <WooPayConnectIframe /> );

		const iframe = await screen.findByTitle(
			'WooPay Connect Direct Checkout'
		);
		const postMessage = jest.spyOn( iframe.contentWindow, 'postMessage' );
		const receive = jest.fn();
		window.addEventListener( 'message', receive );

		try {
			fireEvent.load( iframe );

			expect( getConnectIframeInjectedState() ).toBe( 2 );
			expect( receive ).toHaveBeenCalledWith(
				expect.objectContaining( {
					origin: 'https://woopay.test',
					data: {
						action: 'get_iframe_post_message_success',
						value: expect.any( Function ),
					},
				} )
			);
			const [ [ { data } ] ] = receive.mock.calls;
			data.value( { action: 'getIsUserLoggedIn' } );
			expect( postMessage ).toHaveBeenCalledWith(
				{ action: 'getIsUserLoggedIn' },
				'https://woopay.test'
			);
		} finally {
			window.removeEventListener( 'message', receive );
			postMessage.mockRestore();
		}
	} );
} );
