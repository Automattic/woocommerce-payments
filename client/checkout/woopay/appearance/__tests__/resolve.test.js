/**
 * Internal dependencies
 */
import { getConfig } from 'wcpay/utils/checkout';
import { getAppearance } from 'checkout/upe-styles';

jest.mock( 'wcpay/utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );
jest.mock( 'checkout/upe-styles', () => ( {
	...jest.requireActual( 'checkout/upe-styles' ),
	getAppearance: jest.fn(),
} ) );

const AJAX_URL = 'https://example.org/?wc-ajax=%%endpoint%%';
const SAVED_APPEARANCE = { theme: 'stripe' };

describe( 'resolveWoopayAppearance', () => {
	let page;
	let fetchAppearance;
	let resolveWoopayAppearance;

	beforeEach( () => {
		getConfig.mockImplementation(
			( key ) =>
				( {
					isWooPayGlobalThemeSupportEnabled: true,
					wcAjaxUrl: AJAX_URL,
					woopaySessionNonce: 'appearance-nonce',
				} )[ key ]
		);
		page = document.createElement( 'div' );
		page.className = 'wp-block-woocommerce-checkout';
		document.body.appendChild( page );
		fetchAppearance = jest.spyOn( global, 'fetch' ).mockResolvedValue( {} );
		jest.isolateModules( () => {
			( { resolveWoopayAppearance } = require( '../resolve' ) );
		} );
	} );

	afterEach( () => {
		page.remove();
		fetchAppearance.mockRestore();
		getConfig.mockReset();
		getAppearance.mockReset();
	} );

	it( 'returns null when global theme support is disabled', () => {
		getConfig.mockImplementation(
			( key ) =>
				( {
					isWooPayGlobalThemeSupportEnabled: false,
					woopayAppearance: SAVED_APPEARANCE,
				} )[ key ]
		);

		expect( resolveWoopayAppearance() ).toBeNull();
		expect( getAppearance ).not.toHaveBeenCalled();
		expect( fetchAppearance ).not.toHaveBeenCalled();
	} );

	it( 'returns null when appearance type is not supported', () => {
		page.className = 'shop-page';
		getConfig.mockImplementation(
			( key ) =>
				( {
					isWooPayGlobalThemeSupportEnabled: true,
					woopayAppearance: SAVED_APPEARANCE,
				} )[ key ]
		);

		expect( resolveWoopayAppearance() ).toBeNull();
		expect( fetchAppearance ).not.toHaveBeenCalled();
	} );

	it( 'returns server appearance when available', () => {
		const serverAppearance = { theme: 'stripe' };
		getConfig.mockImplementation(
			( key ) =>
				( {
					isWooPayGlobalThemeSupportEnabled: true,
					woopayAppearance: serverAppearance,
				} )[ key ]
		);

		expect( resolveWoopayAppearance() ).toBe( serverAppearance );
		expect( getAppearance ).not.toHaveBeenCalled();
		expect( fetchAppearance ).not.toHaveBeenCalled();
	} );

	it( 'falls back to DOM extraction on shortcode checkout and persists', () => {
		page.className = 'woocommerce-billing-fields';
		const getCheckoutConfig = getConfig.getMockImplementation();
		getConfig.mockImplementation( ( key ) =>
			key === 'isShortcodeCheckout' ? true : getCheckoutConfig( key )
		);
		const domAppearance = { theme: 'night' };
		getAppearance.mockReturnValue( domAppearance );

		expect( resolveWoopayAppearance() ).toBe( domAppearance );
		expect( getAppearance ).toHaveBeenCalledWith(
			'woopay_shortcode_checkout',
			true
		);
		expect( fetchAppearance ).toHaveBeenCalledWith(
			'https://example.org/?wc-ajax=wcpay_shopper_set_woopay_appearance',
			expect.objectContaining( {
				method: 'POST',
				credentials: 'same-origin',
			} )
		);
		const [ , { body } ] = fetchAppearance.mock.calls[ 0 ];
		expect( body.get( '_ajax_nonce' ) ).toBe( 'appearance-nonce' );
		expect( body.get( 'appearance[theme]' ) ).toBe( 'night' );
	} );

	it( 'returns null when no server appearance and not on shortcode checkout', () => {
		expect( resolveWoopayAppearance() ).toBeNull();
		expect( getAppearance ).not.toHaveBeenCalled();
		expect( fetchAppearance ).not.toHaveBeenCalled();
	} );
} );
