/**
 * External dependencies
 */
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { afterSaveFraudRules, beforeSaveFraudRules } from '../fraud-rules';

const mockAddEntities = jest.fn();

jest.mock( '@wordpress/data', () => ( {
	createReduxStore: jest.fn( ( name, config ) => ( { name, config } ) ),
	dispatch: jest.fn( () => ( {
		addEntities: mockAddEntities,
	} ) ),
	register: jest.fn(),
} ) );

jest.mock( '@wordpress/core-data', () => ( {
	store: { name: 'core' },
} ) );

jest.mock( '../field-parts', () => ( {
	getFieldParts: jest.fn( () => ( { test_field: {} } ) ),
} ) );

jest.mock( '../fraud-rules', () => ( {
	beforeSaveFraudRules: jest.fn(),
	afterSaveFraudRules: jest.fn(),
} ) );

describe( 'settings-screen entrypoint registration', () => {
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;
	const originalScreen = window.wcpaySettingsScreen;

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
		window.wcpaySettingsScreen = originalScreen;
		mockAddEntities.mockReset();
		( dispatch as jest.Mock ).mockClear();
	} );

	it( 'registers fraud-protection save hooks under the entity name and registers all entities', () => {
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			baseURL: '/wc/v3/payments/settings-dataform',
			recordId: 'woopayments',
			entities: [
				{ name: 'woopayments', label: 'WooPayments settings' },
				{
					name: 'woopayments/fraud-protection',
					label: 'Advanced fraud protection',
				},
			],
		};

		jest.isolateModules( () => {
			require( '../index' );
		} );

		expect( window.wcpaySettingsScreen?.beforeSave ).toEqual( {
			'woopayments/fraud-protection': beforeSaveFraudRules,
		} );
		expect( window.wcpaySettingsScreen?.afterSave ).toEqual( {
			'woopayments/fraud-protection': afterSaveFraudRules,
		} );
		expect( mockAddEntities ).toHaveBeenCalledWith(
			expect.arrayContaining( [
				expect.objectContaining( {
					kind: 'woo_settings_payments',
					name: 'woopayments',
				} ),
				expect.objectContaining( {
					kind: 'woo_settings_payments',
					name: 'woopayments/fraud-protection',
				} ),
			] )
		);
	} );
} );
