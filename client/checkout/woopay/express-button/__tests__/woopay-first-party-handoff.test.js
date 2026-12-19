/**
 * @jest-environment-options {"url":"http://localhost/woopay/?platform_checkout_key=handoff-key"}
 */

/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { setupUserWithFakeTimers } from 'jest-utils/user-event-timers';
import { WoopayExpressCheckoutButton } from '../woopay-express-checkout-button';
import WooPayFirstPartyAuth from '../woopay-first-party-auth';
import { INJECTED_STATE } from '../../connect/connect-utils';
import WCPayAPI from 'wcpay/checkout/api';
import request from 'wcpay/checkout/utils/request';

jest.unmock( 'tracks' );

const ORIGIN = 'http://localhost';
const MERCHANT_SESSION = {
	blog_id: 38,
	data: {
		session: 'checkout-session',
		iv: 'checkout-iv',
		hash: 'checkout-hash',
	},
};

describe( 'WoopayExpressCheckoutButton', () => {
	test( 'hands the checkout session to WooPay after clicking the express button', async () => {
		const originalGlobals = [ 'WooPayConnect', 'wcpayConfig' ].map(
			( key ) => [ key, Object.getOwnPropertyDescriptor( window, key ) ]
		);
		const originalSessionConnect = WooPayFirstPartyAuth.sessionConnect;
		const originalUrl = window.location.href;
		const originalOverflow = document.body.style.overflow;
		window.WooPayConnect = { iframeInjectedState: INJECTED_STATE.INJECTED };
		window.wcpayConfig = {
			woopayHost: ORIGIN,
			wcAjaxUrl: 'https://merchant.test/?wc-ajax=%%endpoint%%',
			isWoopayFirstPartyAuthEnabled: true,
			isShopperTrackingEnabled: false,
			woopaySessionNonce: 'sessionnonce',
			billing_email: 'test@test.com',
			key: 'testkey',
			order_id: 1,
		};
		// If the button opens the OTP dialog, identity is available locally.
		document.cookie = 'tk_ai=shopper-fixture; path=/';
		const iframe = document.createElement( 'iframe' );
		iframe.id = 'woopay-connect-iframe';
		document.body.appendChild( iframe );
		const fetchSession = jest.spyOn( global, 'fetch' ).mockResolvedValue(
			new Response( JSON.stringify( MERCHANT_SESSION ), {
				headers: { 'Content-Type': 'application/json' },
			} )
		);
		const postMessage = jest
			.spyOn( iframe.contentWindow, 'postMessage' )
			.mockImplementation( ( message ) => {
				if ( message.action === 'setPreemptiveSessionData' ) {
					window.dispatchEvent(
						new MessageEvent( 'message', {
							source: iframe.contentWindow,
							origin: ORIGIN,
							data: {
								action: 'set_preemptive_session_data_success',
								value: {
									redirect_url:
										ORIGIN +
										'/woopay/?platform_checkout_key=handoff-key#ready-to-pay',
								},
							},
						} )
					);
				}
			} );
		const buttonSettings = {
			type: 'default',
			height: '48px',
			size: 'medium',
			theme: 'dark',
		};
		const api = new WCPayAPI( {}, request );
		let view;

		const user = setupUserWithFakeTimers();
		try {
			view = render(
				<WoopayExpressCheckoutButton
					buttonSettings={ buttonSettings }
					api={ api }
					emailSelector="#email"
				/>
			);

			await user.click( screen.getByRole( 'link', { name: 'WooPay' } ) );
			await act( async () => {
				await jest.advanceTimersByTimeAsync( 0 );
			} );

			expect( fetchSession ).toHaveBeenCalledTimes( 1 );
			const [ endpoint, { method, body } ] = fetchSession.mock.calls[ 0 ];
			expect( endpoint ).toBe(
				'https://merchant.test/?wc-ajax=wcpay_get_woopay_session'
			);
			expect( method ).toBe( 'POST' );
			expect( Object.fromEntries( body ) ).toStrictEqual( {
				_ajax_nonce: 'sessionnonce',
				order_id: '1',
				key: 'testkey',
				billing_email: 'test@test.com',
			} );
			expect( postMessage ).toHaveBeenCalledWith(
				{
					action: 'setPreemptiveSessionData',
					value: {
						blog_id: 38,
						data: {
							session: 'checkout-session',
							iv: 'checkout-iv',
							hash: 'checkout-hash',
						},
					},
				},
				'http://localhost'
			);
			expect( window.location.href ).toBe(
				'http://localhost/woopay/?platform_checkout_key=handoff-key#ready-to-pay'
			);
			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		} finally {
			try {
				await act( async () => {
					await jest.runOnlyPendingTimersAsync();
				} );
			} finally {
				view?.unmount();
				const dialog = screen.queryByRole( 'dialog' );
				if ( dialog ) {
					fireEvent.click( dialog );
				}
				window.history.replaceState(
					window.history.state,
					'',
					originalUrl
				);
				document.body.style.overflow = originalOverflow;
				WooPayFirstPartyAuth.sessionConnect?.detachMessageListener();
				WooPayFirstPartyAuth.sessionConnect = originalSessionConnect;
				postMessage.mockRestore();
				fetchSession.mockRestore();
				iframe.remove();
				document.cookie = 'tk_ai=; Max-Age=0; path=/';
				for ( const [ key, descriptor ] of originalGlobals ) {
					if ( descriptor ) {
						Object.defineProperty( window, key, descriptor );
					} else {
						delete window[ key ];
					}
				}
				jest.useRealTimers();
			}
		}
	} );
} );
