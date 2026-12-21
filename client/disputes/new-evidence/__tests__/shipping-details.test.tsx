/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import ShippingDetails from '../shipping-details';
import { installScopedBrowserClock } from 'jest-utils/browser-state';

describe( 'ShippingDetails', () => {
	let clock: ReturnType< typeof installScopedBrowserClock >;
	beforeEach( () => {
		clock = installScopedBrowserClock( {
			now: Date.parse( '2026-04-29T00:00:00.001Z' ),
			dateOnly: true,
		} );
	} );
	afterEach( () => clock.restore() );

	const baseDispute = {
		evidence: {
			shipping_carrier: 'UPS',
			shipping_tracking_number: '1Z999',
			shipping_address: '123 Ship St',
			shipping_date: '2023-01-01',
		},
	};

	it( 'renders all prefilled shipping fields', () => {
		render(
			<ShippingDetails
				shippingCarrier={ baseDispute.evidence.shipping_carrier }
				shippingDate={ baseDispute.evidence.shipping_date }
				shippingTrackingNumber={
					baseDispute.evidence.shipping_tracking_number
				}
				shippingAddress={ baseDispute.evidence.shipping_address }
				onShippingCarrierChange={ jest.fn() }
				onShippingDateChange={ jest.fn() }
				onShippingTrackingNumberChange={ jest.fn() }
				onShippingAddressChange={ jest.fn() }
			/>
		);
		expect( screen.getByLabelText( /SHIPPING CARRIER/i ) ).toHaveValue(
			'UPS'
		);
		expect( screen.getByLabelText( /SHIPPING DATE/i ) ).toHaveValue(
			'2023-01-01'
		);
		expect( screen.getByLabelText( /TRACKING NUMBER/i ) ).toHaveValue(
			'1Z999'
		);
		expect( screen.getByLabelText( /SHIPPING ADDRESS/i ) ).toHaveValue(
			'123 Ship St'
		);
	} );

	it( 'defaults the shipping date to the current UTC day and leaves other missing fields empty', () => {
		const dispute = {
			evidence: {
				shipping_carrier: '',
				shipping_date: '',
				shipping_tracking_number: '',
				shipping_address: '',
			},
		};
		render(
			<ShippingDetails
				shippingCarrier={ dispute.evidence.shipping_carrier }
				shippingDate={ dispute.evidence.shipping_date }
				shippingTrackingNumber={
					dispute.evidence.shipping_tracking_number
				}
				shippingAddress={ dispute.evidence.shipping_address }
				onShippingCarrierChange={ jest.fn() }
				onShippingDateChange={ jest.fn() }
				onShippingTrackingNumberChange={ jest.fn() }
				onShippingAddressChange={ jest.fn() }
			/>
		);
		expect( screen.getByLabelText( /SHIPPING CARRIER/i ) ).toHaveValue(
			''
		);
		expect( screen.getByLabelText( /TRACKING NUMBER/i ) ).toHaveValue( '' );
		expect( screen.getByLabelText( /SHIPPING ADDRESS/i ) ).toHaveValue(
			''
		);
		expect( screen.getByLabelText( /SHIPPING DATE/i ) ).toHaveValue(
			'2026-04-29'
		);
	} );

	it( 'disables inputs when readOnly', () => {
		render(
			<ShippingDetails
				shippingCarrier={ baseDispute.evidence.shipping_carrier }
				shippingDate={ baseDispute.evidence.shipping_date }
				shippingTrackingNumber={
					baseDispute.evidence.shipping_tracking_number
				}
				shippingAddress={ baseDispute.evidence.shipping_address }
				readOnly={ true }
				onShippingCarrierChange={ jest.fn() }
				onShippingDateChange={ jest.fn() }
				onShippingTrackingNumberChange={ jest.fn() }
				onShippingAddressChange={ jest.fn() }
			/>
		);
		expect( screen.getByLabelText( /SHIPPING CARRIER/i ) ).toBeDisabled();
		expect( screen.getByLabelText( /SHIPPING DATE/i ) ).toBeDisabled();
		expect( screen.getByLabelText( /TRACKING NUMBER/i ) ).toBeDisabled();
		expect( screen.getByLabelText( /SHIPPING ADDRESS/i ) ).toBeDisabled();
	} );
} );
