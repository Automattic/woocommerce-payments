/**
 * External dependencies
 */
import { act, render, screen, within } from '@testing-library/react';
import React from 'react';
import * as ReactDOMClient from 'react-dom/client';

/**
 * Internal dependencies
 */
import { INJECTED_STATE } from '../../connect/connect-utils';

jest.unmock( 'tracks' );

const loadPaymentMethod = () => {
	let paymentMethod;
	// Keep the renderer shared while the shopper gets a fresh page-scoped lookup.
	jest.doMock( 'react', () => React );
	jest.doMock( 'react-dom/client', () => ReactDOMClient );
	try {
		jest.isolateModules( () => {
			paymentMethod =
				require( '../woopay-express-checkout-payment-method' ).default;
		} );
		return paymentMethod();
	} finally {
		jest.dontMock( 'react' );
		jest.dontMock( 'react-dom/client' );
	}
};

const HOST = 'https://woopay.example';
const CARD = { brand: 'visa', last4: '4242' };
const CACHE_KEY = 'woopay_preferred_card';

// Block themes print the button's config after the script that registers it.
test.each( [
	[
		'the config is printed',
		() => {
			window.wcpayConfig = {};
		},
		true,
	],
	[
		'the page is parsed without the config',
		( readyState ) => readyState.mockReturnValue( 'interactive' ),
		false,
	],
] )(
	'answers once %s when asked while the page is loading',
	async ( _, printConfigOrFinishParsing, expected ) => {
		const readyState = jest
			.spyOn( document, 'readyState', 'get' )
			.mockReturnValue( 'loading' );
		try {
			const canMakePayment = loadPaymentMethod().canMakePayment();
			printConfigOrFinishParsing( readyState );

			expect( await canMakePayment ).toBe( expected );
		} finally {
			readyState.mockRestore();
			delete window.wcpayConfig;
		}
	}
);

// Classic themes print the config first; a parsed page has nothing left to print.
test.each( [
	[ 'the config is printed', 'loading', {}, true ],
	[
		'the page is parsed without the config',
		'interactive',
		undefined,
		false,
	],
] )(
	'answers straight away once %s',
	( _, documentReadyState, config, expected ) => {
		const readyState = jest
			.spyOn( document, 'readyState', 'get' )
			.mockReturnValue( documentReadyState );
		if ( config ) {
			window.wcpayConfig = config;
		}
		try {
			expect( loadPaymentMethod().canMakePayment() ).toBe( expected );
		} finally {
			readyState.mockRestore();
			delete window.wcpayConfig;
		}
	}
);

test( 'updates the Blocks WooPay button when the preferred card arrives', async () => {
	jest.useFakeTimers();
	const savedCard = localStorage.getItem( CACHE_KEY );
	localStorage.removeItem( CACHE_KEY );
	const originalGlobals = [ 'WooPayConnect', 'wcpayConfig' ].map( ( key ) => [
		key,
		Object.getOwnPropertyDescriptor( window, key ),
	] );
	window.WooPayConnect = { iframeInjectedState: INJECTED_STATE.INJECTED };
	window.wcpayConfig = {
		woopayButton: {
			type: 'default',
			theme: 'dark',
			height: '48',
			context: 'checkout',
		},
		woopayHost: HOST,
		isWoopayFirstPartyAuthEnabled: false,
		isShopperTrackingEnabled: false,
	};
	const width = jest
		.spyOn( HTMLElement.prototype, 'getBoundingClientRect' )
		.mockReturnValue( { width: 300 } );
	const iframe = document.createElement( 'iframe' );
	iframe.id = 'woopay-connect-iframe';
	document.body.appendChild( iframe );
	const postMessage = jest.spyOn( iframe.contentWindow, 'postMessage' );
	const respondWithCard = ( card ) =>
		window.dispatchEvent(
			new MessageEvent( 'message', {
				origin: HOST,
				source: iframe.contentWindow,
				data: {
					action: 'get_preferred_payment_method_success',
					value: card,
				},
			} )
		);
	let view;

	try {
		view = render( loadPaymentMethod().content );

		const button = await screen.findByRole( 'button', { name: 'WooPay' } );
		expect(
			within( button ).queryByText( '4242' )
		).not.toBeInTheDocument();
		expect( postMessage ).toHaveBeenCalledWith(
			{ action: 'getPreferredPaymentMethod' },
			'https://woopay.example'
		);

		await act( async () => {
			respondWithCard( CARD );
		} );

		expect(
			screen.getByRole( 'button', {
				name: 'WooPay with Visa ending in 4242',
			} )
		).toBe( button );
		expect(
			within( button ).getByRole( 'img', { name: 'Visa' } )
		).toBeVisible();
		expect( within( button ).getByText( '4242' ) ).toBeVisible();
	} finally {
		try {
			await act( async () => {
				respondWithCard( null );
			} );
			view?.unmount();
			await act( async () => {
				await jest.runOnlyPendingTimersAsync();
			} );
		} finally {
			postMessage.mockRestore();
			iframe.remove();
			for ( const [ key, descriptor ] of originalGlobals ) {
				if ( descriptor ) {
					Object.defineProperty( window, key, descriptor );
				} else {
					delete window[ key ];
				}
			}
			if ( savedCard === null ) {
				localStorage.removeItem( CACHE_KEY );
			} else {
				localStorage.setItem( CACHE_KEY, savedCard );
			}
			width.mockRestore();
			jest.useRealTimers();
		}
	}
} );
