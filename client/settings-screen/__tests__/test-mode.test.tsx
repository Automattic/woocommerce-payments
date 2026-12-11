/**
 * Internal dependencies
 */
import { getFieldParts } from '../field-parts';

declare const global: {
	wcpaySettings: typeof wcpaySettings;
	wcpaySettingsScreenConfig: typeof wcpaySettingsScreenConfig;
};

const originalWcpaySettings = global.wcpaySettings;
const originalConfig = global.wcpaySettingsScreenConfig;
afterAll( () => {
	global.wcpaySettings = originalWcpaySettings;
	global.wcpaySettingsScreenConfig = originalConfig;
} );

const setAccount = ( accountStatus: Record< string, unknown > ) => {
	global.wcpaySettings = {
		isAccountConnected: true,
		accountStatus,
	} as unknown as typeof wcpaySettings;
};

describe( 'is_test_mode_enabled', () => {
	beforeAll( () => {
		global.wcpaySettingsScreenConfig = {
			fraudRulesUrl: '',
		} as typeof wcpaySettingsScreenConfig;
	} );

	const parts = () => getFieldParts().is_test_mode_enabled;

	it( 'is disabled for a test account', () => {
		setAccount( { isLive: false, testDrive: true } );
		const item = { is_test_mode_onboarding: true };

		expect( parts().isDisabled?.( { item } ) ).toBe( true );
	} );

	it( 'is disabled in development mode', () => {
		setAccount( { isLive: true } );
		const item = {
			is_test_mode_onboarding: true,
			is_dev_mode_enabled: true,
		};

		expect( parts().isDisabled?.( { item } ) ).toBe( true );
	} );

	it( 'is enabled for other accounts', () => {
		setAccount( { isLive: true } );
		const item = { is_test_mode_onboarding: false };

		expect( parts().isDisabled?.( { item } ) ).toBe( false );
	} );
} );

describe( 'test_account_notice', () => {
	const isVisible = ( item: Record< string, unknown > ) =>
		getFieldParts().test_account_notice.isVisible?.( item );

	it( 'shows for a test account', () => {
		setAccount( { isLive: false, testDrive: true } );

		expect( isVisible( { is_test_mode_onboarding: true } ) ).toBe( true );
	} );

	it( 'does not show for a live account in development mode', () => {
		// Development mode puts every account in test mode onboarding, including live ones.
		setAccount( { isLive: true, testDrive: false } );

		expect(
			isVisible( {
				is_test_mode_onboarding: true,
				is_dev_mode_enabled: true,
			} )
		).toBe( false );
	} );

	it( 'does not show for a test account in development mode', () => {
		// The classic page explains development mode instead of offering to activate payments.
		setAccount( { isLive: false, testDrive: true } );

		expect(
			isVisible( {
				is_test_mode_onboarding: true,
				is_dev_mode_enabled: true,
			} )
		).toBe( false );
	} );

	it( 'does not show for a sandbox account', () => {
		setAccount( { isLive: false, testDrive: false } );

		expect( isVisible( { is_test_mode_onboarding: true } ) ).toBe( false );
	} );

	it( 'does not show for a live account', () => {
		setAccount( { isLive: true } );

		expect( isVisible( { is_test_mode_onboarding: false } ) ).toBe( false );
	} );
} );
