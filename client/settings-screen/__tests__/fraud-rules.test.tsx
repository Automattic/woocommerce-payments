/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { FraudRules, getRulesError } from '../fraud-rules';

const avsRule = {
	key: 'avs_verification',
	outcome: 'block',
	check: { key: 'avs_mismatch', operator: 'equals', value: true },
};

describe( 'FraudRules', () => {
	const originalWcSettings = ( global as Record< string, unknown > )
		.wcSettings;
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;

	beforeEach( () => {
		( global as Record< string, unknown > ).wcSettings = {
			admin: {
				preloadSettings: {
					general: {
						woocommerce_allowed_countries: 'specific',
						woocommerce_all_except_countries: [],
						woocommerce_specific_allowed_countries: [ 'CA', 'US' ],
					},
				},
			},
			countries: { CA: 'Canada', US: 'United States' },
		};
		( global as Record< string, unknown > ).wcpaySettings = {
			storeCurrency: 'USD',
			isMultiCurrencyEnabled: '0',
			featureFlags: { isFRTReviewFeatureActive: false },
			accountStatus: {
				fraudProtection: { declineOnAVSFailure: false },
			},
		};
	} );

	afterEach( () => {
		( global as Record< string, unknown > ).wcSettings = originalWcSettings;
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
	} );

	it( 'saves an enabled rule and switches to advanced protection', async () => {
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

		await userEvent.click(
			screen.getByLabelText( 'Enable AVS Mismatch filter' )
		);

		expect( onChange ).toHaveBeenLastCalledWith( {
			advanced_fraud_protection_settings: [
				expect.objectContaining( { key: 'avs_verification' } ),
			],
			current_protection_level: 'advanced',
		} );
	} );

	it( 'switches to basic protection when every rule is off', async () => {
		const onChange = jest.fn();
		render(
			<FraudRules
				data={ {
					advanced_fraud_protection_settings: [ avsRule ],
					current_protection_level: 'advanced',
				} }
				onChange={ onChange }
			/>
		);

		await userEvent.click(
			screen.getByLabelText( 'Enable AVS Mismatch filter' )
		);

		expect( onChange ).toHaveBeenLastCalledWith( {
			advanced_fraud_protection_settings: [],
			current_protection_level: 'basic',
		} );
	} );

	it( 'reverts the AVS Mismatch toggle when discarded without mutating accountStatus', async () => {
		const initialData = {
			advanced_fraud_protection_settings: [],
			current_protection_level: 'basic',
		};
		let latestData: Record< string, unknown > = initialData;
		const onChange = jest.fn( ( edits: Record< string, unknown > ) => {
			latestData = { ...latestData, ...edits };
		} );
		const { rerender } = render(
			<FraudRules data={ latestData } onChange={ onChange } />
		);

		const avsToggle = screen.getByLabelText( 'Enable AVS Mismatch filter' );
		expect( avsToggle ).not.toBeChecked();

		await userEvent.click( avsToggle );
		rerender( <FraudRules data={ latestData } onChange={ onChange } /> );
		expect( avsToggle ).toBeChecked();
		expect(
			wcpaySettings.accountStatus.fraudProtection?.declineOnAVSFailure
		).toBe( false );

		// Simulate Discard changes restoring the saved empty ruleset.
		rerender( <FraudRules data={ initialData } onChange={ onChange } /> );

		expect( avsToggle ).not.toBeChecked();
	} );

	it( 'shows the load error instead of the rules', () => {
		render(
			<FraudRules
				data={ { advanced_fraud_protection_settings: 'error' } }
				onChange={ jest.fn() }
			/>
		);

		expect(
			screen.getByText( /error retrieving your fraud protection/, {
				selector: '.wcpay-inline-notice__content',
			} )
		).toBeInTheDocument();
		expect(
			screen.queryByLabelText( 'Enable AVS Mismatch filter' )
		).not.toBeInTheDocument();
	} );
} );

describe( 'getRulesError', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;

	beforeEach( () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			featureFlags: { isFRTReviewFeatureActive: false },
		};
	} );

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
	} );

	it( 'blocks saving when fraud protection settings failed to load', () => {
		expect(
			getRulesError( { advanced_fraud_protection_settings: 'error' } )
		).toBe(
			'There was an error retrieving your fraud protection settings.'
		);
	} );

	it.each( [
		[
			'order_items_threshold',
			'An item range must be set for the "Order Item Threshold" filter.',
		],
		[
			'purchase_price_threshold',
			'A price range must be set for the "Purchase Price threshold" filter.',
		],
	] )( 'blocks saving %s without limits', ( key, expected ) => {
		expect(
			getRulesError( {
				advanced_fraud_protection_settings: [
					{
						key,
						outcome: 'block',
						check: null,
					},
				],
			} )
		).toBe( expected );
	} );

	it( 'allows valid rules', () => {
		expect(
			getRulesError( { advanced_fraud_protection_settings: [ avsRule ] } )
		).toBeNull();
	} );
} );
