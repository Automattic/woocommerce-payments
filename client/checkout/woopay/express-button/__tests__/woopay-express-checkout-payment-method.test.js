/**
 * External dependencies
 */
import { act, render, screen, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import wooPayExpressCheckoutPaymentMethod from '../woopay-express-checkout-payment-method';
import { INJECTED_STATE } from '../../connect/connect-utils';
import { getConfig } from 'utils/checkout';

jest.mock( 'utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );

jest.mock( 'tracks', () => ( {
	recordUserEvent: jest.fn(),
} ) );

const HOST = 'https://woopay.example';
const CARD = { brand: 'visa', last4: '4242' };
const CACHE_KEY = 'woopay_preferred_card';

test( 'updates the Blocks WooPay button when the preferred card arrives', async () => {
	jest.useFakeTimers();
	const savedCard = localStorage.getItem( CACHE_KEY );
	localStorage.removeItem( CACHE_KEY );
	const originalConnect = Object.getOwnPropertyDescriptor(
		window,
		'WooPayConnect'
	);
	window.WooPayConnect = { iframeInjectedState: INJECTED_STATE.INJECTED };
	getConfig.mockImplementation(
		( key ) =>
			( {
				woopayButton: {
					type: 'default',
					theme: 'dark',
					height: '48',
					context: 'checkout',
				},
				woopayHost: HOST,
				isWoopayFirstPartyAuthEnabled: false,
			} )[ key ]
	);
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
		view = render( wooPayExpressCheckoutPaymentMethod().content );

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
			if ( originalConnect ) {
				Object.defineProperty(
					window,
					'WooPayConnect',
					originalConnect
				);
			} else {
				delete window.WooPayConnect;
			}
			if ( savedCard === null ) {
				localStorage.removeItem( CACHE_KEY );
			} else {
				localStorage.setItem( CACHE_KEY, savedCard );
			}
			getConfig.mockReset();
			width.mockRestore();
			jest.useRealTimers();
		}
	}
} );
