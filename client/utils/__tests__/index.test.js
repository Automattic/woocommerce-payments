/** @format */

/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { overrideProperty } from 'jest-utils/browser-state';
import {
	getDocumentUrl,
	getFileUrl,
	getPaymentMethodSettingsUrl,
	getPaymentSettingsUrl,
	hasTestAccount,
	hasSandboxAccount,
	isVersionGreaterOrEqual,
} from '..';

describe( 'Utilities', () => {
	test( 'payment settings link matches expected when classic is active', () => {
		expect( getPaymentSettingsUrl() ).toEqual(
			'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments'
		);
	} );

	test( 'payment method settings link matches expected', () => {
		expect( getPaymentMethodSettingsUrl( 'foo' ) ).toEqual(
			'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&method=foo'
		);
	} );

	describe( 'when the new settings screen is enabled', () => {
		const originalWcpaySettings = global.wcpaySettings;
		const paymentMethodSettingsUrls = {
			woopay: 'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/woopay',
			payment_request:
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/apple-pay-google-pay',
			amazon_pay:
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/amazon-pay',
		};

		beforeEach( () => {
			global.wcpaySettings = {
				...originalWcpaySettings,
				isSettingsScreenEnabled: true,
				paymentMethodSettingsUrls,
			};
		} );
		afterEach( () => {
			global.wcpaySettings = originalWcpaySettings;
			delete window.wcpaySettingsScreen;
		} );

		test( 'points the main settings link to the new screen', () => {
			expect( getPaymentSettingsUrl() ).toEqual(
				'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments'
			);
		} );

		test( 'opens express checkout customisation on its server-provided sub-page URL', () => {
			expect( getPaymentMethodSettingsUrl( 'payment_request' ) ).toEqual(
				paymentMethodSettingsUrls.payment_request
			);
			expect( getPaymentMethodSettingsUrl( 'woopay' ) ).toEqual(
				paymentMethodSettingsUrls.woopay
			);
		} );

		test( 'routes unknown methods to the main settings screen', () => {
			expect( getPaymentMethodSettingsUrl( 'foo' ) ).toEqual(
				'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments'
			);
		} );

		test( 'also detects the screen when wcpaySettingsScreen is set on window', () => {
			global.wcpaySettings = {
				...originalWcpaySettings,
				paymentMethodSettingsUrls,
			};
			window.wcpaySettingsScreen = { fieldParts: {} };

			expect( getPaymentMethodSettingsUrl( 'amazon_pay' ) ).toEqual(
				paymentMethodSettingsUrls.amazon_pay
			);
		} );
	} );

	test( 'document url matches the expected URL', () => {
		expect( getDocumentUrl( 'documentID' ) ).toEqual(
			'https://site.com/wp-json/wc/v3/payments/documents/documentID?_wpnonce=random_wp_rest_nonce'
		);
	} );

	test( 'document url encodes characters that would change the request', () => {
		const traversalId = '../../wp/v2/users/me?x=1#';

		expect( getDocumentUrl( traversalId ) ).toEqual(
			'https://site.com/wp-json/wc/v3/payments/documents/..%2F..%2Fwp%2Fv2%2Fusers%2Fme%3Fx%3D1%23?_wpnonce=random_wp_rest_nonce'
		);
	} );

	test( 'document url rejects an invalid document ID', () => {
		const invalidId = '..';

		expect( () => getDocumentUrl( invalidId ) ).toThrow(
			expect.objectContaining( { code: 'wcpay_invalid_path_segment' } )
		);
	} );

	test( 'file url carries the REST nonce', () => {
		expect( getFileUrl( 'file_1' ) ).toEqual(
			'https://site.com/wp-json/wc/v3/payments/file/file_1?_wpnonce=random_wp_rest_nonce'
		);
	} );

	test( 'file url prefers the nonce api-fetch renews', () => {
		const restoreNonce = overrideProperty( apiFetch, 'nonceMiddleware', {
			nonce: 'renewed_nonce',
		} );

		try {
			expect( getFileUrl( 'file_1' ) ).toEqual(
				'https://site.com/wp-json/wc/v3/payments/file/file_1?_wpnonce=renewed_nonce'
			);
		} finally {
			restoreNonce();
		}
	} );

	test( 'file url encodes characters that would change the request', () => {
		const traversalId = '../content?x=1#';

		expect( getFileUrl( traversalId ) ).toEqual(
			'https://site.com/wp-json/wc/v3/payments/file/..%2Fcontent%3Fx%3D1%23?_wpnonce=random_wp_rest_nonce'
		);
	} );

	test( 'file url is empty for an ID that cannot be a path segment', () => {
		const invalidId = '..';

		expect( getFileUrl( invalidId ) ).toEqual( '' );
	} );
} );

describe( 'isVersionGreaterOrEqual', () => {
	it( 'treats pre-release as equal to same numeric version', () => {
		expect( isVersionGreaterOrEqual( '9.4.5-beta', '9.4.5' ) ).toBe( true );
		expect( isVersionGreaterOrEqual( '9.4.5', '9.4.5-beta' ) ).toBe( true );
	} );

	it( 'returns true when version is greater in major/minor/patch', () => {
		expect( isVersionGreaterOrEqual( '10.0.0', '9.9.9' ) ).toBe( true );
		expect( isVersionGreaterOrEqual( '9.5.0', '9.4.9' ) ).toBe( true );
		expect( isVersionGreaterOrEqual( '9.4.6', '9.4.5' ) ).toBe( true );
	} );

	it( 'returns true when versions are equal', () => {
		expect( isVersionGreaterOrEqual( '9.4.5', '9.4.5' ) ).toBe( true );
	} );

	it( 'returns false when version is smaller', () => {
		expect( isVersionGreaterOrEqual( '9.4.4', '9.4.5' ) ).toBe( false );
		expect( isVersionGreaterOrEqual( '9.3.9', '9.4.0' ) ).toBe( false );
	} );

	it( 'handles versions with missing patch/minor', () => {
		expect( isVersionGreaterOrEqual( '9.4', '9.4.0' ) ).toBe( true );
		expect( isVersionGreaterOrEqual( '9', '9.0.0' ) ).toBe( true );
	} );
} );

describe( 'hasTestAccount', () => {
	const originalWcpaySettings = global.wcpaySettings;

	afterEach( () => {
		global.wcpaySettings = originalWcpaySettings;
	} );

	it( 'returns false when wcpaySettings is undefined', () => {
		global.wcpaySettings = undefined;
		expect( hasTestAccount() ).toBe( false );
	} );

	it( 'returns false when wcpaySettings is null', () => {
		global.wcpaySettings = null;
		expect( hasTestAccount() ).toBe( false );
	} );

	it( 'returns false when account is not connected', () => {
		global.wcpaySettings = {
			isAccountConnected: false,
			accountStatus: { isLive: false, testDrive: true },
		};
		expect( hasTestAccount() ).toBe( false );
	} );

	it( 'returns false when accountStatus is not an object', () => {
		global.wcpaySettings = {
			isAccountConnected: true,
			accountStatus: null,
		};
		expect( hasTestAccount() ).toBe( false );
	} );

	it( 'returns true when account is not live and testDrive is true', () => {
		global.wcpaySettings = {
			isAccountConnected: true,
			accountStatus: { isLive: false, testDrive: true },
		};
		expect( hasTestAccount() ).toBe( true );
	} );

	it( 'returns true when isLive is undefined and testDrive is true', () => {
		global.wcpaySettings = {
			isAccountConnected: true,
			accountStatus: { testDrive: true },
		};
		expect( hasTestAccount() ).toBe( true );
	} );

	it( 'returns false when account is live', () => {
		global.wcpaySettings = {
			isAccountConnected: true,
			accountStatus: { isLive: true, testDrive: true },
		};
		expect( hasTestAccount() ).toBe( false );
	} );

	it( 'returns false when testDrive is false', () => {
		global.wcpaySettings = {
			isAccountConnected: true,
			accountStatus: { isLive: false, testDrive: false },
		};
		expect( hasTestAccount() ).toBe( false );
	} );

	it( 'returns false when testDrive is undefined', () => {
		global.wcpaySettings = {
			isAccountConnected: true,
			accountStatus: { isLive: false },
		};
		expect( hasTestAccount() ).toBe( false );
	} );
} );

describe( 'hasSandboxAccount', () => {
	const originalWcpaySettings = global.wcpaySettings;

	afterEach( () => {
		global.wcpaySettings = originalWcpaySettings;
	} );

	it( 'returns false when wcpaySettings is undefined', () => {
		global.wcpaySettings = undefined;
		expect( hasSandboxAccount() ).toBe( false );
	} );

	it( 'returns false when wcpaySettings is null', () => {
		global.wcpaySettings = null;
		expect( hasSandboxAccount() ).toBe( false );
	} );

	it( 'returns false when account is not connected', () => {
		global.wcpaySettings = {
			isAccountConnected: false,
			accountStatus: { isLive: false, testDrive: false },
		};
		expect( hasSandboxAccount() ).toBe( false );
	} );

	it( 'returns false when accountStatus is not an object', () => {
		global.wcpaySettings = {
			isAccountConnected: true,
			accountStatus: null,
		};
		expect( hasSandboxAccount() ).toBe( false );
	} );

	it( 'returns true when account is not live and testDrive is false', () => {
		global.wcpaySettings = {
			isAccountConnected: true,
			accountStatus: { isLive: false, testDrive: false },
		};
		expect( hasSandboxAccount() ).toBe( true );
	} );

	it( 'returns true when isLive is undefined and testDrive is false', () => {
		global.wcpaySettings = {
			isAccountConnected: true,
			accountStatus: { testDrive: false },
		};
		expect( hasSandboxAccount() ).toBe( true );
	} );

	it( 'returns true when isLive is undefined and testDrive is undefined', () => {
		global.wcpaySettings = {
			isAccountConnected: true,
			accountStatus: {},
		};
		expect( hasSandboxAccount() ).toBe( true );
	} );

	it( 'returns false when account is live', () => {
		global.wcpaySettings = {
			isAccountConnected: true,
			accountStatus: { isLive: true, testDrive: false },
		};
		expect( hasSandboxAccount() ).toBe( false );
	} );

	it( 'returns false when testDrive is true', () => {
		global.wcpaySettings = {
			isAccountConnected: true,
			accountStatus: { isLive: false, testDrive: true },
		};
		expect( hasSandboxAccount() ).toBe( false );
	} );
} );
