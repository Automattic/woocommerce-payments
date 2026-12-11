/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { polyfillPointerEvent } from 'jest-utils/pointer-event';
import {
	WooPayCheckoutPreview,
	WooPayGlobalThemeSupportControl,
} from '../express-checkout-controls';

jest.mock(
	'../../settings/express-checkout-settings/woopay-preview',
	() => () => <div>WooPay checkout</div>
);

describe( 'WooPayGlobalThemeSupportControl', () => {
	polyfillPointerEvent();

	it( 'turns global theme support on', async () => {
		const onChange = jest.fn();
		render(
			<WooPayGlobalThemeSupportControl
				data={ {
					is_woopay_enabled: true,
					is_woopay_global_theme_support_enabled: false,
				} }
				onChange={ onChange }
			/>
		);

		await userEvent.click(
			screen.getByRole( 'checkbox', {
				name: 'Enable global theme support',
			} )
		);

		expect( onChange ).toHaveBeenCalledWith( {
			is_woopay_global_theme_support_enabled: true,
		} );
	} );

	it( 'cannot be changed while WooPay is off', async () => {
		const onChange = jest.fn();
		render(
			<WooPayGlobalThemeSupportControl
				data={ {
					is_woopay_enabled: false,
					is_woopay_global_theme_support_enabled: false,
				} }
				onChange={ onChange }
			/>
		);
		const checkbox = screen.getByRole( 'checkbox', {
			name: 'Enable global theme support',
		} );

		await userEvent.click( checkbox );

		expect( checkbox ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'describes the setting, marks it as beta and links to the docs', () => {
		render(
			<WooPayGlobalThemeSupportControl
				data={ { is_woopay_global_theme_support_enabled: true } }
				onChange={ jest.fn() }
			/>
		);

		expect(
			screen.getByRole( 'checkbox', {
				name: 'Enable global theme support',
				description: /themed with your store’s brand colors and fonts/,
			} )
		).toBeChecked();
		expect( screen.getByText( 'Beta' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', {
				name: 'Learn more (opens in a new tab)',
			} )
		).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopay-merchant-documentation/#checkout-appearance'
		);
	} );
} );

describe( 'WooPayCheckoutPreview', () => {
	it( 'labels the preview', () => {
		render( <WooPayCheckoutPreview item={ {} } /> );

		expect(
			screen.getByRole( 'group', { name: 'Preview of checkout' } )
		).toHaveTextContent( 'WooPay checkout' );
	} );
} );
