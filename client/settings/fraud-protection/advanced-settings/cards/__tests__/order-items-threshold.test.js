/**
 * External dependencies
 */
import React from 'react';
import { within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { renderRule } from 'jest-utils/fraud-protection';
import OrderItemsThresholdRuleCard, {
	OrderItemsThresholdValidation,
} from '../order-items-threshold';

const renderCard = ( { enabled, block, min, max } ) => {
	const { container } = renderRule( <OrderItemsThresholdRuleCard />, {
		order_items_threshold: {
			enabled,
			block,
			min_items: min,
			max_items: max,
		},
	} );
	return within( container );
};

describe( 'order items threshold card', () => {
	const originalWcpaySettings = global.wcpaySettings;
	const toggleName = 'Enable Order Items Threshold filter';
	const warning = 'An item range must be set for this filter to take effect.';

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
			card.getByRole( 'heading', { name: 'Order Items Threshold' } )
		).toBeVisible();
		const toggle = card.getByRole( 'checkbox', { name: toggleName } );
		expect( toggle ).not.toBeChecked();
		expect( toggle ).toHaveAccessibleDescription(
			'This filter compares the amount of items in an order to the minimum and maximum counts that you specify. ' +
				'When enabled the payment will be blocked.'
		);
		expect( card.queryByRole( 'spinbutton' ) ).not.toBeInTheDocument();
		expect( card.queryByText( warning ) ).not.toBeInTheDocument();
	} );

	test( 'shows the checked filter and its saved limits', () => {
		const card = renderCard( {
			enabled: true,
			block: false,
			min: 1,
			max: 2,
		} );
		expect(
			card.getByRole( 'checkbox', { name: toggleName } )
		).toBeChecked();
		const minimum = card.getByRole( 'spinbutton', {
			name: 'Minimum items per order',
		} );
		const maximum = card.getByRole( 'spinbutton', {
			name: 'Maximum items per order',
		} );

		expect( minimum ).toBeEnabled();
		expect( maximum ).toBeEnabled();
		expect( minimum ).toHaveAttribute( 'min', '1' );
		expect( maximum ).toHaveAttribute( 'min', '1' );
		expect( minimum ).toHaveAccessibleDescription(
			'Leave blank for no limit'
		);
		expect( maximum ).toHaveAccessibleDescription(
			'Leave blank for no limit'
		);
		expect( minimum ).toHaveValue( 1 );
		expect( maximum ).toHaveValue( 2 );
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
				'Maximum item count must be greater than the minimum item count.'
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
				'An item range must be set for the "Order Item Threshold" filter.',
			],
		],
		[
			true,
			100,
			10,
			[
				'Maximum item count must be greater than the minimum item count on the "Order Item Threshold" rule.',
			],
		],
	] )(
		'validates enabled=%s with a minimum of %s and a maximum of %s',
		( enabled, min, max, expectedErrors ) => {
			const errors = [];
			const isValid = OrderItemsThresholdValidation(
				{ enabled, block: false, min_items: min, max_items: max },
				( errorMessage ) => errors.push( errorMessage )
			);
			expect( isValid ).toBe( expectedErrors.length === 0 );
			expect( errors ).toStrictEqual( expectedErrors );
		}
	);
} );
