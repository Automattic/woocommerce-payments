/**
 * External dependencies
 */
import React from 'react';
import { within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { renderRule } from 'jest-utils/fraud-protection';
import PurchasePriceThresholdRuleCard, {
	PurchasePriceThresholdValidation,
} from '../purchase-price-threshold';

const renderCard = ( { enabled, block, min, max } ) => {
	const { container } = renderRule( <PurchasePriceThresholdRuleCard />, {
		purchase_price_threshold: {
			enabled,
			block,
			min_amount: min,
			max_amount: max,
		},
	} );
	return within( container );
};

describe( 'purchase price threshold card', () => {
	const originalWcpaySettings = global.wcpaySettings;
	const toggleName = 'Enable Purchase Price Threshold filter';
	const warning = 'A price range must be set for this filter to take effect.';

	beforeEach( () => {
		global.wcpaySettings = {
			...originalWcpaySettings,
			featureFlags: { isFRTReviewFeatureActive: false },
		};
	} );

	afterEach( () => {
		global.wcpaySettings = originalWcpaySettings;
	} );

	test( 'shows the unchecked filter and hides its range fields when disabled', () => {
		const card = renderCard( {
			enabled: false,
			block: false,
			min: 1,
			max: 2,
		} );
		expect(
			card.getByRole( 'heading', { name: 'Purchase Price Threshold' } )
		).toBeVisible();
		expect(
			card.getByRole( 'checkbox', { name: toggleName } )
		).not.toBeChecked();
		expect( card.queryByRole( 'textbox' ) ).not.toBeInTheDocument();
		expect( card.queryByText( warning ) ).not.toBeInTheDocument();
	} );

	test( 'shows the checked filter and its saved limits', () => {
		const card = renderCard( {
			enabled: true,
			block: false,
			min: 1.25,
			max: 2.5,
		} );
		expect(
			card.getByRole( 'checkbox', { name: toggleName } )
		).toBeChecked();
		// WooCommerce's generated label IDs do not match AmountInput's explicit IDs.
		// Check the visible labels and the two textboxes in their displayed order.
		expect( card.getByText( 'Minimum purchase price' ) ).toBeVisible();
		expect( card.getByText( 'Maximum purchase price' ) ).toBeVisible();
		const fields = card.getAllByRole( 'textbox' );
		expect( fields ).toHaveLength( 2 );
		const [ minimum, maximum ] = fields;

		expect( minimum ).toBeEnabled();
		expect( maximum ).toBeEnabled();
		expect( minimum ).toHaveAccessibleDescription(
			'Leave blank for no limit $'
		);
		expect( maximum ).toHaveAccessibleDescription(
			'Leave blank for no limit $'
		);
		expect( minimum ).toHaveValue( '1.25' );
		expect( maximum ).toHaveValue( '2.5' );
	} );

	test( 'warns when both limits are empty', () => {
		const card = renderCard( {
			enabled: true,
			block: true,
			min: null,
			max: null,
		} );
		expect( card.getByText( 'Warning notice' ) ).toBeInTheDocument();
		expect( card.getByText( warning ) ).toBeVisible();
	} );

	test.each( [
		[ 1, null ],
		[ null, 2 ],
		[ 1, 2 ],
	] )(
		'does not warn with a minimum of %s and a maximum of %s',
		( min, max ) => {
			const card = renderCard( { enabled: true, block: true, min, max } );
			expect( card.queryByText( warning ) ).not.toBeInTheDocument();
		}
	);

	test( 'shows an error when the minimum exceeds the maximum', () => {
		const card = renderCard( {
			enabled: true,
			block: true,
			min: 2,
			max: 1,
		} );
		expect( card.getByText( 'Error notice' ) ).toBeInTheDocument();
		expect(
			card.getByText(
				'Maximum purchase price must be greater than the minimum purchase price.'
			)
		).toBeVisible();
		expect( card.queryByText( warning ) ).not.toBeInTheDocument();
	} );

	test.each( [
		[ true, 100, null, [] ],
		[ true, null, 100, [] ],
		[ true, 10, 100, [] ],
		[ false, null, null, [] ],
		[
			true,
			null,
			null,
			[
				'A price range must be set for the "Purchase Price threshold" filter.',
			],
		],
		[
			true,
			100,
			10,
			[
				'Maximum purchase price must be greater than the minimum purchase price.',
			],
		],
	] )(
		'validates enabled=%s with a minimum of %s and a maximum of %s',
		( enabled, min, max, expectedErrors ) => {
			const errors = [];
			const isValid = PurchasePriceThresholdValidation(
				{ enabled, block: false, min_amount: min, max_amount: max },
				( errorMessage ) => errors.push( errorMessage )
			);
			expect( isValid ).toBe( expectedErrors.length === 0 );
			expect( errors ).toStrictEqual( expectedErrors );
		}
	);
} );
