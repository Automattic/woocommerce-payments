/** @format **/

/**
 * External dependencies
 */
import { render, screen, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { composeCapturedBodyFromBreakdown } from '../compose';
import { overrideProperty } from 'jest-utils/browser-state';

describe( 'composeCapturedBodyFromBreakdown — discount row split', () => {
	let restoreSettings;

	beforeEach( () => {
		restoreSettings = overrideProperty( window, 'wcpaySettings', {
			shouldUseExplicitPrice: true,
			zeroDecimalCurrencies: [ 'jpy' ],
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

	const buildEnvelopeWithDiscount = () => ( {
		fee_breakdown_v1: {
			rows: [
				{
					key: 'base',
					kind: 'fee',
					label: null,
					amount: 59,
					currency: 'usd',
					rate: {
						percentage: 0.029,
						fixed: 30,
						fixed_currency: 'usd',
						percentage_display: '2.9%',
					},
					meta: null,
					display_amount: -59,
				},
				{
					key: 'additional.international',
					kind: 'fee',
					label: null,
					amount: 0,
					currency: 'usd',
					rate: {
						percentage: 0.015,
						fixed: 0,
						fixed_currency: 'usd',
						percentage_display: '1.5%',
					},
					meta: null,
					display_amount: 0,
				},
				{
					key: 'discount.wcpay-promo-2023', // gitleaks:allow
					kind: 'adjustment',
					label: null,
					// Promo discount — preserved negative deltas off the
					// fee history. Both `percentage` and `fixed` carry
					// negative signs end-to-end so the timeline shows
					// "Variable fee: -0.15%" / "Fixed fee: -$0.02".
					amount: 0,
					currency: 'usd',
					rate: {
						percentage: -0.0015,
						fixed: -2,
						fixed_currency: 'usd',
						percentage_display: '-0.15%',
					},
					meta: { fee_id: 'wcpay-promo-2023' },
					display_amount: 0,
				},
			],
			totals: {
				fee: {
					key: null,
					amount: 57,
					display_amount: -57,
					currency: 'usd',
					rate: {
						percentage: 0.0425,
						fixed: 28,
						fixed_currency: 'usd',
						percentage_display: '4.25%',
					},
				},
				tax: { amount: 0, display_amount: 0, currency: 'usd' },
				net: { amount: 943, currency: 'usd' },
				capture_net: { amount: 943, currency: 'usd' },
				gross: { amount: 1000, currency: 'usd' },
			},
			notes: [],
		},
	} );

	test( 'discount row renders as parent label + signed Variable/Fixed sub-bullets', () => {
		const event = buildEnvelopeWithDiscount();
		render( <>{ composeCapturedBodyFromBreakdown( event ) }</> );

		const discountLabel = screen.getByText( 'Discount' );
		expect( discountLabel ).toBeVisible();
		const details = within( discountLabel.closest( 'li' ) ).getByRole(
			'list'
		);
		const adjustments = within( details ).getAllByRole( 'listitem' );
		expect(
			adjustments.map( ( adjustment ) => adjustment.textContent.trim() )
		).toStrictEqual( [ 'Variable fee: -0.15%', 'Fixed fee: -$0.02' ] );

		const textNodes = document.createTreeWalker(
			details,
			NodeFilter.SHOW_TEXT
		);
		for (
			let text = textNodes.nextNode();
			text;
			text = textNodes.nextNode()
		) {
			if ( text.textContent.trim() ) {
				expect( text.parentElement ).toBeVisible();
			}
		}
	} );
} );
