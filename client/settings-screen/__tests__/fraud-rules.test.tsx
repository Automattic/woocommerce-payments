/**
 * External dependencies
 */
import React, { useMemo, useState } from 'react';
import { createRegistry, RegistryProvider } from '@wordpress/data';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useFormValidity } from '@wordpress/dataviews';

/**
 * Internal dependencies
 */
import { recordEvent } from 'wcpay/tracks';
import {
	afterSaveFraudRules,
	beforeSaveFraudRules,
	FraudRules,
	getRulesError,
	ShopperIPSource,
} from '../fraud-rules';

jest.mock( 'wcpay/tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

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

		expect(
			screen.getByLabelText( 'Enable AVS Mismatch filter' )
		).not.toBeChecked();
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

	const getPriceInput = ( label: string ) =>
		within(
			screen.getByText( label, { selector: 'label' } )
				.parentElement as HTMLElement
		).getByRole( 'textbox' );

	it( 'keeps Save invalid via useFormValidity for reversed purchase price ($2.01/$2.00) and order items (2/0) until corrected or discarded', async () => {
		const initialData: Record< string, unknown > = {
			advanced_fraud_protection_settings: [],
			current_protection_level: 'basic',
		};
		const ValidityHarness = () => {
			const [ data, setData ] = useState( initialData );
			const fields = useMemo(
				() => [
					{
						id: 'advanced_fraud_protection_settings',
						isValid: { custom: getRulesError },
					},
				],
				[]
			);
			const form = useMemo(
				() => ( { fields: [ 'advanced_fraud_protection_settings' ] } ),
				[]
			);
			const { isValid } = useFormValidity( data, fields, form );
			return (
				<>
					<button type="button" disabled={ ! isValid }>
						Save changes
					</button>
					<button
						type="button"
						onClick={ () => setData( initialData ) }
					>
						Discard changes
					</button>
					<FraudRules
						data={ data }
						onChange={ ( edits ) =>
							setData( ( prev ) => ( { ...prev, ...edits } ) )
						}
					/>
				</>
			);
		};

		render( <ValidityHarness /> );
		const saveButton = screen.getByRole( 'button', {
			name: 'Save changes',
		} );

		// Enable Purchase Price Threshold and enter $2.01 min / $2.00 max.
		await userEvent.click(
			screen.getByLabelText( 'Enable Purchase Price Threshold filter' )
		);
		await waitFor( () => expect( saveButton ).toBeDisabled() );

		await userEvent.type(
			getPriceInput( 'Minimum purchase price' ),
			'2.01'
		);
		await waitFor( () => expect( saveButton ).toBeEnabled() );

		await userEvent.type(
			getPriceInput( 'Maximum purchase price' ),
			'2.00'
		);
		await waitFor( () => expect( saveButton ).toBeDisabled() );

		// Correct the price range so validation passes again.
		const maxPriceInput = getPriceInput( 'Maximum purchase price' );
		await userEvent.clear( maxPriceInput );
		await userEvent.type( maxPriceInput, '5.00' );
		await waitFor( () => expect( saveButton ).toBeEnabled() );

		// Enable Order Items Threshold and verify blank-both-fields a11y + reversed 2/0 range.
		await userEvent.click(
			screen.getByLabelText( 'Enable Order Items Threshold filter' )
		);
		await waitFor( () => expect( saveButton ).toBeDisabled() );

		const minItemsInput = screen.getByLabelText(
			'Minimum items per order'
		);
		const maxItemsInput = screen.getByLabelText(
			'Maximum items per order'
		);
		expect( minItemsInput ).toHaveAccessibleDescription(
			expect.stringContaining(
				'An item range must be set for this filter to take effect.'
			)
		);
		expect( maxItemsInput ).toHaveAccessibleDescription(
			expect.stringContaining(
				'An item range must be set for this filter to take effect.'
			)
		);

		await userEvent.type( minItemsInput, '2' );
		await waitFor( () => expect( saveButton ).toBeEnabled() );

		await userEvent.type( maxItemsInput, '0' );
		await waitFor( () => expect( saveButton ).toBeDisabled() );

		// Discarding restores the saved record and clears validation errors.
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		);
		await waitFor( () => expect( saveButton ).toBeEnabled() );
	} );

	it( 'resets Purchase Price Threshold input values when discarded', async () => {
		const savedPriceRule = {
			key: 'purchase_price_threshold',
			outcome: 'block',
			check: {
				key: 'order_total',
				operator: 'less_than',
				value: '1200|usd',
			},
		};
		const savedData: Record< string, unknown > = {
			advanced_fraud_protection_settings: [ savedPriceRule ],
			current_protection_level: 'advanced',
		};
		let latestData: Record< string, unknown > = savedData;
		const onChange = jest.fn( ( edits: Record< string, unknown > ) => {
			latestData = { ...latestData, ...edits };
		} );
		const { rerender } = render(
			<FraudRules data={ latestData } onChange={ onChange } />
		);

		const minInput = getPriceInput( 'Minimum purchase price' );
		expect( minInput ).toHaveValue( '12' );

		await userEvent.clear( minInput );
		await userEvent.type( minInput, '20' );
		rerender( <FraudRules data={ latestData } onChange={ onChange } /> );
		expect( getPriceInput( 'Minimum purchase price' ) ).toHaveValue( '20' );

		// Simulate Discard restoring the saved record.
		rerender( <FraudRules data={ savedData } onChange={ onChange } /> );
		expect( getPriceInput( 'Minimum purchase price' ) ).toHaveValue( '12' );
	} );

	it( 'preserves Advanced protection level when toggling AVS on then off on an empty Advanced store', async () => {
		const initialRules: unknown[] = [];
		const initialData: Record< string, unknown > = {
			advanced_fraud_protection_settings: initialRules,
			current_protection_level: 'advanced',
		};
		let latestData: Record< string, unknown > = initialData;
		const onChange = jest.fn( ( edits: Record< string, unknown > ) => {
			latestData = { ...latestData, ...edits };
		} );
		const { rerender } = render(
			<FraudRules data={ latestData } onChange={ onChange } />
		);

		const avsToggle = screen.getByLabelText( 'Enable AVS Mismatch filter' );
		await userEvent.click( avsToggle );
		rerender( <FraudRules data={ latestData } onChange={ onChange } /> );
		await userEvent.click( avsToggle );

		expect( onChange ).toHaveBeenLastCalledWith( {
			advanced_fraud_protection_settings: initialRules,
			current_protection_level: 'advanced',
		} );
	} );

	it( 'preserves Standard preset level when toggling a rule on then off with lowercase stored currency and different rule order', async () => {
		const priceRule = {
			key: 'purchase_price_threshold',
			outcome: 'block',
			check: {
				key: 'order_total',
				operator: 'greater_than',
				value: '100000|usd',
			},
		};
		const initialRules = [ priceRule, avsRule ];
		const initialData: Record< string, unknown > = {
			advanced_fraud_protection_settings: initialRules,
			current_protection_level: 'standard',
		};
		let latestData: Record< string, unknown > = initialData;
		const onChange = jest.fn( ( edits: Record< string, unknown > ) => {
			latestData = { ...latestData, ...edits };
		} );
		const { rerender } = render(
			<FraudRules data={ latestData } onChange={ onChange } />
		);

		const ipMismatchToggle = screen.getByLabelText(
			'Enable IP Address Mismatch filter'
		);
		await userEvent.click( ipMismatchToggle );
		rerender( <FraudRules data={ latestData } onChange={ onChange } /> );
		await userEvent.click( ipMismatchToggle );

		expect( onChange ).toHaveBeenLastCalledWith( {
			advanced_fraud_protection_settings: initialRules,
			current_protection_level: 'standard',
		} );
	} );

	it( 'disables rule inputs and ignores toggles while the fraud-protection entity is saving', async () => {
		const originalPath = window.location.pathname + window.location.search;
		window.history.replaceState(
			{},
			'',
			'/wp-admin/admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Ffraud-protection'
		);
		const isSavingEntityRecord = jest.fn( () => true );
		const registry = createRegistry();
		registry.registerStore( 'core', {
			reducer: () => ( {} ),
			selectors: {
				isSavingEntityRecord,
			},
		} );
		const onChange = jest.fn();

		try {
			render(
				<RegistryProvider value={ registry }>
					<FraudRules
						data={ {
							advanced_fraud_protection_settings: [],
							current_protection_level: 'basic',
						} }
						onChange={ onChange }
					/>
				</RegistryProvider>
			);

			expect( isSavingEntityRecord ).toHaveBeenCalledWith(
				{},
				'woo_settings_payments',
				'woopayments/fraud-protection',
				'woopayments'
			);
			const avsToggle = screen.getByLabelText(
				'Enable AVS Mismatch filter'
			);
			expect( avsToggle ).toBeDisabled();
			await userEvent.click( avsToggle );

			expect( onChange ).not.toHaveBeenCalled();
			expect( avsToggle ).not.toBeChecked();
		} finally {
			window.history.replaceState( {}, '', originalPath );
		}
	} );
} );

describe( 'ShopperIPSource', () => {
	it( 'edits fraud_prevention_proxy_support independently and disables on load error', async () => {
		const onChange = jest.fn();
		const { rerender } = render(
			<ShopperIPSource
				data={ {
					fraud_prevention_proxy_support: true,
					advanced_fraud_protection_settings: [],
				} }
				onChange={ onChange }
			/>
		);

		const strictRadio = screen.getByRole( 'radio', {
			name: /Use the direct connection IP only/,
		} );
		expect( strictRadio ).toBeEnabled();
		await userEvent.click( strictRadio );

		expect( onChange ).toHaveBeenCalledWith( {
			fraud_prevention_proxy_support: false,
		} );

		rerender(
			<ShopperIPSource
				data={ {
					fraud_prevention_proxy_support: true,
					advanced_fraud_protection_settings: 'error',
				} }
				onChange={ onChange }
			/>
		);
		expect( strictRadio ).toBeDisabled();
	} );
} );

describe( 'beforeSaveFraudRules and afterSaveFraudRules', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;

	beforeEach( () => {
		( recordEvent as jest.Mock ).mockReset();
	} );

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
	} );

	it( 'syncs declineOnAVSFailure only when rules were edited and supports rollback on failure', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {
				fraudProtection: { declineOnAVSFailure: true },
			},
		};

		// Saving only Shopper IP source must not clear declineOnAVSFailure.
		const noOpRollback = beforeSaveFraudRules(
			{
				advanced_fraud_protection_settings: [],
				fraud_prevention_proxy_support: false,
			},
			{ fraud_prevention_proxy_support: false }
		);
		expect( noOpRollback ).toBeUndefined();
		expect(
			wcpaySettings.accountStatus.fraudProtection?.declineOnAVSFailure
		).toBe( true );

		// Saving rules updates declineOnAVSFailure before save and rolls back on failure.
		const rollback = beforeSaveFraudRules(
			{ advanced_fraud_protection_settings: [] },
			{ advanced_fraud_protection_settings: [] }
		);
		expect(
			wcpaySettings.accountStatus.fraudProtection?.declineOnAVSFailure
		).toBe( false );

		rollback?.();
		expect(
			wcpaySettings.accountStatus.fraudProtection?.declineOnAVSFailure
		).toBe( true );
	} );

	it( 'records classic Tracks events only for edited sections after save', () => {
		afterSaveFraudRules(
			{
				advanced_fraud_protection_settings: [ avsRule ],
				fraud_prevention_proxy_support: false,
			},
			{ fraud_prevention_proxy_support: false }
		);
		expect( recordEvent ).toHaveBeenCalledTimes( 1 );
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_fraud_protection_shopper_ip_source_changed',
			{ enabled: false }
		);

		( recordEvent as jest.Mock ).mockReset();
		afterSaveFraudRules(
			{
				advanced_fraud_protection_settings: [ avsRule ],
				fraud_prevention_proxy_support: true,
			},
			{ advanced_fraud_protection_settings: [ avsRule ] }
		);
		expect( recordEvent ).toHaveBeenCalledTimes( 1 );
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_fraud_protection_advanced_settings_saved',
			{ settings: JSON.stringify( [ avsRule ] ) }
		);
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
