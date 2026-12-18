/** @format */
/**
 * External dependencies
 */
import { createRequire } from 'node:module';
import { cleanup, render, screen, within } from '@testing-library/react';
/**
 * Internal dependencies
 */
import PaymentDetailsTimeline from '../';
import { useTimeline } from 'wcpay/data/timeline';
import {
	installScopedBrowserClock,
	overrideProperty,
} from 'jest-utils/browser-state';

jest.mock( 'wcpay/data/timeline', () => ( {
	useTimeline: jest.fn(),
} ) );

describe( 'PaymentDetailsTimeline', () => {
	let restorePaymentSettings;

	beforeEach( () => {
		restorePaymentSettings = overrideProperty( window, 'wcpaySettings', {
			featureFlags: {
				paymentTimeline: true,
			},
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
			},
			dateFormat: 'M j, Y',
		} );
	} );

	afterEach( () => {
		try {
			cleanup();
		} finally {
			restorePaymentSettings();
		}
	} );

	test( 'renders loading', () => {
		useTimeline.mockReturnValue( {
			timeline: [],
			timelineError: null,
			isLoading: true,
		} );

		const { container } = render(
			<PaymentDetailsTimeline chargeId={ 'ch_test' } />
		);

		expect( container ).toMatchSnapshot();
	} );

	test( 'shows a refund event for a reversal transaction as a release', () => {
		const RELEASED_TRANSACTION_ID = 'txn_released';
		useTimeline.mockReturnValue( {
			timeline: [
				{
					amount_refunded: 1300,
					currency: 'USD',
					datetime: 1585940281,
					deposit: null,
					type: 'partial_refund',
					transaction_id: RELEASED_TRANSACTION_ID,
				},
			],
			timelineError: null,
			isLoading: false,
		} );

		render(
			<PaymentDetailsTimeline
				chargeId="ch_test"
				releasedTransactionIds={ [ RELEASED_TRANSACTION_ID ] }
			/>
		);

		expect(
			screen.getByText(
				'The uncaptured $13.00 of the authorization was released to the customer.'
			)
		).toBeInTheDocument();
		expect(
			screen.queryByText( /successfully refunded/ )
		).not.toBeInTheDocument();
	} );

	test( 'renders error', () => {
		useTimeline.mockReturnValue( {
			timeline: [],
			timelineError: new Error( 'Test error' ),
			isLoading: false,
		} );

		const { container } = render(
			<PaymentDetailsTimeline chargeId="ch_test" />
		);

		expect(
			screen.getByText( 'Error while loading timeline' )
		).toBeInTheDocument();
		expect(
			container.querySelector( '.woocommerce-timeline' )
		).not.toBeInTheDocument();
	} );

	test( 'renders a timeline item for each mapped event', () => {
		// Mock all the possible events.
		useTimeline.mockReturnValue( {
			timeline: [
				{
					amount: 7900,
					currency: 'USD',
					datetime: 1585589596,
					type: 'authorized',
				},
				{
					amount: 5900,
					currency: 'USD',
					datetime: 1585652279,
					type: 'authorization_voided',
				},
				{
					amount: 8600,
					currency: 'USD',
					datetime: 1585691920,
					type: 'authorization_expired',
				},
				{
					amount: 7700,
					currency: 'USD',
					datetime: 1585712113,
					reason: 'card_declined',
					type: 'failed',
				},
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
				{
					datetime: 1585859207,
					type: 'dispute_in_review',
					user_id: 1,
				},
				{
					amount_refunded: 5000,
					currency: 'USD',
					datetime: 1585940281,
					deposit: null,
					type: 'partial_refund',
				},
				{
					amount_refunded: 10000,
					currency: 'USD',
					datetime: 1586008266,
					deposit: null,
					type: 'full_refund',
				},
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
			],
			timelineError: null,
			isLoading: false,
		} );

		const { container } = render(
			<PaymentDetailsTimeline chargeId="ch_test" />
		);

		// The 11 mocked events expand into 27 timeline items (including status and payout entries).
		expect(
			container.querySelectorAll( '.woocommerce-timeline-item' )
		).toHaveLength( 27 );
		expect(
			screen.getByText(
				'A payment of $79.00 was successfully authorized.'
			)
		).toBeInTheDocument();
		expect(
			screen.getByText( 'A payment of $63.00 was successfully charged.' )
		).toBeInTheDocument();
	} );

	test( 'renders subscription fee correctly', () => {
		// Mock all the possible events.
		useTimeline.mockReturnValue( {
			timeline: [
				{
					type: 'captured',
					amount: 100,
					amount_captured: 100,
					fee: 34,
					fee_rates: {
						percentage: 0.039,
						fixed: 30,
						fixed_currency: 'USD',
						history: [
							{
								type: 'base',
								percentage_rate: 0.029,
								fixed_rate: 30,
								currency: 'usd',
							},
							{
								type: 'additional',
								additional_type: 'wcpay-subscription',
								percentage_rate: 0.01,
								fixed_rate: 0,
								currency: 'usd',
							},
						],
					},
					currency: 'USD',
					datetime: 1633375102,
					deposit: null,
					transaction_id: 'txn_3Jgwg6R3oniasQM30OzCiu0j',
					transaction_details: {
						customer_currency: 'USD',
						customer_amount: 100,
						customer_amount_captured: 100,
						customer_fee: 34,
						store_currency: 'USD',
						store_amount: 100,
						store_amount_captured: 100,
						store_fee: 34,
					},
				},
				{
					type: 'authorized',
					datetime: 1633375102,
					amount: 100,
					currency: 'USD',
				},
			],
			timelineError: null,
			isLoading: false,
		} );

		render( <PaymentDetailsTimeline chargeId="ch_test" /> );

		expect(
			screen.getByText( 'Fee (3.9% + $0.30): -$0.34' )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Subscription transaction fee: 1%' )
		).toBeInTheDocument();
	} );
} );

const timelineStore = jest.requireMock( 'wcpay/data/timeline' );
// Set the WordPress date instance used by WooCommerce's Timeline.
const { getSettings, setSettings } = jest.requireActual(
	createRequire( require.resolve( '@woocommerce/components' ) ).resolve(
		'@wordpress/date'
	)
);
const authorizationTime = Date.parse( '2026-01-15T23:30:00Z' );

describe( 'PaymentDetailsTimeline timezone', () => {
	test( 'renders timeline dates in the site timezone', () => {
		const incomingDateSettings = getSettings();
		const restoreTimeline = overrideProperty(
			timelineStore,
			'useTimeline',
			() => ( {
				timeline: [
					{
						amount: 7900,
						currency: 'USD',
						datetime: authorizationTime / 1000,
						type: 'authorized',
					},
				],
				timelineError: null,
				isLoading: false,
			} )
		);
		const restorePaymentSettings = overrideProperty(
			window,
			'wcpaySettings',
			{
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
				},
				dateFormat: 'M j, Y',
			}
		);
		const clock = installScopedBrowserClock( {
			now: authorizationTime,
			dateOnly: true,
		} );
		try {
			// January 15 in the New York browser is already January 16 in Athens.
			setSettings( {
				...incomingDateSettings,
				timezone: {
					string: 'Europe/Athens',
					offset: '2',
					offsetFormatted: '+02:00',
					abbr: 'EET',
				},
			} );
			render( <PaymentDetailsTimeline paymentIntentId="pi_test" /> );

			const siteDay = screen.getByText( 'January 16, 2026' );
			expect( siteDay ).toBeVisible();
			expect(
				within( siteDay.closest( 'li' ) ).getByText(
					'A payment of $79.00 was successfully authorized.'
				)
			).toBeVisible();
			expect(
				screen.queryByText( 'January 15, 2026' )
			).not.toBeInTheDocument();
		} finally {
			restoreTimeline();
			clock.restore();
			restorePaymentSettings();
			setSettings( incomingDateSettings );
		}
	} );
} );
