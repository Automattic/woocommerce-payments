/**
 * External dependencies
 */
import React from 'react';
import { render, screen, fireEvent } from '@testing-library/react';

/**
 * Internal dependencies
 */
import ProductDetails from '../product-details';
import { overrideProperty } from 'jest-utils/browser-state';

// Mock wcpaySettings global
declare const global: {
	wcpaySettings: {
		featureFlags: {
			isDisputeAdditionalEvidenceTypesEnabled: boolean;
		};
	};
};

describe( 'ProductDetails', () => {
	let restoreSettings: () => void;
	const baseProps = {
		productType: 'physical_product',
		onProductTypeChange: jest.fn(),
		productDescription: 'A great product',
		onProductDescriptionChange: jest.fn(),
		readOnly: false,
	};

	beforeEach( () => {
		restoreSettings = overrideProperty( global, 'wcpaySettings', {
			...global.wcpaySettings,
			featureFlags: {
				...global.wcpaySettings.featureFlags,
				isDisputeAdditionalEvidenceTypesEnabled: false,
			},
		} );
	} );
	afterEach( () => restoreSettings() );

	it( 'renders product type selector and description', () => {
		render( <ProductDetails { ...baseProps } /> );
		expect( screen.getByLabelText( /PRODUCT TYPE/i ) ).toBeInTheDocument();
		expect(
			screen.getByLabelText( /PRODUCT DESCRIPTION/i )
		).toBeInTheDocument();
		expect(
			screen.getByDisplayValue( 'A great product' )
		).toBeInTheDocument();
	} );

	it( 'disables fields when readOnly', () => {
		render( <ProductDetails { ...baseProps } readOnly={ true } /> );
		expect( screen.getByLabelText( /PRODUCT TYPE/i ) ).toBeDisabled();
		expect(
			screen.getByLabelText( /PRODUCT DESCRIPTION/i )
		).toBeDisabled();
	} );

	it( 'calls change handlers', () => {
		render( <ProductDetails { ...baseProps } /> );
		fireEvent.change( screen.getByLabelText( /PRODUCT DESCRIPTION/i ), {
			target: { value: 'New desc' },
		} );
		expect( baseProps.onProductDescriptionChange ).toHaveBeenCalledWith(
			'New desc'
		);
		fireEvent.change( screen.getByLabelText( /PRODUCT TYPE/i ), {
			target: { value: 'digital_product_or_service' },
		} );
		expect( baseProps.onProductTypeChange ).toHaveBeenCalledTimes( 1 );
		expect( baseProps.onProductTypeChange.mock.calls[ 0 ][ 0 ] ).toBe(
			'digital_product_or_service'
		);
	} );

	it( 'does not show Booking/Reservation option when feature flag is disabled', () => {
		global.wcpaySettings.featureFlags.isDisputeAdditionalEvidenceTypesEnabled = false;
		render( <ProductDetails { ...baseProps } /> );
		const select = screen.getByLabelText( /PRODUCT TYPE/i );
		const options = Array.from( select.querySelectorAll( 'option' ) ).map(
			( option ) => ( option as HTMLOptionElement ).value
		);
		expect( options ).not.toContain( 'booking_reservation' );
		expect( options ).toEqual( [
			'physical_product',
			'digital_product_or_service',
			'offline_service',
			'multiple',
		] );
	} );

	it( 'shows Booking/Reservation and Other options when feature flag is enabled, without Multiple product types', () => {
		global.wcpaySettings.featureFlags.isDisputeAdditionalEvidenceTypesEnabled = true;
		render( <ProductDetails { ...baseProps } /> );
		const select = screen.getByLabelText( /PRODUCT OR SERVICE TYPE/i );
		const options = Array.from( select.querySelectorAll( 'option' ) ).map(
			( option ) => ( option as HTMLOptionElement ).value
		);
		expect( options ).toContain( 'booking_reservation' );
		expect( options ).toContain( 'event' );
		expect( options ).toContain( 'other' );
		expect( options ).not.toContain( 'multiple' );
		expect( options ).toEqual( [
			'physical_product',
			'digital_product_or_service',
			'offline_service',
			'booking_reservation',
			'event',
			'other',
		] );
	} );
} );
