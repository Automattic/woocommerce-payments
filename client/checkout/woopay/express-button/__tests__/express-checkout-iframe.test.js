/* eslint-disable testing-library/no-wait-for-multiple-assertions */
/**
 * External dependencies
 */
import { fireEvent, screen, waitFor } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { expressCheckoutIframe } from '../express-checkout-iframe';
import WCPayAPI from 'wcpay/checkout/api';
import { getConfig } from 'utils/checkout';
import { showErrorMessage } from 'wcpay/checkout/woopay/express-button/utils';
import { redirectTo } from 'wcpay/utils/navigation';

jest.mock( 'utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );

jest.mock( 'wcpay/utils/navigation', () => ( {
	redirectTo: jest.fn(),
} ) );

jest.mock( 'wcpay/checkout/woopay/express-button/utils', () => ( {
	...jest.requireActual( 'wcpay/checkout/woopay/express-button/utils' ),
	showErrorMessage: jest.fn(),
} ) );

jest.mock( 'tracks', () => ( {
	getTracksIdentity: jest
		.fn()
		.mockReturnValue( Promise.resolve( undefined ) ),
} ) );

const getIframe = () => screen.getByTitle( 'WooPay SMS code verification' );

describe( 'expressCheckoutIframe', () => {
	const request = jest.fn();
	const api = new WCPayAPI( {}, request );
	const origin = window.location.origin;
	let originalOverflow;

	beforeEach( () => {
		originalOverflow = document.body.style.overflow;
		getConfig.mockImplementation(
			( key ) =>
				( {
					woopayHost: origin,
					wcAjaxUrl: origin + '/?wc-ajax=%%endpoint%%',
					initWooPayNonce: 'init-nonce',
					order_id: 37,
					key: 'order-key',
					billing_email: 'payfororder@example.com',
				} )[ key ]
		);
	} );

	afterEach( () => {
		const dialog = screen.queryByRole( 'dialog' );
		if ( dialog ) {
			fireEvent.click( dialog );
		}
		document.body.style.overflow = originalOverflow;
		request.mockReset();
		getConfig.mockReset();
	} );

	const receiveCompletion = ( iframe ) =>
		window.dispatchEvent(
			new MessageEvent( 'message', {
				origin,
				source: iframe.contentWindow,
				data: {
					action: 'redirect_to_woopay',
					userEmail: 'shopper@example.com',
					platformCheckoutUserSession: 'existing-shopper-session',
				},
			} )
		);

	test( 'should open the iframe', async () => {
		await expressCheckoutIframe( api, null, '#email' );

		const url = new URL( getIframe().src );
		expect( url.origin ).toBe( origin );
		expect( url.pathname ).toBe( '/otp/' );
	} );

	describe( 'when WooPay sends a redirect URL', () => {
		let oldWcpayConfig;

		// WooPay posts from the sign-in iframe itself, unless `source` says otherwise.
		const openIframeAndSendRedirectUrl = async ( redirectUrl, source ) => {
			expressCheckoutIframe( api, 'checkout', '#email' );
			await waitFor( () =>
				expect(
					document.querySelector( '.woopay-otp-iframe' )
				).not.toBeNull()
			);

			window.dispatchEvent(
				new MessageEvent( 'message', {
					origin,
					source: source ?? getIframe().contentWindow,
					data: {
						action: 'redirect_to_woopay_skip_session_init',
						redirectUrl,
					},
				} )
			);
		};

		beforeEach( () => {
			oldWcpayConfig = window.wcpayConfig;
			window.wcpayConfig = {};
		} );

		afterEach( () => {
			window.wcpayConfig = oldWcpayConfig;
		} );

		test( 'redirects to a WooPay checkout URL', async () => {
			await openIframeAndSendRedirectUrl(
				`${ origin }/woopay/?platform_checkout_key=abc`
			);

			expect( redirectTo ).toHaveBeenCalledWith(
				`${ origin }/woopay/?platform_checkout_key=abc`
			);
			expect( showErrorMessage ).not.toHaveBeenCalled();
		} );

		test( 'ignores a redirect from another WooPay window', async () => {
			await openIframeAndSendRedirectUrl(
				`${ origin }/woopay/?platform_checkout_key=abc`,
				window
			);

			expect( redirectTo ).not.toHaveBeenCalled();
			expect( showErrorMessage ).not.toHaveBeenCalled();
			expect(
				document.querySelector( '.woopay-otp-iframe' )
			).not.toBeNull();
		} );

		test.each( [
			[ 'javascript:alert(1)' ],
			[ 'https://example.org/woopay/?platform_checkout_key=abc' ],
			[ `${ origin }/account/?platform_checkout_key=abc` ],
		] )(
			'shows an error and closes the iframe for %s',
			async ( redirectUrl ) => {
				await openIframeAndSendRedirectUrl( redirectUrl );

				expect( redirectTo ).not.toHaveBeenCalled();
				expect( showErrorMessage ).toHaveBeenCalledTimes( 1 );
				expect( showErrorMessage ).toHaveBeenCalledWith(
					'checkout',
					'WooPay is unavailable at this time. Sorry for the inconvenience.'
				);
				expect(
					document.querySelector( '.woopay-otp-iframe' )
				).toBeNull();
			}
		);
	} );

	test( 'shows an error and closes the iframe when the store request fails', async () => {
		request.mockRejectedValue( new Error( 'Network error' ) );
		await expressCheckoutIframe( api, 'checkout', '#email' );
		const dialog = screen.getByRole( 'dialog' );

		receiveCompletion( getIframe() );

		await waitFor( () => expect( dialog ).not.toBeInTheDocument() );
		expect( showErrorMessage ).toHaveBeenCalledTimes( 1 );
		expect( showErrorMessage ).toHaveBeenCalledWith(
			'checkout',
			'WooPay is unavailable at this time. Sorry for the inconvenience.'
		);
	} );

	test( 'gives focus back to the express button when the iframe closes', async () => {
		const expressButton = document.createElement( 'button' );
		document.body.appendChild( expressButton );
		expressButton.focus();

		await expressCheckoutIframe( api, 'checkout', '#email' );
		expect( expressButton ).not.toHaveFocus();

		window.dispatchEvent(
			new MessageEvent( 'message', {
				origin,
				source: getIframe().contentWindow,
				data: { action: 'close_modal' },
			} )
		);

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( expressButton ).toHaveFocus();
		expressButton.remove();
	} );

	describe( 'when an email input is present', () => {
		beforeEach( () => {
			const emailInput = document.createElement( 'input' );
			emailInput.setAttribute( 'id', 'email' );
			emailInput.value = 'test@example.com';
			document.body.appendChild( emailInput );
		} );

		afterEach( () => {
			document.body.removeChild( document.querySelector( '#email' ) );
		} );

		test( 'should open the iframe when an email is present', async () => {
			await expressCheckoutIframe( api, null, '#email' );

			const url = new URL( getIframe().src );
			expect( url.origin ).toBe( origin );
			expect( url.pathname ).toBe( '/otp/' );
			expect( url.searchParams.get( 'email' ) ).toBe(
				'test@example.com'
			);
		} );
	} );

	describe( 'pay for order flow is used', () => {
		let oldWcpayConfig;
		let oldWcpayCustomerData;
		beforeEach( () => {
			oldWcpayConfig = Object.getOwnPropertyDescriptor(
				window,
				'wcpayConfig'
			);
			oldWcpayCustomerData = Object.getOwnPropertyDescriptor(
				window,
				'wcpayCustomerData'
			);
			window.wcpayConfig = {
				pay_for_order: 'true',
				order_id: 37,
				key: 'order-key',
				billing_email: 'payfororder@example.com',
			};
			window.wcpayCustomerData = {
				email: 'payfororder@example.com',
			};
		} );

		afterEach( () => {
			for ( const [ key, descriptor ] of [
				[ 'wcpayConfig', oldWcpayConfig ],
				[ 'wcpayCustomerData', oldWcpayCustomerData ],
			] ) {
				if ( descriptor ) {
					Object.defineProperty( window, key, descriptor );
				} else {
					delete window[ key ];
				}
			}
		} );

		describe( 'when the store refuses to start WooPay', () => {
			const STORE_MESSAGE =
				'WooPay couldn’t load this order. Please reload the page and try again.';

			const completeWithRefusal = async ( refusal ) => {
				request.mockResolvedValue( refusal );
				await expressCheckoutIframe( api, 'pay_for_order', '#email' );
				const dialog = screen.getByRole( 'dialog' );

				receiveCompletion( getIframe() );
				await waitFor( () => expect( dialog ).not.toBeInTheDocument() );
			};

			test( "shows the store's message when WooPay can't load the order", async () => {
				await completeWithRefusal( {
					success: false,
					data: STORE_MESSAGE,
					code: 'woopay_pay_for_order_unavailable',
				} );

				expect( showErrorMessage ).toHaveBeenCalledTimes( 1 );
				expect( showErrorMessage ).toHaveBeenCalledWith(
					'pay_for_order',
					'WooPay couldn’t load this order. Please reload the page and try again.'
				);
			} );

			test( 'shows the generic message for other refusals', async () => {
				await completeWithRefusal( {
					success: false,
					data: 'You aren’t authorized to do that.',
					code: 'woopay_pay_for_order_not_authorized',
				} );

				expect( showErrorMessage ).toHaveBeenCalledTimes( 1 );
				expect( showErrorMessage ).toHaveBeenCalledWith(
					'pay_for_order',
					'WooPay is unavailable at this time. Sorry for the inconvenience.'
				);
			} );
		} );

		test( 'should handle missing email in wcpayCustomerData', async () => {
			// Remove email from customer data
			window.wcpayCustomerData = {};

			await expressCheckoutIframe( api, null, '#email' );

			expect(
				new URL( getIframe().src ).searchParams.has( 'email' )
			).toBe( false );
		} );
	} );
} );
