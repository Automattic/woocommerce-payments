/**
 * @jest-environment-options {"url":"http://localhost/woopay/?pay_for_order=true&order_id=37&key=order-key&billing_email=buyer%40shop.test"}
 */

/**
 * External dependencies
 */
import { fireEvent, screen, waitFor } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { expressCheckoutIframe } from '../express-checkout-iframe';
import WCPayAPI from 'wcpay/checkout/api';
import request from 'wcpay/checkout/utils/request';

jest.unmock( 'tracks' );

const ORIGIN = 'http://localhost';

describe( 'expressCheckoutIframe', () => {
	describe( 'pay for order flow is used', () => {
		test( 'completes the OTP handoff for the pay-for-order shopper', async () => {
			const originalGlobals = [ 'wcpayConfig', 'wcpayCustomerData' ].map(
				( key ) => [
					key,
					Object.getOwnPropertyDescriptor( window, key ),
				]
			);
			const originalUrl = window.location.href;
			const originalOverflow = document.body.style.overflow;
			window.wcpayConfig = {
				woopayHost: ORIGIN,
				wcAjaxUrl: ORIGIN + '/?wc-ajax=%%endpoint%%',
				initWooPayNonce: 'init-nonce',
				pay_for_order: 'true',
				order_id: 37,
				key: 'order-key',
				billing_email: 'buyer@shop.test',
			};
			window.wcpayCustomerData = { email: 'buyer@shop.test' };
			document.cookie = 'tk_ai=shopper-fixture; path=/';
			const fetchSession = jest
				.spyOn( global, 'fetch' )
				.mockResolvedValue(
					new Response(
						JSON.stringify( {
							result: 'success',
							url: ORIGIN + '/woopay/#signed-in',
						} ),
						{
							headers: { 'Content-Type': 'application/json' },
						}
					)
				);
			const api = new WCPayAPI( {}, request );

			try {
				await expressCheckoutIframe( api, 'pay_for_order', '#email' );
				const iframe = screen.getByTitle(
					'WooPay SMS code verification'
				);
				const url = new URL( iframe.src );
				expect( url.origin ).toBe( 'http://localhost' );
				expect( url.pathname ).toBe( '/otp/' );
				expect( url.searchParams.get( 'email' ) ).toBe(
					'buyer@shop.test'
				);
				expect( window.location.hash ).toBe( '' );

				window.dispatchEvent(
					new MessageEvent( 'message', {
						origin: ORIGIN,
						source: iframe.contentWindow,
						data: {
							action: 'redirect_to_woopay',
							userEmail: 'shopper@example.com',
							platformCheckoutUserSession:
								'existing-shopper-session',
						},
					} )
				);

				expect( fetchSession ).toHaveBeenCalledTimes( 1 );
				const [ endpoint, { method, body } ] =
					fetchSession.mock.calls[ 0 ];
				expect( endpoint ).toBe(
					'http://localhost/?wc-ajax=wcpay_init_woopay'
				);
				expect( method ).toBe( 'POST' );
				expect( Object.fromEntries( body ) ).toStrictEqual( {
					_wpnonce: 'init-nonce',
					email: 'buyer@shop.test',
					user_session: 'existing-shopper-session',
					order_id: '37',
					key: 'order-key',
					billing_email: 'buyer@shop.test',
				} );
				await waitFor( () =>
					expect( window.location.href ).toBe(
						'http://localhost/woopay/?pay_for_order=true&order_id=37&key=order-key&billing_email=buyer%40shop.test#signed-in'
					)
				);
			} finally {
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
				document.cookie = 'tk_ai=; Max-Age=0; path=/';
				fetchSession.mockRestore();
				for ( const [ key, descriptor ] of originalGlobals ) {
					if ( descriptor ) {
						Object.defineProperty( window, key, descriptor );
					} else {
						delete window[ key ];
					}
				}
			}
		} );
	} );
} );
