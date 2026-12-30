/**
 * External dependencies
 */
import React, { useMemo, useState } from 'react';
import { createRegistry, RegistryProvider } from '@wordpress/data';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useFormValidity } from '@wordpress/dataviews/wp';

/**
 * Internal dependencies
 */
import { overrideProperty } from 'jest-utils/browser-state';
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

const polyfillPointerEvent = () => {
	let restorePointerEvent: ( () => void ) | undefined;

	beforeAll( () => {
		if ( ! ( 'PointerEvent' in window ) ) {
			restorePointerEvent = overrideProperty(
				window,
				'PointerEvent',
				MouseEvent as typeof PointerEvent
			);
		}
	} );

	afterAll( () => {
		restorePointerEvent?.();
	} );
};

const fraudSubpagePath =
	'/wp-admin/admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Ffraud-protection';

const createFraudRegistry = (
	savedRecord: Record< string, unknown >,
	isSavingEntityRecord: () => boolean = () => false
) => {
	const registry = createRegistry();
	registry.registerStore( 'core', {
		reducer: () => ( {} ),
		selectors: {
			getEntityRecord: () => savedRecord,
			isSavingEntityRecord,
		},
	} );
	return registry;
};

const renderWithRegistry = (
	registry: ReturnType< typeof createRegistry >,
	data: Record< string, unknown >,
	onChange: ( edits: Record< string, unknown > ) => void = jest.fn()
) => {
	const view = render(
		<RegistryProvider value={ registry }>
			<FraudRules data={ data } onChange={ onChange } />
		</RegistryProvider>
	);
	return {
		...view,
		rerenderData: ( nextData: Record< string, unknown > ) =>
			view.rerender(
				<RegistryProvider value={ registry }>
					<FraudRules data={ nextData } onChange={ onChange } />
				</RegistryProvider>
			),
	};
};

describe( 'FraudRules', () => {
	polyfillPointerEvent();

	const originalPath = window.location.pathname + window.location.search;

	beforeEach( () => {
		setDefaultGlobals();
	} );

	afterEach( () => {
		globals.wcSettings = originalWcSettings;
		globals.wcpaySettings = originalWcpaySettings;
		window.history.replaceState( {}, '', originalPath );
	} );

	it( 'toggles a filter on and off and switches between basic and advanced protection', async () => {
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

		const avsToggle = screen.getByRole( 'switch', {
			name: 'Enable AVS Mismatch filter',
		} );
		await userEvent.click( avsToggle );
		expect( onChange ).toHaveBeenLastCalledWith( {
			advanced_fraud_protection_settings: [
				expect.objectContaining( { key: 'avs_verification' } ),
			],
			current_protection_level: 'advanced',
		} );

		await userEvent.click( avsToggle );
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

		await userEvent.click(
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
			expect(
				screen
					.getAllByRole( 'status' )
					.some( ( el ) =>
						el.textContent?.includes(
							'Orders from outside of the following countries will be blocked by the filter: Canada, United States'
						)
					)
			).toBe( true );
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

		await userEvent.click(
			screen.getByRole( 'switch', {
				name: 'Enable Purchase Price Threshold filter',
			} )
		);

		await waitFor( () => {
			expect(
				screen
					.getAllByRole( 'status' )
					.some( ( el ) =>
						el.textContent?.includes(
							'A price range must be set for this filter to take effect.'
						)
					)
			).toBe( true );
		} );

		const minInput = screen.getByLabelText( 'Minimum purchase price' );
		const maxInput = screen.getByLabelText( 'Maximum purchase price' );

		await userEvent.type( minInput, '50.5' );
		await userEvent.type( maxInput, '25' );

		await waitFor( () => {
			expect(
				screen
					.getAllByRole( 'status' )
					.some( ( el ) =>
						el.textContent?.includes(
							'Maximum purchase price must be greater than the minimum purchase price.'
						)
					)
			).toBe( true );
		} );

		await userEvent.clear( maxInput );
		await userEvent.type( maxInput, '100' );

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

		await userEvent.click(
			screen.getByRole( 'switch', {
				name: 'Enable Order Items Threshold filter',
			} )
		);
		await userEvent.type(
			screen.getByLabelText( 'Minimum items per order' ),
			'5'
		);
		await userEvent.type(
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
			screen.queryByRole( 'switch', {
				name: 'Enable International IP Address filter',
			} )
		).not.toBeInTheDocument();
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

		const avsToggle = screen.getByRole( 'switch', {
			name: 'Enable AVS Mismatch filter',
		} );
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
			screen.getByRole( 'switch', {
				name: 'Enable AVS Mismatch filter',
			} )
		).not.toBeChecked();
	} );

	it( 'preserves in-progress decimals and disabled threshold values across controlled echoes, then resets on discard', async () => {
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

		const ControlledHarness = () => {
			const [ data, setData ] = useState( savedData );
			return (
				<>
					<button
						type="button"
						onClick={ () => setData( savedData ) }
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

		render( <ControlledHarness /> );

		const minPriceInput = screen.getByLabelText( 'Minimum purchase price' );
		expect( minPriceInput ).toHaveValue( '12' );

		// Typing an in-progress decimal keeps the trailing dot when the parent echoes the emitted ruleset.
		await userEvent.clear( minPriceInput );
		await userEvent.type( minPriceInput, '10.' );
		expect( minPriceInput ).toHaveValue( '10.' );

		// Disabling and re-enabling the rule keeps the entered threshold value in local draft state.
		const priceToggle = screen.getByRole( 'switch', {
			name: 'Enable Purchase Price Threshold filter',
		} );
		await userEvent.click( priceToggle );
		expect(
			screen.queryByLabelText( 'Minimum purchase price' )
		).not.toBeInTheDocument();

		await userEvent.click( priceToggle );
		expect( screen.getByLabelText( 'Minimum purchase price' ) ).toHaveValue(
			'10'
		);

		// Replacing the ruleset on discard resets the input back to the saved value.
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		);
		expect( screen.getByLabelText( 'Minimum purchase price' ) ).toHaveValue(
			'12'
		);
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
			screen.queryByRole( 'switch', {
				name: 'Enable AVS Mismatch filter',
			} )
		).not.toBeInTheDocument();
	} );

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
			screen.getByRole( 'switch', {
				name: 'Enable Purchase Price Threshold filter',
			} )
		);
		await waitFor( () => expect( saveButton ).toBeDisabled() );

		await userEvent.type(
			screen.getByLabelText( 'Minimum purchase price' ),
			'2.01'
		);
		await waitFor( () => expect( saveButton ).toBeEnabled() );

		await userEvent.type(
			screen.getByLabelText( 'Maximum purchase price' ),
			'2.00'
		);
		await waitFor( () => expect( saveButton ).toBeDisabled() );

		// Correct the price range so validation passes again.
		const maxPriceInput = screen.getByLabelText( 'Maximum purchase price' );
		await userEvent.clear( maxPriceInput );
		await userEvent.type( maxPriceInput, '5.00' );
		await waitFor( () => expect( saveButton ).toBeEnabled() );

		// Enable Order Items Threshold and verify blank-both-fields a11y + reversed 2/0 range.
		await userEvent.click(
			screen.getByRole( 'switch', {
				name: 'Enable Order Items Threshold filter',
			} )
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

		const avsToggle = screen.getByRole( 'switch', {
			name: 'Enable AVS Mismatch filter',
		} );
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

		const ipMismatchToggle = screen.getByRole( 'switch', {
			name: 'Enable IP Address Mismatch filter',
		} );
		await userEvent.click( ipMismatchToggle );
		rerender( <FraudRules data={ latestData } onChange={ onChange } /> );
		await userEvent.click( ipMismatchToggle );

		expect( onChange ).toHaveBeenLastCalledWith( {
			advanced_fraud_protection_settings: initialRules,
			current_protection_level: 'standard',
		} );
	} );

	it( 'marks rules busy without disabling inputs and ignores toggles while the fraud-protection entity is saving', async () => {
		window.history.replaceState( {}, '', fraudSubpagePath );
		const isSavingEntityRecord = jest.fn( () => true );
		const savedRecord = {
			advanced_fraud_protection_settings: [],
			current_protection_level: 'basic',
			decline_on_avs_failure: false,
		};
		const registry = createFraudRegistry(
			savedRecord,
			isSavingEntityRecord
		);
		const onChange = jest.fn();

		const { container } = renderWithRegistry(
			registry,
			savedRecord,
			onChange
		);

		expect( isSavingEntityRecord ).toHaveBeenCalledWith(
			{},
			'woo_settings_payments',
			'woopayments/fraud-protection',
			'woopayments'
		);
		expect(
			container.querySelector( '.wcpay-form-busy-state' )
		).toHaveAttribute( 'aria-busy', 'true' );
		const avsToggle = screen.getByRole( 'switch', {
			name: 'Enable AVS Mismatch filter',
		} );
		// Uses FormBusyState instead of `disabled` so saving does not drop focus to body.
		expect( avsToggle ).not.toBeDisabled();
		await userEvent.click( avsToggle );

		expect( onChange ).not.toHaveBeenCalled();
		expect( avsToggle ).not.toBeChecked();
	} );

	it( 'uses savedRecord decline_on_avs_failure so Cmd+S or server updates keep AVS off even when wcpaySettings global is stale', () => {
		window.history.replaceState( {}, '', fraudSubpagePath );
		// Stale page-load global says AVS is on, while the saved settings record says false.
		globals.wcpaySettings = {
			...wcpaySettings,
			accountStatus: {
				fraudProtection: { declineOnAVSFailure: true },
			},
		};
		const savedRecord = {
			advanced_fraud_protection_settings: [
				{
					key: 'purchase_price_threshold',
					outcome: 'block',
					check: {
						key: 'order_total',
						operator: 'less_than',
						value: '5000|USD',
					},
				},
			],
			current_protection_level: 'advanced',
			decline_on_avs_failure: false,
		};

		renderWithRegistry( createFraudRegistry( savedRecord ), savedRecord );

		expect(
			screen.getByRole( 'switch', {
				name: 'Enable AVS Mismatch filter',
			} )
		).not.toBeChecked();
		expect(
			screen.queryByText( /enabled at the account level/ )
		).not.toBeInTheDocument();
	} );

	it( 'shows an account-level AVS notice and keeps focus when retyping a saved price after turning AVS off', async () => {
		window.history.replaceState( {}, '', fraudSubpagePath );
		const savedRecord = {
			advanced_fraud_protection_settings: [
				{
					key: 'purchase_price_threshold',
					outcome: 'block',
					check: {
						key: 'order_total',
						operator: 'less_than',
						value: '5000|USD',
					},
				},
			],
			current_protection_level: 'advanced',
			decline_on_avs_failure: true,
		};
		const registry = createFraudRegistry( savedRecord );

		let latestData: Record< string, unknown > = savedRecord;
		const onChange = jest.fn( ( edits: Record< string, unknown > ) => {
			latestData = { ...latestData, ...edits };
		} );

		const { rerenderData } = renderWithRegistry(
			registry,
			latestData,
			onChange
		);

		expect(
			screen.getByText(
				/AVS Mismatch protection is currently enabled at the account level/
			)
		).toBeInTheDocument();
		const avsToggle = screen.getByRole( 'switch', {
			name: 'Enable AVS Mismatch filter',
		} );
		expect( avsToggle ).toBeChecked();

		// Turn AVS off, then delete '0' and retype '0' in the minimum purchase price (50 -> 5 -> 50).
		await userEvent.click( avsToggle );
		rerenderData( latestData );
		expect( avsToggle ).not.toBeChecked();

		const minInput = screen.getByLabelText( 'Minimum purchase price' );
		await userEvent.click( minInput );
		await userEvent.keyboard( '{Backspace}' );
		rerenderData( latestData );
		await userEvent.keyboard( '0' );
		rerenderData( latestData );

		// AVS stays off and the input keeps focus instead of remounting.
		expect(
			screen.getByRole( 'switch', {
				name: 'Enable AVS Mismatch filter',
			} )
		).not.toBeChecked();
		expect(
			screen.getByLabelText( 'Minimum purchase price' )
		).toHaveFocus();
	} );

	it( 'derives baseline from savedRecord and restores invalid draft inputs after unmount/remount (Forward/Back)', async () => {
		window.history.replaceState( {}, '', fraudSubpagePath );
		const savedStandardRules = [ avsRule ];
		const savedRecord = {
			advanced_fraud_protection_settings: savedStandardRules,
			current_protection_level: 'standard',
			decline_on_avs_failure: true,
		};
		const registry = createFraudRegistry( savedRecord );

		let latestData: Record< string, unknown > = savedRecord;
		const onChange = jest.fn( ( edits: Record< string, unknown > ) => {
			latestData = { ...latestData, ...edits };
		} );

		// Turn Address Mismatch on, unmount (Back), remount with dirty data, then turn it off.
		const firstMount = renderWithRegistry( registry, latestData, onChange );
		await userEvent.click(
			screen.getByRole( 'switch', {
				name: 'Enable Address Mismatch filter',
			} )
		);
		firstMount.unmount();

		const secondMount = renderWithRegistry(
			registry,
			latestData,
			onChange
		);
		await userEvent.click(
			screen.getByRole( 'switch', {
				name: 'Enable Address Mismatch filter',
			} )
		);

		// Baseline came from savedRecord so reverting restores Standard instead of storing Advanced.
		expect( onChange ).toHaveBeenLastCalledWith( {
			advanced_fraud_protection_settings: savedStandardRules,
			current_protection_level: 'standard',
		} );

		// Enter invalid Order Items range (min=2, max=0), unmount (Forward), remount (Back).
		await userEvent.click(
			screen.getByRole( 'switch', {
				name: 'Enable Order Items Threshold filter',
			} )
		);
		secondMount.rerenderData( latestData );
		await userEvent.type(
			screen.getByLabelText( 'Minimum items per order' ),
			'2'
		);
		secondMount.rerenderData( latestData );
		await userEvent.type(
			screen.getByLabelText( 'Maximum items per order' ),
			'0'
		);
		secondMount.unmount();

		// Remount restores the invalid '0' value so the UI matches the error and can be corrected.
		renderWithRegistry( registry, latestData, onChange );
		expect(
			screen.getByLabelText( 'Maximum items per order' )
		).toHaveValue( 0 );
	} );
} );

describe( 'ShopperIPSource', () => {
	polyfillPointerEvent();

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
		expect( strictRadio ).toHaveAttribute( 'aria-disabled', 'true' );
		onChange.mockClear();
		await userEvent.click( strictRadio );
		expect( onChange ).not.toHaveBeenCalled();
	} );
} );

describe( 'beforeSaveFraudRules and afterSaveFraudRules', () => {
	beforeEach( () => {
		( recordEvent as jest.Mock ).mockReset();
	} );

	afterEach( () => {
		globals.wcpaySettings = originalWcpaySettings;
	} );

	it( 'syncs declineOnAVSFailure only when rules were edited and supports rollback on failure', () => {
		globals.wcpaySettings = {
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
	beforeEach( () => {
		setDefaultGlobals();
	} );

	afterEach( () => {
		globals.wcSettings = originalWcSettings;
		globals.wcpaySettings = originalWcpaySettings;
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
