/**
 * External dependencies
 */
import {
	getDefaultNormalizer,
	render,
	screen,
	within,
} from '@testing-library/react';
import React from 'react';

/** Internal dependencies */
import FeesBreakdown from '../';
import { TimelineFeeBreakdown, TimelineItem } from 'wcpay/data/timeline/types';
import { overrideProperty } from 'jest-utils/browser-state';

const normalize = getDefaultNormalizer();
// The legacy subpath declaration exposes the chained matcher signature.
const { toBeVisible } = jest.requireActual< {
	toBeVisible: ( element: HTMLElement ) => { pass: boolean };
} >( '@testing-library/jest-dom/matchers' );

function getVisibleText( element: Element ) {
	const walker = document.createTreeWalker( element, NodeFilter.SHOW_TEXT );
	const text = [];
	for ( let node = walker.nextNode(); node; node = walker.nextNode() ) {
		if ( node.parentElement && toBeVisible( node.parentElement ).pass ) {
			text.push( node.textContent );
		}
	}
	return normalize( text.join( '' ) );
}

const baseTransactionDetails = {
	store_currency: 'USD',
	store_fee: 0,
	customer_currency: 'USD',
	customer_amount: 1000,
	customer_amount_captured: 1000,
	customer_fee: 0,
	store_amount: 1000,
	store_amount_captured: 1000,
};

const renderWithEnvelope = ( breakdown: TimelineFeeBreakdown ) => {
	const event: TimelineItem = {
		type: 'captured',
		datetime: 1713100800,
		fee_breakdown_v1: breakdown,
		transaction_details: baseTransactionDetails,
	};
	return render( <FeesBreakdown event={ event } /> );
};

describe( 'FeesBreakdown (envelope v1)', () => {
	let restoreSettings: () => void;

	beforeEach( () => {
		restoreSettings = overrideProperty( window, 'wcpaySettings', {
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
		} );
	} );

	afterEach( () => {
		restoreSettings();
	} );

	it( 'renders the nominal fee and total from the envelope', () => {
		renderWithEnvelope( {
			rows: [
				{
					key: 'base',
					kind: 'fee',
					label: null,
					amount: 59,
					currency: 'USD',
					rate: {
						percentage: 0.029,
						percentage_display: '2.90%',
						fixed: 30,
						fixed_currency: 'USD',
					},
					meta: null,
				},
				{
					key: 'additional.international',
					kind: 'fee',
					label: null,
					amount: 10,
					currency: 'USD',
					rate: { percentage: 0.01 },
					meta: null,
				},
			],
			totals: {
				fee: { amount: 69, currency: 'USD' },
				tax: { amount: 0, currency: 'USD' },
				net: { amount: 931, currency: 'USD' },
				capture_net: { amount: 931, currency: 'USD' },
				gross: { amount: 1000, currency: 'USD' },
			},
			notes: [],
		} );

		const fees = screen.getByRole( 'table', {
			name: 'Transaction fees breakdown',
		} );
		expect( getVisibleText( fees ) ).toMatch(
			/^Base fee\s*2\.90% \+ \$0\.30 USD \(-\$0\.59\)\s*International card fee\s*1% \(-\$0\.10\)\s*Total\s*\$0\.69$/
		);

		for ( const rowText of [
			/^Base fee\s*2\.90% \+ \$0\.30 USD \(-\$0\.59\)$/,
			/^International card fee\s*1% \(-\$0\.10\)$/,
			/^Total\s*\$0\.69$/,
		] ) {
			const matchingRows = within( fees ).queryAllByText(
				( directText, element ) =>
					!! element && rowText.test( getVisibleText( element ) )
			);
			expect( matchingRows ).not.toHaveLength( 0 );
		}

		expect( getVisibleText( document.body ) ).not.toMatch(
			/Stripe processing fee|Fee adjustment|refund/i
		);
	} );

	it( 'suppresses internal-only notes so they never reach merchants', () => {
		renderWithEnvelope( {
			rows: [
				{
					key: 'transaction_fee',
					kind: 'fee',
					label: null,
					amount: 150,
					currency: 'USD',
					rate: null,
					meta: null,
				},
			],
			totals: {
				fee: { amount: 150, currency: 'USD' },
				tax: { amount: 0, currency: 'USD' },
				net: { amount: 850, currency: 'USD' },
				capture_net: { amount: 850, currency: 'USD' },
				gross: { amount: 1000, currency: 'USD' },
			},
			notes: [
				{
					code: 'application_fee_refunded',
					severity: 'info',
					meta: {
						refunded_amount: 30,
						refunded_currency: 'USD',
						reason: 'amazon_pay_non_card_double_fee',
					},
				},
			],
		} );

		// Unknown / internal-only codes must not leak as raw strings.
		expect(
			screen.queryByText( 'application_fee_refunded' )
		).not.toBeInTheDocument();
	} );

	it( 'prefers the server-provided label when supplied', () => {
		renderWithEnvelope( {
			rows: [
				{
					key: 'some.unknown.key',
					kind: 'fee',
					label: 'Custom label',
					amount: 50,
					currency: 'USD',
					rate: null,
					meta: null,
				},
			],
			totals: {
				fee: { amount: 50, currency: 'USD' },
				tax: { amount: 0, currency: 'USD' },
				net: { amount: 950, currency: 'USD' },
				capture_net: { amount: 950, currency: 'USD' },
				gross: { amount: 1000, currency: 'USD' },
			},
			notes: [],
		} );

		expect( screen.getByText( 'Custom label' ) ).toBeInTheDocument();
	} );
} );
