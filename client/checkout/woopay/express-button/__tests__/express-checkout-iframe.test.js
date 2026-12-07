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

jest.mock( 'utils/checkout', () => ( {
	getConfig: jest.fn(),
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
	const originalURL = window.location.href;
	const originalHistoryState = window.history.state;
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
		window.history.replaceState( originalHistoryState, '', originalURL );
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

		test( 'completes the OTP handoff for the pay-for-order shopper', async () => {
			// jsdom can navigate within the current document. Start on the
			// destination path and query so the checkout response changes its fragment.
			window.history.replaceState(
				null,
				'',
				'/woopay/?pay_for_order=true&order_id=37&key=order-key&billing_email=payfororder%40example.com'
			);
			request.mockResolvedValue( {
				result: 'success',
				url: origin + '/woopay/#signed-in',
			} );

			await expressCheckoutIframe( api, 'pay_for_order', '#email' );
			const iframe = getIframe();
			const url = new URL( iframe.src );
			expect( url.origin ).toBe( origin );
			expect( url.pathname ).toBe( '/otp/' );
			expect( url.searchParams.get( 'email' ) ).toBe(
				'payfororder@example.com'
			);
			expect( window.location.hash ).toBe( '' );

			receiveCompletion( iframe );

			expect( request ).toHaveBeenCalledWith(
				origin + '/?wc-ajax=wcpay_init_woopay',
				{
					_wpnonce: 'init-nonce',
					appearance: null,
					font_rules: null,
					email: 'payfororder@example.com',
					user_session: 'existing-shopper-session',
					order_id: 37,
					key: 'order-key',
					billing_email: 'payfororder@example.com',
				}
			);
			await waitFor( () =>
				expect( window.location.href ).toBe(
					origin +
						'/woopay/?pay_for_order=true&order_id=37&key=order-key&billing_email=payfororder%40example.com#signed-in'
				)
			);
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
