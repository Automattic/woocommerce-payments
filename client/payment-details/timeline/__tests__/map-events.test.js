/** @format */
/**
 * External dependencies
 */
import React from 'react';
import { render, fireEvent } from '@testing-library/react';

/**
 * Internal dependencies
 */
import mapTimelineEvents, { composeTaxString } from '../map-events';

jest.mock( 'gridicons/dist/sync', () => 'SyncIcon' );
jest.mock( 'gridicons/dist/plus', () => 'PlusIcon' );
jest.mock( 'gridicons/dist/minus', () => 'MinusIcon' );
jest.mock( 'gridicons/dist/info-outline', () => 'InfoOutlineIcon' );
jest.mock( 'gridicons/dist/checkmark', () => 'CheckmarkIcon' );
jest.mock( 'gridicons/dist/cross', () => 'CrossIcon' );
jest.mock( 'gridicons/dist/notice-outline', () => 'NoticeOutlineIcon' );

describe( 'mapTimelineEvents', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		global.wcpaySettings = {
			shouldUseExplicitPrice: true,
			zeroDecimalCurrencies: [],
			connect: {
				country: 'US',
			},
			currencyData: {
				US: {
					code: 'USD',
					symbol: '$',
					symbolPosition: 'left',
					thousandSeparator: ',',
					decimalSeparator: '.',
					precision: 2,
				},
				FR: {
					code: 'EUR',
					symbol: '€',
					symbolPosition: 'right_space',
					thousandSeparator: ' ',
					decimalSeparator: ',',
					precision: 2,
				},
				GB: {
					code: 'GBP',
					symbol: '£',
					symbolPosition: 'left',
					thousandSeparator: ',',
					decimalSeparator: '.',
					precision: 2,
				},
			},
			dateFormat: 'M j, Y',
		};
	} );

	test( 'handles falsey values', () => {
		expect( mapTimelineEvents( null ) ).toStrictEqual( [] );
	} );

	test( 'formats authorized events', () => {
		expect(
			mapTimelineEvents( [
				{
					amount: 7900,
					currency: 'USD',
					datetime: 1585589596,
					type: 'authorized',
				},
			] )
		).toMatchSnapshot();
	} );

	test( 'formats authorization_voided events', () => {
		expect(
			mapTimelineEvents( [
				{
					amount: 5900,
					currency: 'USD',
					datetime: 1585652279,
					type: 'authorization_voided',
				},
			] )
		).toMatchSnapshot();
	} );

	test( 'formats authorization_expired events', () => {
		expect(
			mapTimelineEvents( [
				{
					amount: 8600,
					currency: 'USD',
					datetime: 1585691920,
					type: 'authorization_expired',
				},
			] )
		).toMatchSnapshot();
	} );

	test( 'formats card_declined events', () => {
		expect(
			mapTimelineEvents( [
				{
					amount: 7700,
					currency: 'USD',
					datetime: 1585712113,
					reason: 'card_declined',
					type: 'failed',
				},
			] )
		).toMatchSnapshot();
	} );

	test( 'formats dispute_needs_response events with no amount', () => {
		expect(
			mapTimelineEvents( [
				{
					amount: null,
					currency: null,
					datetime: 1585793174,
					deposit: null,
					dispute_id: 'some_id',
					evidence_due_by: 1585879574,
					fee: null,
					reason: 'fraudulent',
					type: 'dispute_needs_response',
				},
			] )
		).toMatchSnapshot();
	} );

	test( 'formats dispute_warning_closed events', () => {
		expect(
			mapTimelineEvents( [
				{
					datetime: 1585793174,
					type: 'dispute_warning_closed',
				},
			] )
		).toMatchSnapshot();
	} );

	test( 'formats dispute_charge_refunded events', () => {
		expect(
			mapTimelineEvents( [
				{
					datetime: 1585793174,
					type: 'dispute_charge_refunded',
				},
			] )
		).toMatchSnapshot();
	} );

	test( 'formats dispute_in_review events', () => {
		expect(
			mapTimelineEvents( [
				{
					datetime: 1585859207,
					type: 'dispute_in_review',
					user_id: 1,
				},
			] )
		).toMatchSnapshot();
	} );

	test( 'formats refund_failed events', () => {
		expect(
			mapTimelineEvents( [
				{
					datetime: 1585859207,
					type: 'refund_failed',
					user_id: 1,
					acquirer_reference_number_status: 'available',
					acquirer_reference_number: '4785767637658864',
					failure_reason: 'expired_or_canceled_card',
					amount_refunded: '100',
				},
			] )
		).toMatchSnapshot();
	} );

	test( 'formats refund_failed events without a failure reason', () => {
		const events = mapTimelineEvents( [
			{
				datetime: 1585859207,
				type: 'refund_failed',
				failure_reason: null,
				amount_refunded: '100',
			},
		] );

		expect( events[ 0 ].headline ).toBe(
			'$1.00 USD refund was attempted but failed due to an unknown reason.'
		);
	} );

	test( 'formats actionable early_fraud_warning events', () => {
		expect(
			mapTimelineEvents(
				[
					{
						datetime: 1585859207,
						type: 'early_fraud_warning',
						efw_actionable: true,
						efw_type: 'made_with_stolen_card',
					},
				],
				null,
				undefined,
				jest.fn()
			)
		).toMatchSnapshot();
	} );

	test( 'invokes the refund handler when the early_fraud_warning CTA is clicked', () => {
		const onRefund = jest.fn();
		const items = mapTimelineEvents(
			[
				{
					datetime: 1585859207,
					type: 'early_fraud_warning',
					efw_actionable: true,
					efw_type: 'made_with_stolen_card',
				},
			],
			null,
			undefined,
			onRefund
		);

		// The second item is the main timeline entry; its body carries the CTA.
		// Children are passed positionally to avoid array-key warnings.
		const { getByRole } = render(
			React.createElement( 'div', null, ...items[ 1 ].body )
		);
		fireEvent.click(
			getByRole( 'button', { name: 'Refund this payment' } )
		);

		expect( onRefund ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'formats actionable early_fraud_warning events with an unknown fraud type', () => {
		const items = mapTimelineEvents(
			[
				{
					datetime: 1585859207,
					type: 'early_fraud_warning',
					efw_actionable: true,
					efw_type: 'brand_new_stripe_enum',
				},
			],
			null,
			undefined,
			jest.fn()
		);

		// Guards against both rendering the raw enum and a stale label.
		expect(
			items[ 1 ].body.some(
				( line ) =>
					typeof line === 'string' &&
					line.includes( 'Reported reason' )
			)
		).toBe( false );

		expect( items ).toMatchSnapshot();
	} );

	test( 'formats actionable early_fraud_warning events without a refund handler', () => {
		expect(
			mapTimelineEvents( [
				{
					datetime: 1585859207,
					type: 'early_fraud_warning',
					efw_actionable: true,
					efw_type: 'made_with_stolen_card',
				},
			] )
		).toMatchSnapshot();
	} );

	test( 'formats resolved early_fraud_warning events', () => {
		expect(
			mapTimelineEvents( [
				{
					datetime: 1585859207,
					type: 'early_fraud_warning',
					efw_actionable: false,
					efw_type: 'made_with_stolen_card',
				},
			] )
		).toMatchSnapshot();
	} );

	describe( 'single currency events', () => {
		test( 'formats captured events without fee details', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 6300,
						amount_captured: 6300,
						currency: 'USD',
						datetime: 1585751874,
						deposit: {
							arrival_date: 1585785600,
							id: 'dummy_po_5eaada696b281',
						},
						fee: 350,
						type: 'captured',
						transaction_details: {
							customer_currency: 'USD',
							customer_amount: 6300,
							customer_amount_captured: 6300,
							customer_fee: 350,
							store_currency: 'USD',
							store_amount: 6300,
							store_amount_captured: 6300,
							store_fee: 350,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'should not render fee breakup when fee history is not present', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 6300,
						amount_captured: 6300,
						currency: 'USD',
						datetime: 1585751874,
						deposit: {
							arrival_date: 1585838274,
							id: 'dummy_po_5eaada696b281',
						},
						fee: 350,
						fee_rates: {
							percentage: 0.0195,
							fixed: 15,
							fixed_currency: 'USD',
						},
						type: 'captured',
						transaction_details: {
							customer_currency: 'USD',
							customer_amount: 6300,
							customer_amount_captured: 6300,
							customer_fee: 350,
							store_currency: 'USD',
							store_amount: 6300,
							store_amount_captured: 6300,
							store_fee: 350,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats captured events with fee details', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 6300,
						amount_captured: 6300,
						currency: 'USD',
						datetime: 1585751874,
						deposit: {
							arrival_date: 1585838274,
							id: 'dummy_po_5eaada696b281',
						},
						fee: 350,
						fee_rates: {
							percentage: 0.0195,
							fixed: 15,
							fixed_currency: 'USD',
							history: [
								{
									type: 'base',
									percentage_rate: 0.014,
									fixed_rate: 20,
									currency: 'gbp',
								},
								{
									type: 'additional',
									additional_type: 'international',
									percentage_rate: 0.014999999999999998,
									fixed_rate: 0,
									currency: 'gbp',
								},
								{
									type: 'additional',
									additional_type: 'fx',
									percentage_rate: 0.020000000000000004,
									fixed_rate: 0,
									currency: 'gbp',
								},
								{
									type: 'discount',
									percentage_rate: -0.049,
									fixed_rate: -20,
									currency: 'gbp',
								},
							],
						},
						type: 'captured',
						transaction_details: {
							customer_currency: 'USD',
							customer_amount: 6300,
							customer_amount_captured: 6300,
							customer_fee: 350,
							store_currency: 'USD',
							store_amount: 6300,
							store_amount_captured: 6300,
							store_fee: 350,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats captured events with just the base fee', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 6300,
						amount_captured: 6300,
						currency: 'USD',
						datetime: 1585751874,
						deposit: {
							arrival_date: 1585838274,
							id: 'dummy_po_5eaada696b281',
						},
						fee: 350,
						fee_rates: {
							percentage: 0.0195,
							fixed: 15,
							fixed_currency: 'USD',
							history: [
								{
									type: 'base',
									percentage_rate: 0.014,
									fixed_rate: 20,
									currency: 'gbp',
								},
							],
						},
						type: 'captured',
						transaction_details: {
							customer_currency: 'USD',
							customer_amount: 6300,
							customer_amount_captured: 6300,
							customer_fee: 350,
							store_currency: 'USD',
							store_amount: 6300,
							store_amount_captured: 6300,
							store_fee: 350,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats dispute_needs_response events', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 9500,
						currency: 'USD',
						datetime: 1585793174,
						deposit: null,
						dispute_id: 'some_id',
						evidence_due_by: 1585879574,
						fee: 1500,
						reason: 'fraudulent',
						type: 'dispute_needs_response',
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats partial_refund events', () => {
			expect(
				mapTimelineEvents( [
					{
						amount_refunded: 5000,
						currency: 'USD',
						datetime: 1585940281,
						deposit: null,
						type: 'partial_refund',
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats full_refund events', () => {
			expect(
				mapTimelineEvents( [
					{
						amount_refunded: 10000,
						currency: 'USD',
						datetime: 1586008266,
						deposit: null,
						type: 'full_refund',
						acquirer_reference_number_status: 'available',
						acquirer_reference_number: '4785767637658864',
					},
				] )
			).toMatchSnapshot();
		} );

		describe( 'partial capture reversal', () => {
			const RELEASED_TRANSACTION_ID = 'txn_released';
			const releaseEvent = ( type ) => ( {
				amount_refunded: 1300,
				currency: 'EUR',
				datetime: 1585940281,
				deposit: null,
				type,
				transaction_id: RELEASED_TRANSACTION_ID,
			} );
			const headlines = ( items ) =>
				items.map( ( item ) => item.headline );

			test( 'formats partial_capture_reversal events as a release', () => {
				const items = mapTimelineEvents( [
					releaseEvent( 'partial_capture_reversal' ),
				] );

				expect( headlines( items ) ).toEqual( [
					'€13.00 EUR will be deducted from a future payout.',
					'The uncaptured €13.00 EUR of the authorization was released to the customer.',
				] );
			} );

			test.each( [ 'partial_refund', 'full_refund' ] )(
				'formats a %s event for a reversal transaction as a release',
				( type ) => {
					const items = mapTimelineEvents(
						[ releaseEvent( type ) ],
						null,
						undefined,
						undefined,
						undefined,
						[ RELEASED_TRANSACTION_ID ]
					);

					expect( headlines( items ) ).toEqual( [
						'€13.00 EUR will be deducted from a future payout.',
						'The uncaptured €13.00 EUR of the authorization was released to the customer.',
					] );
				}
			);

			test( 'keeps refund events for other transactions as refunds', () => {
				const items = mapTimelineEvents(
					[
						{
							...releaseEvent( 'partial_refund' ),
							transaction_id: 'txn_refund',
						},
					],
					null,
					undefined,
					undefined,
					undefined,
					[ RELEASED_TRANSACTION_ID ]
				);

				expect( headlines( items ) ).toContain(
					'A payment of €13.00 EUR was successfully refunded.'
				);
			} );

			test( 'keeps other event types for a reversal transaction', () => {
				const items = mapTimelineEvents(
					[
						{
							...releaseEvent( 'refund_failed' ),
							amount_refunded: 1300,
						},
					],
					null,
					undefined,
					undefined,
					undefined,
					[ RELEASED_TRANSACTION_ID ]
				);

				expect( headlines( items ) ).not.toContain(
					'The uncaptured €13.00 EUR of the authorization was released to the customer.'
				);
			} );

			test( 'keeps refund events as refunds without reversal transactions', () => {
				const items = mapTimelineEvents(
					[ releaseEvent( 'partial_refund' ) ],
					null,
					undefined,
					undefined,
					undefined,
					null
				);

				expect( headlines( items ) ).toContain(
					'A payment of €13.00 EUR was successfully refunded.'
				);
			} );

			test( 'shows the payout deduction in the store currency', () => {
				const items = mapTimelineEvents( [
					{
						...releaseEvent( 'partial_capture_reversal' ),
						transaction_details: {
							customer_currency: 'EUR',
							customer_amount: 1300,
							store_currency: 'USD',
							store_amount: 1455,
						},
					},
				] );

				expect( headlines( items ) ).toEqual( [
					'$14.55 USD will be deducted from a future payout.',
					'The uncaptured €13.00 EUR of the authorization was released to the customer.',
				] );
				expect( items[ 1 ].body ).toEqual( [
					'1.00 EUR → 1.11923 USD: $14.55 USD',
				] );
			} );
		} );

		test( 'renders a free-text refund reason when present', () => {
			const [ , , mainItem ] = mapTimelineEvents( [
				{
					amount_refunded: 5000,
					currency: 'USD',
					datetime: 1585940281,
					deposit: null,
					type: 'partial_refund',
					reason: 'Customer changed their mind',
				},
			] );

			expect( mainItem.body ).toContain(
				'Reason: Customer changed their mind'
			);
		} );

		test( 'humanizes Stripe refund reason enums', () => {
			const [ , , mainItem ] = mapTimelineEvents( [
				{
					amount_refunded: 5000,
					currency: 'USD',
					datetime: 1585940281,
					deposit: null,
					type: 'partial_refund',
					reason: 'requested_by_customer',
				},
			] );

			expect( mainItem.body ).toContain(
				'Reason: Requested by customer'
			);
		} );

		test( 'omits the refund reason line when none was captured', () => {
			const [ , , mainItem ] = mapTimelineEvents( [
				{
					amount_refunded: 5000,
					currency: 'USD',
					datetime: 1585940281,
					deposit: null,
					type: 'partial_refund',
				},
			] );

			expect(
				mainItem.body.some(
					( line ) =>
						typeof line === 'string' && line.includes( 'Reason:' )
				)
			).toBe( false );
		} );

		test( 'formats dispute_won events', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 10000,
						currency: 'USD',
						datetime: 1586017250,
						deposit: {
							arrival_date: 1586103650,
							id: 'dummy_po_5eaada696b2d3',
						},
						fee: 1500,
						type: 'dispute_won',
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats dispute_lost events', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 10000,
						currency: 'USD',
						balance_currency: 'USD',
						datetime: 1586055370,
						deposit: {
							arrival_date: 1586141770,
							id: 'dummy_po_5eaada696b2ef',
						},
						fee: 1500,
						type: 'dispute_lost',
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats dispute_lost events with network cost', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 10000,
						currency: 'USD',
						datetime: 1586055370,
						deposit: {
							arrival_date: 1586141770,
							id: 'dummy_po_5eaada696b2ef',
						},
						fee: {
							amount: 1500,
							currency: 'usd',
						},
						network_cost: {
							amount: 500,
							currency: 'usd',
						},
						type: 'dispute_lost',
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats dispute_lost events with network cost but missing fee currency', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 10000,
						currency: 'USD',
						datetime: 1586055370,
						deposit: {
							arrival_date: 1586141770,
							id: 'dummy_po_5eaada696b2ef',
						},
						fee: 1500,
						network_cost: {
							amount: 500,
							currency: 'usd',
						},
						type: 'dispute_lost',
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats dispute_lost events with cross-currency network cost', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 10000,
						currency: 'EUR',
						datetime: 1586055370,
						deposit: {
							arrival_date: 1586141770,
							id: 'dummy_po_5eaada696b2ef',
						},
						fee: {
							amount: 1500,
							currency: 'usd',
						},
						network_cost: {
							amount: 500,
							currency: 'USD',
						},
						type: 'dispute_lost',
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats financing paydown events', () => {
			expect(
				mapTimelineEvents( [
					{
						type: 'financing_paydown',
						datetime: 1643717044,
						amount: -11000,
						loan_id: 'flxln_1KOKzdR4ByxURRrFX9A65q40',
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'gives the calendar day of the payout a financing paydown is in', () => {
			const [ paydown ] = mapTimelineEvents( [
				{
					type: 'financing_paydown',
					datetime: 1643717044,
					amount: -11000,
					loan_id: 'flxln_1KOKzdR4ByxURRrFX9A65q40',
					deposit: {
						arrival_date: 1643760000,
						id: 'dummy_po_5eaada696b281',
					},
				},
			] );
			const { container } = render( paydown.headline );

			expect( container ).toHaveTextContent(
				'$110.00 was subtracted from your Feb 2, 2022 payout.'
			);
		} );

		test( 'in person payments - tap to pay', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 1980,
						amount_captured: 1980,
						currency: 'USD',
						datetime: 1585751874,
						deposit: {
							arrival_date: 1585838274,
							id: 'dummy_po_5eaada696b281',
						},
						fee: 61,
						fee_rates: {
							percentage: 0.026,
							fixed: 20,
							fixed_currency: 'USD',
							history: [
								{
									type: 'base',
									percentage_rate: 0.026,
									fixed_rate: 10,
									currency: 'usd',
								},
								{
									type: 'additional',
									additional_type: 'device',
									percentage_rate: 0,
									fixed_rate: 10,
									currency: 'usd',
								},
							],
						},
						type: 'captured',
						transaction_details: {
							customer_currency: 'USD',
							customer_amount: 1980,
							customer_amount_captured: 1980,
							customer_fee: 61,
							store_currency: 'USD',
							store_amount: 1980,
							store_amount_captured: 1980,
							store_fee: 61,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats captured events with fee details and tax', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 6300,
						amount_captured: 6300,
						currency: 'USD',
						datetime: 1585751874,
						deposit: {
							arrival_date: 1585838274,
							id: 'dummy_po_5eaada696b281',
						},
						fee: 350,
						fee_rates: {
							percentage: 0.0195,
							fixed: 15,
							fixed_currency: 'USD',
							tax: {
								amount: 10,
								currency: 'EUR',
								percentage_rate: 0.21,
								description: 'ES VAT',
							},
							history: [
								{
									type: 'base',
									percentage_rate: 0.014,
									fixed_rate: 20,
									currency: 'gbp',
								},
								{
									type: 'additional',
									additional_type: 'international',
									percentage_rate: 0.014999999999999998,
									fixed_rate: 0,
									currency: 'gbp',
								},
								{
									type: 'additional',
									additional_type: 'fx',
									percentage_rate: 0.020000000000000004,
									fixed_rate: 0,
									currency: 'gbp',
								},
								{
									type: 'discount',
									percentage_rate: -0.049,
									fixed_rate: -20,
									currency: 'gbp',
								},
							],
						},
						type: 'captured',
						transaction_details: {
							customer_currency: 'USD',
							customer_amount: 6300,
							customer_amount_captured: 6300,
							customer_fee: 350,
							store_currency: 'USD',
							store_amount: 6300,
							store_amount_captured: 6300,
							store_fee: 350,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats captured events with fee details and zero tax', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 6300,
						amount_captured: 6300,
						currency: 'USD',
						datetime: 1585751874,
						deposit: {
							arrival_date: 1585838274,
							id: 'dummy_po_5eaada696b281',
						},
						fee: 350,
						fee_rates: {
							percentage: 0.0195,
							fixed: 15,
							fixed_currency: 'USD',
							tax: {
								amount: 0,
								currency: 'EUR',
								percentage_rate: 0.21,
								description: 'ES VAT',
							},
							history: [
								{
									type: 'base',
									percentage_rate: 0.014,
									fixed_rate: 20,
									currency: 'gbp',
								},
								{
									type: 'discount',
									percentage_rate: -0.049,
									fixed_rate: -20,
									currency: 'gbp',
								},
							],
						},
						type: 'captured',
						transaction_details: {
							customer_currency: 'USD',
							customer_amount: 6300,
							customer_amount_captured: 6300,
							customer_fee: 350,
							store_currency: 'USD',
							store_amount: 6300,
							store_amount_captured: 6300,
							store_fee: 350,
						},
					},
				] )
			).toMatchSnapshot();
		} );
	} );

	describe( 'Multi-Currency events', () => {
		test( 'formats captured events without fee details', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 1800,
						amount_captured: 1800,
						currency: 'EUR',
						datetime: 1585751874,
						deposit: {
							arrival_date: 1585838274,
							id: 'dummy_po_5eaada696b281',
						},
						fee: 52,
						type: 'captured',
						transaction_details: {
							customer_amount: 1800,
							customer_amount_captured: 1800,
							customer_currency: 'EUR',
							customer_fee: 52,
							store_amount: 2159,
							store_amount_captured: 2159,
							store_currency: 'USD',
							store_fee: 62,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats captured events with fee details', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 1800,
						amount_captured: 1800,
						currency: 'EUR',
						datetime: 1585751874,
						deposit: {
							arrival_date: 1585838274,
							id: 'dummy_po_5eaada696b281',
						},
						fee: 52,
						fee_rates: {
							percentage: 0.029,
							fixed: 30,
							fixed_currency: 'USD',
							fee_exchange_rate: {
								from_currency: 'EUR',
								to_currency: 'USD',
								from_amount: 52,
								to_amount: 62,
								rate: 0.8387096774193548,
							},
						},
						type: 'captured',
						transaction_details: {
							customer_amount: 1800,
							customer_amount_captured: 1800,
							customer_currency: 'EUR',
							customer_fee: 52,
							store_amount: 2159,
							store_amount_captured: 2159,
							store_currency: 'USD',
							store_fee: 62,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats dispute_needs_response events', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: -2160,
						currency: 'USD',
						datetime: 1585793174,
						deposit: null,
						dispute_id: 'some_id',
						evidence_due_by: 1585879574,
						fee: 1500,
						fee_rates: {
							fee_exchange_rate: {
								from_currency: 'EUR',
								to_currency: 'USD',
								from_amount: null,
								to_amount: 1500,
								rate: null,
							},
						},
						reason: 'fraudulent',
						type: 'dispute_needs_response',
						transaction_details: {
							customer_amount: 1800,
							customer_currency: 'EUR',
							customer_fee: null,
							store_amount: -2160,
							store_currency: 'USD',
							store_fee: 1500,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats partial_refund events', () => {
			global.wcpaySettings.connect.country = 'FR';

			expect(
				mapTimelineEvents( [
					{
						amount_refunded: 500,
						currency: 'EUR',
						datetime: 1585940281,
						deposit: null,
						type: 'partial_refund',
						acquirer_reference_number_status: 'available',
						acquirer_reference_number: '4785767637658864',
						fee_rates: {
							fee_exchange_rate: {
								from_currency: 'EUR',
								to_currency: 'USD',
								from_amount: 0,
								to_amount: 0,
								rate: 1,
							},
						},
						transaction_details: {
							customer_amount: 500,
							customer_amount_captured: 500,
							customer_currency: 'EUR',
							customer_fee: 0,
							store_amount: 600,
							store_amount_captured: 600,
							store_currency: 'USD',
							store_fee: 0,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats full_refund events', () => {
			global.wcpaySettings.connect.country = 'FR';

			expect(
				mapTimelineEvents( [
					{
						amount_refunded: 1800,
						currency: 'EUR',
						datetime: 1586008266,
						deposit: null,
						fee_rates: {
							fee_exchange_rate: {
								from_currency: 'EUR',
								to_currency: 'USD',
								from_amount: 0,
								to_amount: 0,
								rate: 1,
							},
						},
						type: 'full_refund',
						transaction_details: {
							customer_amount: 1800,
							customer_amount_captured: 1800,
							customer_currency: 'EUR',
							customer_fee: 0,
							store_amount: 2164,
							store_amount_captured: 2164,
							store_currency: 'USD',
							store_fee: 0,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats dispute_won events', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 2999,
						currency: 'USD',
						datetime: 1586017250,
						deposit: {
							arrival_date: 1586103650,
							id: 'dummy_po_5eaada696b2d3',
						},
						fee: -1500,
						fee_rates: {
							fee_exchange_rate: {
								from_currency: 'EUR',
								to_currency: 'USD',
								from_amount: null,
								to_amount: -1500,
								rate: null,
							},
						},
						type: 'dispute_won',
						transaction_details: {
							customer_amount: 2500,
							customer_amount_captured: 2500,
							customer_currency: 'EUR',
							customer_fee: null,
							store_amount: 2999,
							store_amount_captured: 2999,
							store_currency: 'USD',
							store_fee: -1500,
						},
					},
				] )
			).toMatchSnapshot();
		} );
	} );

	test( 'formats payment failure events with different error codes', () => {
		const testCases = [
			{
				reason: 'insufficient_funds',
				expectedMessage:
					'A payment of $77.00 USD failed: The card has insufficient funds to complete the purchase.',
			},
			{
				reason: 'expired_card',
				expectedMessage:
					'A payment of $77.00 USD failed: The card has expired.',
			},
			{
				reason: 'invalid_cvc',
				expectedMessage:
					'A payment of $77.00 USD failed: The security code is invalid.',
			},
			{
				reason: 'unknown_reason',
				expectedMessage:
					'A payment of $77.00 USD failed: The payment was declined.',
			},
		];

		testCases.forEach( ( { reason, expectedMessage } ) => {
			const events = mapTimelineEvents( [
				{
					amount: 7700,
					currency: 'USD',
					datetime: 1585712113,
					reason,
					type: 'failed',
				},
			] );

			expect( events[ 1 ].headline ).toBe( expectedMessage );
		} );
	} );

	test( 'formats payment failure events with different currencies', () => {
		const events = mapTimelineEvents( [
			{
				amount: 7700,
				currency: 'EUR',
				datetime: 1585712113,
				reason: 'card_declined',
				type: 'failed',
			},
		] );

		expect( events[ 1 ].headline ).toBe(
			'A payment of €77.00 EUR failed: The card was declined by the bank.'
		);
	} );

	describe( '3-currency scenarios', () => {
		beforeEach( () => {
			global.wcpaySettings.currencyData.SE = {
				code: 'SEK',
				symbol: 'kr',
				symbolPosition: 'right_space',
				thousandSeparator: ' ',
				decimalSeparator: ',',
				precision: 2,
			};
		} );

		test( 'formats captured events with 3 currencies - same order and base fee currencies', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 24000,
						amount_captured: 24000,
						currency: 'SEK',
						datetime: 1770202411,
						deposit: null,
						fee: 1028,
						fee_rates: {
							percentage: 0.0335,
							fixed: 2,
							fixed_currency: 'EUR',
							history: [
								{
									type: 'base',
									additional_type: '',
									fee_id: 'base-se-card-fee',
									percentage_rate: 0.015,
									fixed_rate: 20,
									currency: 'sek',
								},
								{
									type: 'discount',
									additional_type: '',
									fee_id: 'wcpay-promo-2023-incentive-10off3m-se',
									percentage_rate: -0.0015,
									fixed_rate: -2,
									currency: 'sek',
								},
								{
									type: 'additional',
									additional_type: 'fx',
									fee_id: 'additional-se-card-fx-fee',
									percentage_rate: 0.02,
									fixed_rate: 0,
									currency: 'sek',
								},
							],
							tax: {
								percentage_rate: 0.25,
								amount: 206,
								currency: 'sek',
								description: 'SE VAT',
							},
							before_tax: {
								amount: 822,
								currency: 'sek',
							},
							fee_exchange_rate: {
								from_currency: 'SEK',
								to_currency: 'EUR',
								from_amount: 1028,
								to_amount: 97,
								rate: 10.577052239003303,
							},
						},
						type: 'captured',
						transaction_id: 'txn_3Sx3iAFrftSTz62v1ndGkcn0',
						transaction_details: {
							customer_currency: 'SEK',
							customer_amount: 24000,
							customer_amount_captured: 24000,
							customer_fee: 1028,
							store_currency: 'EUR',
							store_amount: 2269,
							store_amount_captured: 2269,
							store_fee: 97,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats captured events with 3 currencies - different order, settlement, and base fee', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 2600,
						amount_captured: 2600,
						currency: 'USD',
						datetime: 1770202475,
						deposit: null,
						fee: 111,
						fee_rates: {
							percentage: 0.0335,
							fixed: 2,
							fixed_currency: 'EUR',
							history: [
								{
									type: 'base',
									additional_type: '',
									fee_id: 'base-se-card-fee',
									percentage_rate: 0.015,
									fixed_rate: 20,
									currency: 'sek',
								},
								{
									type: 'discount',
									additional_type: '',
									fee_id: 'wcpay-promo-2023-incentive-10off3m-se',
									percentage_rate: -0.0015,
									fixed_rate: -2,
									currency: 'sek',
								},
								{
									type: 'additional',
									additional_type: 'fx',
									fee_id: 'additional-se-card-fx-fee',
									percentage_rate: 0.02,
									fixed_rate: 0,
									currency: 'sek',
								},
							],
							tax: {
								percentage_rate: 0.25,
								amount: 22,
								currency: 'usd',
								description: 'SE VAT',
							},
							before_tax: {
								amount: 89,
								currency: 'usd',
							},
							fee_exchange_rate: {
								from_currency: 'USD',
								to_currency: 'EUR',
								from_amount: 111,
								to_amount: 94,
								rate: 1.18141725176356,
							},
						},
						type: 'captured',
						transaction_id: 'txn_3Sx3jDFrftSTz62v178CI0wb',
						transaction_details: {
							customer_currency: 'USD',
							customer_amount: 2600,
							customer_amount_captured: 2600,
							customer_fee: 111,
							store_currency: 'EUR',
							store_amount: 2201,
							store_amount_captured: 2201,
							store_fee: 94,
						},
					},
				] )
			).toMatchSnapshot();
		} );

		test( 'formats captured events with 3 currencies - same order and settlement currencies', () => {
			expect(
				mapTimelineEvents( [
					{
						amount: 6200,
						amount_captured: 6200,
						currency: 'EUR',
						datetime: 1770202445,
						deposit: null,
						fee: 106,
						fee_rates: {
							percentage: 0.0135,
							fixed: 2,
							fixed_currency: 'EUR',
							history: [
								{
									type: 'base',
									additional_type: '',
									fee_id: 'base-se-card-fee',
									percentage_rate: 0.015,
									fixed_rate: 20,
									currency: 'sek',
								},
								{
									type: 'discount',
									additional_type: '',
									fee_id: 'wcpay-promo-2023-incentive-10off3m-se',
									percentage_rate: -0.0015,
									fixed_rate: -2,
									currency: 'sek',
								},
							],
							tax: {
								percentage_rate: 0.25,
								amount: 21,
								currency: 'eur',
								description: 'SE VAT',
							},
							before_tax: {
								amount: 85,
								currency: 'eur',
							},
							fee_exchange_rate: null,
						},
						type: 'captured',
						transaction_id: 'txn_3Sx3iiFrftSTz62v1PCjHEmg',
						transaction_details: {
							customer_currency: 'EUR',
							customer_amount: 6200,
							customer_amount_captured: 6200,
							customer_fee: 106,
							store_currency: 'EUR',
							store_amount: 6200,
							store_amount_captured: 6200,
							store_fee: 106,
						},
					},
				] )
			).toMatchSnapshot();
		} );
	} );
} );

describe( 'mapTimelineEvents dispute ordinal qualifiers', () => {
	beforeEach( () => {
		global.wcpaySettings = {
			shouldUseExplicitPrice: true,
			zeroDecimalCurrencies: [],
			connect: { country: 'US' },
			currencyData: {
				US: {
					code: 'USD',
					symbol: '$',
					symbolPosition: 'left',
					thousandSeparator: ',',
					decimalSeparator: '.',
					precision: 2,
				},
			},
			dateFormat: 'M j, Y',
		};
	} );

	const headlineText = ( item ) =>
		render( <>{ item.headline }</> ).container.textContent;

	const disputeOrder = {
		orderById: { dp_first: 1, dp_second: 2 },
		total: 2,
	};

	const twoDisputeEvents = [
		{
			amount: 9500,
			currency: 'USD',
			datetime: 1585793174,
			deposit: null,
			dispute_id: 'dp_first',
			fee: 1500,
			reason: 'fraudulent',
			type: 'dispute_needs_response',
		},
		{
			amount: 8000,
			currency: 'USD',
			datetime: 1585879574,
			deposit: null,
			dispute_id: 'dp_second',
			fee: 1500,
			reason: 'fraudulent',
			type: 'dispute_needs_response',
		},
	];

	test( 'appends "Dispute N of M" to the status-change and main dispute lines', () => {
		const [ firstStatus, , firstMain, secondStatus, , secondMain ] =
			mapTimelineEvents( twoDisputeEvents, null, disputeOrder );

		expect( headlineText( firstStatus ) ).toContain( 'Dispute 1 of 2' );
		expect( headlineText( firstMain ) ).toContain( 'Dispute 1 of 2' );

		expect( headlineText( secondStatus ) ).toContain( 'Dispute 2 of 2' );
		expect( headlineText( secondMain ) ).toContain( 'Dispute 2 of 2' );
	} );

	test( 'leaves the deposit line unqualified', () => {
		const [ , firstDeposit ] = mapTimelineEvents(
			twoDisputeEvents,
			null,
			disputeOrder
		);

		expect( headlineText( firstDeposit ) ).not.toContain(
			'Dispute 1 of 2'
		);
	} );

	test( 'omits the qualifier when the charge has a single dispute', () => {
		const [ statusItem, , mainItem ] = mapTimelineEvents(
			[ twoDisputeEvents[ 0 ] ],
			null,
			{ orderById: { dp_first: 1 }, total: 1 }
		);

		expect( headlineText( statusItem ) ).not.toContain( '· Dispute' );
		expect( headlineText( mainItem ) ).not.toContain( '· Dispute' );
	} );

	test( 'omits the qualifier when no dispute order map is passed', () => {
		const [ statusItem ] = mapTimelineEvents( [ twoDisputeEvents[ 0 ] ] );

		expect( headlineText( statusItem ) ).not.toContain( '· Dispute' );
	} );
} );

describe( 'mapTimelineEvents Klarna loss reasons', () => {
	beforeEach( () => {
		global.wcpaySettings = {
			shouldUseExplicitPrice: true,
			zeroDecimalCurrencies: [],
			connect: { country: 'US' },
			currencyData: {
				US: {
					code: 'USD',
					symbol: '$',
					symbolPosition: 'left',
					thousandSeparator: ',',
					decimalSeparator: '.',
					precision: 2,
				},
			},
			dateFormat: 'M j, Y',
		};
	} );

	const lostEvent = ( overrides = {} ) => ( {
		amount: 10000,
		currency: 'USD',
		datetime: 1586055370,
		deposit: null,
		fee: 1500,
		type: 'dispute_lost',
		...overrides,
	} );

	// The main "Dispute lost." line is the last item of the event's group.
	const mainItem = ( items ) => items[ items.length - 1 ];
	const headlineText = ( item ) =>
		render( <>{ item.headline }</> ).container.textContent;

	test( 'adds the reason to the lost item when Klarna stated one', () => {
		const items = mapTimelineEvents(
			[ lostEvent() ],
			'Klarna',
			undefined,
			undefined,
			{
				dp_klarna: {
					type: 'stated',
					display: 'Shipping policy violated',
				},
			}
		);

		expect( headlineText( mainItem( items ) ) ).toContain(
			'The customer’s payment provider, Klarna, decided against you ' +
				'for the following reason: Shipping policy violated.'
		);
	} );

	test( 'matches the reason to the event by dispute id', () => {
		const items = mapTimelineEvents(
			[ lostEvent( { dispute_id: 'dp_second' } ) ],
			'Klarna',
			{ orderById: { dp_first: 1, dp_second: 2 }, total: 2 },
			undefined,
			{
				dp_first: {
					type: 'stated',
					display: 'Proof of delivery inadequate',
				},
				dp_second: {
					type: 'stated',
					display: 'Merchant did not issue refund',
				},
			}
		);

		expect( headlineText( mainItem( items ) ) ).toContain(
			'following reason: Merchant did not issue refund.'
		);
	} );

	test( 'leaves an id-less event unannotated when the charge has several disputes', () => {
		const items = mapTimelineEvents(
			[ lostEvent() ],
			'Klarna',
			undefined,
			undefined,
			{
				dp_first: {
					type: 'stated',
					display: 'Proof of delivery inadequate',
				},
				dp_second: {
					type: 'stated',
					display: 'Shipping policy violated',
				},
			}
		);

		expect( headlineText( mainItem( items ) ) ).toContain(
			"reviewed the evidence and decided in the customer's favor."
		);
		expect( headlineText( mainItem( items ) ) ).not.toContain(
			'following reason'
		);
	} );

	test( 'leaves an id-less event unannotated when only one of several disputes stated a reason', () => {
		const items = mapTimelineEvents(
			[ lostEvent() ],
			'Klarna',
			{ orderById: { dp_first: 1, dp_second: 2 }, total: 2 },
			undefined,
			{
				dp_second: {
					type: 'stated',
					display: 'Shipping policy violated',
				},
			}
		);

		expect( headlineText( mainItem( items ) ) ).toContain(
			"reviewed the evidence and decided in the customer's favor."
		);
		expect( headlineText( mainItem( items ) ) ).not.toContain(
			'following reason'
		);
	} );

	test( 'leaves an unspecified reason to the dispute footer', () => {
		const items = mapTimelineEvents(
			[ lostEvent() ],
			'Klarna',
			undefined,
			undefined,
			{ dp_klarna: { type: 'unspecified' } }
		);

		expect( headlineText( mainItem( items ) ) ).toContain(
			"reviewed the evidence and decided in the customer's favor."
		);
		expect( headlineText( mainItem( items ) ) ).not.toContain(
			'following reason'
		);
	} );

	test( 'adds nothing for disputes without a Klarna loss reason', () => {
		const items = mapTimelineEvents( [ lostEvent() ], 'Chase Bank' );

		expect( headlineText( mainItem( items ) ) ).toContain(
			"reviewed the evidence and decided in the customer's favor."
		);
		expect( headlineText( mainItem( items ) ) ).not.toContain(
			'following reason'
		);
	} );
} );

describe( 'composeTaxString', () => {
	beforeEach( () => {
		global.wcpaySettings = {
			shouldUseExplicitPrice: true,
			zeroDecimalCurrencies: [],
			connect: { country: 'US' },
			currencyData: {
				US: {
					code: 'USD',
					symbol: '$',
					symbolPosition: 'left',
					thousandSeparator: ',',
					decimalSeparator: '.',
					precision: 2,
				},
			},
		};
	} );

	it( 'should return empty string when no tax data is present', () => {
		const event = {};
		expect( composeTaxString( event ) ).toBe( '' );
	} );

	it( 'should return empty string when fee_rates is present but no tax data', () => {
		const event = {
			fee_rates: {},
		};
		expect( composeTaxString( event ) ).toBe( '' );
	} );

	it( 'should return empty string when tax amount is zero', () => {
		const event = {
			fee_rates: {
				tax: {
					amount: 0,
					currency: 'EUR',
					percentage_rate: 0.21,
					description: 'ES VAT',
				},
			},
		};
		expect( composeTaxString( event ) ).toBe( '' );
	} );

	it( 'should format tax with localized description and percentage', () => {
		const event = {
			fee_rates: {
				tax: {
					amount: 10,
					currency: 'EUR',
					percentage_rate: 0.21,
					description: 'ES VAT',
				},
			},
		};
		expect( composeTaxString( event ) ).toBe(
			'Tax ES VAT (21.00%): -€0.10'
		);
	} );

	it( 'should use the translatable label for the tax description', () => {
		const event = {
			fee_rates: {
				tax: {
					amount: 10,
					currency: 'GBP',
					percentage_rate: 0.2,
					description: 'GB VAT',
				},
			},
		};
		expect( composeTaxString( event ) ).toBe(
			'Tax UK VAT (20.00%): -£0.10'
		);
	} );

	it( 'should format tax with just percentage when no description', () => {
		const event = {
			fee_rates: {
				tax: {
					amount: 10,
					currency: 'EUR',
					percentage_rate: 0.21,
				},
			},
		};
		expect( composeTaxString( event ) ).toBe( 'Tax (21.00%): -€0.10' );
	} );

	it( 'should format tax with just localized description when no percentage', () => {
		const event = {
			fee_rates: {
				tax: {
					amount: 10,
					currency: 'EUR',
					description: 'ES VAT',
				},
			},
		};
		expect( composeTaxString( event ) ).toBe( 'Tax ES VAT: -€0.10' );
	} );

	it( 'should handle different currencies', () => {
		const event = {
			fee_rates: {
				tax: {
					amount: 100,
					currency: 'USD',
					percentage_rate: 0.15,
					description: 'FR VAT',
				},
			},
		};
		expect( composeTaxString( event ) ).toBe(
			'Tax FR VAT (15.00%): -$1.00'
		);
	} );

	it( 'should handle tax percentage rate at boundary (0%)', () => {
		const event = {
			fee_rates: {
				tax: {
					amount: 10,
					currency: 'EUR',
					percentage_rate: 0,
					description: 'ES VAT',
				},
			},
		};
		expect( composeTaxString( event ) ).toBe( 'Tax ES VAT: -€0.10' );
	} );

	it( 'should handle tax percentage rate at boundary (100%)', () => {
		const event = {
			fee_rates: {
				tax: {
					amount: 10,
					currency: 'EUR',
					percentage_rate: 1,
					description: 'ES VAT',
				},
			},
		};
		expect( composeTaxString( event ) ).toBe(
			'Tax ES VAT (100.00%): -€0.10'
		);
	} );
} );
