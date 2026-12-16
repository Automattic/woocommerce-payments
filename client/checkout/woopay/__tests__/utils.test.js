/**
 * Internal dependencies
 */
import { getConfig } from 'wcpay/utils/checkout';
import {
	shouldSkipWooPay,
	isShortcodeCheckout,
	isSupportedThemeEntrypoint,
	validateEmail,
	getWooPayRedirectUrl,
} from 'wcpay/checkout/woopay/utils';

jest.mock( 'wcpay/utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );

describe( 'WooPay Utils', () => {
	const originalCookieDescriptor = Object.getOwnPropertyDescriptor(
		document,
		'cookie'
	);

	it.each( [
		[ 'user@example.com', true ],
		[ 'user+tag@sub.example.co.uk', true ],
		[ 'first.last@my-store.example.com', true ],
		[ 'user@example.co.', true ],
		[ 'user@example.c', false ],
		[ 'user@example.com-', false ],
		[ 'user@example', false ],
		[ '.user@example.com', false ],
		[ 'user.@example.com', false ],
		[ 'user..name@example.com', false ],
		[ 'user@-example.com', false ],
		[ 'user@example-.com', false ],
		[ 'user@example..com', false ],
		[ '用户@example.com', false ],
		[ '!@' + '0.0.'.repeat( 14 ) + '!', false ],
	] )( 'validates WooPay email %s', ( email, expected ) => {
		expect( validateEmail( email ) ).toBe( expected );
	} );

	it( 'does not stall on a malformed email', () => {
		const email = '!@' + '0.0.'.repeat( 14 ) + '!';
		const start = performance.now();

		validateEmail( email );
		const elapsed = performance.now() - start;

		expect( elapsed ).toBeLessThan( 100 );
	} );

	afterEach( () => {
		if ( originalCookieDescriptor ) {
			Object.defineProperty(
				document,
				'cookie',
				originalCookieDescriptor
			);
		} else {
			delete document.cookie;
		}
	} );

	test( 'should skip WooPay returns true if cookie is set', () => {
		Object.defineProperty( window.document, 'cookie', {
			configurable: true,
			writable: true,
			value: 'skip_woopay=1',
		} );

		const shouldSkip = shouldSkipWooPay();

		expect( shouldSkip ).toBe( true );
	} );

	test( 'should skip WooPay returns false if cookie is not set', () => {
		Object.defineProperty( window.document, 'cookie', {
			configurable: true,
			writable: true,
			value: 'something=else',
		} );

		const shouldSkip = shouldSkipWooPay();

		expect( shouldSkip ).toBe( false );
	} );

	test( 'should not skip WooPay if skip_woopay cookie is set to 10', () => {
		Object.defineProperty( window.document, 'cookie', {
			configurable: true,
			writable: true,
			value: 'skip_woopay=10',
		} );

		const shouldSkip = shouldSkipWooPay();

		expect( shouldSkip ).toBe( false );
	} );

	test( 'should not skip WooPay if skip_woopay cookie is called something else', () => {
		Object.defineProperty( window.document, 'cookie', {
			configurable: true,
			writable: true,
			value: 'sskip_woopay=1',
		} );

		const shouldSkip = shouldSkipWooPay();

		expect( shouldSkip ).toBe( false );
	} );

	describe( 'isShortcodeCheckout', () => {
		test( 'returns true when server flag is set', () => {
			getConfig.mockReturnValue( true );
			expect( isShortcodeCheckout() ).toBe( true );
		} );

		test( 'returns false when server flag is not set', () => {
			getConfig.mockReturnValue( false );
			expect( isShortcodeCheckout() ).toBe( false );
		} );

		test( 'returns false when server flag is undefined', () => {
			getConfig.mockReturnValue( undefined );
			expect( isShortcodeCheckout() ).toBe( false );
		} );

		afterEach( () => {
			getConfig.mockReset();
		} );
	} );

	describe( 'isSupportedThemeEntrypoint', () => {
		test.each( [
			'woopay_shortcode_checkout',
			'woopay_blocks_checkout',
			'blocks_checkout',
			'bnpl_product_page',
			'bnpl_classic_cart',
			'bnpl_cart_block',
		] )( 'returns true for %s', ( type ) => {
			expect( isSupportedThemeEntrypoint( type ) ).toBe( true );
		} );

		test( 'returns false for unknown type', () => {
			expect( isSupportedThemeEntrypoint( 'unknown_type' ) ).toBe(
				false
			);
		} );

		test( 'returns false for undefined', () => {
			expect( isSupportedThemeEntrypoint( undefined ) ).toBe( false );
		} );
	} );

	describe( 'getWooPayRedirectUrl', () => {
		afterEach( () => {
			getConfig.mockReset();
		} );

		test.each( [
			[
				'https://pay.woo.com',
				'https://pay.woo.com/woopay/?platform_checkout_key=abc',
				'https://pay.woo.com/woopay/?platform_checkout_key=abc',
			],
			[
				'https://pay.woo.com/',
				'https://pay.woo.com/woopay/?platform_checkout_key=abc&user_session=def',
				'https://pay.woo.com/woopay/?platform_checkout_key=abc&user_session=def',
			],
			[
				'https://pay.woo.com',
				'HTTPS://PAY.WOO.COM:443/woopay/?platform_checkout_key=abc',
				'https://pay.woo.com/woopay/?platform_checkout_key=abc',
			],
			[
				'http://localhost:8670',
				'http://localhost:8670//woopay/?platform_checkout_key=abc',
				'http://localhost:8670//woopay/?platform_checkout_key=abc',
			],
		] )(
			'returns the WooPay checkout URL on %s for %s',
			( woopayHost, redirectUrl, expected ) => {
				getConfig.mockReturnValue( woopayHost );

				expect( getWooPayRedirectUrl( redirectUrl ) ).toBe( expected );
			}
		);

		test.each( [
			[ 'javascript:alert(1)' ],
			[ 'JavaScript:alert(1)' ],
			[ 'data:text/html,<p>hi</p>' ],
			[ 'blob:https://pay.woo.com/0c0b6a4e-1111-2222-3333-444455556666' ],
			[
				'https://pay.woo.com.example.com/woopay/?platform_checkout_key=abc',
			],
			[ 'https://evil.pay.woo.com/woopay/?platform_checkout_key=abc' ],
			[ 'http://pay.woo.com/woopay/?platform_checkout_key=abc' ],
			[ 'https://pay.woo.com:8443/woopay/?platform_checkout_key=abc' ],
			[ 'https://example.com/woopay/?platform_checkout_key=abc' ],
			[ 'https://pay.woo.com/account/?platform_checkout_key=abc' ],
			[ 'https://pay.woo.com/?platform_checkout_key=abc' ],
			[
				'https://pay.woo.com/woopay/checkout/?platform_checkout_key=abc',
			],
			[ 'https://pay.woo.com/woopay' ],
			[ 'https://pay.woo.com/woopay/' ],
			[ 'https://pay.woo.com/woopay/?platform_checkout_key=' ],
			[ 'https://pay.woo.com/woopay/?platform_checkout_key=abc&foo=bar' ],
			[ '/woopay/?platform_checkout_key=abc' ],
			[ '' ],
			[ undefined ],
			[ null ],
			[
				{
					href: 'https://pay.woo.com/woopay/?platform_checkout_key=abc',
				},
			],
		] )( 'returns null for %p', ( redirectUrl ) => {
			getConfig.mockReturnValue( 'https://pay.woo.com' );

			expect( getWooPayRedirectUrl( redirectUrl ) ).toBeNull();
		} );

		test( 'returns null when the WooPay host is missing', () => {
			getConfig.mockReturnValue( undefined );

			expect(
				getWooPayRedirectUrl(
					'https://pay.woo.com/woopay/?platform_checkout_key=abc'
				)
			).toBeNull();
		} );
	} );
} );
