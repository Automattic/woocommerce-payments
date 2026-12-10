/**
 * Internal dependencies
 */
import { getFieldParts } from '../field-parts';

describe( 'is_test_mode_enabled', () => {
	beforeAll( () => {
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			fraudRulesUrl: '',
		};
	} );

	const parts = () => getFieldParts().is_test_mode_enabled;

	it( 'is disabled and shows the test account notice for a test account', () => {
		const item = { is_test_mode_onboarding: true };

		expect( parts().isDisabled?.( { item } ) ).toBe( true );
		expect( getFieldParts().test_account_notice.isVisible?.( item ) ).toBe(
			true
		);
	} );

	it( 'is enabled without the test account notice for other accounts', () => {
		const item = { is_test_mode_onboarding: false };

		expect( parts().isDisabled?.( { item } ) ).toBe( false );
		expect( getFieldParts().test_account_notice.isVisible?.( item ) ).toBe(
			false
		);
	} );
} );
