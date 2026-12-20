/**
 * External dependencies
 */
import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { polyfillPointerEvent } from 'jest-utils/pointer-event';
import { FraudRules, getRulesError } from '../fraud-rules';

const avsRule = {
	key: 'avs_verification',
	outcome: 'block',
	check: { key: 'avs_mismatch', operator: 'equals', value: true },
};

const globals = global as Record< string, unknown >;
const originalWcSettings = globals.wcSettings;
const originalWcpaySettings = globals.wcpaySettings;

const setDefaultGlobals = (
	overrides: {
		allowedCountries?: string;
		isFRTReviewFeatureActive?: boolean;
	} = {}
) => {
	globals.wcSettings = {
		admin: {
			preloadSettings: {
				general: {
					woocommerce_allowed_countries:
						overrides.allowedCountries ?? 'specific',
					woocommerce_all_except_countries: [],
					woocommerce_specific_allowed_countries: [ 'CA', 'US' ],
				},
			},
		},
		countries: { CA: 'Canada', US: 'United States' },
	};
	globals.wcpaySettings = {
		adminUrl: 'https://example.test/wp-admin/',
		storeCurrency: 'USD',
		isMultiCurrencyEnabled: '0',
		featureFlags: {
			isFRTReviewFeatureActive:
				overrides.isFRTReviewFeatureActive ?? false,
		},
		accountStatus: {
			fraudProtection: {
				declineOnAVSFailure: false,
				declineOnCVCFailure: true,
			},
		},
	};
};

describe( 'FraudRules', () => {
	polyfillPointerEvent();

	beforeEach( () => {
		setDefaultGlobals();
	} );

	afterEach( () => {
		globals.wcSettings = originalWcSettings;
		globals.wcpaySettings = originalWcpaySettings;
	} );

	it( 'toggles a filter on and off and switches between basic and advanced protection', () => {
		const onChange = jest.fn();
		render(
			<FraudRules
				data={ {
					advanced_fraud_protection_settings: [],
					current_protection_level: 'basic',
				} }
				onChange={ onChange }
			/>
		);

		const avsToggle = screen.getByRole( 'checkbox', {
			name: 'Enable AVS Mismatch filter',
		} );
		userEvent.click( avsToggle );
		expect( onChange ).toHaveBeenLastCalledWith( {
			advanced_fraud_protection_settings: [
				expect.objectContaining( { key: 'avs_verification' } ),
			],
			current_protection_level: 'advanced',
		} );

		userEvent.click( avsToggle );
		expect( onChange ).toHaveBeenLastCalledWith( {
			advanced_fraud_protection_settings: [],
			current_protection_level: 'basic',
		} );
	} );

	it( 'switches between review and block actions when the review feature is active', async () => {
		setDefaultGlobals( { isFRTReviewFeatureActive: true } );
		const onChange = jest.fn();
		render(
			<FraudRules
				data={ {
					advanced_fraud_protection_settings: [
						{
							key: 'international_ip_address',
							outcome: 'review',
							check: {
								key: 'ip_country',
								operator: 'not_in',
								value: 'ca|us',
							},
						},
					],
					current_protection_level: 'advanced',
				} }
				onChange={ onChange }
			/>
		);

		expect(
			screen.getByText(
				/Orders from outside of the following countries will be screened by the filter:/
			)
		).toBeInTheDocument();

		userEvent.click(
			screen.getByRole( 'radio', { name: 'Block Payment' } )
		);

		expect( onChange ).toHaveBeenLastCalledWith( {
			advanced_fraud_protection_settings: [
				expect.objectContaining( {
					key: 'international_ip_address',
					outcome: 'block',
				} ),
			],
			current_protection_level: 'advanced',
		} );
		await waitFor( () => {
			expect( screen.getByRole( 'status' ) ).toHaveTextContent(
				'Orders from outside of the following countries will be blocked by the filter: Canada, United States'
			);
		} );
	} );

	it( 'announces threshold notices in Notice.List and validates purchase price limits', async () => {
		const onChange = jest.fn();
		render(
			<FraudRules
				data={ {
					advanced_fraud_protection_settings: [],
					current_protection_level: 'basic',
				} }
				onChange={ onChange }
			/>
		);

		userEvent.click(
			screen.getByRole( 'checkbox', {
				name: 'Enable Purchase Price Threshold filter',
			} )
		);

		await waitFor( () => {
			expect( screen.getByRole( 'status' ) ).toHaveTextContent(
				'A price range must be set for this filter to take effect.'
			);
		} );

		const minInput = screen.getByLabelText( 'Minimum purchase price' );
		const maxInput = screen.getByLabelText( 'Maximum purchase price' );

		userEvent.type( minInput, '50.5' );
		userEvent.type( maxInput, '25' );

		await waitFor( () => {
			expect( screen.getByRole( 'status' ) ).toHaveTextContent(
				'Maximum purchase price must be greater than the minimum purchase price.'
			);
		} );

		userEvent.clear( maxInput );
		userEvent.type( maxInput, '100' );

		await waitFor( () => {
			expect(
				screen.queryByText(
					'Maximum purchase price must be greater than the minimum purchase price.'
				)
			).not.toBeInTheDocument();
		} );
		expect( onChange ).toHaveBeenLastCalledWith( {
			advanced_fraud_protection_settings: [
				{
					key: 'purchase_price_threshold',
					outcome: 'block',
					check: {
						operator: 'or',
						checks: [
							{
								key: 'order_total',
								operator: 'less_than',
								value: '5050|USD',
							},
							{
								key: 'order_total',
								operator: 'greater_than',
								value: '10000|USD',
							},
						],
					},
				},
			],
			current_protection_level: 'advanced',
		} );
	} );

	it( 'updates order item threshold limits', async () => {
		const onChange = jest.fn();
		render(
			<FraudRules
				data={ {
					advanced_fraud_protection_settings: [],
					current_protection_level: 'basic',
				} }
				onChange={ onChange }
			/>
		);

		userEvent.click(
			screen.getByRole( 'checkbox', {
				name: 'Enable Order Items Threshold filter',
			} )
		);
		userEvent.type(
			screen.getByLabelText( 'Minimum items per order' ),
			'5'
		);
		userEvent.type(
			screen.getByLabelText( 'Maximum items per order' ),
			'10'
		);

		await waitFor( () => {
			expect(
				screen.queryByText(
					'An item range must be set for this filter to take effect.'
				)
			).not.toBeInTheDocument();
		} );
		expect( onChange ).toHaveBeenLastCalledWith( {
			advanced_fraud_protection_settings: [
				{
					key: 'order_items_threshold',
					outcome: 'block',
					check: {
						operator: 'or',
						checks: [
							{
								key: 'item_count',
								operator: 'less_than',
								value: 5,
							},
							{
								key: 'item_count',
								operator: 'greater_than',
								value: 10,
							},
						],
					},
				},
			],
			current_protection_level: 'advanced',
		} );
	} );

	it( 'hides the International IP Address toggle when selling to all countries', () => {
		setDefaultGlobals( { allowedCountries: 'all' } );
		render(
			<FraudRules
				data={ { advanced_fraud_protection_settings: [] } }
				onChange={ jest.fn() }
			/>
		);

		expect(
			screen.getByText(
				"This filter is disabled because you're currently selling to all countries."
			)
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'checkbox', {
				name: 'Enable International IP Address filter',
			} )
		).not.toBeInTheDocument();
	} );

	it( 'shows the load error instead of the rules', () => {
		render(
			<FraudRules
				data={ { advanced_fraud_protection_settings: 'error' } }
				onChange={ jest.fn() }
			/>
		);

		expect(
			screen.getByText( /error retrieving your fraud protection/ )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'checkbox', {
				name: 'Enable AVS Mismatch filter',
			} )
		).not.toBeInTheDocument();
	} );
} );

describe( 'getRulesError', () => {
	beforeEach( () => {
		setDefaultGlobals();
	} );

	afterEach( () => {
		globals.wcSettings = originalWcSettings;
		globals.wcpaySettings = originalWcpaySettings;
	} );

	it( 'returns an error when the ruleset failed to load', () => {
		expect(
			getRulesError( { advanced_fraud_protection_settings: 'error' } )
		).toBe(
			'There was an error retrieving your fraud protection settings.'
		);
	} );

	it( 'blocks saving a purchase price threshold rule without limits', () => {
		expect(
			getRulesError( {
				advanced_fraud_protection_settings: [
					{
						key: 'purchase_price_threshold',
						outcome: 'block',
						check: null,
					},
				],
			} )
		).toBe(
			'A price range must be set for the "Purchase Price threshold" filter.'
		);
	} );

	it( 'blocks saving an order items threshold rule without limits', () => {
		expect(
			getRulesError( {
				advanced_fraud_protection_settings: [
					{
						key: 'order_items_threshold',
						outcome: 'block',
						check: null,
					},
				],
			} )
		).toBe(
			'An item range must be set for the "Order Item Threshold" filter.'
		);
	} );

	it( 'allows valid rules', () => {
		expect(
			getRulesError( { advanced_fraud_protection_settings: [ avsRule ] } )
		).toBeNull();
	} );
} );
