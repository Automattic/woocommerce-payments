/**
 * External dependencies
 */
import { screen, waitFor } from '@testing-library/react';
import { overrideWindowMethod } from 'jest-utils/browser-state';

/**
 * Internal dependencies
 */
import { handleWooPayEmailInput } from '../email-input-iframe';
import { getConfig } from 'wcpay/utils/checkout';
import { redirectTo } from 'wcpay/utils/navigation';
import request from 'wcpay/checkout/utils/request';

jest.mock( 'wcpay/utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );

jest.mock( 'wcpay/utils/navigation', () => ( {
	redirectTo: jest.fn(),
} ) );

jest.mock( 'wcpay/checkout/utils/request', () => jest.fn() );

jest.mock( 'wcpay/checkout/woopay/init-woopay', () => ( {
	initWooPay: jest.fn(),
} ) );

jest.mock( 'wcpay/checkout/woopay/appearance/resolve', () => ( {
	resolveWoopayAppearance: jest.fn(),
} ) );

jest.mock( 'tracks', () => ( {
	recordUserEvent: jest.fn(),
	getTracksIdentity: jest.fn().mockResolvedValue( undefined ),
} ) );

const WOOPAY_HOST = 'https://pay.woo.com';
const UNAVAILABLE_MESSAGE =
	'WooPay is unavailable at this time. Please complete your checkout below. Sorry for the inconvenience.';

describe( 'handleWooPayEmailInput', () => {
	let messageHandler;
	let listenerSpies;
	let listeners;
	let oldWcpayConfig;
	let oldFetch;
	let restoreScrollTo;

	// Set after the handler starts, since a skip cookie at load means the
	// shopper came back from WooPay.
	const setSkipWooPayCookie = () => {
		document.cookie = 'skip_woopay=1; path=/';
	};

	const hasSkipWooPayCookie = () =>
		document.cookie.includes( 'skip_woopay=1' );

	const getSignInIframe = () =>
		document.querySelector( '.woopay-otp-iframe' );

	// WooPay posts from the sign-in iframe itself.
	const sendRedirectUrl = (
		redirectUrl,
		source = getSignInIframe()?.contentWindow
	) =>
		messageHandler( {
			origin: WOOPAY_HOST,
			source,
			data: {
				action: 'redirect_to_woopay_skip_session_init',
				redirectUrl,
			},
		} );

	const openEmailIframe = async () => {
		const emailInput = document.querySelector( '#billing_email' );
		emailInput.value = 'shopper@example.com';
		emailInput.dispatchEvent( new Event( 'input' ) );

		await waitFor(
			() =>
				expect(
					document.querySelector( '.woopay-otp-iframe' )
				).not.toBeNull(),
			{ timeout: 3000 }
		);
	};

	beforeEach( async () => {
		// jsdom doesn't implement scrolling.
		restoreScrollTo = overrideWindowMethod( 'scrollTo', jest.fn() );
		oldWcpayConfig = window.wcpayConfig;
		window.wcpayConfig = {};

		// jsdom doesn't implement navigation timing entries.
		Object.defineProperty( window.performance, 'getEntriesByType', {
			configurable: true,
			value: () => [ { type: 'navigate' } ],
		} );

		oldFetch = global.fetch;
		global.fetch = jest.fn().mockResolvedValue( {
			status: 200,
			json: () => Promise.resolve( { 'user-exists': true } ),
		} );

		request.mockResolvedValue( {
			success: true,
			data: { signature: 'signature' },
		} );

		getConfig.mockImplementation( ( key ) => {
			switch ( key ) {
				case 'woopayHost':
					return WOOPAY_HOST;
				case 'wcAjaxUrl':
					return '/?wc-ajax=%%endpoint%%';
				default:
					return undefined;
			}
		} );

		document.body.innerHTML = `
			<form name="checkout">
				<div class="email-wrapper">
					<input id="billing_email" type="email" />
				</div>
			</form>
		`;

		// Track the window and document listeners the handler adds, so each
		// test removes them and they don't fire in the next one.
		listeners = [];
		listenerSpies = [ window, document ].map( ( target ) => {
			const addEventListener = target.addEventListener.bind( target );
			return jest
				.spyOn( target, 'addEventListener' )
				.mockImplementation( ( type, listener, options ) => {
					listeners.push( [ target, type, listener, options ] );
					addEventListener( type, listener, options );
				} );
		} );

		await handleWooPayEmailInput( '#billing_email', {
			request: jest.fn(),
		} );

		messageHandler = listeners.find(
			( [ target, type ] ) => target === window && type === 'message'
		)[ 2 ];
	} );

	afterEach( () => {
		document.cookie =
			'skip_woopay=; path=/; expires=Thu, 01 Jan 1970 00:00:00 UTC';
		listenerSpies.forEach( ( spy ) => spy.mockRestore() );
		listeners.forEach( ( [ target, type, listener, options ] ) =>
			target.removeEventListener( type, listener, options )
		);
		document.body.innerHTML = '';
		document.body.style.overflow = '';
		window.wcpayConfig = oldWcpayConfig;
		global.fetch = oldFetch;
		delete window.performance.getEntriesByType;
		restoreScrollTo();
		jest.clearAllMocks();
	} );

	test( 'redirects to a WooPay checkout URL from the sign-in iframe', async () => {
		await openEmailIframe();
		setSkipWooPayCookie();

		sendRedirectUrl( `${ WOOPAY_HOST }/woopay/?platform_checkout_key=abc` );

		expect( redirectTo ).toHaveBeenCalledWith(
			`${ WOOPAY_HOST }/woopay/?platform_checkout_key=abc`
		);
		expect( hasSkipWooPayCookie() ).toBe( false );
	} );

	test.each( [
		[ `${ WOOPAY_HOST }/woopay/?platform_checkout_key=abc` ],
		[ 'javascript:alert(1)' ],
	] )(
		'ignores %s from another WooPay window while the iframe is closed',
		( redirectUrl ) => {
			setSkipWooPayCookie();

			sendRedirectUrl( redirectUrl, window );

			expect( redirectTo ).not.toHaveBeenCalled();
			expect( hasSkipWooPayCookie() ).toBe( true );
			expect(
				screen.queryByText( UNAVAILABLE_MESSAGE )
			).not.toBeInTheDocument();
		}
	);

	// A frame that posts and is removed before the message is handled leaves
	// `e.source` as null, which matches the closed iframe's `contentWindow`.
	test( 'ignores a redirect with no source while the iframe is closed', () => {
		setSkipWooPayCookie();

		sendRedirectUrl(
			`${ WOOPAY_HOST }/woopay/?platform_checkout_key=abc`,
			null
		);

		expect( redirectTo ).not.toHaveBeenCalled();
		expect( hasSkipWooPayCookie() ).toBe( true );
	} );

	test( 'ignores a redirect from another WooPay window while the iframe is open', async () => {
		await openEmailIframe();
		setSkipWooPayCookie();

		sendRedirectUrl(
			`${ WOOPAY_HOST }/woopay/?platform_checkout_key=abc`,
			window
		);

		expect( redirectTo ).not.toHaveBeenCalled();
		expect( hasSkipWooPayCookie() ).toBe( true );
		expect( getSignInIframe() ).not.toBeNull();
		expect(
			screen.queryByText( UNAVAILABLE_MESSAGE )
		).not.toBeInTheDocument();
	} );

	test.each( [
		[ 'javascript:alert(1)' ],
		[ 'https://example.com/woopay/?platform_checkout_key=abc' ],
		[ `${ WOOPAY_HOST }/account/?platform_checkout_key=abc` ],
	] )(
		'shows an error and closes the iframe for %s',
		async ( redirectUrl ) => {
			await openEmailIframe();
			setSkipWooPayCookie();

			sendRedirectUrl( redirectUrl );

			expect( redirectTo ).not.toHaveBeenCalled();
			expect( hasSkipWooPayCookie() ).toBe( true );
			expect(
				screen.getByText( UNAVAILABLE_MESSAGE )
			).toBeInTheDocument();
			expect( getSignInIframe() ).toBeNull();
		}
	);

	test( "leaves the express button's iframe messages to its own listener", () => {
		const expressIframe = document.createElement( 'iframe' );
		expressIframe.classList.add( 'woopay-otp-iframe' );
		document.body.appendChild( expressIframe );
		setSkipWooPayCookie();

		sendRedirectUrl( 'javascript:alert(1)', expressIframe.contentWindow );

		expect( redirectTo ).not.toHaveBeenCalled();
		expect( hasSkipWooPayCookie() ).toBe( true );
		expect(
			screen.queryByText( UNAVAILABLE_MESSAGE )
		).not.toBeInTheDocument();
		expect( expressIframe.isConnected ).toBe( true );
	} );

	test( 'ignores messages from other origins', async () => {
		await openEmailIframe();

		messageHandler( {
			origin: 'https://example.com',
			source: getSignInIframe().contentWindow,
			data: {
				action: 'redirect_to_woopay_skip_session_init',
				redirectUrl: `${ WOOPAY_HOST }/woopay/?platform_checkout_key=abc`,
			},
		} );

		expect( redirectTo ).not.toHaveBeenCalled();
	} );
} );
