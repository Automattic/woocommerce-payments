/**
 * Internal dependencies
 */
import { initWooPay } from 'wcpay/checkout/woopay/init-woopay';
import request from 'wcpay/checkout/utils/request';
import { getConfig } from 'wcpay/utils/checkout';

jest.mock( 'wcpay/checkout/utils/request', () =>
	jest.fn( () => Promise.resolve( {} ).finally( () => {} ) )
);
jest.mock( 'wcpay/utils/checkout', () => ( {
	getConfig: jest.fn(),
	getUPEConfig: jest.fn(),
} ) );

const AJAX_URL = 'https://example.org/?wc-ajax=%%endpoint%%';
const SHOPPER_EMAIL = 'shopper@example.org';
const SHOPPER_SESSION = 'existing-shopper-session';
const APPEARANCE = {
	rules: { '.Input': { color: '#333333' } },
	theme: 'stripe',
};
const FONT_RULES = [ { cssSrc: 'https://example.org/fonts.css' } ];

describe( 'initWooPay', () => {
	beforeEach( () => {
		request.mockClear();
	} );

	// The in-flight guard is module-level state, so we simulate a pending request rather
	// than poking an attribute: the first call holds the flag, the second should bail out.
	test( 'skips the request while one is already in flight', async () => {
		getConfig.mockImplementation(
			( key ) =>
				( { wcAjaxUrl: AJAX_URL, initWooPayNonce: 'foo' } )[ key ]
		);

		let resolveInFlight;
		request.mockReturnValueOnce(
			new Promise( ( resolve ) => {
				resolveInFlight = resolve;
			} )
		);

		const inFlight = initWooPay( request, SHOPPER_EMAIL, SHOPPER_SESSION );
		try {
			const second = initWooPay(
				request,
				SHOPPER_EMAIL,
				SHOPPER_SESSION
			);
			expect( second ).toBeUndefined();
			expect( request ).toHaveBeenCalledTimes( 1 );
		} finally {
			resolveInFlight( {} );
			await inFlight;
		}

		await initWooPay( request, SHOPPER_EMAIL, SHOPPER_SESSION );
		expect( request ).toHaveBeenCalledTimes( 2 );
	} );

	test( 'initializes woopay using config params', async () => {
		getConfig.mockImplementation( ( key ) => {
			const mockProperties = {
				wcAjaxUrl: AJAX_URL,
				initWooPayNonce: 'foo',
				order_id: 1,
				key: 'testkey',
				billing_email: 'test@example.com',
				isWooPayGlobalThemeSupportEnabled: true,
				woopayAppearance: APPEARANCE,
				woopayFontRules: FONT_RULES,
			};
			return mockProperties[ key ];
		} );

		await initWooPay( request, SHOPPER_EMAIL, SHOPPER_SESSION );

		expect( request ).toHaveBeenLastCalledWith(
			'https://example.org/?wc-ajax=wcpay_init_woopay',
			{
				_wpnonce: 'foo',
				appearance: {
					rules: { '.Input': { color: '#333333' } },
					theme: 'stripe',
				},
				font_rules: [ { cssSrc: 'https://example.org/fonts.css' } ],
				email: 'shopper@example.org',
				user_session: 'existing-shopper-session',
				order_id: 1,
				key: 'testkey',
				billing_email: 'test@example.com',
			}
		);
	} );

	test( 'WooPay should not support global theme styles', async () => {
		getConfig.mockImplementation( ( key ) => {
			const mockProperties = {
				wcAjaxUrl: AJAX_URL,
				initWooPayNonce: 'foo',
				isWooPayGlobalThemeSupportEnabled: false,
			};
			return mockProperties[ key ];
		} );

		await initWooPay( request, SHOPPER_EMAIL, SHOPPER_SESSION );

		expect( request ).toHaveBeenLastCalledWith(
			'https://example.org/?wc-ajax=wcpay_init_woopay',
			{
				_wpnonce: 'foo',
				appearance: null,
				font_rules: null,
				email: 'shopper@example.org',
				user_session: 'existing-shopper-session',
				order_id: undefined,
				key: undefined,
				billing_email: undefined,
			}
		);
	} );
} );
