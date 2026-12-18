/**
 * External dependencies
 */
import React from 'react';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import {
	BorderRadiusControl,
	isWooPayGlobalThemeSupportEligible,
	WooPayGlobalThemeSupportControl,
} from '../express-checkout-controls';

describe( 'BorderRadiusControl', () => {
	const renderControl = ( onChange = jest.fn() ) => {
		render(
			<BorderRadiusControl
				data={ { payment_request_button_border_radius: 4 } }
				onChange={ onChange }
			/>
		);
		return onChange;
	};

	it( 'saves the radius typed in the number input', () => {
		const onChange = renderControl();

		fireEvent.change(
			screen.getByLabelText( 'Border radius, number input' ),
			{ target: { value: '12' } }
		);

		expect( onChange ).toHaveBeenLastCalledWith( {
			payment_request_button_border_radius: 12,
		} );
	} );

	it( 'keeps the radius between 0 and 30', () => {
		const onChange = renderControl();
		const input = screen.getByLabelText( 'Border radius, number input' );

		fireEvent.change( input, { target: { value: '45' } } );
		expect( onChange ).toHaveBeenLastCalledWith( {
			payment_request_button_border_radius: 30,
		} );

		fireEvent.change( input, { target: { value: '-5' } } );
		expect( onChange ).toHaveBeenLastCalledWith( {
			payment_request_button_border_radius: 0,
		} );

		fireEvent.change( input, { target: { value: '' } } );
		expect( onChange ).toHaveBeenLastCalledWith( {
			payment_request_button_border_radius: 0,
		} );
	} );
} );

describe( 'WooPayGlobalThemeSupportControl', () => {
	const wcpayConfig = wcpaySettings as typeof wcpaySettings & {
		isWooPayGlobalThemeSupportEligible?: boolean | string;
	};
	const originalEligible = wcpayConfig.isWooPayGlobalThemeSupportEligible;

	afterEach( () => {
		wcpayConfig.isWooPayGlobalThemeSupportEligible = originalEligible;
	} );

	it( 'recognizes string "1" from wp_localize_script as eligible', () => {
		wcpayConfig.isWooPayGlobalThemeSupportEligible = '1';
		expect( isWooPayGlobalThemeSupportEligible() ).toBe( true );
		wcpayConfig.isWooPayGlobalThemeSupportEligible = '';
		expect( isWooPayGlobalThemeSupportEligible() ).toBe( false );
	} );

	it( 'disables the checkbox when WooPay is off', () => {
		render(
			<WooPayGlobalThemeSupportControl
				data={ {
					is_woopay_enabled: false,
					is_woopay_global_theme_support_enabled: false,
				} }
				onChange={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'checkbox', {
				name: 'Enable global theme support',
			} )
		).toBeDisabled();
	} );
} );
